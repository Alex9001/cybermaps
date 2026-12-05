<?php
declare(strict_types=1);

namespace Cybermaps\Tests\Admin;

use PHPUnit\Framework\TestCase;

final class SettingsActionBoundaryTest extends TestCase {
	public function test_wrong_methods_reject_before_authorization_or_side_effects(): void {
		foreach ( array( 'indexnow' => 'GET', 'export' => 'POST', 'logs' => 'POST' ) as $handler => $method ) {
			foreach ( array( $method, 'HEAD', 'ARRAY', 'MISSING' ) as $wrong_method ) {
				$result = $this->invoke_boundary( $handler, $wrong_method, true, true );
				self::assertSame( 405, $result['status'] );
				self::assertSame( array(), $result['boundary_reads'] );
				self::assertTrue( $result['options_unchanged'] );
				self::assertSame( 0, $result['remote_calls'] );
			}
		}
	}

	public function test_expected_methods_still_require_capability_and_valid_nonce(): void {
		foreach ( array( 'indexnow' => 'POST', 'export' => 'GET', 'logs' => 'GET' ) as $handler => $method ) {
			$no_capability = $this->invoke_boundary( $handler, $method, false, true );
			self::assertSame( 403, $no_capability['status'] );
			self::assertSame( array( 'capability' ), $no_capability['boundary_reads'] );
			$bad_nonce = $this->invoke_boundary( $handler, $method, true, false );
			self::assertSame( 403, $bad_nonce['status'] );
			self::assertSame( array( 'capability', 'nonce' ), $bad_nonce['boundary_reads'] );
			$authorized = $this->invoke_boundary( $handler, $method, true, true );
			self::assertSame( 200, $authorized['status'] );
			self::assertSame( array( 'capability', 'nonce' ), $authorized['boundary_reads'] );
		}
	}

	public function test_rotate_api_secret_enforces_method_capability_and_nonce_before_touching_options(): void {
		foreach ( array( 'GET', 'HEAD', 'ARRAY', 'MISSING' ) as $method ) {
			$wrong_method = $this->invoke_rotate_boundary( $method, true, true );
			self::assertSame( 405, $wrong_method['status'] );
			self::assertSame( array(), $wrong_method['boundary_reads'] );
			self::assertSame( array(), $wrong_method['option_reads'] );
			self::assertSame( array(), $wrong_method['option_writes'] );
			self::assertTrue( $wrong_method['options_unchanged'] );
		}

		$no_capability = $this->invoke_rotate_boundary( 'POST', false, true );
		self::assertSame( 403, $no_capability['status'] );
		self::assertSame( array( 'capability' ), $no_capability['boundary_reads'] );
		self::assertSame( array(), $no_capability['option_reads'] );
		self::assertSame( array(), $no_capability['option_writes'] );
		self::assertTrue( $no_capability['options_unchanged'] );

		$bad_nonce = $this->invoke_rotate_boundary( 'POST', true, false );
		self::assertSame( 403, $bad_nonce['status'] );
		self::assertSame( array( 'capability', 'nonce' ), $bad_nonce['boundary_reads'] );
		self::assertSame( array(), $bad_nonce['option_reads'] );
		self::assertSame( array(), $bad_nonce['option_writes'] );
		self::assertTrue( $bad_nonce['options_unchanged'] );
	}

	public function test_rotate_api_secret_persists_and_discloses_one_strong_32_character_secret(): void {
		$result = $this->invoke_rotate_boundary( 'POST', true, true );

		self::assertSame( 200, $result['status'] );
		self::assertSame( array( 'capability', 'nonce' ), $result['boundary_reads'] );
		self::assertSame( array( 'cybermaps_settings' ), $result['option_reads'] );
		self::assertSame( array( 'cybermaps_settings' ), $result['option_writes'] );
		self::assertSame( 'Keep Agency', $result['agency_name'] );
		self::assertIsString( $result['payload']['secret'] ?? null );
		self::assertSame( 32, strlen( $result['payload']['secret'] ) );
		self::assertSame( 'mZ7vQ8xR4pL7sN1wT3f6Y9aD2jH5kB6e', $result['payload']['secret'] );
		self::assertTrue( \Cybermaps\Admin\Settings\Sanitizers\SettingsAdvancedNormalizer::is_strong_api_secret( $result['payload']['secret'] ) );
		self::assertSame( $result['payload']['secret'], $result['stored_secret'] );
		self::assertNotSame( 'legacy-secret', $result['stored_secret'] );
		self::assertStringContainsString( 'will not be shown again', (string) ( $result['payload']['message'] ?? '' ) );
		self::assertStringContainsString( 'Cache-Control: no-store', implode( "\n", $result['headers'] ) );

		$settings_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/Settings.php' );
		self::assertStringContainsString( "'wp_ajax_cybermaps_rotate_api_secret'", $settings_source );
	}

