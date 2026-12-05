<?php
declare(strict_types=1);

namespace Cybermaps\Tests\Core {

use Cybermaps\Core\CacheManager;
use Cybermaps\Core\Container;
use Cybermaps\Core\Lifecycle;
use Cybermaps\Core\Plugin;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/mocks/configuration-database.php';

final class PluginTest extends TestCase {
	private mixed $previous_database;

	protected function setUp(): void {
		parent::setUp();
		\cybermaps_mock_reset_cache_runtime();
		$this->previous_database = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new \CybermapsConfigurationDatabase();

		$GLOBALS['cybermaps_mock_is_multisite'] = false;
		$GLOBALS['cybermaps_mock_options']      = array(
			'cybermaps_settings' => array(
				'static_engine_mode' => 'all',
			),
		);
		$GLOBALS['wp_hooks']                 = array();
		$GLOBALS['cybermaps_mock_scheduled'] = array();
		$this->reset_runtime_state();
	}

	protected function tearDown(): void {
		$this->reset_runtime_state();
		$GLOBALS['wpdb'] = $this->previous_database;
		parent::tearDown();
	}

	public function test_bootstrap_registers_edge_cache_hooks_once(): void {
		( new Plugin( new Container() ) )->run();
		( new Plugin( new Container() ) )->run();

		$this->assertSame( 1, $this->hook_count( 'cybermaps_static_sync_complete' ) );
		$this->assertSame( 1, $this->hook_count( 'cybermaps_edge_cache_retry' ) );
		$this->assertSame( 1, $this->hook_count( 'cybermaps_cache_family_invalidated' ) );
		$cache_hook = array_values(
			array_filter(
				$GLOBALS['wp_hooks'],
				static fn( array $entry ): bool => 'cybermaps_cache_family_invalidated' === ( $entry['hook'] ?? '' )
			)
		);
		$this->assertSame( 3, $cache_hook[0]['accepted_args'] );
		$this->assertSame( 1, $this->hook_count( Lifecycle::RUNTIME_COUNTER_CLEANUP_HOOK ) );
	}

	public function test_public_cache_family_invalidation_is_deduplicated_per_request(): void {
		( new Plugin( new Container() ) )->run();

		Plugin::on_cache_family_invalidated( 'discovery', 7 );
		Plugin::on_cache_family_invalidated( 'discovery', 7 );

		$history = get_option( 'cybermaps_edge_cache_delivery_status', array() );
		$pending = get_option( 'cybermaps_edge_cache_pending_static', array() );

		$this->assertCount( 1, $history );
		$this->assertSame( 'pending_static_sync', $history[0]['status'] ?? '' );
		$this->assertSame( 'discovery', $history[0]['family'] ?? '' );
		$this->assertGreaterThan( 0, (int) ( $history[0]['url_count'] ?? 0 ) );
		$this->assertIsArray( $pending );
		$this->assertCount( 1, $pending );
	}

	public function test_default_well_known_dispatches_dynamic_discovery_invalidations_immediately(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings'] = array();
		$GLOBALS['cybermaps_mock_post_type_objects'] = array(
			'post' => (object) array( 'name' => 'post', 'public' => true ),
		);
		$GLOBALS['cybermaps_mock_posts'][20] = (object) array(
			'ID'          => 20,
			'post_type'   => 'post',
			'post_status' => 'publish',
		);
		( new Plugin( new Container() ) )->run();
		$previous_actions = $this->connect_cache_invalidation_action();

		try {
			CacheManager::clear_family( 'discovery' );
			( new \Cybermaps\Discovery\Manager( new \Cybermaps\Discovery\ADP(), new \Cybermaps\Discovery\Robots() ) )->on_post_saved( 20, $GLOBALS['cybermaps_mock_posts'][20] );
			( new \Cybermaps\SEO\IndexabilityInvalidator() )->on_post_meta( 1, 20, '_cybermaps_exclude_ai', '1' );
			( new \Cybermaps\Admin\Settings() )->on_discovery_center_updated( '', '{"archetype":"blog"}' );
			( new \Cybermaps\Admin\IdentityHub() )->on_identity_updated( array(), array( 'name' => 'Publisher' ) );

			$statuses = array_filter(
				( new \Cybermaps\Integration\EdgeCache\Coordinator() )->get_status(),
				static fn( array $row ): bool => 'discovery' === ( $row['family'] ?? '' )
			);
			$this->assertSame( array_fill( 0, 5, 'dispatched' ), array_column( $statuses, 'status' ) );
			$this->assertSame( array(), get_option( 'cybermaps_edge_cache_pending_static', array() ) );
			$this->assertArrayNotHasKey( 'cybermaps_bg_sync_static_files', $GLOBALS['cybermaps_mock_scheduled'] );
		} finally {
			$GLOBALS['cybermaps_mock_action_callbacks'] = $previous_actions;
		}
	}

