<?php
declare(strict_types=1);
namespace Cybermaps\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class InternationalPanel {
	private \Cybermaps\Core\TranslationRegistry $registry;

	/**
	 * Most recent relationship validation failure.
	 *
	 * @var array{code:string,message:string,status:int}|null
	 */
	private ?array $relationship_failure = null;

	public function __construct( ?\Cybermaps\Core\TranslationRegistry $registry = null ) {
		$this->registry = $registry ?? new \Cybermaps\Core\TranslationRegistry();
	}

	/**
	 * Register hooks for the international panel.
	 */
	public function register_hooks() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_meta_box_data' ) );
		add_action( 'rest_api_init', array( $this, 'register_editor_route' ) );
	}

	/**
	 * Register the capability-protected block-editor relationship action.
	 */
	public function register_editor_route(): void {
		register_rest_route(
			\Cybermaps\Core\EndpointRegistry::REST_NAMESPACE,
			'/editor/translation/(?P<post_id>[1-9][0-9]*)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_editor_update' ),
				'permission_callback' => static function ( $request ): bool {
					$post_id = is_object( $request ) && method_exists( $request, 'get_param' )
						? absint( $request->get_param( 'post_id' ) )
						: 0;
					return $post_id > 0 && current_user_can( 'edit_post', $post_id );
				},
				'args'                => array(
					'action'   => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'assign', 'create', 'unlink', 'resume' ),
					),
					'group_id' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Add the meta box to supported post types.
	 */
	public function add_meta_box() {
		$settings = \Cybermaps\Core\ConfigurationStore::settings();
		if ( empty( $settings['enable_translation_integrations'] ) ) {
			return;
		}

		$post_types = \Cybermaps\Core\PublicationPostTypes::names();
		add_meta_box(
			'cybermaps_international_panel',
			__( 'Cybermaps International', 'cybermaps' ),
			array( $this, 'render_meta_box' ),
			$post_types,
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Return current relationship state for the iframe-safe document panel.
	 *
	 * @return array{group_id:int,sync_paused:bool}
	 */
	public function get_editor_state( int $post_id ): array {
		$translations = $this->registry->get_translations( get_current_blog_id(), $post_id, 'post' );
		$group_id     = ! empty( $translations ) ? (int) ( $translations[0]['group_id'] ?? 0 ) : 0;

		return array(
			'group_id'    => max( 0, $group_id ),
			'sync_paused' => '1' === (string) get_post_meta(
				$post_id,
				\Cybermaps\Integration\TranslationManager::SYNC_DISABLED_META,
				true
			),
		);
	}

	/**
	 * Apply a document-panel relationship action immediately and return its state.
	 */
	public function handle_editor_update( $request ): \WP_REST_Response|\WP_Error {
		$settings = \Cybermaps\Core\ConfigurationStore::settings();
		if ( empty( $settings['enable_translation_integrations'] ) ) {
			return new \WP_Error(
				'cybermaps_translation_disabled',
				__( 'Translation integrations are disabled.', 'cybermaps' ),
				array( 'status' => 404 )
			);
		}

		$post_id  = is_object( $request ) && method_exists( $request, 'get_param' )
			? absint( $request->get_param( 'post_id' ) )
			: 0;
		$action   = is_object( $request ) && method_exists( $request, 'get_param' )
			? sanitize_key( (string) $request->get_param( 'action' ) )
			: '';
		$group_id = is_object( $request ) && method_exists( $request, 'get_param' )
			? absint( $request->get_param( 'group_id' ) )
			: 0;
		$post     = get_post( $post_id );
		if (
			$post_id < 1
			|| ! $post instanceof \WP_Post
			|| ! \Cybermaps\Core\PublicationPostTypes::contains( (string) $post->post_type )
			|| ! current_user_can( 'edit_post', $post_id )
		) {
			return new \WP_Error( 'cybermaps_translation_forbidden', __( 'This post cannot be updated through the translation panel.', 'cybermaps' ), array( 'status' => 403 ) );
		}
		if ( ! $this->apply_relationship_action( $post_id, $action, $group_id ) ) {
			$failure = $this->relationship_failure( 400 );
			return new \WP_Error( $failure['code'], $failure['message'], array( 'status' => $failure['status'] ) );
		}

		return new \WP_REST_Response( $this->get_editor_state( $post_id ) );
	}

	/**
	 * Render the meta box content.
	 *
	 * @param \WP_Post $post Post object.
	 */
	public function render_meta_box( $post ) {
		wp_nonce_field( 'cybermaps_international_save', 'cybermaps_international_nonce' );

		$translations = $this->registry->get_translations( get_current_blog_id(), $post->ID, 'post' );
		$group_id     = ! empty( $translations ) ? $translations[0]['group_id'] : '';
		$sync_paused  = '1' === (string) get_post_meta(
			(int) $post->ID,
			\Cybermaps\Integration\TranslationManager::SYNC_DISABLED_META,
			true
		);

		echo '<p><label for="cybermaps_group_id"><strong>' . esc_html__( 'Translation group ID', 'cybermaps' ) . '</strong></label></p>';
		echo '<input type="number" min="1" id="cybermaps_group_id" name="cybermaps_group_id" value="' . esc_attr( $group_id ) . '" style="width: 100%;" placeholder="' . esc_attr__( 'Enter an existing group ID', 'cybermaps' ) . '">';
		if ( $group_id ) {
			echo '<p><label><input type="checkbox" name="cybermaps_unlink_translation" value="1"> ' . esc_html__( 'Remove this post and pause automatic translation sync', 'cybermaps' ) . '</label></p>';
		} elseif ( $sync_paused ) {
			echo '<p><label><input type="checkbox" name="cybermaps_resume_translation_sync" value="1"> ' . esc_html__( 'Resume automatic translation sync', 'cybermaps' ) . '</label></p>';
		} else {
			echo '<p><label><input type="checkbox" name="cybermaps_create_translation_group" value="1"> ' . esc_html__( 'Create a new translation group for this post', 'cybermaps' ) . '</label></p>';
		}
		echo '<p class="description">' . esc_html__( 'To connect translations across sites, create a group on the original post and enter its displayed ID on each translated post.', 'cybermaps' ) . '</p>';
		if ( $sync_paused ) {
			echo '<p class="description">' . esc_html__( 'Automatic WPML or Polylang grouping is paused for this post until you resume it or assign a group manually.', 'cybermaps' ) . '</p>';
		}
	}

	/**
	 * Save the meta box data.
	 *
	 * @param int $post_id Post ID.
	 */
	public function save_meta_box_data( $post_id ) {
		$settings = $this->save_settings_if_allowed( (int) $post_id );
		if ( null === $settings ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by save_settings_if_allowed().
		$group_id = isset( $_POST['cybermaps_group_id'] ) && is_scalar( $_POST['cybermaps_group_id'] )
			? absint( wp_unslash( (string) $_POST['cybermaps_group_id'] ) )
			: 0;
		$unlink   = isset( $_POST['cybermaps_unlink_translation'] )
			&& is_scalar( $_POST['cybermaps_unlink_translation'] )
			&& '1' === sanitize_key( wp_unslash( (string) $_POST['cybermaps_unlink_translation'] ) );
		$create   = isset( $_POST['cybermaps_create_translation_group'] )
			&& is_scalar( $_POST['cybermaps_create_translation_group'] )
			&& '1' === sanitize_key( wp_unslash( (string) $_POST['cybermaps_create_translation_group'] ) );
		$resume   = isset( $_POST['cybermaps_resume_translation_sync'] )
			&& is_scalar( $_POST['cybermaps_resume_translation_sync'] )
			&& '1' === sanitize_key( wp_unslash( (string) $_POST['cybermaps_resume_translation_sync'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$lang   = self::configured_language( $settings );
		$action = self::relationship_action( $group_id, $unlink, $create, $resume );

		if ( '' !== $action && ! $this->apply_relationship_action( (int) $post_id, $action, $group_id, $lang ) ) {
			$failure = $this->relationship_failure( 500 );
			wp_die(
				esc_html( $failure['message'] ),
				'',
				array(
					'response'  => absint( $failure['status'] ),
					'back_link' => true,
				)
			);
		}
	}

	/**
	 * Validate classic-editor save preconditions and return the settings snapshot.
	 *
	 * @return array<string, mixed>|null
	 */
	private function save_settings_if_allowed( int $post_id ): ?array {
		$nonce = isset( $_POST['cybermaps_international_nonce'] ) && is_scalar( $_POST['cybermaps_international_nonce'] )
			? sanitize_text_field( wp_unslash( (string) $_POST['cybermaps_international_nonce'] ) )
			: '';
		if ( ! wp_verify_nonce( $nonce, 'cybermaps_international_save' ) ) {
			return null;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return null;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return null;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! \Cybermaps\Core\PublicationPostTypes::contains( (string) $post->post_type ) ) {
			return null;
		}
		$settings = \Cybermaps\Core\ConfigurationStore::settings();
		return empty( $settings['enable_translation_integrations'] ) ? null : $settings;
	}

	/**
	 * Resolve the canonical language from a settings snapshot and site fallback.
	 *
	 * @param array<string, mixed> $settings General settings.
	 */
	private static function configured_language( array $settings ): string {
		$configured_language = $settings['site_language'] ?? '';
		$lang                = \Cybermaps\Core\TranslationHelper::normalize_hreflang(
			is_scalar( $configured_language ) ? (string) $configured_language : ''
		);
		if ( '' === $lang ) {
			$lang = \Cybermaps\Core\TranslationHelper::normalize_hreflang(
				(string) get_bloginfo( 'language' )
			);
		}
		return $lang;
	}

	/**
	 * Preserve the classic-editor action precedence in an explicit dispatcher.
	 */
	private static function relationship_action( int $group_id, bool $unlink, bool $create, bool $resume ): string {
		if ( $unlink ) {
			return 'unlink';
		}
		if ( $create ) {
			return 'create';
		}
		if ( $resume ) {
			return 'resume';
		}
		return $group_id > 0 ? 'assign' : '';
	}

	/**
	 * Apply one normalized relationship action for classic or block editors.
	 */
	private function apply_relationship_action( int $post_id, string $action, int $group_id = 0, string $lang = '' ): bool {
		$this->relationship_failure = null;
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return $this->fail_relationship_action(
				'cybermaps_translation_forbidden',
				__( 'You can only change translation relationships for posts you can edit.', 'cybermaps' ),
				403
			);
		}
		if ( '' === $lang ) {
			$lang = self::configured_language( \Cybermaps\Core\ConfigurationStore::settings() );
		}
		$lang = \Cybermaps\Core\TranslationHelper::normalize_hreflang( $lang );

		if ( 'unlink' === $action ) {
			return $this->unlink_relationship( $post_id );
		}
		if ( 'assign' === $action ) {
			return $this->assign_relationship( $post_id, $group_id, $lang );
		}
		if ( 'create' === $action ) {
			$group_id = 0;
			return $this->persist_relationship( $post_id, $group_id, $lang );
		}
		if ( 'resume' === $action ) {
			return self::set_sync_paused( $post_id, false );
		}

		return false;
	}

	/** Pause synchronization before removing this post's local relationship. */
	private function unlink_relationship( int $post_id ): bool {
		if ( ! self::set_sync_paused( $post_id, true ) ) {
			return false;
		}
		// Keep the verified pause if unlink fails; never undo another writer.
		return $this->registry->delete_relationship( get_current_blog_id(), $post_id, 'post' );
	}

	/** Authorize and persist assignment to an existing translation group. */
	private function assign_relationship( int $post_id, int $group_id, string $lang ): bool {
		if ( '' === $lang || $group_id < 1 ) {
			return false;
		}
		if ( ! $this->validate_new_assignment( $post_id, $group_id, $lang ) ) {
			return false;
		}
		return $this->persist_relationship( $post_id, $group_id, $lang );
	}

	/** Persist a relationship and verify the resulting synchronization state. */
	private function persist_relationship( int $post_id, int $group_id, string $lang ): bool {
		if ( '' === $lang || $this->registry->update_relationship( $group_id, get_current_blog_id(), $post_id, $lang, 'post' ) < 1 ) {
			return false;
		}
		return self::set_sync_paused( $post_id, false );
	}

	/**
	 * Validate membership, authorization, and language uniqueness for a target group.
	 *
	 * @param int    $post_id Local post being assigned.
	 * @param int    $group_id Positive target group.
	 * @param string $lang    Normalized language for the local post.
	 */
	private function validate_new_assignment( int $post_id, int $group_id, string $lang ): bool {
		$members = $this->registry->get_group_members_fresh( $group_id, 'post' );
		if ( array() === $members ) {
			return $this->fail_relationship_action(
				'cybermaps_translation_group_missing',
				sprintf(
					/* translators: %d: translation group ID. */
					__( 'Translation group %d does not exist. Create a group on the original post first, then enter its displayed ID.', 'cybermaps' ),
					$group_id
				),
				404
			);
		}
		if ( $this->has_own_group_membership( $members, $post_id ) ) {
			return true;
		}
		if ( ! $this->can_edit_group_members( $members ) ) {
			return $this->fail_relationship_action(
				'cybermaps_translation_group_forbidden',
				sprintf(
					/* translators: %d: translation group ID. */
					__( 'You cannot join translation group %d because you cannot edit every post already in that group. Ask a network administrator or an authorized editor to make this assignment.', 'cybermaps' ),
					$group_id
				),
				403
			);
		}
		if ( $this->group_has_language( $members, $lang ) ) {
			return $this->fail_relationship_action(
				'cybermaps_translation_duplicate_language',
				sprintf(
					/* translators: 1: translation group ID, 2: normalized language tag. */
					__( 'Translation group %1$d already contains a %2$s translation. Choose a different group or update the existing translation.', 'cybermaps' ),
					$group_id,
					$lang
				),
				400
			);
		}

		return true;
	}

	/**
	 * Determine whether the target group already contains this local post.
	 *
	 * @param array<int,array{blog_id:int,object_id:int,language_code:string}> $members Group members.
	 */
	private function has_own_group_membership( array $members, int $post_id ): bool {
		$current_blog_id = get_current_blog_id();
		foreach ( $members as $member ) {
			if ( $current_blog_id === $member['blog_id'] && $post_id === $member['object_id'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check whether the current user can edit every member of the group they are joining.
	 *
	 * @param array<int,array{blog_id:int,object_id:int,language_code:string}> $members Group members.
	 */
	private function can_edit_group_members( array $members ): bool {
		if ( current_user_can( 'manage_network' ) ) {
			return true;
		}

		foreach ( $members as $member ) {
			if ( ! $this->can_edit_group_member( $member['blog_id'], $member['object_id'] ) ) {
				return false;
			}
		}

		return true;
	}

	/** Check edit permission for one member in its own site context. */
	private function can_edit_group_member( int $blog_id, int $object_id ): bool {
		if ( get_current_blog_id() === $blog_id ) {
			return (bool) current_user_can( 'edit_post', $object_id );
		}
		if ( ! is_multisite() ) {
			return false;
		}
		if ( function_exists( 'current_user_can_for_site' ) ) {
			return (bool) current_user_can_for_site( $blog_id, 'edit_post', $object_id );
		}
		if ( ! switch_to_blog( $blog_id ) ) {
			return false;
		}

		try {
			return (bool) current_user_can( 'edit_post', $object_id );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Determine whether a normalized language is already occupied in a group.
	 *
	 * @param array<int,array{blog_id:int,object_id:int,language_code:string}> $members Group members.
	 */
	private function group_has_language( array $members, string $lang ): bool {
		foreach ( $members as $member ) {
			if ( $lang === $member['language_code'] ) {
				return true;
			}
		}
		return false;
	}

	/** Record a specific actionable failure and report action failure. */
	private function fail_relationship_action( string $code, string $message, int $status ): bool {
		$this->relationship_failure = array(
			'code'    => $code,
			'message' => $message,
			'status'  => $status,
		);
		return false;
	}

	/**
	 * Return the recorded failure or the persistence failure used by partial writes.
	 *
	 * @return array{code:string,message:string,status:int}
	 */
	private function relationship_failure( int $default_status ): array {
		return $this->relationship_failure ?? array(
			'code'    => 'cybermaps_translation_invalid',
			'message' => self::action_failure_message(),
			'status'  => $default_status,
		);
	}

	/** Verify the requested metadata state, including legitimate no-change writes. */
	private static function set_sync_paused( int $post_id, bool $paused ): bool {
		$before = self::read_sync_pause( $post_id );
		if ( null === $before ) {
			return false;
		}
		if ( self::sync_pause_matches( $before, $paused ) ) {
			return true;
		}
		$key = \Cybermaps\Integration\TranslationManager::SYNC_DISABLED_META;
		if ( $paused ) {
			update_post_meta( $post_id, $key, '1' );
		} else {
			delete_post_meta( $post_id, $key );
		}
		$after = self::read_sync_pause( $post_id );
		return null !== $after && self::sync_pause_matches( $after, $paused );
	}

	/** @return array<mixed>|null Fresh metadata values, or null on a failed read. */
	private static function read_sync_pause( int $post_id ): ?array {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! property_exists( $wpdb, 'last_error' ) ) {
			return null;
		}
		wp_cache_delete( $post_id, 'post_meta' );
		$wpdb->last_error = '';
		$values           = get_post_meta( $post_id, \Cybermaps\Integration\TranslationManager::SYNC_DISABLED_META, false );
		return '' === $wpdb->last_error && is_array( $values ) ? $values : null;
	}

	/** @param array<mixed> $values Stored metadata values. */
	private static function sync_pause_matches( array $values, bool $paused ): bool {
		return $paused ? isset( $values[0] ) && '1' === $values[0] : array() === $values;
	}

	/** Describe partial persistence without promising rollback of saved changes. */
	private static function action_failure_message(): string {
		return __( 'The translation action did not complete. The post, relationship, or sync-pause changes may already have been saved. Reload this post to check its current state before retrying.', 'cybermaps' );
	}
}
