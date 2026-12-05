<?php
declare(strict_types=1);

namespace Cybermaps\Tests\Discovery;

use Cybermaps\Discovery\Feed;

final class FeedTest extends \WP_UnitTestCase {
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cybermaps_mock_options'] = array();
		$GLOBALS['cybermaps_mock_post_meta'] = array();
		$GLOBALS['cybermaps_mock_post_types'] = array( 'post' );
		$GLOBALS['cybermaps_mock_post_type_objects'] = array( 'post' => (object) array( 'name' => 'post', 'public' => true ) );
		$GLOBALS['cybermaps_mock_posts'] = array();
		foreach ( range( 1, 4 ) as $id ) {
			$GLOBALS['cybermaps_mock_posts'][ $id ] = (object) array(
				'ID' => $id,
				'post_type' => 'post',
				'post_status' => 4 === $id ? 'private' : 'publish',
				'post_password' => 3 === $id ? 'secret' : '',
				'post_title' => 'Feed article',
				'post_excerpt' => '<p>Hello <strong>world</strong>.</p><script>hidden()</script>[demo]Literal[/demo]',
				'post_content' => '<p>Stored content</p>',
			);
		}
		$GLOBALS['cybermaps_mock_post_meta'][2]['_cybermaps_exclude_ai'] = '1';
		$GLOBALS['cybermaps_mock_wp_query_callback'] = static fn( array $args ): array => array_values( $GLOBALS['cybermaps_mock_posts'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cybermaps_mock_wp_query_callback'] );
		$GLOBALS['cybermaps_mock_filter_callbacks'] = array();
		\cybermaps_mock_reset_cache_runtime();
		parent::tearDown();
	}

	public function test_summary_mode_has_required_plain_content_and_excludes_nonpublic_posts(): void {
		$data = json_decode( ( new Feed() )->get_json_content(), true, 512, JSON_THROW_ON_ERROR );
		self::assertCount( 1, $data['items'] );
		$item = $data['items'][0];
		self::assertSame( '1', $item['id'] );
		self::assertSame( 'Hello world. Literal', $item['content_text'] );
		self::assertSame( $item['content_text'], $item['summary'] );
		self::assertArrayNotHasKey( 'content_html', $item );
	}

	public function test_summary_without_explicit_excerpt_uses_bounded_literal_stored_content(): void {
		$GLOBALS['cybermaps_mock_posts'][1]->post_excerpt = '';
		$GLOBALS['cybermaps_mock_posts'][1]->post_content = '<p>' . str_repeat( 'word ', 200000 ) . '</p>[demo]Never rendered[/demo]';
		$data = json_decode( ( new Feed() )->get_json_content(), true, 512, JSON_THROW_ON_ERROR );
		self::assertStringStartsWith( 'word word', $data['items'][0]['content_text'] );
		self::assertLessThan( 500, strlen( $data['items'][0]['content_text'] ) );
		self::assertStringNotContainsString( 'Never rendered', $data['items'][0]['content_text'] );
	}

	public function test_full_mode_retains_required_html_content(): void {
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings'] = array( 'ai_feed_full_content' => '1' );
		$data = json_decode( ( new Feed() )->get_json_content(), true, 512, JSON_THROW_ON_ERROR );
		self::assertCount( 1, $data['items'] );
		self::assertSame( '<p>Stored content</p>', $data['items'][0]['content_html'] );
	}

	public function test_generation_change_during_feed_data_filter_rejects_the_document(): void {
		$GLOBALS['cybermaps_mock_filter_callbacks']['cybermaps_ai_feed_data'][] = static function( array $feed ): array {
			\Cybermaps\Core\CacheManager::clear_family( 'discovery' );
			return $feed;
		};

		try {
			( new Feed() )->get_json_content();
			self::fail( 'A feed built across a privacy invalidation must not be returned.' );
		} catch ( \Cybermaps\Core\BuildUnavailableException ) {
			self::assertTrue( true );
		} finally {
			$GLOBALS['cybermaps_mock_filter_callbacks'] = array();
		}
	}

	/** @dataProvider privacy_invalidated_feed_requests */
	public function test_generation_change_during_feed_data_filter_serves_no_cacheable_representation( string $method, bool $conditional, bool $full_content ): void {
		$response = $this->privacy_invalidated_feed_response( $method, $conditional, $full_content );
		$headers  = strtolower( implode( "\n", $response['headers'] ) );

		self::assertStringContainsString( ' 503 ', $response['headers'][0] );
		self::assertStringContainsString( 'cache-control: no-store, max-age=0', $headers );
		self::assertStringContainsString( 'retry-after: 5', $headers );
		foreach ( array( 'etag:', 'last-modified:', 'repr-digest:', 'content-digest:', 'link:' ) as $validator ) {
			self::assertStringNotContainsString( $validator, $headers );
		}
		self::assertStringNotContainsString( '"items"', $response['body'] );
		self::assertSame( 'HEAD' === $method, '' === $response['body'] );
	}

	public static function privacy_invalidated_feed_requests(): array {
		$requests = array();
		foreach ( array( false, true ) as $full_content ) {
			foreach ( array( 'GET', 'HEAD' ) as $method ) {
				foreach ( array( false, true ) as $conditional ) {
					$requests[] = array( $method, $conditional, $full_content );
				}
			}
		}
		return $requests;
	}

	public function test_matching_conditional_etag_returns_304_when_generation_is_stable(): void {
		$server = $this->start_feed_privacy_server( false, 'none' );
		try {
			$prime = $this->http_request( $server['address'], '/feed.json?prime=1', 'GET' );
			$etag  = $this->header_value( $prime['headers'], 'ETag' );
			self::assertStringContainsString( ' 200 ', $prime['headers'][0] );
			self::assertNotSame( '', $etag );

			$response = $this->http_request( $server['address'], '/feed.json', 'GET', array( 'If-None-Match: ' . $etag ) );

			self::assertStringContainsString( ' 304 ', $response['headers'][0] );
			self::assertSame( '', $response['body'] );
		} finally {
			$this->stop_feed_privacy_server( $server );
		}
	}

	public function test_generation_change_after_validator_and_websub_headers_removes_representation_headers(): void {
		$server = $this->start_feed_privacy_server( false, 'websub' );
		try {
			$response = $this->http_request( $server['address'], '/feed.json', 'GET' );
			$headers  = strtolower( implode( "\n", $response['headers'] ) );

			self::assertStringContainsString( ' 503 ', $response['headers'][0] );
			self::assertStringContainsString( 'cache-control: no-store, max-age=0', $headers );
			self::assertStringContainsString( 'retry-after: 5', $headers );
			foreach ( array( 'etag:', 'last-modified:', 'repr-digest:', 'content-digest:', 'link:' ) as $validator ) {
				self::assertStringNotContainsString( $validator, $headers );
			}
			self::assertStringNotContainsString( '"items"', $response['body'] );
			self::assertNotSame( '', $response['body'] );
		} finally {
			$this->stop_feed_privacy_server( $server );
		}
	}

	public function test_disabled_discovery_hub_falls_through_even_when_discovery_policy_read_fails(): void {
		$server = $this->start_feed_privacy_server( false, 'disabled' );
		try {
			$response = $this->http_request( $server['address'], '/feed.json', 'GET' );

			self::assertStringContainsString( ' 200 ', $response['headers'][0] );
			self::assertSame( 'feed_fell_through:discovery_read_failed', $response['body'] );
		} finally {
			$this->stop_feed_privacy_server( $server );
		}
	}

	/** @return array{body:string,headers:array<int,string>} */
	private function privacy_invalidated_feed_response( string $method, bool $conditional, bool $full_content ): array {
		$server = $this->start_feed_privacy_server( $full_content );
		try {
			$request_headers = array();
			if ( $conditional ) {
				$prime = $this->http_request( $server['address'], '/feed.json?prime=1', 'GET' );
				$etag  = $this->header_value( $prime['headers'], 'ETag' );
				self::assertStringContainsString( ' 200 ', $prime['headers'][0] );
				self::assertNotSame( '', $etag );
				$request_headers[] = 'If-None-Match: ' . $etag;
			}
			return $this->http_request( $server['address'], '/feed.json', $method, $request_headers );
		} finally {
			$this->stop_feed_privacy_server( $server );
		}
	}

	/** @param array{process:resource,fixture:string,log:string,log_stream:resource} $server */
	private function stop_feed_privacy_server( array $server ): void {
		proc_terminate( $server['process'] );
		proc_close( $server['process'] );
		fclose( $server['log_stream'] );
		unlink( $server['fixture'] );
		unlink( $server['log'] );
	}

	/** @return array{address:string,process:resource,fixture:string,log:string,log_stream:resource} */
	private function start_feed_privacy_server( bool $full_content, string $invalidation = 'feed_data' ): array {
		$socket = stream_socket_server( 'tcp://127.0.0.1:0', $code, $message );
		self::assertIsResource( $socket, $message );
		$address = stream_socket_get_name( $socket, false );
		fclose( $socket );

		$fixture = tempnam( sys_get_temp_dir(), 'feed-privacy-fixture-' );
		$log     = tempnam( sys_get_temp_dir(), 'feed-privacy-log-' );
		self::assertIsString( $fixture );
		self::assertIsString( $log );
		file_put_contents( $fixture, $this->feed_privacy_fixture( $full_content, $invalidation ) );
		$log_stream = fopen( $log, 'ab' );
		self::assertIsResource( $log_stream );
		$process = proc_open(
			array( PHP_BINARY, '-S', $address, $fixture ),
			array( 0 => array( 'pipe', 'r' ), 1 => $log_stream, 2 => $log_stream ),
			$pipes
		);
		self::assertIsResource( $process );
		fclose( $pipes[0] );
		$this->wait_for_feed_server( $address );

		return array(
			'address'    => $address,
			'process'    => $process,
			'fixture'    => $fixture,
			'log'        => $log,
			'log_stream' => $log_stream,
		);
	}

	private function feed_privacy_fixture( bool $full_content, string $invalidation ): string {
		$template = <<<'PHP'
<?php
if ( 'disabled' === '{{INVALIDATION}}' ) {
	define( 'CYBERMAPS_PHPUNIT', false );
}
require {{BOOTSTRAP}};
ob_start();
register_shutdown_function( static function(): void {
	http_response_code( end( $GLOBALS['cybermaps_mock_status_headers'] ) ?: 200 );
	ob_end_flush();
} );
$GLOBALS['cybermaps_mock_status_headers'] = array( 200 );
$GLOBALS['cybermaps_mock_options'] = array(
	'blog_public' => '1',
	'cybermaps_settings' => array(
		'enable_discovery_hub' => '1',
		'ai_feed_full_content' => '{{FULL_CONTENT}}',
		'enable_websub' => '1',
	),
);
if ( 'disabled' === '{{INVALIDATION}}' ) {
	$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['enable_discovery_hub'] = '0';
	$GLOBALS['cybermaps_mock_options']['cybermaps_cache_generation_discovery'] = '-1';
	$database = cybermaps_mock_enable_static_ownership_database();
	$database->failure = static function( mixed $database, mixed $prepared ): bool {
		unset( $database );
		return is_array( $prepared )
			&& 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1' === (string) ( $prepared['query'] ?? '' )
			&& 'cybermaps_discovery_center' === (string) ( $prepared['args'][1] ?? '' );
	};
}
$GLOBALS['cybermaps_mock_post_types'] = array( 'post' );
$GLOBALS['cybermaps_mock_post_type_objects'] = array( 'post' => (object) array( 'name' => 'post', 'public' => true ) );
$GLOBALS['cybermaps_mock_posts'] = array(
	1 => (object) array(
		'ID' => 1,
		'post_type' => 'post',
		'post_status' => 'publish',
		'post_password' => '',
		'post_title' => 'Public feed resource',
		'post_excerpt' => 'Public summary.',
		'post_content' => '<p>Public stored content.</p>',
		'post_date_gmt' => '2026-01-01 00:00:00',
		'post_modified_gmt' => '2026-01-01 00:00:00',
	),
);
$GLOBALS['cybermaps_mock_wp_query_callback'] = static fn( array $args ): array => array_values( $GLOBALS['cybermaps_mock_posts'] );
if ( ! isset( $_GET['prime'] ) && 'feed_data' === '{{INVALIDATION}}' ) {
	$GLOBALS['cybermaps_mock_filter_callbacks']['cybermaps_ai_feed_data'][] = static function( array $feed ): array {
		\Cybermaps\Core\CacheManager::clear_family( 'discovery' );
		return $feed;
	};
}
if ( ! isset( $_GET['prime'] ) && 'websub' === '{{INVALIDATION}}' ) {
	$late_invalidated = false;
	$invalidating      = false;
	$GLOBALS['cybermaps_mock_get_option_observer'] = static function( string $option ) use ( &$late_invalidated, &$invalidating ): void {
		if ( $late_invalidated || $invalidating || 'cybermaps_cache_generation_discovery' !== $option ) {
			return;
		}
		foreach ( headers_list() as $header_line ) {
			if ( 0 === stripos( $header_line, 'Link:' ) ) {
				$late_invalidated = true;
				$invalidating      = true;
				\Cybermaps\Core\AtomicOptionSequence::increment( 'cybermaps_cache_generation_discovery' );
				$invalidating = false;
				return;
			}
		}
	};
}
( new \Cybermaps\Discovery\Feed() )->handle();
if ( 'disabled' === '{{INVALIDATION}}' ) {
	echo 'feed_fell_through';
	try {
		\Cybermaps\Core\ConfigurationStore::publication_discovery();
	} catch ( \Cybermaps\Core\BuildUnavailableException ) {
		echo ':discovery_read_failed';
	}
	exit;
}
throw new \RuntimeException( 'The feed route did not terminate.' );
PHP;

		return strtr(
			$template,
			array(
				'{{BOOTSTRAP}}'    => var_export( dirname( __DIR__ ) . '/bootstrap.php', true ),
				'{{FULL_CONTENT}}' => $full_content ? '1' : '0',
				'{{INVALIDATION}}' => $invalidation,
			)
		);
	}

	/** @return array{body:string,headers:array<int,string>} */
	private function http_request( string $address, string $path, string $method, array $headers = array() ): array {
		$context = stream_context_create(
			array(
				'http' => array(
					'method'        => $method,
					'header'        => implode( "\r\n", $headers ),
					'ignore_errors' => true,
					'timeout'       => 3,
				),
			)
		);
		$body = file_get_contents( 'http://' . $address . $path, false, $context );
		self::assertIsString( $body );
		self::assertNotEmpty( $http_response_header );
		return array(
			'body'    => $body,
			'headers' => $http_response_header,
		);
	}

	/** @param array<int,string> $headers */
	private function header_value( array $headers, string $name ): string {
		$prefix = strtolower( $name ) . ':';
		foreach ( $headers as $header ) {
			if ( str_starts_with( strtolower( $header ), $prefix ) ) {
				return trim( substr( $header, strlen( $prefix ) ) );
			}
		}
		return '';
	}

	private function wait_for_feed_server( string $address ): void {
		for ( $attempt = 0; $attempt < 50; ++$attempt ) {
			$connection = @stream_socket_client( 'tcp://' . $address, $code, $message, 0.1 );
			if ( is_resource( $connection ) ) {
				fclose( $connection );
				return;
			}
			usleep( 10000 );
		}
		self::fail( 'The bounded local feed fixture did not start.' );
	}
}
