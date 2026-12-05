<?php
declare(strict_types=1);

namespace Cybermaps\Tests\Admin;

use Cybermaps\Admin\InternationalPanel;
use Cybermaps\Core\TranslationRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Configurable in-memory registry for panel interaction tests.
 */
final class InternationalPanelRegistryStub extends TranslationRegistry {
	public array $updates = array();
	public array $deletes = array();
	public array $members = array();
	public array $assignments = array();
	public int $created_group_id = 9002;
	public bool $update_succeeds = true;
	public bool $delete_succeeds = true;

	public function seed_group( int $group_id, array $members, string $object_type = 'post' ): void {
		$this->members[ $group_id ][ $object_type ] = $members;
	}

	public function update_relationship( $group_id, $site_id, $item_id, $lang, $type = 'post' ) {
		$this->updates[] = array( $group_id, $site_id, $item_id, $lang, $type );
		if ( ! $this->update_succeeds ) {
			return 0;
		}
		$group = $group_id > 0 ? (int) $group_id : $this->created_group_id;
		$this->assignments[ $this->key( $site_id, $item_id, $type ) ] = array(
			'group_id'  => $group,
			'site_id'   => (int) $site_id,
			'item_id'   => (int) $item_id,
			'item_type' => (string) $type,
			'lang_code' => (string) $lang,
		);
		return $group;
	}

	public function delete_relationship( $site_id, $item_id, $type = 'post' ) {
		$this->deletes[] = array( $site_id, $item_id, $type );
		unset( $this->assignments[ $this->key( $site_id, $item_id, $type ) ] );
		return $this->delete_succeeds;
	}

	public function get_group_members_fresh( int $group_id, string $object_type = 'post' ): array {
		return $this->members[ $group_id ][ $object_type ] ?? array();
	}

	public function get_translations( $site_id, $item_id, $type = 'post' ) {
		$assignment = $this->assignments[ $this->key( $site_id, $item_id, $type ) ] ?? null;
		return null === $assignment ? array() : array( $assignment );
	}

	private function key( $site_id, $item_id, $type ): string {
		return (int) $site_id . ':' . (int) $item_id . ':' . (string) $type;
	}
}

final class InternationalPanelTest extends TestCase {
	private mixed $prior_database;
	private array $previous_globals = array();
	private array $previous_post = array();

