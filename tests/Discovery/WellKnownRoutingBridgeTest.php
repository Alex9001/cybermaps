<?php
declare(strict_types=1);

namespace Cybermaps\Tests\Discovery;

use Cybermaps\Discovery\WellKnownRoutingBridge;
use PHPUnit\Framework\TestCase;

final class WellKnownRoutingBridgeTest extends TestCase {
	private string $root;

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/cybermaps-well-known-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->root . '/.well-known', 0777, true );
		$GLOBALS['cybermaps_mock_options'] = array(
			'cybermaps_settings' => array(
				'enable_discovery_hub' => '1',
				'enable_mcp_adapter'             => '0',
				'static_engine_mode'   => 'well_known',
			),
		);
		$GLOBALS['cybermaps_mock_filter_callbacks']['cybermaps_static_publication_root'] = array( fn(): string => $this->root );
		$GLOBALS['cybermaps_mock_rewrite_rules'] = array();
		$GLOBALS['wp_rewrite'] = new class() {
			public array $extra_rules_top = array();
			public array $extra_rules = array();
			public array $non_wp_rules = array();
			public function add_external_rule( string $regex, string $query ): void {
				$this->non_wp_rules[ $regex ] = $query;
			}
		};
		$this->reset_registry();
		$this->reset_hooks();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cybermaps_mock_filter_callbacks']['cybermaps_static_publication_root'], $GLOBALS['wp_rewrite'] );
		$this->reset_hooks();
		$this->remove_tree( $this->root );
		parent::tearDown();
	}

	public function test_reconcile_uses_native_global_rules_without_creating_nested_configuration(): void {
		$status = ( new WellKnownRoutingBridge() )->reconcile( false );

		$this->assertSame( 'native_rewrite', $status['status'] );
		$this->assertSame( 'wordpress_global_rewrite', $status['delivery'] );
		$this->assertFileDoesNotExist( $this->root . '/.well-known/.htaccess' );
		$this->assertArrayHasKey( '^\\.well\\-known/api\\-catalog$', $GLOBALS['wp_rewrite']->non_wp_rules );
	}

	public function test_remove_deletes_only_a_hash_verified_legacy_marker_block(): void {
		$file  = $this->root . '/.well-known/.htaccess';
		$block = "# BEGIN Cybermaps well-known routing\nRewriteEngine On\n# END Cybermaps well-known routing\n";
		file_put_contents( $file, "# Existing ACME rule\n" . $block );
		update_option( 'cybermaps_well_known_routing_hash', hash( 'sha256', $block ), false );

		$status = ( new WellKnownRoutingBridge() )->remove();

		$this->assertSame( 'removed', $status['status'] );
		$this->assertSame( "# Existing ACME rule\n", file_get_contents( $file ) );
	}

	public function test_external_legacy_edit_is_preserved_as_conflict(): void {
		$file  = $this->root . '/.well-known/.htaccess';
		$block = "# BEGIN Cybermaps well-known routing\nRewriteEngine Off\n# END Cybermaps well-known routing\n";
		file_put_contents( $file, $block );
		update_option( 'cybermaps_well_known_routing_hash', hash( 'sha256', str_replace( 'Off', 'On', $block ) ), false );

		$status = ( new WellKnownRoutingBridge() )->remove();

		$this->assertSame( 'conflict', $status['status'] );
		$this->assertSame( $block, file_get_contents( $file ) );
	}

	public static function unsafe_legacy_files(): array {
		return array( array( 'oversized' ), array( 'symlink' ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'unsafe_legacy_files' )]
	public function test_unsafe_legacy_configuration_preserves_hash_without_reading( string $kind ): void {
		$file = $this->root . '/.well-known/.htaccess';
		WP_Filesystem();
		global $wp_filesystem;
		if ( 'symlink' === $kind ) {
			symlink( $file . '.missing', $file );
		} else {
			$wp_filesystem->put_contents( $file, str_repeat( 'x', 1024 * 1024 + 1 ) );
		}
		$hash = hash( 'sha256', 'previously owned' );
		update_option( 'cybermaps_well_known_routing_hash', $hash );
		$GLOBALS['cybermaps_mock_filesystem_read_observer'] = static function (): void {
			self::fail( 'Rejected configuration reached get_contents().' );
		};
		try {
			self::assertSame( 'conflict', ( new WellKnownRoutingBridge() )->remove()['status'] );
			self::assertSame( $hash, get_option( 'cybermaps_well_known_routing_hash' ) );
		} finally {
			unset( $GLOBALS['cybermaps_mock_filesystem_read_observer'] );
		}
	}

	public function test_legacy_cleanup_retains_edits_outside_the_owned_block(): void {
		$file  = $this->root . '/.well-known/.htaccess';
		$block = "# BEGIN Cybermaps well-known routing\nRewriteEngine On\n# END Cybermaps well-known routing\n";
		$hash  = hash( 'sha256', $block );
		WP_Filesystem();
		global $wp_filesystem;
		$wp_filesystem->put_contents( $file, $block );
		update_option( 'cybermaps_well_known_routing_hash', $hash );
		$GLOBALS['cybermaps_mock_get_option_observer'] = static function ( $key ) use ( $wp_filesystem, $file, $block ): void {
			if ( 'cybermaps_well_known_routing_hash' === $key ) {
				unset( $GLOBALS['cybermaps_mock_get_option_observer'] );
				$wp_filesystem->put_contents( $file, $block . "# Added during cleanup\n" );
			}
		};
		try {
			self::assertSame( 'conflict', ( new WellKnownRoutingBridge() )->remove()['status'] );
			self::assertSame( $block . "# Added during cleanup\n", $wp_filesystem->get_contents( $file ) );
			self::assertSame( $hash, get_option( 'cybermaps_well_known_routing_hash' ) );
		} finally {
			unset( $GLOBALS['cybermaps_mock_get_option_observer'] );
		}
	}

	public function test_root_configuration_rechecks_after_saving_recovery_data(): void {
		WP_Filesystem();
		global $wp_filesystem;
		$GLOBALS['cybermaps_mock_home_path'] = $this->root;
		$file  = $this->root . '/.htaccess';
		$other = $this->root . '/other';
		$block = "# BEGIN Cybermaps managed delivery\n# END Cybermaps managed delivery\n";
		$wp_filesystem->put_contents( $this->root . '/index.php', '' );
		$wp_filesystem->put_contents( $file, $block );
		$wp_filesystem->put_contents( $other, $block );
		$option = \Cybermaps\Discovery\ManagedHtaccess::OPTION;
		$state = array( 'block' => $block, 'path' => $file );
		update_option( $option, $state );
		$GLOBALS['cybermaps_mock_update_option_behavior'] = static function ( $key, $record, $phase ) use ( $option, $file, $other ): void {
			if ( $key === $option && 'after' === $phase && isset( $record['previous'] ) ) {
				wp_delete_file( $file );
				symlink( $other, $file );
			}
		};
		try {
			( new \Cybermaps\Discovery\ManagedHtaccess() )->change( false );
			self::fail( 'A symbolic link replaced the verified configuration.' );
		} catch ( \RuntimeException $error ) {
			self::assertTrue( is_link( $file ) );
			self::assertSame( $block, $wp_filesystem->get_contents( $other ) );
			self::assertSame( $state, get_option( $option ) );
		} finally {
			unset( $GLOBALS['cybermaps_mock_update_option_behavior'], $GLOBALS['cybermaps_mock_home_path'] );
		}
	}

	public function test_failed_write_restores_absent_root_configuration(): void {
		WP_Filesystem();
		global $wp_filesystem;
		$wp_filesystem->put_contents( $this->root . '/index.php', '' );
		$file   = $this->root . '/.htaccess';
		$option = \Cybermaps\Discovery\ManagedHtaccess::OPTION;
		$state  = array( 'message' => 'Prior configuration' );
		update_option( $option, $state );
		$GLOBALS['cybermaps_mock_home_path'] = $this->root;
		$GLOBALS['cybermaps_mock_wp_filesystem_put_contents_callback'] = static function ( $path, $body ) use ( $wp_filesystem, $file ): bool {
			unset( $GLOBALS['cybermaps_mock_wp_filesystem_put_contents_callback'] );
			self::assertSame( $file, $path );
			self::assertTrue( $wp_filesystem->put_contents( $path, $body ) );
			return false;
		};
		try {
			( new \Cybermaps\Discovery\ManagedHtaccess() )->change( false );
			self::fail( 'Expected the transport write failure.' );
		} catch ( \RuntimeException $error ) {
			self::assertStringContainsString( 'could not be written', $error->getMessage() );
			self::assertFileDoesNotExist( $file );
			self::assertSame( $state, get_option( $option ) );
		} finally {
			unset( $GLOBALS['cybermaps_mock_wp_filesystem_put_contents_callback'], $GLOBALS['cybermaps_mock_home_path'] );
		}
	}

	public function test_hook_registration_is_process_idempotent(): void {
		$GLOBALS['wp_hooks'] = array();
		WellKnownRoutingBridge::register_hooks();
		WellKnownRoutingBridge::register_hooks();

		$this->assertSame( 1, $this->hook_count( WellKnownRoutingBridge::RECONCILE_HOOK ) );
		$this->assertSame( 1, $this->hook_count( WellKnownRoutingBridge::VERIFY_HOOK ) );
	}

	public function test_probe_uses_bounded_diagnostic_get(): void {
		$prior_calls = $GLOBALS['cybermaps_mock_safe_remote_get_calls'] ?? null;
		$GLOBALS['cybermaps_mock_safe_remote_get_calls'] = array();
		try {
			( new \ReflectionMethod( WellKnownRoutingBridge::class, 'probe' ) )->invoke( new WellKnownRoutingBridge(), '/.well-known/api-catalog' );
			$this->assertSame(
				array(
					'timeout'             => 8,
					'redirection'         => 0,
					'limit_response_size' => 1024,
					'headers'             => array( 'X-Cybermaps-Diagnostic' => '1' ),
				),
				$GLOBALS['cybermaps_mock_safe_remote_get_calls'][0]['args']
			);
		} finally {
			if ( null === $prior_calls ) {
				unset( $GLOBALS['cybermaps_mock_safe_remote_get_calls'] );
			} else {
				$GLOBALS['cybermaps_mock_safe_remote_get_calls'] = $prior_calls;
			}
		}
	}

	private function reset_registry(): void {
		$registry = new \ReflectionProperty( \Cybermaps\Core\EndpointRegistry::class, 'instance' );
		$registry->setValue( null, null );
	}

	private function reset_hooks(): void {
		( new \ReflectionProperty( WellKnownRoutingBridge::class, 'hooks_registered' ) )->setValue( null, false );
	}

	private function hook_count( string $hook ): int {
		return count( array_filter( $GLOBALS['wp_hooks'] ?? array(), static fn( array $entry ): bool => $hook === ( $entry['hook'] ?? '' ) ) );
	}

	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( (array) scandir( $path ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$child = $path . '/' . $item;
			! is_link( $child ) && is_dir( $child ) ? $this->remove_tree( $child ) : unlink( $child );
		}
		rmdir( $path );
	}
}
