<?php
declare(strict_types=1);

namespace Cybermaps\Tests\Core;

use Cybermaps\Core\CacheManager;
use Cybermaps\Core\RestAPI;
use Cybermaps\Discovery\LLMSTLDR;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RestAPITest extends \WP_UnitTestCase {
	private mixed $original_wpdb = null;

	protected function setUp(): void {
		parent::setUp();
		global $wpdb;

		$this->original_wpdb = $wpdb ?? null;
		$wpdb = null;
		\cybermaps_mock_reset_cache_runtime();
		$GLOBALS['cybermaps_mock_transients'] = array();
		$GLOBALS['cybermaps_mock_posts'] = array();
		$GLOBALS['cybermaps_mock_post_meta'] = array();
		$GLOBALS['cybermaps_mock_is_multisite'] = false;
		$GLOBALS['cybermaps_mock_options'] = array(
			'cybermaps_settings' => array(
				'static_engine_mode'   => 'all',
				'enable_discovery_hub' => '1',
				'enable_caching'       => '1',
			),
			'cybermaps_last_static_sync'         => '2026-07-28T10:00:00+00:00',
			'cybermaps_last_static_sync_attempt' => '2026-07-29T10:00:00+00:00',
			'cybermaps_static_generation'        => 4,
		);
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->original_wpdb;
		unset(
			$_SERVER['HTTP_IF_NONE_MATCH'],
			$GLOBALS['cybermaps_mock_get_posts_callback'],
			$GLOBALS['cybermaps_mock_get_transient_observer']
		);
		\cybermaps_mock_reset_cache_runtime();
		parent::tearDown();
	}

	public function test_unavailable_briefing_is_retryable_and_never_gets_public_cache_validators(): void {
		\cybermaps_mock_reset_cache_runtime();
		\Cybermaps\Core\CacheManager::clear_family( 'discovery' );
		$GLOBALS['cybermaps_mock_post_types'] = array( 'post' );
		$GLOBALS['cybermaps_mock_post_type_objects'] = array( 'post' => (object) array( 'public' => true ) );
		$GLOBALS['cybermaps_mock_get_posts_callback'] = static function (): never {
			throw new \Cybermaps\Core\BuildUnavailableException( 'A build already owns this publication.' );
		};
		try {
			$api = new RestAPI();
			$response = $api->get_llms_tldr();
			$request = new class { public function get_route(): string { return '/cybermaps/v1/llms-tldr'; } };
			$response = $api->add_public_cache_headers( $response, null, $request );
			self::assertSame( 503, $response->get_status() );
			self::assertSame( 'cybermaps_publication_unavailable', $response->get_data()['code'] );
			self::assertSame( '5', (string) $response->get_headers()['Retry-After'] );
			self::assertStringContainsString( 'no-store', $response->get_headers()['Cache-Control'] );
			self::assertArrayNotHasKey( 'ETag', $response->get_headers() );
		} finally {
			unset( $GLOBALS['cybermaps_mock_get_posts_callback'] );
		}
	}

	public function test_enabled_briefing_remains_a_cacheable_success_when_generation_is_stable(): void {
		$this->enable_briefing_fixture();
		$api     = new RestAPI();
		$request = $this->briefing_request();

		self::assertTrue( $api->check_llms_tldr_permission( $request ) );
		$response = $api->get_llms_tldr( $request );
		self::assertSame( 200, $response->get_status() );
		self::assertIsString( $response->get_data()['content'] );

		$response = $api->add_public_cache_headers( $response, null, $request );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'public, max-age=300, must-revalidate', $response->get_headers()['Cache-Control'] );
	}

	public function test_disabled_briefing_permission_remains_not_found(): void {
		$this->enable_briefing_fixture();
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['enable_llms_tldr'] = '0';

		$permission = ( new RestAPI() )->check_llms_tldr_permission( $this->briefing_request() );

		self::assertInstanceOf( \WP_Error::class, $permission );
	}

	public function test_briefing_invalidation_during_cached_read_returns_retryable_unavailable(): void {
		$this->enable_briefing_fixture();
		CacheManager::put( LLMSTLDR::CACHE_KEY, "# Cached briefing\n", HOUR_IN_SECONDS, 'discovery' );
		$changed = false;
		$GLOBALS['cybermaps_mock_get_transient_observer'] = static function ( string $key ) use ( &$changed ): void {
			if ( ! $changed && str_starts_with( $key, 'v2:g' ) ) {
				$changed = true;
				CacheManager::clear_family( 'discovery' );
			}
		};

		$api      = new RestAPI();
		$request  = $this->briefing_request();
		$response = $api->get_llms_tldr( $request );

		$this->assertBriefingUnavailable( $response );
		$this->assertBriefingUnavailable( $api->add_public_cache_headers( $response, null, $request ) );
		self::assertTrue( $changed );
	}

	public function test_briefing_invalidation_during_producer_fill_returns_retryable_unavailable(): void {
		$this->enable_briefing_fixture();
		$changed = false;
		$GLOBALS['cybermaps_mock_get_posts_callback'] = static function () use ( &$changed ): ?array {
			if ( ! $changed ) {
				$changed = true;
				CacheManager::clear_family( 'discovery' );
			}
			return null;
		};

		$api      = new RestAPI();
		$request  = $this->briefing_request();
		$response = $api->get_llms_tldr( $request );

		$this->assertBriefingUnavailable( $response );
		$this->assertBriefingUnavailable( $api->add_public_cache_headers( $response, null, $request ) );
		self::assertTrue( $changed );
	}

	public function test_briefing_invalidation_between_permission_and_callback_returns_retryable_unavailable(): void {
		$this->enable_briefing_fixture();
		$api     = new RestAPI();
		$request = $this->briefing_request();
		self::assertTrue( $api->check_llms_tldr_permission( $request ) );

		CacheManager::clear_family( 'discovery' );
		$response = $api->get_llms_tldr( $request );

		$this->assertBriefingUnavailable( $response );
	}

	public function test_briefing_invalidation_before_public_cache_headers_returns_retryable_unavailable(): void {
		$this->enable_briefing_fixture();
		$api      = new RestAPI();
		$request  = $this->briefing_request();
		$response = $api->get_llms_tldr( $request );
		self::assertSame( 200, $response->get_status() );

		CacheManager::clear_family( 'discovery' );
		$response = $api->add_public_cache_headers( $response, null, $request );

		$this->assertBriefingUnavailable( $response );
	}

	public function test_stale_tracked_briefing_is_unavailable_for_a_mixed_case_rest_route(): void {
		$this->enable_briefing_fixture();
		$api      = new RestAPI();
		$request  = $this->briefing_request();
		$response = $api->get_llms_tldr( $request );
		self::assertSame( 200, $response->get_status() );

		CacheManager::clear_family( 'discovery' );
		$mixed_case_request = new class() {
			public function get_route(): string {
				return '/cybermaps/v1/LLMS-TLDR';
			}
		};
		$response = $api->add_public_cache_headers( $response, null, $mixed_case_request );

		$this->assertBriefingUnavailable( $response );
	}

	public function test_disabled_briefing_not_found_response_survives_a_changed_discovery_generation(): void {
		list( $api, $request, $response ) = $this->disabled_briefing_not_found_exchange();
		CacheManager::clear_family( 'discovery' );

		$result = $api->add_public_cache_headers( $response, null, $request );

		self::assertSame( $response, $result );
		self::assertSame( 404, $result->get_status() );
		self::assertSame( 'budgeted_briefing_disabled', $result->get_data()['code'] );
		self::assertArrayNotHasKey( 'Retry-After', $result->get_headers() );
		self::assertArrayNotHasKey( 'Cache-Control', $result->get_headers() );
	}

	public function test_disabled_briefing_not_found_response_survives_an_unreadable_discovery_generation(): void {
		list( $api, $request, $response ) = $this->disabled_briefing_not_found_exchange();
		$GLOBALS['cybermaps_mock_options']['cybermaps_cache_generation_discovery'] = 'unreadable';
		self::assertSame( -1, CacheManager::get_generation( 'discovery', true ) );

		$result = $api->add_public_cache_headers( $response, null, $request );

		self::assertSame( $response, $result );
		self::assertSame( 404, $result->get_status() );
		self::assertSame( 'budgeted_briefing_disabled', $result->get_data()['code'] );
		self::assertArrayNotHasKey( 'Retry-After', $result->get_headers() );
		self::assertArrayNotHasKey( 'Cache-Control', $result->get_headers() );
	}

	public function test_publication_unavailable_response_headers_are_repaired_before_cache_decision(): void {
		$response = new \WP_REST_Response(
			array(
				'code'    => 'cybermaps_publication_unavailable',
				'message' => 'Publication is temporarily unavailable.',
			),
			503
		);

		$response = ( new RestAPI() )->add_public_cache_headers( $response, null, null );

		$this->assertBriefingUnavailable( $response );
	}

	public function test_direct_zero_arg_briefing_callback_is_still_fenced_at_publication_time(): void {
		$this->enable_briefing_fixture();
		$api      = new RestAPI();
		$response = $api->get_llms_tldr();
		self::assertSame( 200, $response->get_status() );

		CacheManager::clear_family( 'discovery' );
		$response = $api->add_public_cache_headers( $response, null, $this->briefing_request() );

		$this->assertBriefingUnavailable( $response );
	}

	public function test_direct_zero_arg_briefing_callback_repins_after_invalidation(): void {
		$this->enable_briefing_fixture();
		$api   = new RestAPI();
		$first = $api->get_llms_tldr();
		self::assertSame( 200, $first->get_status() );

		CacheManager::clear_family( 'discovery' );
		$second = $api->get_llms_tldr();

		self::assertSame( 200, $second->get_status() );
		self::assertIsString( $second->get_data()['content'] );
	}

	public function test_new_briefing_request_without_permission_check_repins_after_invalidation(): void {
		$this->enable_briefing_fixture();
		$api           = new RestAPI();
		$first_request = $this->briefing_request();
		self::assertTrue( $api->check_llms_tldr_permission( $first_request ) );
		self::assertSame( 200, $api->get_llms_tldr( $first_request )->get_status() );

		CacheManager::clear_family( 'discovery' );
		$second = $api->get_llms_tldr( $this->briefing_request() );

		self::assertSame( 200, $second->get_status() );
		self::assertIsString( $second->get_data()['content'] );
	}

	public function test_briefing_permission_uses_durable_settings_after_memo_warm_and_generation_advance(): void {
		$result = $this->run_briefing_permission_memo_fixture();

		self::assertTrue( $result['first_allowed'] );
		self::assertTrue( $result['second_is_error'] );
		self::assertSame( 'budgeted_briefing_disabled', $result['code'] );
		self::assertSame( array( 'status' => 404 ), $result['data'] );
	}

	public function test_briefing_permission_durable_read_failure_returns_the_retryable_unavailable_contract(): void {
		$result = $this->run_briefing_permission_memo_fixture();

		self::assertTrue( $result['read_failure_is_error'] );
		self::assertSame( 'cybermaps_publication_unavailable', $result['read_failure_code'] );
		self::assertSame( 503, $result['read_failure_status'] );
		self::assertSame( 503, $result['read_failure_response_status'] );
		self::assertSame( 'cybermaps_publication_unavailable', $result['read_failure_response_code'] );
		self::assertSame( '5', (string) $result['read_failure_response_headers']['Retry-After'] );
		self::assertSame( 'no-store, max-age=0', $result['read_failure_response_headers']['Cache-Control'] );
	}

	public function test_public_discovery_response_gets_cache_policy_without_premature_byte_claims(): void {
		$request = new class() {
			public function get_route(): string {
				return '/cybermaps/v1/discovery';
			}
		};
		$response = rest_ensure_response( array( 'ok' => true ) );

		$result  = ( new RestAPI() )->add_public_cache_headers( $response, null, $request );
		$headers = $result->get_headers();

		$this->assertSame( 200, $result->get_status() );
		$this->assertArrayNotHasKey( 'ETag', $headers );
		$this->assertSame( 'public, max-age=300, must-revalidate', $headers['Cache-Control'] );
		$this->assertSame( 'Accept', $headers['Vary'] );
		$this->assertSame( '6.0.0', $headers['X-Cybermaps-Version'] );
		$this->assertArrayNotHasKey( 'Content-Digest', $headers );
		$this->assertArrayNotHasKey( 'Repr-Digest', $headers );
	}

	public function test_public_health_and_mcp_card_responses_get_cache_policy(): void {
		$api = new RestAPI();
		foreach ( array( '/cybermaps/v1/health', '/cybermaps/v1/mcp/server-card' ) as $route ) {
			$request = new class( $route ) {
				public function __construct( private string $route ) {}

				public function get_route(): string {
					return $this->route;
				}
			};
			$response = $api->add_public_cache_headers( rest_ensure_response( array( 'ok' => true ) ), null, $request );

			$this->assertArrayNotHasKey( 'ETag', $response->get_headers() );
			$this->assertSame( 'public, max-age=300, must-revalidate', $response->get_headers()['Cache-Control'] );
		}
	}

	public function test_public_cache_headers_preserve_existing_wildcard_vary(): void {
		$request = new class { public function get_route(): string { return '/cybermaps/v1/discovery'; } };
		$response = rest_ensure_response( array( 'ok' => true ) );
		$response->header( 'vary', '*' );
		$result = ( new RestAPI() )->add_public_cache_headers( $response, null, $request );
		$this->assertSame( '*', $result->get_headers()['Vary'] );
	}

	public function test_public_metadata_callbacks_set_cors_and_media_type(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['mcp_mode'] = 'discovery';
		$api = new RestAPI();

		$health = $api->get_public_health();
		$card   = $api->get_mcp_server_card();

		$this->assertSame( \Cybermaps\Discovery\PublicHealth::MEDIA_TYPE, $health->get_headers()['Content-Type'] );
		$this->assertSame( '*', $health->get_headers()['Access-Control-Allow-Origin'] );
		$this->assertSame( \Cybermaps\Discovery\MCPServerCard::MEDIA_TYPE, $card->get_headers()['Content-Type'] );
		$this->assertSame( '*', $card->get_headers()['Access-Control-Allow-Origin'] );
	}

	public function test_public_discovery_response_leaves_conditional_requests_to_final_serving_layer(): void {
		$request = new class() {
			public function get_route(): string {
				return '/cybermaps/v1/discovery';
			}
		};
		$api      = new RestAPI();
		$_SERVER['HTTP_IF_NONE_MATCH'] = '"' . md5( wp_json_encode( array( 'ok' => true ) ) ) . '"';

		$validated = $api->add_public_cache_headers( rest_ensure_response( array( 'ok' => true ) ), null, $request );

		$this->assertSame( 200, $validated->get_status() );
		$this->assertSame( array( 'ok' => true ), $validated->get_data() );
	}

	public function test_private_rest_response_does_not_get_public_validators(): void {
		$request = new class() {
			public function get_route(): string {
				return '/cybermaps/v1/status';
			}
		};
		$response = new \WP_REST_Response( array( 'private' => true ) );
		$response->header( 'Cache-Control', 'no-store, private' );

		$result = ( new RestAPI() )->add_public_cache_headers( $response, null, $request );

		$this->assertSame( array( 'Cache-Control' => 'no-store, private' ), $result->get_headers() );
	}

	public function test_status_reports_failed_physical_publication_factually(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_last_static_sync_report'] = array(
			'status'     => 'failed',
			'success'    => false,
			'mode'       => 'all',
			'generation' => 4,
			'counts'     => array(
				'desired' => 12,
				'written' => 3,
				'failed'  => 2,
			),
		);

		$response = ( new RestAPI() )->get_status();
		$data     = $response->get_data();

		$this->assertSame( 'degraded', $data['status'] );
		$this->assertSame( 'all', $data['static_publication']['mode'] );
		$this->assertSame( 'failed', $data['static_publication']['sync_state'] );
		$this->assertFalse( $data['static_publication']['success'] );
		$this->assertSame( 12, $data['static_publication']['counts']['desired'] );
		$this->assertSame( 3, $data['static_publication']['counts']['written'] );
		$this->assertSame( 2, $data['static_publication']['counts']['failed'] );
		$this->assertSame( 0, $data['static_publication']['counts']['conflicted'] );
		$this->assertTrue( $data['sitemap']['cache_enabled'] );
		$this->assertTrue( $data['discovery']['enabled'] );
		$this->assertSame( 'wordpress-transients', $data['cache']['backend'] );
		$this->assertSame( array(), $data['edge_invalidation'] );
		$this->assertPrivateNoStoreHeaders( $response );
	}

	public function test_status_does_not_claim_a_physical_sync_when_mode_is_off(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['static_engine_mode'] = 'off';
		$GLOBALS['cybermaps_mock_options']['cybermaps_last_static_sync_report'] = array(
			'status'     => 'failed',
			'success'    => false,
			'mode'       => 'all',
			'generation' => 4,
		);

		$response = ( new RestAPI() )->get_status();
		$data     = $response->get_data();

		$this->assertSame( 'operational', $data['status'] );
		$this->assertSame( 'not_required', $data['static_publication']['sync_state'] );
		$this->assertSame( 'off', $data['static_publication']['mode'] );
		$this->assertTrue( $data['static_publication']['success'] );
		$this->assertPrivateNoStoreHeaders( $response );
	}

	public function test_status_marks_a_previous_generation_report_as_stale(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_last_static_sync_report'] = array(
			'status'     => 'complete',
			'success'    => true,
			'mode'       => 'well_known',
			'generation' => 3,
		);

		$data = ( new RestAPI() )->get_status()->get_data();

		$this->assertSame( 'attention', $data['status'] );
		$this->assertSame( 'stale', $data['static_publication']['sync_state'] );
		$this->assertFalse( $data['static_publication']['success'] );
	}

	public function test_status_is_unverified_before_first_required_sync(): void {
		unset( $GLOBALS['cybermaps_mock_options']['cybermaps_last_static_sync_report'] );

		$data = ( new RestAPI() )->get_status()->get_data();

		$this->assertSame( 'unverified', $data['status'] );
		$this->assertSame( 'not_run', $data['static_publication']['sync_state'] );
	}

	public function test_status_fails_closed_for_malformed_nested_runtime_state(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['enable_caching'] = array( '1' );
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['enable_discovery_hub'] = new \stdClass();
		$GLOBALS['cybermaps_mock_options']['cybermaps_static_generation'] = array( 4 );
		$GLOBALS['cybermaps_mock_options']['cybermaps_last_static_sync'] = array( 'bad' );
		$GLOBALS['cybermaps_mock_options']['cybermaps_last_static_sync_attempt'] = new \stdClass();
		$GLOBALS['cybermaps_mock_options']['cybermaps_last_static_sync_report'] = array(
			'status'     => array( 'complete' ),
			'mode'       => new \stdClass(),
			'generation' => array( 4 ),
			'success'    => array( true ),
			'counts'     => array(
				'desired' => array( 12 ),
				'written' => new \stdClass(),
			),
		);

		$data = ( new RestAPI() )->get_status()->get_data();

		$this->assertSame( 'unverified', $data['status'] );
		$this->assertSame( 'not_run', $data['static_publication']['sync_state'] );
		$this->assertFalse( $data['static_publication']['success'] );
		$this->assertSame( 0, $data['static_publication']['counts']['desired'] );
		$this->assertSame( 0, $data['static_publication']['counts']['written'] );
		$this->assertSame( '', $data['static_publication']['last_success'] );
		$this->assertSame( '', $data['static_publication']['last_attempt'] );
		$this->assertFalse( $data['sitemap']['cache_enabled'] );
		$this->assertFalse( $data['discovery']['enabled'] );
		$this->assertSame( 'wordpress-transients', $data['cache']['backend'] );
	}

	public function test_status_sanitizes_edge_invalidation_history(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_edge_cache_delivery_status'] = array(
			array(
				'id'         => 'evt-1',
				'time'       => 123,
				'family'     => 'discovery',
				'generation' => 9,
				'tag_count'  => 3,
				'url_count'  => 2,
				'status'     => 'ok',
				'urls'       => array( 'https://example.com/leak' ),
				'adapters'   => array(
					array(
						'adapter'   => 'varnish',
						'status'    => 'ok',
						'supported' => true,
						'purged'    => 2,
						'code'      => 200,
						'token'     => 'secret',
						'headers'   => array( 'Authorization' => 'Bearer token' ),
					),
				),
			),
		);

		$data    = ( new RestAPI() )->get_status()->get_data();
		$history = $data['edge_invalidation'];

		$this->assertCount( 1, $history );
		$this->assertArrayNotHasKey( 'urls', $history[0] );
		$this->assertSame(
			array(
				'adapter'   => 'varnish',
				'status'    => 'ok',
				'supported' => true,
				'purged'    => 2,
				'code'      => 200,
			),
			$history[0]['adapters'][0]
		);
	}

	public function test_latest_audit_success_is_private_and_non_cacheable(): void {
		global $wpdb;
		$wpdb = new RestAuditDatabaseStub( 7 );

		$response = ( new RestAPI() )->get_latest_audit();
		$data     = $response->get_data();

		$this->assertSame( 7, (int) $data['id'] );
		$this->assertSame( array(), $data['resources'] );
		$this->assertSame( array(), $data['findings'] );
		$this->assertSame( 0, $data['diff']['baseline_run_id'] );
		$this->assertPrivateNoStoreHeaders( $response );
	}

	public function test_edge_scope_metadata_is_preserved_with_bounded_scalar_types(): void {
		$method = new \ReflectionMethod( RestAPI::class, 'sanitize_edge_status_row' );
		$row = $method->invoke( new RestAPI(), array(
			'status' => 'incomplete',
			'requested_url_count' => '60',
			'truncated_url_count' => '10',
			'url_scope_complete' => false,
			'adapters' => array( array(
				'adapter' => 'varnish', 'status' => 'incomplete_scope',
				'count' => 50, 'failed' => 0, 'requested_url_count' => 60,
				'truncated_url_count' => 10, 'url_scope_complete' => false,
				'urls' => array( 'https://example.com/private' ), 'token' => 'secret',
			) ),
		) );
		$this->assertSame( 60, $row['requested_url_count'] );
		$this->assertSame( 10, $row['truncated_url_count'] );
		$this->assertFalse( $row['url_scope_complete'] );
		$this->assertSame( 'incomplete_scope', $row['adapters'][0]['status'] );
		$this->assertSame( 50, $row['adapters'][0]['count'] );
		$this->assertSame( 10, $row['adapters'][0]['truncated_url_count'] );
		$this->assertArrayNotHasKey( 'urls', $row['adapters'][0] );
		$this->assertArrayNotHasKey( 'token', $row['adapters'][0] );

		$row = $method->invoke( new RestAPI(), array(
			'requested_url_count' => array( 60 ), 'truncated_url_count' => new \stdClass(),
			'url_scope_complete' => array( true ),
			'adapters' => array( array( 'count' => array( 50 ), 'failed' => -5, 'url_scope_complete' => array( true ) ) ),
		) );
		$this->assertSame( 0, $row['requested_url_count'] );
		$this->assertSame( 0, $row['truncated_url_count'] );
		$this->assertFalse( $row['url_scope_complete'] );
		$this->assertFalse( $row['adapters'][0]['url_scope_complete'] );
		$this->assertSame( 0, $row['adapters'][0]['failed'] );
		$this->assertArrayNotHasKey( 'count', $row['adapters'][0] );
	}

	public function test_latest_audit_not_found_error_is_private_and_non_cacheable(): void {
		global $wpdb;
		$wpdb = new RestAuditDatabaseStub( 0 );

		$response = ( new RestAPI() )->get_latest_audit();
		$data     = $response->get_data();

		$this->assertSame( 'cybermaps_audit_not_found', $data['code'] );
		$this->assertSame( 404, $data['data']['status'] );
		$this->assertPrivateNoStoreHeaders( $response );
	}

	public function test_latest_audit_rejects_an_oversized_json_snapshot_before_hydration(): void {
		global $wpdb;
		$wpdb = new RestAuditDatabaseStub( 7, 25000, 1 );

		$response = ( new RestAPI() )->get_latest_audit();
		$data     = $response->get_data();

		$this->assertSame( 'cybermaps_audit_too_large', $data['code'] );
		$this->assertSame( 413, $data['data']['status'] );
		$this->assertStringNotContainsString(
			'SELECT * FROM wp_cybermaps_audit_resources',
			implode( "\n", $wpdb->queries )
		);
		$this->assertPrivateNoStoreHeaders( $response );
	}

	public function test_audit_run_database_failure_is_a_private_server_error_not_not_found(): void {
		global $wpdb;
		$wpdb = new RestAuditDatabaseStub( 7 );
		$wpdb->fail_profile_read = true;
		$request = new class() {
			public function get_param( string $name ): int {
				unset( $name );
				return 7;
			}
		};

		$response = ( new RestAPI() )->get_audit_run( $request );
		$data     = $response->get_data();

		$this->assertSame( 'cybermaps_audit_database_error', $data['code'] );
		$this->assertSame( 500, $data['data']['status'] );
		$this->assertPrivateNoStoreHeaders( $response );
	}

	public function test_private_url_inventory_remains_available_when_public_hub_is_disabled(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['enable_discovery_hub'] = '0';

		$response = ( new RestAPI() )->get_urls( null );
		$data     = $response->get_data();

		$this->assertFalse( $data['discovery_enabled'] );
		$this->assertArrayHasKey( 'discovery', $data );
		$this->assertArrayHasKey( 'sitemap_xml', $data );
		$this->assertPrivateNoStoreHeaders( $response );
	}

	public function test_secret_permission_fails_closed_for_malformed_stored_or_request_values(): void {
		$api = new RestAPI();
		$request = new class( 'secret-value' ) {
			public function __construct( private mixed $header ) {}

			public function get_header( string $name ): mixed {
				unset( $name );
				return $this->header;
			}
		};

		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['api_secret'] = array( 'bad' );
		$this->assertFalse( $api->check_secret_permission( $request ) );

		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['api_secret'] = 'secret-value';
		$this->assertFalse( $api->check_secret_permission( new \stdClass() ) );
		$this->assertTrue( $api->check_secret_permission( $request ) );
	}

	/** @return array<string,mixed> */
	private function run_briefing_permission_memo_fixture(): array {
		$fixture = tempnam( sys_get_temp_dir(), 'briefing-permission-fixture-' );
		self::assertIsString( $fixture );
		file_put_contents( $fixture, $this->briefing_permission_memo_fixture() );

		$process = proc_open(
			array( PHP_BINARY, $fixture ),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] );
		$error  = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit = proc_close( $process );
		unlink( $fixture );

		self::assertSame( 0, $exit, (string) $error );
		$result = json_decode( (string) $output, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $result );
		return $result;
	}

	private function briefing_permission_memo_fixture(): string {
		$template = <<<'PHP'
<?php
declare(strict_types=1);

define( 'CYBERMAPS_PHPUNIT', false );

class WP_Error {
	public function __construct(
		private string $code = '',
		private string $message = '',
		private mixed $data = ''
	) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_data(): mixed {
		return $this->data;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

require {{BOOTSTRAP}};

final class BriefingPermissionFixtureDatabase {
	public string $options = 'wp_options';
	public string $last_error = '';
	public array $last_result = array();
	public int $generation = 0;
	public bool $fail_settings = false;
	/** @var array<string,mixed> */
	public array $settings = array();

	public function prepare( string $sql, mixed ...$args ): array {
		return array( 'query' => $sql, 'args' => array_values( $args ) );
	}

	public function get_var( mixed $sql ): mixed {
		$this->last_error = '';
		$option = is_array( $sql ) ? (string) ( $sql['args'][1] ?? '' ) : '';
		if ( 'cybermaps_settings' === $option ) {
			if ( $this->fail_settings ) {
				$this->last_error = 'Simulated cybermaps_settings read failure';
				return false;
			}
			return serialize( $this->settings );
		}
		if ( 'cybermaps_cache_generation_discovery' === $option ) {
			return (string) $this->generation;
		}
		return null;
	}

	public function query( mixed $sql ): int {
		unset( $sql );
		return 0;
	}
}

cybermaps_mock_reset_cache_runtime();
$GLOBALS['wpdb'] = new BriefingPermissionFixtureDatabase();
$settings = array(
	'enable_discovery_hub' => '1',
	'enable_llms_tldr' => '1',
);
$GLOBALS['wpdb']->settings = $settings;
$GLOBALS['cybermaps_mock_options'] = array( 'cybermaps_settings' => $settings );

\Cybermaps\Core\ConfigurationStore::settings();
$api = new \Cybermaps\Core\RestAPI();
$request = new class() {
	public function get_route(): string {
		return '/cybermaps/v1/llms-tldr';
	}
};
$first = $api->check_llms_tldr_permission( $request );
$GLOBALS['wpdb']->settings['enable_llms_tldr'] = '0';
$GLOBALS['wpdb']->generation = 1;
$second = $api->check_llms_tldr_permission( $request );
$GLOBALS['wpdb']->fail_settings = true;
$read_failure = $api->check_llms_tldr_permission( $request );
$read_failure_data = $read_failure instanceof WP_Error ? $read_failure->get_error_data() : null;
$read_failure_status = is_array( $read_failure_data ) && is_scalar( $read_failure_data['status'] ?? null )
	? (int) $read_failure_data['status']
	: 0;
$read_failure_response = null;
if ( $read_failure instanceof WP_Error ) {
	$read_failure_response = new WP_REST_Response(
		array(
			'code' => $read_failure->get_error_code(),
			'message' => $read_failure->get_error_message(),
		),
		$read_failure_status
	);
	$read_failure_response = $api->add_public_cache_headers( $read_failure_response, null, $request );
}

echo json_encode(
	array(
		'first_allowed' => true === $first,
		'second_is_error' => $second instanceof WP_Error,
		'code' => $second instanceof WP_Error ? $second->get_error_code() : '',
		'data' => $second instanceof WP_Error ? $second->get_error_data() : null,
		'read_failure_is_error' => $read_failure instanceof WP_Error,
		'read_failure_code' => $read_failure instanceof WP_Error ? $read_failure->get_error_code() : '',
		'read_failure_status' => $read_failure_status,
		'read_failure_response_status' => $read_failure_response instanceof WP_REST_Response ? $read_failure_response->get_status() : 0,
		'read_failure_response_code' => $read_failure_response instanceof WP_REST_Response ? (string) ( $read_failure_response->get_data()['code'] ?? '' ) : '',
		'read_failure_response_headers' => $read_failure_response instanceof WP_REST_Response ? $read_failure_response->get_headers() : array(),
	)
);
PHP;

		return strtr(
			$template,
			array( '{{BOOTSTRAP}}' => var_export( dirname( __DIR__ ) . '/bootstrap.php', true ) )
		);
	}

	private function enable_briefing_fixture(): void {
		$GLOBALS['cybermaps_mock_options']['blog_public'] = '1';
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['enable_llms_tldr'] = '1';
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['llms_included_types'] = array( 'post' );
		$GLOBALS['cybermaps_mock_post_types'] = array( 'post' );
		$GLOBALS['cybermaps_mock_post_type_objects'] = array(
			'post' => (object) array(
				'public' => true,
				'labels' => (object) array( 'name' => 'Posts' ),
			),
		);
		$GLOBALS['cybermaps_mock_posts'][1] = (object) array(
			'ID'                => 1,
			'post_title'        => 'Public resource',
			'post_content'      => 'Public literal content.',
			'post_excerpt'      => '',
			'post_type'         => 'post',
			'post_status'       => 'publish',
			'post_password'     => '',
			'post_date_gmt'     => '2026-01-01 00:00:00',
			'post_modified_gmt' => '2026-01-01 00:00:00',
		);
	}

	/** @return array{RestAPI,object,\WP_REST_Response} */
	private function disabled_briefing_not_found_exchange(): array {
		$this->enable_briefing_fixture();
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['enable_llms_tldr'] = '0';
		$api     = new RestAPI();
		$request = $this->briefing_request();

		self::assertInstanceOf( \WP_Error::class, $api->check_llms_tldr_permission( $request ) );

		return array(
			$api,
			$request,
			new \WP_REST_Response(
				array(
					'code'    => 'budgeted_briefing_disabled',
					'message' => 'The experimental budgeted site briefing is disabled.',
					'data'    => array( 'status' => 404 ),
				),
				404
			),
		);
	}

	private function briefing_request(): object {
		return new class() {
			public function get_route(): string {
				return '/cybermaps/v1/llms-tldr';
			}
		};
	}

	private function assertBriefingUnavailable( \WP_REST_Response $response ): void {
		$data = $response->get_data();
		self::assertSame( 503, $response->get_status() );
		self::assertSame( 'cybermaps_publication_unavailable', $data['code'] );
		self::assertSame( '5', (string) $response->get_headers()['Retry-After'] );
		self::assertSame( 'no-store, max-age=0', $response->get_headers()['Cache-Control'] );
	}

	private function assertPrivateNoStoreHeaders( \WP_REST_Response $response ): void {
		$property = new \ReflectionProperty( \WP_REST_Response::class, 'headers' );
		$headers  = $property->getValue( $response );

		$this->assertSame( 'no-cache, no-store, must-revalidate, private', $headers['Cache-Control'] );
		$this->assertSame( 'no-cache', $headers['Pragma'] );
		$this->assertSame( '0', $headers['Expires'] );
	}
}

/**
 * Minimal database surface needed by AuditReadAPI.
 */
final class RestAuditDatabaseStub {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public bool $fail_profile_read = false;
	/** @var string[] */
	public array $queries = array();

	public function __construct(
		private readonly int $latest_id,
		private readonly int $resource_count = 0,
		private readonly int $finding_count = 0,
		private readonly int $baseline_finding_count = 0
	) {}

	public function get_var( string $query ): int {
		$this->queries[] = $query;
		return $this->latest_id;
	}

	public function prepare( string $query, mixed ...$args ): string {
		foreach ( $args as $arg ) {
			preg_match( '/%[dis]/', $query, $placeholder );
			$replacement = '%i' === ( $placeholder[0] ?? '' )
				? (string) $arg
				: ( is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'" );
			$query = (string) preg_replace( '/%[dis]/', $replacement, $query, 1 );
		}
		return $query;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function get_row( string $query, string $output ): ?array {
		unset( $output );
		$this->queries[] = $query;
		if ( $this->latest_id < 1 || ! str_contains( $query, 'id = ' . $this->latest_id ) ) {
			return null;
		}
		if ( str_contains( $query, 'SELECT report.resource_count' ) ) {
			if ( $this->fail_profile_read ) {
				$this->last_error = 'Simulated report profile failure';
				return null;
			}
			return array(
				'resource_count'          => $this->resource_count,
				'finding_count'           => $this->finding_count,
				'baseline_run_id'         => 0,
				'baseline_finding_count'  => $this->baseline_finding_count,
			);
		}

		return array(
			'id'              => $this->latest_id,
			'status'          => 'complete',
			'policy_json'     => '{}',
			'baseline_run_id' => 0,
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function get_results( string $query, string $output ): array {
		unset( $output );
		$this->queries[] = $query;
		return array();
	}
}