	protected function setUp(): void {
		$this->prior_database = $GLOBALS['wpdb'] ?? null;
		$this->previous_post  = $_POST;
		foreach (
			array(
				'cybermaps_mock_blog_stack',
				'cybermaps_mock_current_blog_id',
				'cybermaps_mock_current_user_capabilities',
				'cybermaps_mock_is_multisite',
				'cybermaps_mock_options',
				'cybermaps_mock_post_meta',
				'cybermaps_mock_post_type_objects',
				'cybermaps_mock_posts',
				'cybermaps_mock_switched_blogs',
			) as $key
		) {
			$this->previous_globals[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$GLOBALS['wpdb'] = (object) array( 'last_error' => '' );
		$GLOBALS['cybermaps_mock_is_multisite'] = false;
		$GLOBALS['cybermaps_mock_current_blog_id'] = 1;
		$GLOBALS['cybermaps_mock_blog_stack'] = array();
		$GLOBALS['cybermaps_mock_switched_blogs'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->prior_database;
		$_POST = $this->previous_post;
		foreach ( $this->previous_globals as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
	}

	public function test_failed_relationship_write_preserves_existing_or_newly_verified_pause(): void {
		$registry = new InternationalPanelRegistryStub();
		$registry->seed_group(
			9001,
			array( array( 'blog_id' => 1, 'object_id' => 82, 'language_code' => 'fr-FR' ) )
		);
		$registry->update_succeeds = false;
		$registry->delete_succeeds = false;
		$this->prepare_save();
		$panel = new InternationalPanel( $registry );
		$method = new \ReflectionMethod( InternationalPanel::class, 'apply_relationship_action' );
		$GLOBALS['cybermaps_mock_post_meta'][81]['_cybermaps_translation_sync_disabled'] = '1';
		$this->assertFalse( $method->invoke( $panel, 81, 'assign', 9001, 'en-US' ) );
		$this->assertSame( '1', get_post_meta( 81, '_cybermaps_translation_sync_disabled', true ) );
		unset( $GLOBALS['cybermaps_mock_post_meta'][81]['_cybermaps_translation_sync_disabled'] );
		$this->assertFalse( $method->invoke( $panel, 81, 'unlink', 0, 'en-US' ) );
		$this->assertSame( '1', get_post_meta( 81, '_cybermaps_translation_sync_disabled', true ) );
	}

	public function test_metadata_success_noop_failure_and_partial_outcomes_are_verified(): void {
		$fixture = (string) file_get_contents( __DIR__ . '/fixtures/translation-persistence.php' );
		$needle  = "\t\t\tpublic function get_translations( \$site_id, \$item_id, \$type = 'post' )";
		$seeded  = "\t\t\tpublic function get_group_members_fresh( int \$group_id, string \$object_type = 'post' ): array {\n" .
			"\t\t\t\tunset( \$group_id, \$object_type );\n" .
			"\t\t\t\treturn array( array( 'blog_id' => 1, 'object_id' => 82, 'language_code' => 'fr-FR' ) );\n" .
			"\t\t\t}\n" .
			$needle;
		$this->assertStringContainsString( $needle, $fixture );
		$fixture = str_replace( $needle, $seeded, $fixture );
		$fixture = str_replace(
			"require dirname( __DIR__, 2 ) . '/bootstrap.php';",
			'require ' . var_export( dirname( __DIR__, 2 ) . '/tests/bootstrap.php', true ) . ';',
			$fixture
		);
		$fixture = str_replace(
			"\$GLOBALS['cybermaps_mock_posts'] = array( 81 => new \\WP_Post( array( 'ID' => 81, 'post_type' => 'post' ) ) );",
			"\$GLOBALS['cybermaps_mock_posts'] = array( 81 => new \\WP_Post( array( 'ID' => 81, 'post_type' => 'post' ) ), 82 => new \\WP_Post( array( 'ID' => 82, 'post_type' => 'post' ) ) );",
			$fixture
		);
		$result  = $this->run_php_script( $fixture );
		$this->assertSame( 0, $result['exit'], $result['error'] );
		$this->assertSame( '', $result['error'] );
		$cases = json_decode( $result['output'], true, 512, JSON_THROW_ON_ERROR );
		foreach ( array( 'unlink_success', 'unlink_already_paused', 'resume_success', 'resume_already_active', 'assign_success', 'create_success' ) as $name ) {
			$this->assertSame( 200, $cases[$name]['status'], $name );
		}
		$this->assertSame( array( 'pause', 'unlink' ), $cases['unlink_success']['mutations'] );
		$this->assertSame( array( 'unlink' ), $cases['unlink_already_paused']['mutations'] );
		$this->assertSame( array(), $cases['resume_already_active']['mutations'] );
		foreach ( array( 'pause_failure', 'resume_failure', 'assign_resume_failure', 'create_resume_failure', 'unlink_failure', 'initial_read_failure', 'verification_read_failure' ) as $name ) {
			$this->assertSame( 400, $cases[$name]['status'], $name );
			$this->assertStringContainsString( 'may already have been saved', $cases[$name]['message'], $name );
		}
		$this->assertSame( array( 'pause' ), $cases['pause_failure']['mutations'] );
		$this->assertSame( array(), $cases['initial_read_failure']['mutations'] );
		$this->assertSame( '1', $cases['unlink_failure']['pause'] );
		$this->assertSame( '1', $cases['assign_resume_failure']['pause'] );
		$this->assertSame( 9001, $cases['assign_resume_failure']['group'] );
		$this->assertSame( 500, $cases['classic_failure']['status'] );
		$this->assertStringContainsString( 'may already have been saved', $cases['classic_failure']['message'] );
		$this->assertSame( array( 'pause' ), $cases['classic_failure']['mutations'] );
	}

	public function test_manual_translation_ui_supports_create_link_and_unlink_actions(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/InternationalPanel.php' );

		$this->assertStringContainsString( 'cybermaps_create_translation_group', $source );
		$this->assertStringContainsString( 'cybermaps_unlink_translation', $source );
		$this->assertStringContainsString( 'cybermaps_resume_translation_sync', $source );
		$this->assertStringContainsString( 'TranslationManager::SYNC_DISABLED_META', $source );
		$this->assertStringContainsString( '$this->registry->update_relationship(', $source );
		$this->assertStringContainsString( '$this->registry->delete_relationship(', $source );
		$this->assertStringContainsString( 'pause automatic translation sync', $source );
		$this->assertStringNotContainsString( 'placeholder="Leave empty for auto"', $source );
	}

	public function test_manual_translation_save_is_bounded_to_supported_post_types(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Admin/InternationalPanel.php' );

		$this->assertStringContainsString( 'wp_is_post_revision( $post_id )', $source );
		$this->assertStringContainsString( 'wp_is_post_autosave( $post_id )', $source );
		$this->assertStringContainsString( 'PublicationPostTypes::contains', $source );
		$this->assertStringContainsString( "empty( \$settings['enable_translation_integrations'] )", $source );
		foreach (
			array(
				'cybermaps_international_nonce',
				'cybermaps_group_id',
				'cybermaps_unlink_translation',
				'cybermaps_create_translation_group',
				'cybermaps_resume_translation_sync',
			) as $control
		) {
			$this->assertStringContainsString( "is_scalar( \$_POST['" . $control . "'] )", $source );
		}
	}

	public function test_create_and_assign_translation_controls_use_the_selected_group(): void {
		$registry = new InternationalPanelRegistryStub();
		$registry->seed_group(
			9001,
			array( array( 'blog_id' => 1, 'object_id' => 82, 'language_code' => 'fr-FR' ) )
		);
		$this->prepare_save();

		$_POST = array(
			'cybermaps_international_nonce' => wp_create_nonce( 'cybermaps_international_save' ),
			'cybermaps_create_translation_group' => '1',
		);
		( new InternationalPanel( $registry ) )->save_meta_box_data( 81 );

		self::assertSame( array( array( 0, 1, 81, 'en-US', 'post' ) ), $registry->updates );

		$_POST = array(
			'cybermaps_international_nonce' => wp_create_nonce( 'cybermaps_international_save' ),
			'cybermaps_group_id'            => '9001',
		);
		( new InternationalPanel( $registry ) )->save_meta_box_data( 81 );

		self::assertSame( array( 9001, 1, 81, 'en-US', 'post' ), $registry->updates[1] );
	}

	public function test_unlink_and_resume_controls_change_only_their_translation_sync_state(): void {
		$registry = new InternationalPanelRegistryStub();
		$this->prepare_save();
		$_POST = array(
			'cybermaps_international_nonce' => wp_create_nonce( 'cybermaps_international_save' ),
			'cybermaps_unlink_translation'  => '1',
		);
		( new InternationalPanel( $registry ) )->save_meta_box_data( 81 );

		self::assertSame( array( array( 1, 81, 'post' ) ), $registry->deletes );
		self::assertSame( '1', $GLOBALS['cybermaps_mock_post_meta'][81]['_cybermaps_translation_sync_disabled'] );

		$_POST = array(
			'cybermaps_international_nonce' => wp_create_nonce( 'cybermaps_international_save' ),
			'cybermaps_resume_translation_sync' => '1',
		);
		( new InternationalPanel( $registry ) )->save_meta_box_data( 81 );

		self::assertArrayNotHasKey( '_cybermaps_translation_sync_disabled', $GLOBALS['cybermaps_mock_post_meta'][81] );
	}

	public function test_block_editor_action_fails_closed_when_translation_integrations_are_disabled(): void {
		$this->prepare_save();
		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['enable_translation_integrations'] = '0';
		$request = new class() {
			public function get_param( string $name ): int|string {
				return 'post_id' === $name ? 81 : 'resume';
			}
		};

		$response = ( new InternationalPanel() )->handle_editor_update( $request );

		self::assertInstanceOf( \WP_Error::class, $response );
		self::assertArrayNotHasKey(
			'_cybermaps_translation_sync_disabled',
			$GLOBALS['cybermaps_mock_post_meta'][81] ?? array()
		);
	}

	public function test_unchanged_cross_site_classic_save_does_not_require_remote_authorization(): void {
		$registry = new InternationalPanelRegistryStub();
		$registry->seed_group(
			9001,
			array(
				array( 'blog_id' => 1, 'object_id' => 81, 'language_code' => 'en-US' ),
				array( 'blog_id' => 2, 'object_id' => 202, 'language_code' => 'fr-FR' ),
			)
		);
		$this->prepare_save();
		$GLOBALS['cybermaps_mock_is_multisite'] = true;
		$_POST = array(
			'cybermaps_international_nonce' => wp_create_nonce( 'cybermaps_international_save' ),
			'cybermaps_group_id'            => '9001',
		);

		( new InternationalPanel( $registry ) )->save_meta_box_data( 81 );

		self::assertSame( array( array( 9001, 1, 81, 'en-US', 'post' ) ), $registry->updates );

		$GLOBALS['cybermaps_mock_options']['cybermaps_settings']['site_language'] = 'de-DE';
		( new InternationalPanel( $registry ) )->save_meta_box_data( 81 );
		self::assertSame( array( 9001, 1, 81, 'de-DE', 'post' ), $registry->updates[1] );
		self::assertSame( array(), $GLOBALS['cybermaps_mock_switched_blogs'] );
	}

	public function test_cross_site_capability_fallback_restores_the_current_blog(): void {
		$registry = new InternationalPanelRegistryStub();
		$registry->seed_group(
			9001,
			array( array( 'blog_id' => 2, 'object_id' => 202, 'language_code' => 'fr-FR' ) )
		);
		$this->prepare_save();
		$GLOBALS['cybermaps_mock_is_multisite'] = true;
		$method = new \ReflectionMethod( InternationalPanel::class, 'apply_relationship_action' );

		self::assertTrue( $method->invoke( new InternationalPanel( $registry ), 81, 'assign', 9001, 'en-US' ) );
		self::assertSame( array( 2 ), $GLOBALS['cybermaps_mock_switched_blogs'] );
		self::assertSame( 1, get_current_blog_id() );
		self::assertSame( array(), $GLOBALS['cybermaps_mock_blog_stack'] );
	}

	public function test_create_action_discards_a_typed_group_identifier(): void {
		$registry = new InternationalPanelRegistryStub();
		$this->prepare_save();
		$method = new \ReflectionMethod( InternationalPanel::class, 'apply_relationship_action' );

		self::assertTrue( $method->invoke( new InternationalPanel( $registry ), 81, 'create', 9001, 'en-US' ) );
		self::assertSame( array( array( 0, 1, 81, 'en-US', 'post' ) ), $registry->updates );
		self::assertSame( 9002, $registry->get_translations( 1, 81 )[0]['group_id'] );

		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/sitemap-exclusion.js' );
		self::assertStringContainsString( "group_id: 'create' === action ? 0", $script );
	}

	public function test_classic_editor_validation_errors_keep_specific_status_and_message(): void {
		$result = $this->run_php_script( $this->classic_validation_harness_script() );
		$this->assertSame( 0, $result['exit'], $result['error'] );
		$this->assertSame( '', $result['error'] );
		$case = json_decode( $result['output'], true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( 404, $case['status'] );
		$this->assertStringContainsString( 'does not exist', $case['message'] );
		$this->assertSame( 0, $case['updates'] );
	}

	public function test_rest_assignment_security_errors_and_authorized_joins_are_actionable(): void {
		$result = $this->run_php_script( $this->rest_security_harness_script() );
		$this->assertSame( 0, $result['exit'], $result['error'] );
		$this->assertSame( '', $result['error'] );
		$cases = json_decode( $result['output'], true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( 403, $cases['site_scoped_rejected']['status'] );
		$this->assertSame( 0, $cases['site_scoped_rejected']['updates'] );
		$this->assertStringContainsString( 'cannot edit every post', $cases['site_scoped_rejected']['message'] );
		$this->assertSame( 403, $cases['partial_access_rejected']['status'] );
		$this->assertSame( 0, $cases['partial_access_rejected']['updates'] );

		$this->assertSame( 200, $cases['network_admin_allowed']['status'] );
		$this->assertSame( array( 9001 ), $cases['network_admin_allowed']['update_groups'] );
		$this->assertSame( 200, $cases['multisite_editor_allowed']['status'] );
		$this->assertSame( array( 9001 ), $cases['multisite_editor_allowed']['update_groups'] );

		$this->assertSame( 404, $cases['missing_group']['status'] );
		$this->assertSame( 0, $cases['missing_group']['updates'] );
		$this->assertStringContainsString( 'does not exist', $cases['missing_group']['message'] );

		$this->assertSame( 400, $cases['duplicate_language']['status'] );
		$this->assertSame( 0, $cases['duplicate_language']['updates'] );
		$this->assertStringContainsString( 'already contains', $cases['duplicate_language']['message'] );

		$this->assertSame( 200, $cases['create_ignores_typed_group']['status'] );
		$this->assertSame( array( 0 ), $cases['create_ignores_typed_group']['update_groups'] );
	}

	public function test_real_registry_authorization_denies_101st_inaccessible_invalid_lang_member_and_db_error_despite_warm_cache(): void {
		$result = $this->run_php_script( $this->real_registry_authorization_harness_script() );
		$this->assertSame( 0, $result['exit'], $result['error'] );
		$this->assertSame( '', $result['error'] );
		$cases = json_decode( $result['output'], true, 512, JSON_THROW_ON_ERROR );

		$this->assertSame( 403, $cases['row_101_inaccessible']['status'] );
		$this->assertStringContainsString( 'cannot edit every post', $cases['row_101_inaccessible']['message'] );
		$this->assertSame( 0, $cases['row_101_inaccessible']['writes'] );

		$this->assertSame( 404, $cases['db_read_error']['status'] );
		$this->assertStringContainsString( 'does not exist', $cases['db_read_error']['message'] );
		$this->assertSame( 0, $cases['db_read_error']['writes'] );
	}

	private function prepare_save(): void {
		$_POST = array();
		$GLOBALS['cybermaps_mock_options'] = array(
			'cybermaps_settings' => array( 'enable_translation_integrations' => '1' ),
		);
		$GLOBALS['cybermaps_mock_current_user_capabilities'] = array( 'edit_post' );
		$GLOBALS['cybermaps_mock_post_meta'] = array();
		$GLOBALS['cybermaps_mock_post_type_objects'] = array(
			'post' => (object) array( 'name' => 'post', 'public' => true ),
		);
		$GLOBALS['cybermaps_mock_posts'] = array(
			81 => new \WP_Post( array( 'ID' => 81, 'post_type' => 'post' ) ),
			82 => new \WP_Post( array( 'ID' => 82, 'post_type' => 'post' ) ),
		);
	}

	/**
	 * Execute one isolated PHP script through stdin and capture its result.
	 *
	 * @return array{output:string,error:string,exit:int}
	 */
	private function run_php_script( string $script ): array {
		$process = proc_open(
			array( PHP_BINARY ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process );
		fwrite( $pipes[0], $script );
		fclose( $pipes[0] );
		$output = (string) stream_get_contents( $pipes[1] );
		$error  = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		return array(
			'output' => $output,
			'error'  => $error,
			'exit'   => proc_close( $process ),
		);
	}

	/** Build an isolated classic-editor harness with an inspectable wp_die boundary. */
	private function classic_validation_harness_script(): string {
		$bootstrap = dirname( __DIR__, 2 ) . '/tests/bootstrap.php';
		$script    = <<<'SCRIPT'
<?php
declare(strict_types=1);

namespace Cybermaps\Admin {
	function wp_die( $message, $title, $args ): never {
		throw new \RuntimeException( (string) $message, (int) ( $args['response'] ?? 0 ) );
	}
}

namespace {
	require '__BOOTSTRAP__';

	class ClassicHarnessRegistry extends \Cybermaps\Core\TranslationRegistry {
		public array $updates = array();
		public function update_relationship( $group_id, $site_id, $item_id, $lang, $type = 'post' ) {
			$this->updates[] = array( $group_id, $site_id, $item_id, $lang, $type );
			return 9001;
		}
		public function get_group_members_fresh( int $group_id, string $object_type = 'post' ): array {
			unset( $group_id, $object_type );
			return array();
		}
	}

	$GLOBALS['cybermaps_mock_options'] = array(
		'cybermaps_settings' => array( 'enable_translation_integrations' => '1', 'site_language' => 'en-US' ),
	);
	$GLOBALS['cybermaps_mock_current_user_capabilities'] = array( 'edit_post' );
	$GLOBALS['cybermaps_mock_post_meta'] = array();
	$GLOBALS['cybermaps_mock_post_type_objects'] = array(
		'post' => (object) array( 'name' => 'post', 'public' => true ),
	);
	$GLOBALS['cybermaps_mock_posts'] = array(
		81 => new \WP_Post( array( 'ID' => 81, 'post_type' => 'post' ) ),
	);
	$GLOBALS['wpdb'] = (object) array( 'last_error' => '' );
	$_POST = array(
		'cybermaps_international_nonce' => wp_create_nonce( 'cybermaps_international_save' ),
		'cybermaps_group_id' => '9001',
	);
	$registry = new ClassicHarnessRegistry();
	$status = 200;
	$message = '';
	try {
		( new \Cybermaps\Admin\InternationalPanel( $registry ) )->save_meta_box_data( 81 );
	} catch ( \RuntimeException $error ) {
		$status = $error->getCode();
		$message = $error->getMessage();
	}
	echo json_encode(
		array(
			'status' => $status,
			'message' => $message,
			'updates' => count( $registry->updates ),
		)
	);
}
SCRIPT;
		return str_replace( '__BOOTSTRAP__', $bootstrap, $script );
	}

	/** Build an isolated REST security harness with inspectable WP_Error data. */
	private function rest_security_harness_script(): string {
		$bootstrap = dirname( __DIR__, 2 ) . '/tests/bootstrap.php';
		$script    = <<<'SCRIPT'
<?php
declare(strict_types=1);

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): array { return $this->data; }
	public function get_error_message(): string { return $this->message; }
}

function current_user_can_for_site( $blog_id, $capability, ...$args ) {
	$object_id = (int) ( $args[0] ?? 0 );
	return ! empty( $GLOBALS['harness_remote_edit'][ (int) $blog_id ][ $object_id ] )
		&& in_array( (string) $capability, array( 'edit_post' ), true );
}

require '__BOOTSTRAP__';

class HarnessRegistry extends \Cybermaps\Core\TranslationRegistry {
	public array $updates = array();
	private int $assigned_group = 0;

	public function __construct( private array $members ) {}

	public function update_relationship( $group_id, $site_id, $item_id, $lang, $type = 'post' ) {
		$this->updates[] = array( (int) $group_id, (int) $site_id, (int) $item_id, (string) $lang, (string) $type );
		$this->assigned_group = $group_id > 0 ? (int) $group_id : 9100;
		return $this->assigned_group;
	}

	public function get_group_members_fresh( int $group_id, string $object_type = 'post' ): array {
		unset( $object_type );
		return $this->members[ $group_id ] ?? array();
	}

	public function get_translations( $site_id, $item_id, $type = 'post' ) {
		unset( $site_id, $item_id, $type );
		return $this->assigned_group > 0 ? array( array( 'group_id' => $this->assigned_group ) ) : array();
	}
}

function harness_case( string $action, int $typed_group, array $members, bool $network_admin, array $remote_edit, string $site_language ): array {
	$GLOBALS['cybermaps_mock_options'] = array(
		'cybermaps_settings' => array(
			'enable_translation_integrations' => '1',
			'site_language' => $site_language,
		),
	);
	$GLOBALS['cybermaps_mock_current_user_capabilities'] = $network_admin
		? array( 'edit_post', 'manage_network' )
		: array( 'edit_post' );
	$GLOBALS['cybermaps_mock_post_meta'] = array();
	$GLOBALS['cybermaps_mock_post_type_objects'] = array(
		'post' => (object) array( 'name' => 'post', 'public' => true ),
	);
	$GLOBALS['cybermaps_mock_posts'] = array(
		81 => new \WP_Post( array( 'ID' => 81, 'post_type' => 'post' ) ),
	);
	$GLOBALS['cybermaps_mock_is_multisite'] = true;
	$GLOBALS['cybermaps_mock_current_blog_id'] = 1;
	$GLOBALS['cybermaps_mock_blog_stack'] = array();
	$GLOBALS['cybermaps_mock_switched_blogs'] = array();
	$GLOBALS['harness_remote_edit'] = $remote_edit;
	$GLOBALS['wpdb'] = (object) array( 'last_error' => '' );

	$registry = new HarnessRegistry( array( $typed_group => $members ) );
	$panel = new \Cybermaps\Admin\InternationalPanel( $registry );
	$request = new class( $action, $typed_group ) {
		public function __construct( private string $action, private int $group_id ) {}
		public function get_param( string $key ): int|string {
			return match ( $key ) {
				'post_id' => 81,
				'group_id' => $this->group_id,
				default => $this->action,
			};
		}
	};
	$response = $panel->handle_editor_update( $request );
	$result = array(
		'updates' => count( $registry->updates ),
		'update_groups' => array_map( static fn( array $update ): int => $update[0], $registry->updates ),
		'message' => '',
	);
	if ( is_wp_error( $response ) ) {
		$result['status'] = (int) ( $response->get_error_data()['status'] ?? 0 );
		$result['message'] = $response->get_error_message();
		return $result;
	}
	$result['status'] = $response->get_status();
	return $result;
}

$cross_site_members = array(
	array( 'blog_id' => 2, 'object_id' => 202, 'language_code' => 'fr-FR' ),
	array( 'blog_id' => 3, 'object_id' => 81, 'language_code' => '' ),
);
$partial_access = array( 2 => array( 202 => true ) );
$full_access = $partial_access + array( 3 => array( 81 => true ) );
$results = array(
	'site_scoped_rejected' => harness_case( 'assign', 9001, $cross_site_members, false, array(), 'en-US' ),
	'partial_access_rejected' => harness_case( 'assign', 9001, $cross_site_members, false, $partial_access, 'en-US' ),
	'network_admin_allowed' => harness_case( 'assign', 9001, $cross_site_members, true, array(), 'en-US' ),
	'multisite_editor_allowed' => harness_case( 'assign', 9001, $cross_site_members, false, $full_access, 'en-US' ),
	'missing_group' => harness_case( 'assign', 9001, array(), false, $full_access, 'en-US' ),
	'duplicate_language' => harness_case(
		'assign',
		9001,
		array( array( 'blog_id' => 2, 'object_id' => 202, 'language_code' => 'en-US' ) ),
		false,
		$full_access,
		'en_us'
	),
	'create_ignores_typed_group' => harness_case( 'create', 9001, $cross_site_members, false, array(), 'en-US' ),
);
echo json_encode( $results );
SCRIPT;
		return str_replace( '__BOOTSTRAP__', $bootstrap, $script );
	}

	/** Build an isolated harness pairing InternationalPanel with the real TranslationRegistry. */
	private function real_registry_authorization_harness_script(): string {
		$bootstrap = dirname( __DIR__, 2 ) . '/tests/bootstrap.php';
		$script    = <<<'SCRIPT'
<?php
declare(strict_types=1);

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): array { return $this->data; }
	public function get_error_message(): string { return $this->message; }
}

function current_user_can_for_site( $blog_id, $capability, ...$args ) {
	$object_id = (int) ( $args[0] ?? 0 );
	return ! empty( $GLOBALS['harness_remote_edit'][ (int) $blog_id ][ $object_id ] )
		&& in_array( (string) $capability, array( 'edit_post' ), true );
}

require '__BOOTSTRAP__';

class RealRegistryAuthorizationDb {
	public string $base_prefix = 'wp_';
	public string $last_error = '';
	public bool $fail_fresh_read = false;
	public int $writes = 0;
	/** @var array<int,array<string,mixed>> */
	public array $rows = array();

	public function prepare( string $query, ...$args ): string {
		return wp_json_encode( array( 'query' => $query, 'args' => $args ) ) ?: '';
	}

	public function get_var( string $prepared ): mixed {
		$payload = json_decode( $prepared, true );
		$args    = is_array( $payload['args'] ?? null ) ? $payload['args'] : array();
		if ( str_contains( (string) ( $payload['query'] ?? '' ), 'SELECT group_id' ) ) {
			foreach ( $this->rows as $row ) {
				if (
					(int) $row['site_id'] === (int) ( $args[1] ?? 0 )
					&& (int) $row['item_id'] === (int) ( $args[2] ?? 0 )
					&& (string) $row['item_type'] === (string) ( $args[3] ?? '' )
				) {
					return (string) $row['group_id'];
				}
			}
		}
		return null;
	}

	public function get_results( string $prepared, $output = OBJECT ): array {
		unset( $output );
		$payload = json_decode( $prepared, true );
		$query   = (string) ( $payload['query'] ?? '' );
		$args    = is_array( $payload['args'] ?? null ) ? $payload['args'] : array();
		if ( str_contains( $query, 'SELECT site_id, item_id, lang_code' ) ) {
			if ( $this->fail_fresh_read ) {
				$this->last_error = 'injected authorization read failure';
				return array();
			}
			$this->last_error = '';
			$group_id         = (int) ( $args[1] ?? 0 );
			$object_type      = (string) ( $args[2] ?? '' );
			$matches          = array();
			foreach ( $this->rows as $row ) {
				if (
					(int) $row['group_id'] === $group_id
					&& (string) $row['item_type'] === $object_type
					&& (int) $row['site_id'] > 0
					&& (int) $row['item_id'] > 0
				) {
					$matches[] = array(
						'site_id'   => $row['site_id'],
						'item_id'   => $row['item_id'],
						'lang_code' => $row['lang_code'],
					);
				}
			}
			return $matches;
		}
		return array();
	}

	public function query( string $prepared ): int {
		unset( $prepared );
		++$this->writes;
		return 1;
	}

	public function insert( ...$args ): int {
		unset( $args );
		++$this->writes;
		return 1;
	}

	public function update( ...$args ): int {
		unset( $args );
		++$this->writes;
		return 1;
	}

	public function replace( ...$args ): int {
		unset( $args );
		++$this->writes;
		return 1;
	}

	public function delete( ...$args ): int {
		unset( $args );
		++$this->writes;
		return 1;
	}
}

function run_real_case( bool $fail_fresh_read ): array {
	$GLOBALS['cybermaps_mock_options'] = array(
		'cybermaps_settings' => array(
			'enable_translation_integrations' => '1',
			'site_language'                   => 'en-US',
		),
	);
	$GLOBALS['cybermaps_mock_current_user_capabilities'] = array( 'edit_post' );
	$GLOBALS['cybermaps_mock_post_meta']                 = array();
	$GLOBALS['cybermaps_mock_post_type_objects']         = array(
		'post' => (object) array( 'name' => 'post', 'public' => true ),
	);
	$GLOBALS['cybermaps_mock_posts']                     = array(
		81 => new \WP_Post( array( 'ID' => 81, 'post_type' => 'post' ) ),
	);
	$GLOBALS['cybermaps_mock_is_multisite']              = true;
	$GLOBALS['cybermaps_mock_current_blog_id']           = 1;
	$GLOBALS['cybermaps_mock_blog_stack']                = array();
	$GLOBALS['cybermaps_mock_switched_blogs']            = array();

	$db = new RealRegistryAuthorizationDb();
	$remote_edit = array( 2 => array() );
	for ( $i = 1; $i <= 100; ++$i ) {
		$db->rows[] = array(
			'id'        => $i,
			'group_id'  => 9001,
			'site_id'   => 2,
			'item_id'   => $i,
			'item_type' => 'post',
			'lang_code' => 'fr-FR',
		);
		$remote_edit[2][ $i ] = true;
	}
	// Row 101 sits beyond the public 100-row read cap, has an invalid language tag, and is inaccessible.
	$db->rows[] = array(
		'id'        => 101,
		'group_id'  => 9001,
		'site_id'   => 3,
		'item_id'   => 999,
		'item_type' => 'post',
		'lang_code' => '--invalid--',
	);
	$db->fail_fresh_read = $fail_fresh_read;
	$GLOBALS['harness_remote_edit'] = $remote_edit;
	$GLOBALS['wpdb'] = $db;

	// Warm legacy/public translation transients with only accessible rows so stale cache cannot authorize the join.
	set_transient(
		'cybermaps_trans_2_1_post',
		array( array( 'group_id' => 9001, 'site_id' => 2, 'item_id' => 1, 'item_type' => 'post', 'lang_code' => 'fr-FR' ) ),
		HOUR_IN_SECONDS
	);
	set_transient( 'cybermaps_trans_1_81_post', array(), HOUR_IN_SECONDS );

	$panel = new \Cybermaps\Admin\InternationalPanel( new \Cybermaps\Core\TranslationRegistry() );
	$request = new class() {
		public function get_param( string $key ): int|string {
			return match ( $key ) {
				'post_id'  => 81,
				'group_id' => 9001,
				default    => 'assign',
			};
		}
	};

	$response = $panel->handle_editor_update( $request );
	$status   = is_wp_error( $response ) ? (int) ( $response->get_error_data()['status'] ?? 0 ) : $response->get_status();
	$message  = is_wp_error( $response ) ? $response->get_error_message() : '';

	return array(
		'status'  => $status,
		'message' => $message,
		'writes'  => $db->writes,
	);
}

echo json_encode(
	array(
		'row_101_inaccessible' => run_real_case( false ),
		'db_read_error'        => run_real_case( true ),
	)
);
SCRIPT;
		return str_replace( '__BOOTSTRAP__', $bootstrap, $script );
	}
}
