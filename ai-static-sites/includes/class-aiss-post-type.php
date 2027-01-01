<?php
defined( 'ABSPATH' ) || exit;

/**
 * Custom post type, capabilities, slug helpers and URL helpers.
 */
class AISS_Post_Type {

	const META_SLUG      = '_ai_site_slug';
	const META_FILES     = '_ai_site_files';
	const META_BYTES     = '_ai_site_bytes';
	const META_DEPLOYED  = '_ai_site_deployed';
	const META_SOURCE    = '_ai_site_source';
	const META_COVER_URL = '_ai_site_cover_url';
	const META_VIEWS     = '_ai_site_views';

	const BASE_ROLES = array( 'administrator', 'editor', 'author' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 0 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ) );
	}

	public static function register() {
		register_post_type(
			AISS_POST_TYPE,
			array(
				'labels'              => array(
					'name'               => 'AI 静态站点',
					'singular_name'      => 'AI 静态站点',
					'menu_name'          => 'AI 静态站点',
					'add_new'            => '新建站点',
					'add_new_item'       => '新建静态站点',
					'edit_item'          => '编辑静态站点',
					'new_item'           => '新静态站点',
					'view_item'          => '查看站点',
					'search_items'       => '搜索站点',
					'not_found'          => '暂无站点',
					'not_found_in_trash' => '回收站中没有站点',
					'all_items'          => '全部站点',
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => true,
				'show_in_rest'        => false, // Disables Gutenberg.
				'menu_icon'           => 'dashicons-media-code',
				'menu_position'       => 21,
				'supports'            => array( 'title', 'author' ),
				'capability_type'     => array( 'ai_static_site', 'ai_static_sites' ),
				'map_meta_cap'        => true,
				'rewrite'             => false,
				'query_var'           => false,
				'has_archive'         => false,
				'can_export'          => true,
			)
		);
	}

	/** Capabilities for managing one's own sites. */
	public static function own_caps() {
		return array(
			'edit_ai_static_sites',
			'edit_published_ai_static_sites',
			'edit_private_ai_static_sites',
			'publish_ai_static_sites',
			'delete_ai_static_sites',
			'delete_published_ai_static_sites',
			'delete_private_ai_static_sites',
		);
	}

	/** Extra capabilities for administrators (manage everyone's sites). */
	public static function admin_caps() {
		return array(
			'edit_others_ai_static_sites',
			'delete_others_ai_static_sites',
			'read_private_ai_static_sites',
		);
	}

	public static function enabled_roles() {
		$extra = (array) AISS_Settings::get( 'extra_roles' );
		return array_values( array_unique( array_merge( self::BASE_ROLES, $extra ) ) );
	}

	public static function sync_role_caps() {
		$enabled = self::enabled_roles();
		foreach ( wp_roles()->role_objects as $name => $role ) {
			$on = in_array( $name, $enabled, true );
			foreach ( self::own_caps() as $cap ) {
				$on ? $role->add_cap( $cap ) : $role->remove_cap( $cap );
			}
			foreach ( self::admin_caps() as $cap ) {
				( 'administrator' === $name ) ? $role->add_cap( $cap ) : $role->remove_cap( $cap );
			}
		}
	}

	public static function user_can_create( $user ) {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		return $user && $user->has_cap( 'edit_ai_static_sites' );
	}

	public static function on_delete( $post_id ) {
		if ( AISS_POST_TYPE === get_post_type( $post_id ) ) {
			AISS_Storage::delete_site( $post_id );
		}
	}

	/* ---------------------------- slugs ------------------------------- */

	/**
	 * Decode HTML entities introduced by WordPress kses filters when storing
	 * non-admin post titles/excerpts or profile fields, so JSON (.textContent)
	 * and esc_html() outputs show literal characters like "&" and "<".
	 */
	public static function plain_text( $text ) {
		return html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	public static function get_slug( $post_id ) {
		return (string) get_post_meta( $post_id, self::META_SLUG, true );
	}

	public static function get_cover_url( $post_id ) {
		$url = trim( (string) get_post_meta( (int) $post_id, self::META_COVER_URL, true ) );
		return ( '' !== $url && preg_match( '#^https?://#i', $url ) ) ? $url : '';
	}

	public static function get_views( $post_id ) {
		return max( 0, (int) get_post_meta( (int) $post_id, self::META_VIEWS, true ) );
	}

	public static function increment_views( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return 0;
		}
		$next = self::get_views( $post_id ) + 1;
		update_post_meta( $post_id, self::META_VIEWS, $next );
		return $next;
	}

	public static function is_valid_slug( $slug ) {
		return (bool) preg_match( '/^[a-z0-9][a-z0-9-]{0,62}$/', (string) $slug );
	}

	/** Normalise arbitrary text to a slug candidate ('' if nothing usable). */
	public static function normalize_slug( $text ) {
		$s = remove_accents( (string) $text );
		$s = strtolower( $s );
		$s = preg_replace( '/[^a-z0-9-]+/', '-', $s );
		$s = preg_replace( '/-+/', '-', $s );
		$s = trim( $s, '-' );
		return substr( $s, 0, 63 );
	}

	/**
	 * Find a site by author + slug.
	 *
	 * @param string[] $statuses
	 * @return WP_Post|null
	 */
	public static function find( $author_id, $slug, $statuses = array( 'publish', 'private' ), $exclude_id = 0 ) {
		$q = new WP_Query(
			array(
				'post_type'              => AISS_POST_TYPE,
				'post_status'            => $statuses,
				'author'                 => (int) $author_id,
				'posts_per_page'         => 1,
				'post__not_in'           => $exclude_id ? array( (int) $exclude_id ) : array(),
				'meta_key'               => self::META_SLUG, // phpcs:ignore
				'meta_value'             => (string) $slug,  // phpcs:ignore
				'no_found_rows'          => true,
				'suppress_filters'       => true,
				'update_post_term_cache' => false,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
			)
		);
		return $q->posts ? $q->posts[0] : null;
	}

	/** Return $slug or $slug-2, $slug-3 … unique for the author. */
	public static function unique_slug( $author_id, $slug, $exclude_id ) {
		$statuses  = array( 'publish', 'private', 'draft', 'pending', 'future', 'trash' );
		$candidate = $slug;
		$n         = 2;
		while ( self::find( $author_id, $candidate, $statuses, $exclude_id ) ) {
			$suffix    = '-' . $n;
			$candidate = substr( $slug, 0, 63 - strlen( $suffix ) ) . $suffix;
			++$n;
		}
		return $candidate;
	}

	/* ----------------------------- URLs ------------------------------- */

	/**
	 * Record deployment metadata for a static site.
	 *
	 * @param int      $post_id
	 * @param int      $files
	 * @param int      $bytes
	 * @param string   $source
	 * @param int|null $timestamp
	 */
	public static function record_deploy( $post_id, $files, $bytes, $source, $timestamp = null ) {
		update_post_meta( $post_id, self::META_FILES, (int) $files );
		update_post_meta( $post_id, self::META_BYTES, (int) $bytes );
		update_post_meta( $post_id, self::META_DEPLOYED, null === $timestamp ? time() : (int) $timestamp );
		update_post_meta( $post_id, self::META_SOURCE, sanitize_file_name( (string) $source ) );
	}

	/**
	 * Read deployment metadata for a static site.
	 *
	 * @param int $post_id
	 * @return array{files:int,bytes:int,deployed_at:int,source:string}
	 */
	public static function get_deploy_meta( $post_id ) {
		return array(
			'files'       => (int) get_post_meta( $post_id, self::META_FILES, true ),
			'bytes'       => (int) get_post_meta( $post_id, self::META_BYTES, true ),
			'deployed_at' => (int) get_post_meta( $post_id, self::META_DEPLOYED, true ),
			'source'      => (string) get_post_meta( $post_id, self::META_SOURCE, true ),
		);
	}

	public static function profile_url( $user ) {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		$base = AISS_Settings::preview_base_url();
		if ( ! $user || '' === $base ) {
			return '';
		}
		return $base . $user->user_nicename . '/';
	}

	public static function site_url( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return '';
		}
		$profile = self::profile_url( (int) $post->post_author );
		$slug    = self::get_slug( $post->ID );
		if ( '' === $profile || '' === $slug ) {
			return '';
		}
		return $profile . $slug . '/';
	}
}
