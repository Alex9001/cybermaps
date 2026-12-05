<?php
/**
 * Private storage for file-backed publications whose contents follow post visibility.
 *
 * @package Cybermaps
 */

declare(strict_types=1);

namespace Cybermaps\Discovery;

use Cybermaps\Core\EndpointRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Public URLs never point directly at a generation of these files. */
final class GuardedPublicationCache {
	public const PREFIX        = '@publication/';
	public const MIGRATION_KEY = 'cybermaps_guarded_publications_cutover';

	private const LOCAL_TYPE_MASK    = 0170000;
	private const LOCAL_TYPE_SYMLINK = 0120000;
	private const LOCAL_TYPE_REGULAR = 0100000;
	private const LOCAL_TYPE_DIR     = 0040000;

	/** Retire previously owned origin files independently of the background scheduler. */
	public static function retire_public_files(): void {
		if ( is_multisite() || 'complete' === get_option( self::MIGRATION_KEY ) ) {
			return;
		}
		$bridge = StaticBridge::get_instance();
		if ( add_option( self::MIGRATION_KEY, 'started', '', false ) && 'all' === StaticBridge::get_mode() ) {
			// Fence a worker that began before the installation was upgraded.
			$bridge->invalidate();
		}
		$result = $bridge->purge_all( '', '', 'legacy_content' );
		if ( 'complete' === $result['status'] ) {
			update_option( self::MIGRATION_KEY, 'complete', false );
			if ( 'all' === StaticBridge::get_mode() ) {
				$bridge->request_sync();
			}
		}
	}

	/** Prioritize earlier public content copies during a visibility change on a migrating site. */
	public static function retire_post_files( int $post_id ): void {
		if ( is_multisite() || 'complete' === get_option( self::MIGRATION_KEY ) ) {
			return;
		}
		$bridge = StaticBridge::get_instance();
		$files  = array( 'discovery/chunks/' . $post_id . '.json' );
		foreach ( EndpointRegistry::get_instance()->get_static_targets( 'all', null, true ) as $target ) {
			if ( 'all' === $target['bucket'] ) {
				$files[] = $target['filename'];
			}
		}
		foreach ( $bridge->runner_get_localized_languages() as $language ) {
			foreach ( array( 'llms.txt', 'llms-full.txt', 'llms-tldr.txt' ) as $filename ) {
				$files[] = $language . '/' . $filename;
			}
		}
		$bridge->purge_all( '', '', 'failed_publication', $files );
		self::retire_public_files();
	}

	/** Identify content-derived publications, including previously configured XML slugs. */
	public static function covers( string $filename ): bool {
		if ( str_starts_with( $filename, self::PREFIX ) ) {
			return false;
		}
		if ( str_ends_with( $filename, '.xml' ) || 1 === preg_match( '#^(?:discovery/chunks/[1-9][0-9]*\.json|[a-z0-9_-]{2,16}/llms(?:-full|-tldr)?\.txt)$#D', $filename ) ) {
			return true;
		}
		$entry = EndpointRegistry::get_instance()->match_path( '/' . $filename );
		foreach ( $entry['definition']['static_targets'] ?? array() as $target ) {
			if ( 'all' === $target['bucket'] && '/' . $filename === $target['path'] ) {
				return true;
			}
		}
		return false;
	}

	/** Bound file reads and allow room for the response, hashing and WordPress shutdown. */
	public static function can_read_body( int $size ): bool {
		if ( $size < 0 || $size > LLMS::FULL_OUTPUT_MAX_BYTES ) {
			return false;
		}
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit <= 0 || $size <= intdiv( max( 0, $limit - memory_get_usage( true ) - 16 * 1024 * 1024 ), 2 );
	}

