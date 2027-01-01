<?php
declare(strict_types=1);

/**
 * Stateful, resettable in-memory WordPress test environment.
 */
final class WpTestEnv {

	/** @var array<string, mixed> */
	public static array $options = array();

	/** @var array<string, mixed> */
	public static array $transients = array();

	/** @var array<int, array{setting:string,code:string,message:string,type:string}> */
	public static array $settings_errors = array();

	/** @var array<int, WP_User> */
	public static array $users = array();

	/** @var array<int, WP_Post> */
	public static array $posts = array();

	/** @var array<int, array<string, array<int, mixed>>> */
	public static array $post_meta = array();

	/** @var array<int, array<string, mixed>> */
	public static array $user_meta = array();

	/** @var array<int, string> */
	public static array $attachments = array();

	/** @var array<string, array<int, array<int, array{callback:callable,accepted_args:int}>>> */
	public static array $hooks = array();

	/** @var array<string, array<string, mixed>> */
	public static array $registered_post_types = array();

	/** @var array<string, array<int, array<string, mixed>>> */
	public static array $rest_routes = array();

	public static ?WP_Roles $roles = null;

	public static int $current_user_id = 0;

	public static bool $is_admin = false;

	public static bool $is_404 = false;

	public static bool $doing_cron = false;

	public static bool $doing_ajax = false;

	public static string $home_url = 'https://main.example.com';

	public static string $blog_name = 'Main Site';

	public static string $blog_description = '';

	public static int $max_upload_size = 67108864; // 64 MB

	public static ?object $current_screen = null;

	/** @var array<string, string> */
	public static array $salts = array();

	public static ?string $upload_basedir = null;

	private static int $next_user_id = 1;

	private static int $next_post_id = 1;

	public static function reset(): void {
		self::cleanup();

		self::$options               = array();
		self::$transients            = array();
		self::$settings_errors       = array();
		self::$users                 = array();
		self::$posts                 = array();
		self::$post_meta             = array();
		self::$user_meta             = array();
		self::$attachments           = array();
		self::$hooks                 = array();
		self::$registered_post_types = array();
		self::$rest_routes           = array();
		self::$current_user_id       = 0;
		self::$is_admin              = false;
		self::$is_404                = false;
		self::$doing_cron            = false;
		self::$doing_ajax            = false;
		self::$home_url              = 'https://main.example.com';
		self::$blog_name             = 'Main Site';
		self::$blog_description      = '';
		self::$max_upload_size       = 67108864;
		self::$current_screen        = null;
		self::$next_user_id          = 1;
		self::$next_post_id          = 1;
		self::$salts                 = array(
			'auth'        => 'test-auth-salt-0123456789abcdef',
			'secure_auth' => 'test-secure-auth-salt-0123456789abcdef',
			'logged_in'   => 'test-logged-in-salt-0123456789abcdef',
			'nonce'       => 'test-nonce-salt-0123456789abcdef',
		);

		self::$roles = new WP_Roles();
		self::$roles->add_role( 'administrator', 'Administrator', array( 'manage_options' => true, 'read' => true ) );
		self::$roles->add_role( 'editor', 'Editor', array( 'read' => true ) );
		self::$roles->add_role( 'author', 'Author', array( 'read' => true ) );
		self::$roles->add_role( 'contributor', 'Contributor', array( 'read' => true ) );
		self::$roles->add_role( 'subscriber', 'Subscriber', array( 'read' => true ) );

		$tmp = rtrim( sys_get_temp_dir(), '/\\' ) . '/aiss-test-' . bin2hex( random_bytes( 8 ) );
		mkdir( $tmp, 0777, true );
		self::$upload_basedir = $tmp;

		if ( class_exists( 'AISS_Post_Type', false ) ) {
			AISS_Post_Type::sync_role_caps();
		}
	}

	public static function cleanup(): void {
		if ( null !== self::$upload_basedir && is_dir( self::$upload_basedir ) ) {
			self::remove_dir( self::$upload_basedir );
		}
		self::$upload_basedir = null;
	}