	public function test_rotate_api_secret_retains_a_concurrent_settings_save_and_redacts_the_failed_replacement(): void {
		$result = $this->invoke_rotate_boundary( 'POST', true, true, true );

		self::assertSame( 500, $result['status'] );
		self::assertSame( 'Concurrent Agency', $result['agency_name'] );
		self::assertSame( 'legacy-secret', $result['stored_secret'] );
		self::assertArrayNotHasKey( 'secret', $result['payload'] );
	}

	public function test_rotate_api_secret_returns_the_persisted_secret_when_an_option_observer_throws(): void {
		$result = $this->invoke_rotate_boundary( 'POST', true, true, throwing_observer: true );

		self::assertSame( 200, $result['status'] );
		self::assertIsString( $result['payload']['secret'] ?? null );
		self::assertNotSame( 'legacy-secret', $result['stored_secret'] );
		self::assertSame( $result['stored_secret'], $result['payload']['secret'] );
		self::assertSame( $result['stored_secret'], $result['observed_secret'] );
	}

	private function invoke_rotate_boundary( string $method, bool $capability, bool $nonce, bool $concurrent_save = false, bool $throwing_observer = false ): array {
		$script = <<<'PHP'
namespace Cybermaps\Admin\Settings\Sanitizers {
	function wp_generate_password( $length, $special_chars ) {
		static $attempt = 0;
		if ( 32 !== $length || false !== $special_chars ) {
			throw new \UnexpectedValueException( 'Unexpected password generation parameters.' );
		}
		return 1 === ++$attempt ? null : 'mZ7vQ8xR4pL7sN1wT3f6Y9aD2jH5kB6e';
	}
}
namespace Cybermaps\Admin\Settings {
	function current_user_can( $capability ) {
		$GLOBALS['boundary_reads'][] = 'capability';
		return 'manage_options' === $capability && $GLOBALS['allowed'];
	}
	function check_ajax_referer( $action, $field ) {
		$GLOBALS['boundary_reads'][] = 'nonce';
		if ( 'cybermaps_rotate_api_secret' !== $action || 'nonce' !== $field || ! $GLOBALS['nonce_valid'] ) {
			wp_send_json_error( array( 'message' => 'Invalid nonce.' ), 403 );
		}
	}
	function wp_send_json_error( $payload, $status = 400 ) { $GLOBALS['boundary_payload'] = $payload; throw new \RuntimeException( 'boundary', $status ); }
	function wp_send_json_success( $payload ) { $GLOBALS['boundary_payload'] = $payload; throw new \RuntimeException( 'success', 200 ); }
	function header( $value ) { $GLOBALS['headers'][] = $value; }
}
namespace {
	use Cybermaps\Core\ConfigurationStore;

	define( 'CYBERMAPS_PHPUNIT', false );
	require $argv[1];
	require dirname( $argv[1] ) . '/mocks/configuration-database.php';
	$GLOBALS['wpdb'] = new CybermapsConfigurationDatabase();
	$GLOBALS['boundary_reads'] = array();
	$GLOBALS['headers'] = array();
	$GLOBALS['option_reads'] = array();
	$GLOBALS['option_writes'] = array();
	$GLOBALS['allowed'] = '1' === $argv[3];
	$GLOBALS['nonce_valid'] = '1' === $argv[4];
	$GLOBALS['cybermaps_mock_options'] = array(
		'cybermaps_settings' => array(
			'api_secret' => 'legacy-secret',
			'agency_name' => 'Keep Agency',
		),
	);
	$before = $GLOBALS['cybermaps_mock_options'];
	$observed_secret = null;
	if ( '1' === $argv[6] ) {
		ConfigurationStore::settings();
		$GLOBALS['cybermaps_mock_action_callbacks']['update_option_cybermaps_settings'][] = static function () use ( &$observed_secret ): void {
			$observed_secret = ConfigurationStore::settings()['api_secret'];
			throw new \Error( 'Post-write observer failed.' );
		};
	}
	$GLOBALS['cybermaps_mock_get_option_observer'] = static function ( $option ) {
		$GLOBALS['option_reads'][] = $option;
	};
	$GLOBALS['wpdb']->before_query = static function ( $sql, $option ) use ( $argv ) {
		$GLOBALS['option_writes'][] = $option;
		if ( '1' === $argv[5] ) {
			$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['agency_name'] = 'Concurrent Agency';
		}
	};
	$_SERVER['REQUEST_METHOD'] = 'ARRAY' === $argv[2] ? array( 'POST' ) : $argv[2];
	if ( 'MISSING' === $argv[2] ) { unset( $_SERVER['REQUEST_METHOD'] ); }
	$status = 0;
	try { \Cybermaps\Admin\Settings\SettingsAjax::ajax_rotate_api_secret(); }
	catch ( \RuntimeException $error ) { $status = $error->getCode(); }
	unset( $GLOBALS['cybermaps_mock_get_option_observer'] );
	$settings = \get_option( 'cybermaps_settings', array() );
	echo json_encode( array(
		'status' => $status,
		'boundary_reads' => $GLOBALS['boundary_reads'],
		'option_reads' => $GLOBALS['option_reads'],
		'option_writes' => $GLOBALS['option_writes'],
		'headers' => $GLOBALS['headers'],
		'options_unchanged' => $before === $GLOBALS['cybermaps_mock_options'],
		'stored_secret' => is_array( $settings ) && isset( $settings['api_secret'] ) && is_scalar( $settings['api_secret'] ) ? (string) $settings['api_secret'] : '',
		'observed_secret' => $observed_secret,
		'agency_name' => is_array( $settings ) && isset( $settings['agency_name'] ) ? (string) $settings['agency_name'] : '',
		'payload' => $GLOBALS['boundary_payload'] ?? array(),
	) );
}
PHP;
		$process = proc_open(
			array( PHP_BINARY, '-r', $script, dirname( __DIR__ ) . '/bootstrap.php', $method, $capability ? '1' : '0', $nonce ? '1' : '0', $concurrent_save ? '1' : '0', $throwing_observer ? '1' : '0' ),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] );
		$error  = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), $error );
		self::assertSame( '', $error );
		return json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
	}

	private function invoke_boundary( string $handler, string $method, bool $capability, bool $nonce ): array {
		$script = <<<'PHP'
namespace Cybermaps\Admin {
	function current_user_can( $capability ) { $GLOBALS['boundary_reads'][] = 'capability'; return $GLOBALS['allowed']; }
	function wp_die( $message = '', $title = '', $args = array() ) { throw new \RuntimeException( 'boundary', $args['response'] ?? 403 ); }
	function check_admin_referer( $action ) { $GLOBALS['boundary_reads'][] = 'nonce'; throw new \RuntimeException( 'authorized boundary reached', $GLOBALS['nonce_valid'] ? 200 : 403 ); }
}
namespace Cybermaps\Admin\Settings {
	function current_user_can( $capability ) { return \Cybermaps\Admin\current_user_can( $capability ); }
	function wp_die( $message = '', $title = '', $args = array() ) { \Cybermaps\Admin\wp_die( $message, $title, $args ); }
	function check_admin_referer( $action ) { \Cybermaps\Admin\check_admin_referer( $action ); }
}
namespace {
	require $argv[1];
	$GLOBALS['boundary_reads'] = array();
	$GLOBALS['allowed'] = '1' === $argv[4];
	$GLOBALS['nonce_valid'] = '1' === $argv[5];
	$GLOBALS['cybermaps_mock_options'] = array( 'boundary_sentinel' => 'unchanged' );
	$before = $GLOBALS['cybermaps_mock_options'];
	$_GET = array( 'include_values' => array( 'poisoned selector' ) );
	$_SERVER['REQUEST_METHOD'] = 'ARRAY' === $argv[3] ? array( 'GET' ) : $argv[3];
	if ( 'MISSING' === $argv[3] ) { unset( $_SERVER['REQUEST_METHOD'] ); }
	$status = 0;
	try {
		if ( 'indexnow' === $argv[2] ) { ( new \Cybermaps\Admin\Settings() )->handle_verify_indexnow_key(); }
		elseif ( 'logs' === $argv[2] ) { ( new \Cybermaps\Admin\Logs() )->handle_export_logs(); }
		else { \Cybermaps\Admin\Settings\SettingsAjax::handle_export_config(); }
	} catch ( \RuntimeException $error ) { $status = $error->getCode(); }
	echo json_encode( array( 'status' => $status, 'boundary_reads' => $GLOBALS['boundary_reads'], 'options_unchanged' => $before === $GLOBALS['cybermaps_mock_options'], 'remote_calls' => count( $GLOBALS['cybermaps_mock_safe_remote_get_calls'] ?? array() ) ) );
}
PHP;
		$process = proc_open(
			array( PHP_BINARY, '-r', $script, dirname( __DIR__ ) . '/bootstrap.php', $handler, $method, $capability ? '1' : '0', $nonce ? '1' : '0' ),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		self::assertIsResource( $process );
		$output = stream_get_contents( $pipes[1] );
		$error = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), $error );
		self::assertSame( '', $error );
		return json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
	}
}