	/** Read only a verified local regular file through the direct WordPress transport. */
	public static function read_local_body( object $filesystem, string $path, string $root, int $limit, ?array &$issue = null ): string|false {
		$issue = self::local_path_integrity_issue( $path, $root, true );
		if ( null !== $issue ) {
			return false;
		}
		if ( 'direct' !== ( $filesystem->method ?? '' ) || ! method_exists( $filesystem, 'size' ) ) {
			$issue = self::integrity_issue( 'ownership_size_unavailable', __( 'The local file size could not be verified.', 'cybermaps' ) );
			return false;
		}
		$size = $filesystem->size( $path );
		// Transport callbacks and cached metadata cannot authorize the subsequent read.
		$issue = self::local_path_integrity_issue( $path, $root, true );
		if ( null !== $issue ) {
			return false;
		}
		$stat = self::local_stat( $path );
		if ( ! is_array( $stat ) || self::LOCAL_TYPE_REGULAR !== self::local_component_type( $stat ) ) {
			$issue = self::integrity_issue( 'publication_target_not_regular', __( 'The local publication target is not a regular file.', 'cybermaps' ) );
			return false;
		}
		if ( ! is_numeric( $size ) || $size < 0 || (float) $stat['size'] !== (float) $size ) {
			$issue = self::integrity_issue( 'ownership_size_unavailable', __( 'The local file size could not be verified.', 'cybermaps' ) );
			return false;
		}
		if ( $size > $limit || ! self::can_read_body( (int) $size ) ) {
			$issue                  = self::integrity_issue( 'owned_file_too_large_to_verify', __( 'The file exceeds the safe ownership verification limit.', 'cybermaps' ) );
			$issue['current_bytes'] = (int) $size;
			return false;
		}
		$body  = $filesystem->get_contents( $path );
		$issue = self::local_path_integrity_issue( $path, $root, true );
		if ( null === $issue && ( ! is_string( $body ) || strlen( $body ) !== (int) $size ) ) {
			$issue = self::integrity_issue( 'read_failed', __( 'The file could not be read at its verified size.', 'cybermaps' ) );
		}
		return null === $issue ? $body : false;
	}

	/** Distinguish an absent path below a valid root from an unsafe path. */
	public static function target_missing( string $path, string $root ): bool {
		$issue = self::local_path_integrity_issue( $path, $root, true );
		return 'publication_target_missing' === ( $issue['code'] ?? '' );
	}

	/** Pin both content families so a failed static sequence update cannot make old bytes eligible. */
	public static function privacy_generation(): string {
		$discovery = \Cybermaps\Core\CacheManager::get_generation( 'discovery', true );
		$sitemap   = \Cybermaps\Core\CacheManager::get_generation( 'sitemap', true );
		return $discovery . '-' . $sitemap;
	}

	/** The ownership key pins the generation that produced the bytes. */
	public static function key( string $filename, int $generation, string $privacy ): string {
		return self::PREFIX . $generation . '-' . $privacy . '/' . $filename;
	}

	/** Retrieve the logical filename from an internal ownership key. */
	public static function filename( string $key ): string {
		if ( preg_match( '#^@publication/[0-9]+-[0-9]+-[0-9]+/(.+)$#D', $key, $matches ) ) {
			return $matches[1];
		}
		return $key;
	}

	/**
	 * Establish a mode-0700 local directory outside the origin and WordPress trees.
	 * A host with no private writable temp storage falls back to WordPress.
	 *
	 * @param string $public_root Physical publication root.
	 * @param bool   $create Whether this operation may create a missing directory.
	 */
	public static function private_root( string $public_root, bool $create ): string {
		$temp = realpath( sys_get_temp_dir() );
		if ( false === $temp ) {
			return '';
		}
		$temp = self::normalize_local_path( $temp );
		$root = trailingslashit( $temp ) . 'cybermaps-publications-' . wp_hash( ABSPATH . '|' . get_current_blog_id() );
		if ( ! self::outside_public_roots( $root, $public_root ) ) {
			return '';
		}
		if ( self::target_missing( $root, $temp ) ) {
			if ( ! $create ) {
				return $root;
			}
			if ( ! self::make_private_directory( $root, $temp ) ) {
				return '';
			}
		}
		if ( null !== self::pinned_root_integrity_issue( $root ) ) {
			return '';
		}
		$stat = self::local_stat( $root );
		return 0700 === ( ( $stat['mode'] ?? 0 ) & 0777 ) ? $root : '';
	}

	private static function make_private_directory( string $root, string $temp ): bool {
		global $wp_filesystem;
		if ( ! is_object( $wp_filesystem ) && ! WP_Filesystem() ) {
			return false;
		}
		return 'direct' === ( $wp_filesystem->method ?? '' )
			&& null === self::local_path_integrity_issue( $root, $temp, false )
			&& $wp_filesystem->mkdir( $root, 0700 );
	}