	public static function upload_basedir(): string {
		if ( null === self::$upload_basedir || ! is_dir( self::$upload_basedir ) ) {
			$tmp = rtrim( sys_get_temp_dir(), '/\\' ) . '/aiss-test-' . bin2hex( random_bytes( 8 ) );
			mkdir( $tmp, 0777, true );
			self::$upload_basedir = $tmp;
		}
		return self::$upload_basedir;
	}

	/**
	 * Create and register a WP_User in memory.
	 *
	 * @param array<string, mixed> $args
	 */
	public static function create_user( array $args = array() ): WP_User {
		$id = isset( $args['ID'] ) ? (int) $args['ID'] : self::$next_user_id++;
		if ( $id >= self::$next_user_id ) {
			self::$next_user_id = $id + 1;
		}
		$login    = isset( $args['user_login'] ) ? (string) $args['user_login'] : 'user' . $id;
		$nicename = isset( $args['user_nicename'] ) ? (string) $args['user_nicename'] : strtolower( $login );
		$display  = isset( $args['display_name'] ) ? (string) $args['display_name'] : $login;
		$email    = isset( $args['user_email'] ) ? (string) $args['user_email'] : $nicename . '@example.com';

		$user                = new WP_User();
		$user->ID            = $id;
		$user->user_login    = $login;
		$user->user_nicename = $nicename;
		$user->display_name  = $display;
		$user->user_email    = $email;

		$role = isset( $args['role'] ) ? (string) $args['role'] : 'author';
		if ( '' !== $role ) {
			$user->set_role( $role );
		}
		if ( ! empty( $args['caps'] ) && is_array( $args['caps'] ) ) {
			foreach ( $args['caps'] as $cap => $grant ) {
				$user->add_cap( (string) $cap, (bool) $grant );
			}
		}

		self::$users[ $id ] = $user;
		return $user;
	}

	/**
	 * Create and register a WP_Post in memory.
	 *
	 * @param array<string, mixed> $args
	 */
	public static function create_post( array $args = array() ): WP_Post {
		$id = isset( $args['ID'] ) ? (int) $args['ID'] : self::$next_post_id++;
		if ( $id >= self::$next_post_id ) {
			self::$next_post_id = $id + 1;
		}
		$now                  = gmdate( 'Y-m-d H:i:s' );
		$post                 = new WP_Post();
		$post->ID             = $id;
		$post->post_author    = isset( $args['post_author'] ) ? (string) $args['post_author'] : '0';
		$post->post_title     = isset( $args['post_title'] ) ? (string) $args['post_title'] : '';
		$post->post_excerpt   = isset( $args['post_excerpt'] ) ? (string) $args['post_excerpt'] : '';
		$post->post_content   = isset( $args['post_content'] ) ? (string) $args['post_content'] : '';
		$post->post_status    = isset( $args['post_status'] ) ? (string) $args['post_status'] : 'publish';
		$post->post_type      = isset( $args['post_type'] ) ? (string) $args['post_type'] : 'post';
		$post->post_name      = isset( $args['post_name'] ) ? (string) $args['post_name'] : '';
		$post->post_password  = isset( $args['post_password'] ) ? (string) $args['post_password'] : '';
		$post->post_date      = isset( $args['post_date'] ) ? (string) $args['post_date'] : $now;
		$post->post_modified  = isset( $args['post_modified'] ) ? (string) $args['post_modified'] : $now;

		self::$posts[ $id ] = $post;

		if ( ! empty( $args['meta_input'] ) && is_array( $args['meta_input'] ) ) {
			foreach ( $args['meta_input'] as $k => $v ) {
				update_post_meta( $id, (string) $k, $v );
			}
		}

		return $post;
	}

