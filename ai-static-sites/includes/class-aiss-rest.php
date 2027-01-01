<?php
defined( 'ABSPATH' ) || exit;

/**
 * Custom REST API namespace (ai-static-sites/v1) for automated site publishing.
 */
class AISS_REST {

	const REST_NAMESPACE = 'ai-static-sites/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/sites',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'list_sites' ),
					'permission_callback' => array( __CLASS__, 'permission_list_or_create' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'create_site' ),
					'permission_callback' => array( __CLASS__, 'permission_list_or_create' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sites/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'update_site' ),
					'permission_callback' => array( __CLASS__, 'permission_update_site' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( __CLASS__, 'delete_site' ),
					'permission_callback' => array( __CLASS__, 'permission_delete_site' ),
				),
			)
		);
	}

	/* -------------------------- permissions --------------------------- */

	public static function permission_list_or_create() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'aiss_unauthorized', '请先登录。', array( 'status' => 401 ) );
		}
		if ( ! current_user_can( 'edit_ai_static_sites' ) ) {
			return new WP_Error( 'aiss_forbidden', '当前账号没有管理静态站点的权限。', array( 'status' => 403 ) );
		}
		return true;
	}

	public static function permission_update_site( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'aiss_unauthorized', '请先登录。', array( 'status' => 401 ) );
		}
		$post = self::find_site_post( $request->get_param( 'id' ), false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'aiss_forbidden', '无权编辑此站点。', array( 'status' => 403 ) );
		}
		return true;
	}

	public static function permission_delete_site( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'aiss_unauthorized', '请先登录。', array( 'status' => 401 ) );
		}
		$post = self::find_site_post( $request->get_param( 'id' ), true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! current_user_can( 'delete_post', $post->ID ) ) {
			return new WP_Error( 'aiss_forbidden', '无权删除此站点。', array( 'status' => 403 ) );
		}
		return true;
	}

	/* --------------------------- endpoints ---------------------------- */

	public static function list_sites( WP_REST_Request $request ) {
		$per_page_raw = $request->get_param( 'per_page' );
		$per_page     = ( null === $per_page_raw || '' === $per_page_raw ) ? 50 : (int) $per_page_raw;
		$per_page     = max( 1, min( 200, $per_page ) );

		$args = array(
			'post_type'              => AISS_POST_TYPE,
			'post_status'            => array( 'publish', 'private' ),
			'posts_per_page'         => $per_page,
			'orderby'                => 'modified',
			'order'                  => 'DESC',
			'suppress_filters'       => true,
			'update_post_term_cache' => false,
		);

		$is_admin = current_user_can( 'edit_others_ai_static_sites' );
		$mine     = self::to_bool( $request->get_param( 'mine' ) );
		if ( ! $is_admin || $mine ) {
			$args['author'] = get_current_user_id();
		}

		$slug = trim( (string) $request->get_param( 'slug' ) );
		if ( '' !== $slug ) {
			$args['meta_key']   = AISS_Post_Type::META_SLUG; // phpcs:ignore
			$args['meta_value'] = $slug; // phpcs:ignore
		}

		$q     = new WP_Query( $args );
		$sites = array();
		foreach ( $q->posts as $post ) {
			$sites[] = self::format_site( $post );
		}

		$total = isset( $q->found_posts ) ? (int) $q->found_posts : count( $sites );

		return new WP_REST_Response(
			array(
				'sites' => $sites,
				'total' => $total,
			),
			200
		);
	}

	public static function create_site( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		$input = array(
			'package' => ( is_array( $files ) && isset( $files['package'] ) ) ? $files['package'] : null,
		);
		foreach ( array( 'title', 'excerpt', 'visibility', 'slug' ) as $field ) {
			if ( $request->has_param( $field ) ) {
				$input[ $field ] = $request->get_param( $field );
			}
		}

		$options = array(
			'on_conflict'           => $request->has_param( 'on_conflict' ) ? (string) $request->get_param( 'on_conflict' ) : 'error',
			'require_package'       => true,
			'require_uploaded_file' => false,
		);

		$result = AISS_Publisher::create( get_current_user_id(), $input, $options );
		if ( is_wp_error( $result ) ) {
			return self::format_error( $result );
		}

		return new WP_REST_Response(
			self::format_site( $result['post'], $result['skipped'] ),
			$result['created'] ? 201 : 200
		);
	}

	public static function update_site( WP_REST_Request $request ) {
		$post = self::find_site_post( $request->get_param( 'id' ), false );
		if ( is_wp_error( $post ) ) {
			return $post;
		}

		$input = array();
		foreach ( array( 'visibility', 'title', 'excerpt', 'slug' ) as $field ) {
			if ( $request->has_param( $field ) ) {
				$input[ $field ] = $request->get_param( $field );
			}
		}

		$files = $request->get_file_params();
		if ( is_array( $files ) && isset( $files['package'] ) ) {
			$input['package'] = $files['package'];
		}

		$result = AISS_Publisher::update( $post, $input, array( 'require_uploaded_file' => false ) );
		if ( is_wp_error( $result ) ) {
			return self::format_error( $result );
		}

		return new WP_REST_Response( self::format_site( $result['post'], $result['skipped'] ), 200 );
	}

	public static function delete_site( WP_REST_Request $request ) {
		$post = self::find_site_post( $request->get_param( 'id' ), true );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$id = (int) $post->ID;

		$force = self::to_bool( $request->get_param( 'force' ) );
		if ( $force ) {
			$result = wp_delete_post( $id, true );
			if ( ! $result ) {
				return new WP_Error( 'aiss_delete_failed', '永久删除站点失败。', array( 'status' => 500 ) );
			}
		} elseif ( 'trash' !== $post->post_status ) {
			$result = wp_trash_post( $id );
			if ( ! $result ) {
				return new WP_Error( 'aiss_trash_failed', '移至回收站失败。', array( 'status' => 500 ) );
			}
		}

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'trashed' => ! $force,
				'id'      => $id,
			),
			200
		);
	}

	/* ---------------------------- helpers ----------------------------- */

	/**
	 * Look up an ai_static_site post by ID or return a 404 WP_Error.
	 *
	 * @param int|string $id
	 * @param bool       $allow_trash
	 * @return WP_Post|WP_Error
	 */
	private static function find_site_post( $id, $allow_trash = false ) {
		$post = get_post( absint( $id ) );
		if ( ! $post || AISS_POST_TYPE !== $post->post_type || ( ! $allow_trash && 'trash' === $post->post_status ) ) {
			return new WP_Error( 'aiss_not_found', '站点不存在。', array( 'status' => 404 ) );
		}
		return $post;
	}

	/**
	 * Translate domain WP_Error payloads (e.g. existing_post) into REST error payloads.
	 *
	 * @param WP_Error $error
	 * @return WP_Error
	 */
	private static function format_error( WP_Error $error ) {
		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['existing_post'] ) && $data['existing_post'] instanceof WP_Post ) {
			$existing              = $data['existing_post'];
			unset( $data['existing_post'] );
			$data['existing_site'] = self::format_site( $existing );
			return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
		}
		return $error;
	}

	/**
	 * Build a uniform REST payload for a static site post.
	 *
	 * @param WP_Post  $post
	 * @param string[] $skipped
	 * @return array<string, mixed>
	 */
	public static function format_site( WP_Post $post, array $skipped = array() ) {
		$visibility  = (string) $post->post_status;
		$preview_url = ( 'private' === $visibility && '' !== AISS_Settings::preview_host() )
			? AISS_Token::preview_url( $post )
			: '';

		$deploy = AISS_Post_Type::get_deploy_meta( $post->ID );

		return array(
			'id'             => (int) $post->ID,
			'title'          => AISS_Post_Type::plain_text( $post->post_title ),
			'slug'           => AISS_Post_Type::get_slug( $post->ID ),
			'excerpt'        => AISS_Post_Type::plain_text( $post->post_excerpt ),
			'visibility'     => $visibility,
			'public_url'     => AISS_Post_Type::site_url( $post ),
			'preview_url'    => $preview_url,
			'profile_url'    => AISS_Post_Type::profile_url( (int) $post->post_author ),
			'admin_edit_url' => admin_url( 'post.php?post=' . (int) $post->ID . '&action=edit' ),
			'files'          => $deploy['files'],
			'bytes'          => $deploy['bytes'],
			'deployed_at'    => $deploy['deployed_at'],
			'source'         => $deploy['source'],
			'modified'       => (string) $post->post_modified,
			'skipped'        => array_values( $skipped ),
		);
	}

	private static function to_bool( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (bool) $value;
		}
		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
		}
		return false;
	}
}
