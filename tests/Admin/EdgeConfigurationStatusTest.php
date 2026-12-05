<?php
/** Truthful read-only configuration and compatibility-mode status regressions. */
declare(strict_types=1);
namespace Cybermaps\Tests\Admin;

use Cybermaps\Admin\SitemapStatus;
use Cybermaps\Admin\SystemStatusCollector;
use Cybermaps\Integration\EdgeCache\VarnishAdapter;
use PHPUnit\Framework\TestCase;

final class EdgeConfigurationStatusTest extends TestCase {
	protected function tearDown(): void {
		foreach ( array( 'enabled', 'url', 'token', 'hosts' ) as $suffix ) { unset( $GLOBALS['cybermaps_mock_filter_callbacks']['cybermaps_varnish_purge_' . $suffix] ); }
		unset( $GLOBALS['cybermaps_mock_filter_callbacks']['cybermaps_varnish_allow_insecure_http'] );
		parent::tearDown();
	}

	private function filter( string $name, callable $callback ): void {
		$GLOBALS['cybermaps_mock_filter_callbacks'][$name] = array( $callback );
	}

	public function test_registered_false_filter_does_not_claim_enabled_transport(): void {
		$this->filter( 'cybermaps_varnish_purge_enabled', static fn(): bool => false );
		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => 'https://example.com' );
		$projection = ( new VarnishAdapter() )->configuration_status();
		self::assertFalse( $projection['enabled_for_probe'] );
		self::assertTrue( $projection['configured'] );
		self::assertFalse( $projection['valid'] );
		$item = ( new \ReflectionMethod( SystemStatusCollector::class, 'varnish_item' ) )->invoke( null );
		self::assertStringContainsString( 'Not enabled for diagnostic context', wp_json_encode( $item ) );
		self::assertStringNotContainsString( '"active"', wp_json_encode( $item ) );
	}

	public function test_endpoint_token_and_per_event_enablement_are_projected_without_secrets(): void {
		$this->filter( 'cybermaps_varnish_purge_enabled', static fn( bool $default, array $event ): bool => 'configuration_status' === $event['reason'] );
		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => home_url( '/' ) );
		$adapter = new VarnishAdapter();
		self::assertFalse( $adapter->configuration_status()['valid'] );
		$this->filter( 'cybermaps_varnish_purge_token', static fn(): string => 'sensitive-config-token' );
		self::assertSame( array( 'enabled_for_probe' => true, 'configured' => true, 'valid' => true ), $adapter->configuration_status() );
		self::assertSame( 'https', $adapter->transport_security() );
		$item = ( new \ReflectionMethod( SystemStatusCollector::class, 'varnish_item' ) )->invoke( null );
		self::assertStringContainsString( 'Enabled for diagnostic context', wp_json_encode( $item ) );
		self::assertStringNotContainsString( 'sensitive-config-token', wp_json_encode( $item ) );
		self::assertSame( 'disabled', $adapter->purge( array( 'reason' => 'actual_update', 'urls' => array() ) )['status'] );
		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => 'https://unapproved.example/purge?secret=hidden' );
		self::assertFalse( $adapter->configuration_status()['valid'] );
		$item    = ( new \ReflectionMethod( SystemStatusCollector::class, 'varnish_item' ) )->invoke( null );
		$encoded = wp_json_encode( $item );
		self::assertStringContainsString( 'HTTPS PURGE endpoint or a loopback HTTP endpoint', $encoded );
		self::assertStringNotContainsString( 'unapproved.example', $encoded );
		self::assertStringNotContainsString( 'secret=hidden', $encoded );
	}

	public function test_non_loopback_http_endpoints_are_rejected_by_default(): void {
		$this->filter( 'cybermaps_varnish_purge_enabled', static fn(): bool => true );
		$this->filter( 'cybermaps_varnish_purge_token', static fn(): string => 'test-token' );
		$this->filter( 'cybermaps_varnish_purge_hosts', static fn(): array => array( 'varnish.internal' ) );
		$adapter = new VarnishAdapter();

		foreach ( array( 'http://example.com', 'http://varnish.internal:6081' ) as $endpoint ) {
			$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => $endpoint );
			self::assertFalse( $adapter->configuration_status()['valid'] );
			self::assertSame( 'invalid', $adapter->transport_security() );
			self::assertSame( 'invalid_configuration', $adapter->purge( array( 'urls' => array( home_url( '/ai.json' ) ) ) )['status'] );
		}
	}

	/** @dataProvider loopback_http_endpoints */
	public function test_loopback_http_endpoints_are_allowed( string $endpoint ): void {
		$this->filter( 'cybermaps_varnish_purge_enabled', static fn(): bool => true );
		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => $endpoint );
		$this->filter( 'cybermaps_varnish_purge_token', static fn(): string => 'test-token' );
		$adapter = new VarnishAdapter();

		self::assertSame( array( 'enabled_for_probe' => true, 'configured' => true, 'valid' => true ), $adapter->configuration_status() );
		self::assertSame( 'loopback_http', $adapter->transport_security() );
	}

	public static function loopback_http_endpoints(): array {
		return array(
			'ipv4 loopback' => array( 'http://127.0.0.1:6081' ),
			'localhost'     => array( 'http://localhost:6081' ),
			'ipv6 loopback' => array( 'http://[::1]:6081' ),
		);
	}

	public function test_loopback_http_still_rejects_credentials_query_and_fragment(): void {
		$this->filter( 'cybermaps_varnish_purge_enabled', static fn(): bool => true );
		$this->filter( 'cybermaps_varnish_purge_token', static fn(): string => 'test-token' );
		$adapter = new VarnishAdapter();

		foreach ( array( 'http://user@127.0.0.1:6081', 'http://user:pass@127.0.0.1:6081', 'http://127.0.0.1:6081/?secret=hidden', 'http://127.0.0.1:6081/#fragment' ) as $endpoint ) {
			$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => $endpoint );
			self::assertFalse( $adapter->configuration_status()['valid'] );
			self::assertSame( 'invalid', $adapter->transport_security() );
		}
	}

	public function test_insecure_http_opt_in_warns_without_leaking_endpoint_or_token(): void {
		$this->filter( 'cybermaps_varnish_purge_enabled', static fn(): bool => true );
		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => 'http://varnish.internal:6081' );
		$this->filter( 'cybermaps_varnish_purge_token', static fn(): string => 'sensitive-purge-token' );
		$this->filter( 'cybermaps_varnish_purge_hosts', static fn(): array => array( 'varnish.internal' ) );
		$adapter = new VarnishAdapter();
		self::assertFalse( $adapter->configuration_status()['valid'] );

		$seen = array();
		$this->filter(
			'cybermaps_varnish_allow_insecure_http',
			function ( bool $allow, string $endpoint, array $event ) use ( &$seen ): bool {
				$seen[] = array( $endpoint, (string) ( $event['reason'] ?? '' ) );
				return true;
			}
		);

		self::assertTrue( $adapter->configuration_status()['valid'] );
		self::assertSame( 'insecure_http', $adapter->transport_security() );
		self::assertNotEmpty( $seen );
		self::assertSame( 'http://varnish.internal:6081', $seen[0][0] );
		self::assertSame( 'configuration_status', $seen[0][1] );

		$item    = ( new \ReflectionMethod( SystemStatusCollector::class, 'varnish_item' ) )->invoke( null );
		$encoded = wp_json_encode( $item );
		self::assertSame( 'attention', $item['state'] );
		self::assertStringContainsString( 'Non-loopback cleartext HTTP is explicitly opted in', $encoded );
		self::assertStringContainsString( 'Use HTTPS or a loopback HTTP endpoint instead', $encoded );
		self::assertStringNotContainsString( 'varnish.internal', $encoded );
		self::assertStringNotContainsString( 'sensitive-purge-token', $encoded );

		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => 'http://example.com' );
		self::assertTrue( $adapter->configuration_status()['valid'] );
		$seen_count = count( $seen );
		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => 'http://unapproved.internal:6081' );
		self::assertFalse( $adapter->configuration_status()['valid'] );
		self::assertSame( $seen_count, count( $seen ) );
	}

	/** @dataProvider truthy_non_boolean_insecure_opt_in_values */
	public function test_truthy_non_boolean_insecure_http_opt_in_is_rejected( mixed $insecure_opt_in ): void {
		$this->filter( 'cybermaps_varnish_purge_enabled', static fn(): bool => true );
		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => 'http://varnish.internal:6081' );
		$this->filter( 'cybermaps_varnish_purge_token', static fn(): string => 'test-token' );
		$this->filter( 'cybermaps_varnish_purge_hosts', static fn(): array => array( 'varnish.internal' ) );
		$this->filter( 'cybermaps_varnish_allow_insecure_http', static fn() => $insecure_opt_in );
		$adapter = new VarnishAdapter();

		self::assertFalse( $adapter->configuration_status()['valid'] );
		self::assertSame( 'invalid', $adapter->transport_security() );
		self::assertFalse( $adapter->diagnostic_snapshot()['valid'] );
		self::assertSame( 'invalid', $adapter->diagnostic_snapshot()['transport_security'] );
	}

	public static function truthy_non_boolean_insecure_opt_in_values(): array {
		return array(
			'string false' => array( 'false' ),
			'integer one'  => array( 1 ),
		);
	}

	public function test_varnish_status_uses_one_atomic_diagnostic_snapshot(): void {
		$this->filter( 'cybermaps_varnish_purge_enabled', static fn(): bool => true );
		$this->filter( 'cybermaps_varnish_purge_url', static fn(): string => 'http://varnish.internal:6081' );
		$this->filter( 'cybermaps_varnish_purge_token', static fn(): string => 'test-token' );
		$this->filter( 'cybermaps_varnish_purge_hosts', static fn(): array => array( 'varnish.internal' ) );
		$calls = 0;
		$this->filter(
			'cybermaps_varnish_allow_insecure_http',
			static function () use ( &$calls ): bool {
				++$calls;
				return 1 === $calls;
			}
		);

		$item = ( new \ReflectionMethod( SystemStatusCollector::class, 'varnish_item' ) )->invoke( null );
		self::assertSame( 'attention', $item['state'] );
		self::assertSame( 1, $calls );
	}

	public function test_diagnostic_snapshot_evaluates_enablement_before_transport_classification(): void {
		$calls = array();
		$this->filter(
			'cybermaps_varnish_purge_enabled',
			static function () use ( &$calls ): bool {
				$calls[] = 'cybermaps_varnish_purge_enabled';
				return true;
			}
		);
		$this->filter(
			'cybermaps_varnish_purge_url',
			static function () use ( &$calls ): string {
				$calls[] = 'cybermaps_varnish_purge_url';
				return 'http://varnish.internal:6081';
			}
		);
		$this->filter(
			'cybermaps_varnish_purge_token',
			static function () use ( &$calls ): string {
				$calls[] = 'cybermaps_varnish_purge_token';
				return 'test-token';
			}
		);
		$this->filter(
			'cybermaps_varnish_purge_hosts',
			static function () use ( &$calls ): array {
				$calls[] = 'cybermaps_varnish_purge_hosts';
				return array( 'varnish.internal' );
			}
		);
		$this->filter(
			'cybermaps_varnish_allow_insecure_http',
			static function () use ( &$calls ): bool {
				$calls[] = 'cybermaps_varnish_allow_insecure_http';
				return true;
			}
		);

		( new VarnishAdapter() )->diagnostic_snapshot();
		self::assertSame(
			array(
				'cybermaps_varnish_purge_enabled',
				'cybermaps_varnish_purge_url',
				'cybermaps_varnish_purge_token',
				'cybermaps_varnish_purge_hosts',
				'cybermaps_varnish_allow_insecure_http',
			),
			$calls
		);
	}

	public function test_compatibility_mode_explains_dynamic_protocols_and_disabled_hub(): void {
		$method = new \ReflectionMethod( SitemapStatus::class, 'render_well_known_mode_notice' );
		foreach ( array( true, false ) as $enabled ) {
			ob_start(); $method->invoke( null, $enabled ); $output = ob_get_clean();
			self::assertStringContainsString( 'API Catalog and Discovery Index', $output );
			self::assertStringContainsString( $enabled ? 'remain dynamic' : 'no compatibility publications are materialized', $output );
		}
	}
}