	/**
	 * Convenience helper to create an ai_static_site post with slug and optional files.
	 *
	 * @param array<string, mixed>  $args
	 * @param array<string, string> $files Relative path => file contents
	 */
	public static function create_site( array $args = array(), array $files = array() ): WP_Post {
		$slug = isset( $args['slug'] ) ? (string) $args['slug'] : 'demo';
		unset( $args['slug'] );

		$defaults = array(
			'post_type'   => defined( 'AISS_POST_TYPE' ) ? AISS_POST_TYPE : 'ai_static_site',
			'post_status' => 'publish',
			'post_title'  => 'Demo Site',
		);
		$post     = self::create_post( array_merge( $defaults, $args ) );

		if ( '' !== $slug ) {
			update_post_meta( $post->ID, AISS_Post_Type::META_SLUG, $slug );
		}

		if ( $files ) {
			AISS_Storage::ensure_base_dir();
			$site_dir = AISS_Storage::site_dir( $post->ID );
			foreach ( $files as $rel => $content ) {
				$target = $site_dir . '/' . ltrim( $rel, '/' );
				$dir    = dirname( $target );
				if ( ! is_dir( $dir ) ) {
					mkdir( $dir, 0777, true );
				}
				file_put_contents( $target, $content );
			}
		}

		return $post;
	}

	/**
	 * Export serializable state for cross-request persistence in local HTTP tests.
	 *
	 * @return array<string, mixed>
	 */
	public static function export_state(): array {
		$users = array();
		foreach ( self::$users as $user ) {
			$users[] = array(
				'ID'            => $user->ID,
				'user_login'    => $user->user_login,
				'user_nicename' => $user->user_nicename,
				'display_name'  => $user->display_name,
				'user_email'    => $user->user_email,
				'roles'         => array_values( $user->roles ),
				'caps'          => $user->caps,
			);
		}

		$posts = array();
		foreach ( self::$posts as $post ) {
			$posts[] = array(
				'ID'            => $post->ID,
				'post_author'   => $post->post_author,
				'post_title'    => $post->post_title,
				'post_excerpt'  => $post->post_excerpt,
				'post_content'  => $post->post_content,
				'post_status'   => $post->post_status,
				'post_type'     => $post->post_type,
				'post_name'     => $post->post_name,
				'post_password' => $post->post_password,
				'post_date'     => $post->post_date,
				'post_modified' => $post->post_modified,
			);
		}

		return array(
			'home_url'     => self::$home_url,
			'blog_name'    => self::$blog_name,
			'options'      => self::$options,
			'salts'        => self::$salts,
			'next_user_id' => self::$next_user_id,
			'next_post_id' => self::$next_post_id,
			'users'        => $users,
			'posts'        => $posts,
			'post_meta'    => self::$post_meta,
		);
	}