	/**
	 * Canonicalize a local directory root while allowing the configured root to be an alias.
	 * The returned canonical path itself must be a real directory, not another link.
	 */
	public static function canonical_local_root( string $root ): string {
		$root = self::normalize_local_path( trim( $root ) );
		if ( '' === $root || str_contains( $root, "\0" ) ) {
			return '';
		}
		clearstatcache( true );
		$canonical = realpath( $root );
		if ( false === $canonical ) {
			return '';
		}
		$canonical = self::normalize_local_path( $canonical );
		return null === self::pinned_root_integrity_issue( $canonical ) ? $canonical : '';
	}

	/**
	 * Prove that a local sink stays below a pinned canonical root.
	 *
	 * Every existing component below the root is checked with lstat(). Symlinks are
	 * rejected even when they point back inside the root, and an existing final
	 * component must be a regular file. Metadata helpers are appropriate here
	 * because no file contents are read or written by this method.
	 *
	 * @return array{code:string,message:string,current_bytes:int}|null
	 */
	public static function local_path_integrity_issue(
		string $path,
		string $canonical_root,
		bool $must_exist,
		bool $require_parent = true
	): ?array {
		$canonical_root = self::normalize_local_path( $canonical_root );
		$issue          = self::pinned_root_integrity_issue( $canonical_root );
		if ( null !== $issue ) {
			return $issue;
		}
		$relative = self::relative_local_path( $path, $canonical_root );
		if ( null === $relative ) {
			return self::integrity_issue( 'publication_path_escape', __( 'The local path escapes its pinned canonical root.', 'cybermaps' ) );
		}
		$issue = self::walk_local_components( $canonical_root, $relative, $must_exist );
		if ( null !== $issue ) {
			return $issue;
		}
		return $require_parent ? self::parent_containment_issue( $path, $canonical_root ) : null;
	}

	/** Normalize separators without treating a filesystem root as a relative path. */
	private static function normalize_local_path( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		if ( '/' === $path || 1 === preg_match( '#^[A-Za-z]:/$#D', $path ) ) {
			return $path;
		}
		return rtrim( $path, '/' );
	}

	/** @return array{code:string,message:string,current_bytes:int} */
	private static function integrity_issue( string $code, string $message ): array {
		return array(
			'code'          => $code,
			'message'       => $message,
			'current_bytes' => 0,
		);
	}

	/** Revalidate the pinned root itself immediately before a filesystem boundary. */
	private static function pinned_root_integrity_issue( string $canonical_root ): ?array {
		if ( '' === $canonical_root ) {
			return self::integrity_issue( 'publication_root_invalid', __( 'The pinned local publication root is empty or invalid.', 'cybermaps' ) );
		}
		clearstatcache( true );
		$stat = self::local_stat( $canonical_root );
		if ( ! is_array( $stat ) ) {
			return self::integrity_issue( 'publication_metadata_unavailable', __( 'Local publication metadata could not be inspected safely.', 'cybermaps' ) );
		}
		$type = self::local_component_type( $stat );
		if ( self::LOCAL_TYPE_SYMLINK === $type ) {
			return self::integrity_issue( 'publication_path_symlink', __( 'The pinned local publication root was replaced by a symbolic link.', 'cybermaps' ) );
		}
		if ( self::LOCAL_TYPE_DIR !== $type ) {
			return self::integrity_issue( 'publication_root_not_directory', __( 'The pinned local publication root is not a directory.', 'cybermaps' ) );
		}
		$resolved = realpath( $canonical_root );
		if ( false === $resolved || self::normalize_local_path( $resolved ) !== $canonical_root ) {
			return self::integrity_issue( 'publication_root_changed', __( 'The pinned local publication root no longer resolves to itself.', 'cybermaps' ) );
		}
		return null;
	}

	/** Return the safe relative portion of a canonical-root-contained path. */
	private static function relative_local_path( string $path, string $canonical_root ): ?string {
		$path   = self::normalize_local_path( $path );
		$prefix = str_ends_with( $canonical_root, '/' ) ? $canonical_root : $canonical_root . '/';
		if ( ! str_starts_with( $path, $prefix ) ) {
			return null;
		}
		$relative = substr( $path, strlen( $prefix ) );
		if ( '' === $relative || str_contains( $relative, "\0" ) ) {
			return null;
		}
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		return $relative;
	}

