<?php
defined( 'ABSPATH' ) || exit;

/**
 * Brand identity (custom login logo, unified favicon) and public /support creator guide
 * on the main WordPress host.
 */
class AISS_Branding {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_support' ), 0 );
		add_action( 'login_head', array( __CLASS__, 'render_login_branding' ) );
		add_filter( 'login_headerurl', array( __CLASS__, 'login_header_url' ) );
		add_filter( 'login_headertext', array( __CLASS__, 'login_header_text' ) );
		add_filter( 'login_title', array( __CLASS__, 'login_page_title' ), 10, 2 );
		add_filter( 'login_display_language_dropdown', array( __CLASS__, 'return_false' ) );
		add_filter( 'login_site_html_link', array( __CLASS__, 'return_empty_string' ) );
		add_action( 'login_footer', array( __CLASS__, 'render_login_support_link' ) );
		add_action( 'login_form', array( __CLASS__, 'render_login_terms_checkbox' ) );
		add_filter( 'authenticate', array( __CLASS__, 'enforce_login_terms_acceptance' ), 30, 3 );
		add_filter( 'login_redirect', array( 'AISS_Admin', 'creator_login_redirect' ), 10, 3 );
		add_filter( 'auth_cookie_expiration', array( __CLASS__, 'extend_auth_cookie_expiration' ), 10, 3 );
		add_action( 'admin_head', array( __CLASS__, 'render_favicon_link' ) );
		add_action( 'wp_head', array( __CLASS__, 'render_favicon_link' ) );
	}

	/**
	 * Raw SVG markup of the brand icon / favicon.
	 *
	 * @return string
	 */
	public static function icon_svg() {
		$file = AISS_DIR . 'assets/brand-icon.svg';
		if ( is_file( $file ) && is_readable( $file ) ) {
			$svg = file_get_contents( $file ); // phpcs:ignore
			if ( false !== $svg ) {
				return $svg;
			}
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="#14151a"/><circle cx="32" cy="32" r="14" fill="#fbbf24"/></svg>';
	}

	/**
	 * Public URL of the brand icon on the main WordPress host.
	 *
	 * @return string
	 */
	public static function main_icon_url() {
		return AISS_URL . 'assets/brand-icon.svg';
	}

	/**
	 * Public brand landing page served at / on the main WordPress host.
	 *
	 * @return array<string, mixed>
	 */
	public static function landing_response() {
		$landing = array(
			'site_name'     => (string) get_bloginfo( 'name' ),
			'site_subtitle' => trim( (string) get_bloginfo( 'description' ) ),
			'preview_url'   => AISS_Settings::preview_base_url(),
			'login_url'     => function_exists( 'wp_login_url' ) ? (string) wp_login_url() : (string) home_url( '/wp-login.php' ),
			'register_url'  => (string) home_url( '/register' ),
			'support_url'   => (string) home_url( '/support' ),
			'terms_url'     => (string) home_url( '/terms' ),
			'icon_url'      => self::main_icon_url(),
			'support_email' => AISS_Settings::support_email(),
			'icp_number'    => AISS_Settings::icp_number(),
		);

		ob_start();
		include AISS_DIR . 'templates/landing.php';
		$body = (string) ob_get_clean();

		return array(
			'status'    => 200,
			'headers'   => array(
				'Content-Type'           => 'text/html; charset=utf-8',
				'X-Content-Type-Options' => 'nosniff',
				'Cache-Control'          => 'public, max-age=300',
			),
			'cookies'   => array(),
			'body'      => $body,
			'file'      => null,
			'head_only' => false,
		);
	}

	/**
	 * Pure response seam for GET /support (or /support/) on the main WordPress host.
	 *
	 * @param string $uri
	 * @param string $method
	 * @return array<string, mixed>|null
	 */
	public static function support_response( $uri, $method = 'GET' ) {
		$path = trim( (string) wp_parse_url( (string) $uri, PHP_URL_PATH ), '/' );
		if ( 'favicon.ico' === strtolower( $path ) ) {
			return array(
				'status'    => 200,
				'headers'   => array(
					'Content-Type'           => 'image/svg+xml',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'public, max-age=86400',
				),
				'cookies'   => array(),
				'body'      => self::icon_svg(),
				'file'      => null,
				'head_only' => 'HEAD' === strtoupper( (string) $method ),
			);
		}
		if ( 'terms' === strtolower( $path ) ) {
			$method = strtoupper( (string) $method );
			if ( 'GET' !== $method && 'HEAD' !== $method ) {
				return array(
					'status'    => 405,
					'headers'   => array(
						'Content-Type' => 'text/plain; charset=utf-8',
						'Allow'        => 'GET, HEAD',
					),
					'cookies'   => array(),
					'body'      => 'Method Not Allowed',
					'file'      => null,
					'head_only' => false,
				);
			}

			$terms = array(
				'site_name'     => (string) get_bloginfo( 'name' ),
				'login_url'     => function_exists( 'wp_login_url' ) ? (string) wp_login_url() : (string) home_url( '/wp-login.php' ),
				'support_url'   => (string) home_url( '/support' ),
				'preview_url'   => AISS_Settings::preview_base_url(),
				'icon_url'      => self::main_icon_url(),
				'support_email' => AISS_Settings::support_email(),
				'icp_number'    => AISS_Settings::icp_number(),
			);

			ob_start();
			include AISS_DIR . 'templates/terms.php';
			$body = (string) ob_get_clean();

			return array(
				'status'    => 200,
				'headers'   => array(
					'Content-Type'           => 'text/html; charset=utf-8',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'public, max-age=300',
				),
				'cookies'   => array(),
				'body'      => $body,
				'file'      => null,
				'head_only' => 'HEAD' === $method,
			);
		}
		if ( 'register' === strtolower( $path ) ) {
			$method = strtoupper( (string) $method );
			if ( ! in_array( $method, array( 'GET', 'HEAD', 'POST' ), true ) ) {
				return array(
					'status'    => 405,
					'headers'   => array(
						'Content-Type' => 'text/plain; charset=utf-8',
						'Allow'        => 'GET, HEAD, POST',
					),
					'cookies'   => array(),
					'body'      => 'Method Not Allowed',
					'file'      => null,
					'head_only' => false,
				);
			}

			$error         = '';
			$success       = '';
			$apply_error   = '';
			$apply_success = '';
			$apply_email   = '';
			$apply_note    = '';
			$values        = array(
				'invite_code'  => isset( $_GET['code'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['code'] ) ) : '', // phpcs:ignore
				'username'     => '',
				'display_name' => '',
				'email'        => '',
			);

			if ( 'POST' === $method ) {
				$form_mode = isset( $_POST['aiss_form_mode'] ) ? sanitize_key( (string) wp_unslash( $_POST['aiss_form_mode'] ) ) : 'register'; // phpcs:ignore
				if ( 'apply_invite' === $form_mode ) {
					$apply_email = isset( $_POST['apply_email'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['apply_email'] ) ) : ''; // phpcs:ignore
					$apply_note  = isset( $_POST['apply_note'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['apply_note'] ) ) : ''; // phpcs:ignore
					$app_res     = AISS_Governance::submit_invite_request(
						array(
							'email' => $apply_email,
							'note'  => $apply_note,
						)
					);
					if ( is_wp_error( $app_res ) ) {
						$apply_error = $app_res->get_error_message();
					} else {
						$apply_success = '已收到你的申请！我们将在一周内把邀请码发送到 ' . $app_res['email'] . '，请注意查收。';
						$apply_email   = '';
						$apply_note    = '';
					}
				} else {
					$values = array(
						'invite_code'  => isset( $_POST['invite_code'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['invite_code'] ) ) : '', // phpcs:ignore
						'username'     => isset( $_POST['username'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['username'] ) ) : '', // phpcs:ignore
						'display_name' => isset( $_POST['display_name'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['display_name'] ) ) : '', // phpcs:ignore
						'email'        => isset( $_POST['email'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['email'] ) ) : '', // phpcs:ignore
					);
					$reg_res = AISS_Governance::register_creator(
						array(
							'invite_code'  => $values['invite_code'],
							'username'     => $values['username'],
							'display_name' => $values['display_name'],
							'email'        => $values['email'],
							'password'     => isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '', // phpcs:ignore
							'accept_terms' => isset( $_POST['accept_terms'] ) ? (string) $_POST['accept_terms'] : '', // phpcs:ignore
						)
					);
					if ( is_wp_error( $reg_res ) ) {
						$error = $reg_res->get_error_message();
					} else {
						$new_uid = (int) $reg_res['user_id'];
						if ( function_exists( 'wp_set_auth_cookie' ) ) {
							wp_set_current_user( $new_uid );
							wp_set_auth_cookie( $new_uid, true );
							$new_user = get_userdata( $new_uid );
							if ( $new_user instanceof WP_User ) {
								do_action( 'wp_login', $new_user->user_login, $new_user );
							}
							return array(
								'status'    => 302,
								'headers'   => array(
									'Location'      => (string) admin_url( 'edit.php?post_type=' . AISS_POST_TYPE ),
									'Cache-Control' => 'private, no-store',
								),
								'cookies'   => array(),
								'body'      => '',
								'file'      => null,
								'head_only' => false,
							);
						}
						$success = '账号「' . $reg_res['username'] . '」已创建成功！现在可以直接登录创作后台发布作品。';
					}
				}
			}

			$reg = array(
				'site_name'     => (string) get_bloginfo( 'name' ),
				'login_url'     => function_exists( 'wp_login_url' ) ? (string) wp_login_url() : (string) home_url( '/wp-login.php' ),
				'support_url'   => (string) home_url( '/support' ),
				'terms_url'     => (string) home_url( '/terms' ),
				'icon_url'      => self::main_icon_url(),
				'support_email' => AISS_Settings::support_email(),
				'icp_number'    => AISS_Settings::icp_number(),
				'error'         => $error,
				'success'       => $success,
				'apply_error'   => $apply_error,
				'apply_success' => $apply_success,
				'apply_email'   => $apply_email,
				'apply_note'    => $apply_note,
				'values'        => $values,
			);

			ob_start();
			include AISS_DIR . 'templates/register.php';
			$body = (string) ob_get_clean();

			return array(
				'status'    => 200,
				'headers'   => array(
					'Content-Type'           => 'text/html; charset=utf-8',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'no-store',
				),
				'cookies'   => array(),
				'body'      => $body,
				'file'      => null,
				'head_only' => 'HEAD' === $method,
			);
		}
		if ( 'admin_guide' === strtolower( $path ) ) {
			$method = strtoupper( (string) $method );
			if ( 'GET' !== $method && 'HEAD' !== $method ) {
				return array(
					'status'    => 405,
					'headers'   => array(
						'Content-Type' => 'text/plain; charset=utf-8',
						'Allow'        => 'GET, HEAD',
					),
					'cookies'   => array(),
					'body'      => 'Method Not Allowed',
					'file'      => null,
					'head_only' => false,
				);
			}
			if ( ! is_user_logged_in() ) {
				$target = home_url( '/admin_guide' );
				$login  = function_exists( 'wp_login_url' ) ? wp_login_url( $target ) : home_url( '/wp-login.php?redirect_to=' . rawurlencode( $target ) );
				return array(
					'status'    => 302,
					'headers'   => array(
						'Location'      => (string) $login,
						'Cache-Control' => 'private, no-store',
					),
					'cookies'   => array(),
					'body'      => '',
					'file'      => null,
					'head_only' => false,
				);
			}
			if ( ! current_user_can( 'manage_options' ) ) {
				return array(
					'status'    => 403,
					'headers'   => array(
						'Content-Type'           => 'text/plain; charset=utf-8',
						'X-Content-Type-Options' => 'nosniff',
						'Cache-Control'          => 'private, no-store',
						'X-Robots-Tag'           => 'noindex, nofollow',
					),
					'cookies'   => array(),
					'body'      => '仅限站点管理员访问。',
					'file'      => null,
					'head_only' => 'HEAD' === $method,
				);
			}

			$invites    = AISS_Governance::all_invites();
			$inv_active = 0;
			$inv_used   = 0;
			foreach ( $invites as $inv ) {
				$u = (int) ( $inv['used'] ?? 0 );
				if ( $u >= 1 ) {
					++$inv_used;
				} elseif ( empty( $inv['revoked'] ) ) {
					++$inv_active;
				}
			}

			$guide = array(
				'site_name'           => (string) get_bloginfo( 'name' ),
				'icon_url'            => self::main_icon_url(),
				'preview_url'         => AISS_Settings::preview_base_url(),
				'settings_url'        => (string) admin_url( 'options-general.php?page=ai-static-sites' ),
				'invites_url'         => (string) admin_url( 'edit.php?post_type=' . AISS_POST_TYPE . '&page=aiss-invites' ),
				'sites_url'           => (string) admin_url( 'edit.php?post_type=' . AISS_POST_TYPE ),
				'users_url'           => (string) admin_url( 'users.php' ),
				'support_url'         => (string) home_url( '/support' ),
				'terms_url'           => (string) home_url( '/terms' ),
				'register_url'        => (string) home_url( '/register' ),
				'support_email'       => AISS_Settings::support_email(),
				'icp_number'          => AISS_Settings::icp_number(),
				'smtp_enabled'        => (bool) AISS_Settings::get( 'smtp_enabled' ),
				'smtp_host'           => (string) AISS_Settings::get( 'smtp_host' ),
				'max_zip_mb'          => (int) AISS_Settings::get( 'max_zip_mb' ),
				'max_unzip_mb'        => (int) AISS_Settings::get( 'max_unzip_mb' ),
				'max_files'           => (int) AISS_Settings::get( 'max_files' ),
				'max_sites_per_user'  => (int) AISS_Settings::get( 'max_sites_per_user' ),
				'max_user_storage_mb' => (int) AISS_Settings::get( 'max_user_storage_mb' ),
				'invites_active'      => $inv_active,
				'invites_used'        => $inv_used,
			);

			ob_start();
			include AISS_DIR . 'templates/admin-guide.php';
			$body = (string) ob_get_clean();

			return array(
				'status'    => 200,
				'headers'   => array(
					'Content-Type'           => 'text/html; charset=utf-8',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'private, no-store',
					'X-Robots-Tag'           => 'noindex, nofollow',
				),
				'cookies'   => array(),
				'body'      => $body,
				'file'      => null,
				'head_only' => 'HEAD' === $method,
			);
		}
		if ( 'support' !== strtolower( $path ) ) {
			return null;
		}
		$method = strtoupper( (string) $method );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return array(
				'status'    => 405,
				'headers'   => array(
					'Content-Type' => 'text/plain; charset=utf-8',
					'Allow'        => 'GET, HEAD',
				),
				'cookies'   => array(),
				'body'      => 'Method Not Allowed',
				'file'      => null,
				'head_only' => false,
			);
		}

		$support = array(
			'site_name'   => (string) get_bloginfo( 'name' ),
			'admin_url'   => (string) admin_url(),
			'login_url'   => function_exists( 'wp_login_url' ) ? (string) wp_login_url() : (string) home_url( '/wp-login.php' ),
			'preview_url'   => AISS_Settings::preview_base_url(),
			'icon_url'      => self::main_icon_url(),
			'support_email' => AISS_Settings::support_email(),
			'icp_number'    => AISS_Settings::icp_number(),
			'max_zip_mb'    => (int) AISS_Settings::get( 'max_zip_mb' ),
			'max_unzip_mb' => (int) AISS_Settings::get( 'max_unzip_mb' ),
			'max_files'   => (int) AISS_Settings::get( 'max_files' ),
		);

		ob_start();
		include AISS_DIR . 'templates/support.php';
		$body = (string) ob_get_clean();

		return array(
			'status'    => 200,
			'headers'   => array(
				'Content-Type'           => 'text/html; charset=utf-8',
				'X-Content-Type-Options' => 'nosniff',
				'Cache-Control'          => 'public, max-age=300',
			),
			'cookies'   => array(),
			'body'      => $body,
			'file'      => null,
			'head_only' => 'HEAD' === $method,
		);
	}

	/**
	 * Serve /support on the main WordPress host without requiring login.
	 */
	public static function maybe_render_support() {
		if ( AISS_Router::is_preview_request() || is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET'; // phpcs:ignore
		$res    = self::support_response( $uri, $method );
		if ( null !== $res ) {
			AISS_Router::emit_public_response( $res );
			exit;
		}
	}

	public static function render_favicon_link() {
		echo '<link rel="icon" type="image/svg+xml" href="' . esc_url( self::main_icon_url() ) . '">' . "\n";
	}

	public static function login_header_url() {
		$preview = AISS_Settings::preview_base_url();
		return '' !== $preview ? $preview : home_url( '/' );
	}

	public static function login_header_text() {
		return (string) get_bloginfo( 'name' );
	}

	public static function login_page_title( $login_title, $title ) { // phpcs:ignore
		$name = (string) get_bloginfo( 'name' );
		return '' !== trim( (string) $title ) ? ( $title . ' · ' . $name ) : $name;
	}

	public static function return_false() {
		return false;
	}

	public static function return_empty_string() {
		return '';
	}

	public static function render_login_branding() {
		$icon = esc_url( self::main_icon_url() );
		self::render_favicon_link();
		?>
		<style>
			body.login { background: #f6f3ec; }
			body.login h1 a {
				background-image: url("<?php echo $icon; ?>");
				background-size: 76px 76px;
				width: 76px;
				height: 76px;
				margin-bottom: 18px;
				border-radius: 18px;
				box-shadow: 0 8px 24px rgba(15, 16, 20, 0.14);
			}
			body.login form {
				border-radius: 12px;
				border-color: #e4ddd0;
				box-shadow: 0 4px 18px rgba(15, 16, 20, 0.05);
			}
			body.login .button-primary {
				background: #171614;
				border-color: #171614;
			}
			body.login .button-primary:hover,
			body.login .button-primary:focus {
				background: #c2410c;
				border-color: #c2410c;
			}
			body.login .button-primary:disabled,
			body.login .button-primary[disabled] {
				background: #a8a29e !important;
				border-color: #a8a29e !important;
				color: #f5f5f4 !important;
				cursor: not-allowed;
				opacity: 0.85;
			}
			.aiss-login-terms {
				margin: 12px 0 14px !important;
				padding: 10px 12px;
				background: #faf6ee;
				border: 1px solid #e4ddd0;
				border-radius: 8px;
				font-size: 13px;
				line-height: 1.5;
				color: #4a463f;
			}
			.aiss-login-terms label {
				display: flex;
				align-items: flex-start;
				gap: 8px;
				cursor: pointer;
				font-size: 13px;
				margin: 0;
			}
			.aiss-login-terms input[type="checkbox"] {
				margin-top: 2px;
				flex: none;
			}
			.aiss-login-terms a {
				color: #c2410c;
				text-decoration: none;
				font-weight: 600;
			}
			.aiss-login-terms a:hover { text-decoration: underline; }
			body.login #backtoblog,
			body.login .language-switcher {
				display: none;
			}
			body.login #nav {
				text-align: center;
				padding: 0;
			}
			.aiss-login-support {
				text-align: center;
				margin: 12px auto 0;
				font-size: 13px;
				color: #6b655c;
				line-height: 1.7;
			}
			.aiss-login-support a {
				color: #c2410c;
				text-decoration: none;
				font-weight: 500;
			}
			.aiss-login-support a:hover { text-decoration: underline; }
		</style>
		<?php
	}

	/**
	 * Keep creator sessions alive longer (7 days default, 30 days with "Remember Me")
	 * to prevent premature wp-login.php?reauth=1 redirects when jumping between wp-admin and preview tabs.
	 */
	public static function extend_auth_cookie_expiration( $length, $user_id, $remember ) { // phpcs:ignore
		$day    = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
		$target = $remember ? 30 * $day : 7 * $day;
		return max( (int) $length, $target );
	}

	public static function render_login_terms_checkbox() {
		$terms_url = home_url( '/terms' );
		$checked   = isset( $_POST['aiss_accept_terms'] ) && '1' === (string) $_POST['aiss_accept_terms']; // phpcs:ignore
		echo '<p class="aiss-login-terms"><label for="aiss_accept_terms">';
		echo '<input type="checkbox" name="aiss_accept_terms" id="aiss_accept_terms" value="1" required' . ( $checked ? ' checked' : '' ) . '>';
		echo '<span>我已阅读并同意 <a href="' . esc_url( $terms_url ) . '" target="_blank" rel="noopener">《创作者协议》</a></span>';
		echo '</label></p>' . "\n";
	}

	/**
	 * Server-side enforcement: require the creator agreement checkbox on interactive wp-login.php submissions.
	 * Does not interfere with REST API Application Passwords or non-form authentication.
	 *
	 * @param WP_User|WP_Error|null $user
	 * @param string                $username
	 * @param string                $password
	 * @return WP_User|WP_Error|null
	 */
	public static function enforce_login_terms_acceptance( $user, $username, $password ) {
		if ( '' === (string) $username && '' === (string) $password ) {
			return $user;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return $user;
		}
		// Only enforce on interactive login form POSTs (which submit `log` or `wp-submit`).
		if ( ! isset( $_POST['log'] ) && ! isset( $_POST['wp-submit'] ) ) { // phpcs:ignore
			return $user;
		}
		// Users who already accepted the current agreement version (e.g. during registration or an earlier login) do not need to re-confirm.
		if ( $user instanceof WP_User && class_exists( 'AISS_Governance' ) ) {
			$rec = AISS_Governance::get_terms_record( $user->ID );
			if ( AISS_Governance::TERMS_VERSION === (string) ( $rec['version'] ?? '' ) ) {
				return $user;
			}
		}
		$accepted = isset( $_POST['aiss_accept_terms'] ) && '1' === (string) $_POST['aiss_accept_terms']; // phpcs:ignore
		if ( ! $accepted ) {
			return new WP_Error( 'aiss_terms_required', '请先阅读并勾选同意《创作者协议》后再登录。' );
		}
		return $user;
	}

	public static function render_login_support_link() {
		$url   = home_url( '/support' );
		$terms = home_url( '/terms' );
		$reg   = home_url( '/register' );
		$email = AISS_Settings::support_email();
		$icp   = AISS_Settings::icp_number();
		echo '<p class="aiss-login-support"><a href="' . esc_url( $reg ) . '">邀请码注册</a> · <a href="' . esc_url( $reg . '#apply-invite' ) . '">申请邀请码</a> · <a href="' . esc_url( $url ) . '">创作者使用指南</a> · <a href="' . esc_url( $terms ) . '">创作者协议</a>';
		echo '<br><span style="color:#8c857b;font-weight:400">当前仅支持受邀 AI 创作者凭邀请码入驻，暂未开放公开注册</span>';
		if ( '' !== $email ) {
			echo '<br>遇到问题请联系 <a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>';
		}
		if ( '' !== $icp ) {
			echo '<br><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener" style="color:#8c857b;font-weight:400">' . esc_html( $icp ) . '</a>';
		}
		echo '</p>' . "\n";
		?>
		<script>
		(function () {
			var box = document.getElementById('aiss_accept_terms');
			var btn = document.getElementById('wp-submit');
			if (!box || !btn) return;
			var ver = <?php echo wp_json_encode( class_exists( 'AISS_Governance' ) ? AISS_Governance::TERMS_VERSION : '1' ); ?>;
			var key = 'aiss_terms_accepted_v';
			try {
				if (!box.checked && window.localStorage && localStorage.getItem(key) === ver) {
					box.checked = true;
				}
			} catch (e) {}
			function sync() {
				btn.disabled = !box.checked;
				try {
					if (window.localStorage) {
						if (box.checked) { localStorage.setItem(key, ver); }
						else { localStorage.removeItem(key); }
					}
				} catch (e) {}
			}
			sync();
			box.addEventListener('change', sync);
			var rem = document.getElementById('rememberme');
			if (rem && !rem.checked) { rem.checked = true; }
		})();
		</script>
		<?php
	}
}