	/**
	 * Restore state previously exported by export_state().
	 *
	 * @param array<string, mixed> $state
	 */
	public static function import_state( array $state ): void {
		if ( isset( $state['home_url'] ) && is_string( $state['home_url'] ) ) {
			self::$home_url = $state['home_url'];
		}
		if ( isset( $state['blog_name'] ) && is_string( $state['blog_name'] ) ) {
			self::$blog_name = $state['blog_name'];
		}
		if ( isset( $state['options'] ) && is_array( $state['options'] ) ) {
			self::$options = $state['options'];
		}
		if ( isset( $state['salts'] ) && is_array( $state['salts'] ) ) {
			self::$salts = $state['salts'];
		}

		self::$users = array();
		if ( isset( $state['users'] ) && is_array( $state['users'] ) ) {
			foreach ( $state['users'] as $u ) {
				if ( ! is_array( $u ) ) {
					continue;
				}
				$user                = new WP_User();
				$user->ID            = (int) ( $u['ID'] ?? 0 );
				$user->user_login    = (string) ( $u['user_login'] ?? '' );
				$user->user_nicename = (string) ( $u['user_nicename'] ?? '' );
				$user->display_name  = (string) ( $u['display_name'] ?? '' );
				$user->user_email    = (string) ( $u['user_email'] ?? '' );
				$user->roles         = isset( $u['roles'] ) && is_array( $u['roles'] ) ? array_values( $u['roles'] ) : array();
				$user->caps          = isset( $u['caps'] ) && is_array( $u['caps'] ) ? $u['caps'] : array();
				if ( $user->ID > 0 ) {
					self::$users[ $user->ID ] = $user;
				}
			}
		}

		self::$posts = array();
		if ( isset( $state['posts'] ) && is_array( $state['posts'] ) ) {
			foreach ( $state['posts'] as $p ) {
				if ( ! is_array( $p ) ) {
					continue;
				}
				$post                = new WP_Post();
				$post->ID            = (int) ( $p['ID'] ?? 0 );
				$post->post_author   = (string) ( $p['post_author'] ?? '0' );
				$post->post_title    = (string) ( $p['post_title'] ?? '' );
				$post->post_excerpt  = (string) ( $p['post_excerpt'] ?? '' );
				$post->post_content  = (string) ( $p['post_content'] ?? '' );
				$post->post_status   = (string) ( $p['post_status'] ?? 'publish' );
				$post->post_type     = (string) ( $p['post_type'] ?? 'post' );
				$post->post_name     = (string) ( $p['post_name'] ?? '' );
				$post->post_password = (string) ( $p['post_password'] ?? '' );
				$post->post_date     = (string) ( $p['post_date'] ?? '' );
				$post->post_modified = (string) ( $p['post_modified'] ?? '' );
				if ( $post->ID > 0 ) {
					self::$posts[ $post->ID ] = $post;
				}
			}
		}

		self::$post_meta = array();
		if ( isset( $state['post_meta'] ) && is_array( $state['post_meta'] ) ) {
			foreach ( $state['post_meta'] as $post_id => $meta_map ) {
				if ( is_array( $meta_map ) ) {
					self::$post_meta[ (int) $post_id ] = $meta_map;
				}
			}
		}

		if ( isset( $state['next_user_id'] ) ) {
			self::$next_user_id = max( 1, (int) $state['next_user_id'] );
		}
		if ( isset( $state['next_post_id'] ) ) {
			self::$next_post_id = max( 1, (int) $state['next_post_id'] );
		}
	}

	/**
	 * Dispatch a WP_REST_Request against registered REST routes, mirroring WP_REST_Server.
	 */
	public static function dispatch_rest( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$method = strtoupper( $request->get_method() );
		$route  = $request->get_route();

		foreach ( self::$rest_routes as $pattern => $handlers ) {
			$regex = '#^' . $pattern . '$#';
			if ( 1 !== preg_match( $regex, $route, $matches ) ) {
				continue;
			}
			$url_params = array();
			foreach ( $matches as $k => $v ) {
				if ( is_string( $k ) ) {
					$url_params[ $k ] = $v;
				}
			}
			$request->set_url_params( $url_params );

			foreach ( $handlers as $handler ) {
				$methods = array_map( 'strtoupper', (array) ( $handler['methods'] ?? array( 'GET' ) ) );
				if ( ! in_array( $method, $methods, true ) ) {
					continue;
				}
				if ( isset( $handler['permission_callback'] ) ) {
					$perm = ( $handler['permission_callback'] )( $request );
					if ( is_wp_error( $perm ) ) {
						return $perm;
					}
					if ( true !== $perm ) {
						return new WP_Error(
							'rest_forbidden',
							'Forbidden',
							array( 'status' => is_user_logged_in() ? 403 : 401 )
						);
					}
				}
				$result = ( $handler['callback'] )( $request );
				return rest_ensure_response( $result );
			}
		}

		return new WP_Error(
			'rest_no_route',
			'No route was found matching the URL and request method.',
			array( 'status' => 404 )
		);
	}

	private static function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			if ( $f->isDir() && ! $f->isLink() ) {
				@rmdir( $f->getPathname() );
			} else {
				@unlink( $f->getPathname() );
			}
		}
		@rmdir( $dir );
	}
}