	/** Walk only existing path components below the pinned root. */
	private static function walk_local_components( string $canonical_root, string $relative, bool $must_exist ): ?array {
		$current  = str_ends_with( $canonical_root, '/' ) ? rtrim( $canonical_root, '/' ) : $canonical_root;
		$segments = explode( '/', $relative );
		$last     = count( $segments ) - 1;
		foreach ( $segments as $index => $segment ) {
			$current .= '/' . $segment;
			$issue    = self::local_component_integrity_issue( $current, $index === $last );
			if ( null !== $issue ) {
				return ! $must_exist && 'publication_target_missing' === $issue['code'] ? null : $issue;
			}
		}
		return null;
	}

	/** Inspect one existing component without following a final symbolic link. */
	private static function local_component_integrity_issue( string $component, bool $is_final ): ?array {
		$stat = self::local_stat( $component );
		if ( false === $stat ) {
			// A failed lookup below an inaccessible directory is not evidence of absence.
			if ( false === self::local_stat( dirname( $component ) . '/.' ) || false !== realpath( $component ) ) {
				return self::integrity_issue( 'publication_metadata_unavailable', __( 'Local publication metadata could not be inspected safely.', 'cybermaps' ) );
			}
			return self::integrity_issue( 'publication_target_missing', __( 'The local publication target is missing.', 'cybermaps' ) );
		}
		return self::local_component_type_issue( self::local_component_type( $stat ), $is_final );
	}

	/** Enforce directory components and a regular final file. */
	private static function local_component_type_issue( int $type, bool $is_final ): ?array {
		if ( self::LOCAL_TYPE_SYMLINK === $type ) {
			return self::integrity_issue( 'publication_path_symlink', __( 'A symbolic link was found in the local publication path and was not followed.', 'cybermaps' ) );
		}
		if ( ! $is_final && self::LOCAL_TYPE_DIR !== $type ) {
			return self::integrity_issue( 'publication_target_not_directory', __( 'A local publication path component is not a directory.', 'cybermaps' ) );
		}
		if ( $is_final && self::LOCAL_TYPE_REGULAR !== $type ) {
			return self::integrity_issue( 'publication_target_not_regular', __( 'The local publication target is not a regular file.', 'cybermaps' ) );
		}
		return null;
	}

	/** Re-resolve the immediate parent at the sink and prove textual containment. */
	private static function parent_containment_issue( string $path, string $canonical_root ): ?array {
		$parent = dirname( self::normalize_local_path( $path ) );
		$issue  = self::local_component_integrity_issue( $parent, false );
		if ( null !== $issue ) {
			return $issue;
		}
		clearstatcache( true, $parent );
		$resolved = realpath( $parent );
		if ( false === $resolved ) {
			return self::integrity_issue( 'publication_metadata_unavailable', __( 'The local publication parent could not be resolved safely.', 'cybermaps' ) );
		}
		$resolved = self::normalize_local_path( $resolved );
		$prefix   = str_ends_with( $canonical_root, '/' ) ? $canonical_root : $canonical_root . '/';
		if ( $resolved !== $parent || ( $resolved !== $canonical_root && ! str_starts_with( $resolved, $prefix ) ) ) {
			return self::integrity_issue( 'publication_path_escape', __( 'The local publication parent escapes its pinned canonical root.', 'cybermaps' ) );
		}
		return null;
	}

	/** Avoid an lstat warning on absence while still inspecting dangling links. */
	private static function local_stat( string $path ): array|false {
		clearstatcache( true, $path );
		if ( false === realpath( $path ) && ! is_link( $path ) ) {
			return false;
		}
		return lstat( $path );
	}

	/** Return the portable file-type bits from an lstat() result. */
	private static function local_component_type( array $stat ): int {
		return (int) ( $stat['mode'] ?? 0 ) & self::LOCAL_TYPE_MASK;
	}

	/** Refuse a temporary directory exposed below any known public root. */
	private static function outside_public_roots( string $root, string $public_root ): bool {
		$paths = array( ABSPATH, $public_root, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '', (string) getenv( 'DOCUMENT_ROOT' ) );
		foreach ( array_filter( $paths ) as $path ) {
			$public = realpath( $path );
			if ( false === $public || str_starts_with( $root . '/', trailingslashit( self::normalize_local_path( $public ) ) ) ) {
				return false;
			}
		}
		return true;
	}
}