	public function test_well_known_global_policy_change_waits_after_dynamic_content_invalidation(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings'] = array( 'static_engine_mode' => 'well_known' );
		( new Plugin( new Container() ) )->run();
		$previous_actions = $this->connect_cache_invalidation_action();

		try {
			$invalidator = new \Cybermaps\SEO\IndexabilityInvalidator();
			$invalidator->invalidate_content();
			$this->assertSame( array(), get_option( 'cybermaps_edge_cache_pending_static', array() ) );
			$invalidator->on_updated_option( 'blog_public', '1', '0' );

			$pending = get_option( 'cybermaps_edge_cache_pending_static', array() );
			$this->assertCount( 1, $pending );
			$this->assertSame( 'discovery', $pending[0]['family'] );
			$this->assertFalse( $pending[0]['static_ready'] );
			$this->assertArrayHasKey( 'cybermaps_bg_sync_static_files', $GLOBALS['cybermaps_mock_scheduled'] );
		} finally {
			$GLOBALS['cybermaps_mock_action_callbacks'] = $previous_actions;
		}
	}

	public function test_well_known_settings_mutation_waits_for_static_sync(): void {
		$old = array( 'static_engine_mode' => 'well_known', 'ai_topics' => 'old' );
		$new = array( 'static_engine_mode' => 'well_known', 'ai_topics' => 'new' );
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings'] = $new;
		( new Plugin( new Container() ) )->run();
		$previous_actions = $this->connect_cache_invalidation_action();

		try {
			( new \Cybermaps\Admin\Settings() )->on_settings_updated( $old, $new );

			$pending = get_option( 'cybermaps_edge_cache_pending_static', array() );
			$this->assertCount( 1, $pending );
			$this->assertSame( 'discovery', $pending[0]['family'] );
			$this->assertFalse( $pending[0]['static_ready'] );
			$this->assertGreaterThan( time(), (int) $pending[0]['static_wait_until'] );
			$statuses = array_filter(
				( new \Cybermaps\Integration\EdgeCache\Coordinator() )->get_status(),
				static fn( array $row ): bool => 'discovery' === ( $row['family'] ?? '' )
			);
			$this->assertNotEmpty( $statuses );
			$this->assertSame( 'pending_static_sync', reset( $statuses )['status'] );
			$this->assertArrayHasKey( 'cybermaps_bg_sync_static_files', $GLOBALS['cybermaps_mock_scheduled'] );
		} finally {
			$GLOBALS['cybermaps_mock_action_callbacks'] = $previous_actions;
		}
	}

	public function test_family_invalidation_does_not_claim_complete_url_inventory(): void {
		$method = new \ReflectionMethod( Plugin::class, 'edge_invalidation_plan' );
		foreach ( array( 'discovery', 'sitemap', 'chunks' ) as $family ) {
			$plan = $method->invoke( null, $family );
			$this->assertFalse( $plan['url_scope_complete'] );
		}
	}

	public function test_production_invalidation_deduplication_is_scoped_to_blog_family_and_generation(): void {
		$process = proc_open(
			array( PHP_BINARY, dirname( __DIR__ ) . '/fixtures/plugin-blog-invalidation.php' ),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		$this->assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] );
		$error = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$this->assertSame( 0, proc_close( $process ), $error );
		$this->assertSame( array( 1, 1, 1, 2, 3 ), json_decode( $output, true, 512, JSON_THROW_ON_ERROR ) );
	}

	/** @return array<string,array<int,callable>> */
	private function connect_cache_invalidation_action(): array {
		$previous = $GLOBALS['cybermaps_mock_action_callbacks'] ?? array();
		$GLOBALS['cybermaps_mock_action_callbacks']['cybermaps_cache_family_invalidated'][] = array( Plugin::class, 'on_cache_family_invalidated' );
		return $previous;
	}

	private function hook_count( string $hook ): int {
		return count(
			array_filter(
				$GLOBALS['wp_hooks'],
				static fn( array $entry ): bool => $hook === ( $entry['hook'] ?? '' )
			)
		);
	}

	private function reset_runtime_state(): void {
		( new \ReflectionProperty( Plugin::class, 'edge_cache_coordinator' ) )->setValue( null, null );
		( new \ReflectionProperty( Plugin::class, 'edge_cache_hooks_registered' ) )->setValue( null, false );
		( new \ReflectionProperty( Plugin::class, 'edge_invalidation_signatures' ) )->setValue( null, array() );
		( new \ReflectionProperty( \Cybermaps\Discovery\WellKnownRoutingBridge::class, 'hooks_registered' ) )->setValue( null, false );
	}
}
}
