<?php
defined( 'ABSPATH' ) || exit;

/**
 * Handles every request that arrives on the preview host:
 *   /                              → creator directory homepage (template + injected JSON)
 *   /_aiss/home.json               → read-only JSON feed for homepage directory
 *   /_aiss/profile/{user}.json     → read-only JSON feed for a creator's public profile
 *   /{user_nicename}/              → public profile page (template + injected JSON)
 *   /{user_nicename}/{slug}/...    → static site files
 * Nothing is routed on the main WordPress host.
 */
class AISS_Router {

	const MIME = array(
		'html'        => 'text/html; charset=utf-8',
		'htm'         => 'text/html; charset=utf-8',
		'css'         => 'text/css; charset=utf-8',
		'js'          => 'text/javascript; charset=utf-8',
		'mjs'         => 'text/javascript; charset=utf-8',
		'map'         => 'application/json; charset=utf-8',
		'json'        => 'application/json; charset=utf-8',
		'webmanifest' => 'application/manifest+json; charset=utf-8',
		'txt'         => 'text/plain; charset=utf-8',
		'md'          => 'text/markdown; charset=utf-8',
		'xml'         => 'application/xml; charset=utf-8',
		'csv'         => 'text/csv; charset=utf-8',
		'svg'         => 'image/svg+xml',
		'png'         => 'image/png',
		'jpg'         => 'image/jpeg',
		'jpeg'        => 'image/jpeg',
		'gif'         => 'image/gif',
		'webp'        => 'image/webp',
		'avif'        => 'image/avif',
		'ico'         => 'image/x-icon',
		'bmp'         => 'image/bmp',
		'woff'        => 'font/woff',
		'woff2'       => 'font/woff2',
		'ttf'         => 'font/ttf',
		'otf'         => 'font/otf',
		'eot'         => 'application/vnd.ms-fontobject',
		'mp3'         => 'audio/mpeg',
		'wav'         => 'audio/wav',
		'ogg'         => 'audio/ogg',
		'm4a'         => 'audio/mp4',
		'mp4'         => 'video/mp4',
		'webm'        => 'video/webm',
		'wasm'        => 'application/wasm',
		'pdf'         => 'application/pdf',
		'glb'         => 'model/gltf-binary',
		'gltf'        => 'model/gltf+json',
		'bin'         => 'application/octet-stream',
	);

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_handle' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_main_root' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect_main_404' ), 1 );
	}

	public static function is_preview_request() {
		$host = AISS_Settings::preview_host();
		if ( '' === $host || ( defined( 'WP_CLI' ) && WP_CLI ) || is_admin() || wp_doing_cron() || wp_doing_ajax() ) {
			return false;
		}
		$req = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) $_SERVER['HTTP_HOST'] ) : ''; // phpcs:ignore
		$req = preg_replace( '/:\d+$/', '', $req );
		return $req === $host;
	}

	public static function mime_for( $ext ) {
		$ext = strtolower( (string) $ext );
		if ( '' === $ext ) {
			return 'application/octet-stream';
		}
		if ( isset( self::MIME[ $ext ] ) ) {
			return self::MIME[ $ext ];
		}
		if ( function_exists( 'wp_get_mime_types' ) ) {
			$wp_mimes = wp_get_mime_types();
			if ( is_array( $wp_mimes ) ) {
				if ( isset( $wp_mimes[ $ext ] ) ) {
					return (string) $wp_mimes[ $ext ];
				}
				foreach ( $wp_mimes as $exts => $mime ) {
					$parts = explode( '|', strtolower( (string) $exts ) );
					if ( in_array( $ext, $parts, true ) ) {
						return (string) $mime;
					}
				}
			}
		}
		return 'application/octet-stream';
	}

	public static function maybe_handle() {
		if ( ! self::is_preview_request() ) {
			return;
		}
		// The preview host never carries a WordPress session.
		wp_set_current_user( 0 );

		$headers = array();
		if ( isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) { // phpcs:ignore
			$headers['If-None-Match'] = (string) $_SERVER['HTTP_IF_NONE_MATCH']; // phpcs:ignore
		}
		if ( isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) { // phpcs:ignore
			$headers['If-Modified-Since'] = (string) $_SERVER['HTTP_IF_MODIFIED_SINCE']; // phpcs:ignore
		}

		$cookies = array();
		foreach ( $_COOKIE as $k => $v ) { // phpcs:ignore
			if ( is_string( $v ) ) {
				$cookies[ $k ] = wp_unslash( $v );
			}
		}

		$response = self::dispatch(
			array(
				'method'  => isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET', // phpcs:ignore
				'uri'     => isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/', // phpcs:ignore
				'headers' => $headers,
				'cookies' => $cookies,
			)
		);
		self::emit( $response );
		exit;
	}

	/**
	 * Build a 302 redirect response to wp-admin for the bare main-site root path `/`.
	 *
	 * @param string $uri Request URI.
	 * @return array<string, mixed>|null
	 */
	public static function main_root_redirect_response( $uri ) {
		$path  = (string) wp_parse_url( (string) $uri, PHP_URL_PATH );
		$query = (string) wp_parse_url( (string) $uri, PHP_URL_QUERY );
		if ( '' !== trim( $path, '/' ) || '' !== $query ) {
			return null;
		}
		return AISS_Branding::landing_response();
	}

	/**
	 * Redirect the bare main WordPress homepage `/` to wp-admin (which redirects guests to wp-login.php).
	 */
	public static function maybe_redirect_main_root() {
		if ( self::is_preview_request() || is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore
		$res = self::main_root_redirect_response( $uri );
		if ( null !== $res ) {
			self::emit( $res );
			exit;
		}
	}

	/**
	 * On the main WordPress host, if a URL would otherwise 404 and matches a creator's
	 * public profile or public site, 302 redirect it to the isolated preview subdomain.
	 */
	public static function maybe_redirect_main_404() {
		if ( ! is_404() || self::is_preview_request() ) {
			return;
		}
		$base = AISS_Settings::preview_base_url();
		if ( '' === $base ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore
		$path = trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		if ( '' === $path ) {
			return;
		}
		$segs = explode( '/', $path );
		$user = get_user_by( 'slug', strtolower( $segs[0] ) );
		if ( ! $user || ! AISS_Post_Type::user_can_create( $user ) ) {
			return;
		}
		if ( 1 === count( $segs ) ) {
			self::emit( self::redirect_response( $base . $user->user_nicename . '/', 302 ) );
			exit;
		}
		if ( 2 === count( $segs ) ) {
			$slug = strtolower( $segs[1] );
			if ( AISS_Post_Type::is_valid_slug( $slug ) && AISS_Post_Type::find( $user->ID, $slug, array( 'publish' ) ) ) {
				self::emit( self::redirect_response( $base . $user->user_nicename . '/' . $slug . '/', 302 ) );
				exit;
			}
		}
	}

	/**
	 * Pure request-handling seam for preview subdomain requests.
	 *
	 * @param array{
	 *   method?: string,
	 *   uri?: string,
	 *   headers?: array<string, string>,
	 *   cookies?: array<string, string>
	 * } $request
	 * @return array{
	 *   status: int,
	 *   headers: array<string, string>,
	 *   cookies: array<int, array{name:string,value:string,options:array<string,mixed>}>,
	 *   body: ?string,
	 *   file: ?string,
	 *   head_only: bool
	 * }
	 */
	public static function dispatch( array $request ) {
		$method  = isset( $request['method'] ) ? strtoupper( (string) $request['method'] ) : 'GET';
		$uri     = isset( $request['uri'] ) ? (string) $request['uri'] : '/';
		$cookies = isset( $request['cookies'] ) && is_array( $request['cookies'] ) ? $request['cookies'] : array();

		$req_headers = array();
		if ( isset( $request['headers'] ) && is_array( $request['headers'] ) ) {
			foreach ( $request['headers'] as $k => $v ) {
				$req_headers[ strtolower( (string) $k ) ] = (string) $v;
			}
		}

		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return self::plain_response( 405, 'Method Not Allowed', array( 'Allow' => 'GET, HEAD' ) );
		}

		$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		if ( '' === $path ) {
			$path = '/';
		}

		if ( '/' === $path ) {
			parse_str( $query, $home_qs );
			$page     = isset( $home_qs['page'] ) ? (int) $home_qs['page'] : 1;
			$per_page = isset( $home_qs['per_page'] ) ? (int) $home_qs['per_page'] : AISS_Home::DEFAULT_PER_PAGE;
			$payload  = AISS_Home::build_payload( $page, $per_page );
			return array(
				'status'    => 200,
				'headers'   => array(
					'Content-Type'           => 'text/html; charset=utf-8',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'public, max-age=60',
				),
				'cookies'   => array(),
				'body'      => AISS_Home::render_html( $payload ),
				'file'      => null,
				'head_only' => 'HEAD' === $method,
			);
		}
		if ( '/_aiss/home.json' === $path ) {
			parse_str( $query, $home_qs );
			$page     = isset( $home_qs['page'] ) ? (int) $home_qs['page'] : 1;
			$per_page = isset( $home_qs['per_page'] ) ? (int) $home_qs['per_page'] : AISS_Home::DEFAULT_PER_PAGE;
			$payload  = AISS_Home::build_payload( $page, $per_page );
			return array(
				'status'    => 200,
				'headers'   => array(
					'Content-Type'           => 'application/json; charset=utf-8',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'public, max-age=60',
				),
				'cookies'   => array(),
				'body'      => AISS_Home::encode_json( $payload ),
				'file'      => null,
				'head_only' => 'HEAD' === $method,
			);
		}
		if ( preg_match( '#^/_aiss/profile/([^/]+)\.json$#', $path, $pm ) ) {
			$nicename = strtolower( rawurldecode( $pm[1] ) );
			$p_user   = '' !== $nicename ? get_user_by( 'slug', $nicename ) : false;
			if ( ! $p_user || ! AISS_Post_Type::user_can_create( $p_user ) ) {
				return self::not_found_response( 'HEAD' === $method );
			}
			parse_str( $query, $prof_qs );
			$page     = isset( $prof_qs['page'] ) ? (int) $prof_qs['page'] : 1;
			$per_page = isset( $prof_qs['per_page'] ) ? (int) $prof_qs['per_page'] : AISS_Profile::DEFAULT_PER_PAGE;
			$payload  = AISS_Profile::build_payload( $p_user, $page, $per_page );
			return array(
				'status'    => 200,
				'headers'   => array(
					'Content-Type'           => 'application/json; charset=utf-8',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'no-cache, must-revalidate',
				),
				'cookies'   => array(),
				'body'      => AISS_Profile::encode_json( $payload ),
				'file'      => null,
				'head_only' => 'HEAD' === $method,
			);
		}
		if ( '/_aiss/favicon.svg' === $path || '/favicon.ico' === $path ) {
			return array(
				'status'    => 200,
				'headers'   => array(
					'Content-Type'           => 'image/svg+xml',
					'X-Content-Type-Options' => 'nosniff',
					'Cache-Control'          => 'public, max-age=86400',
				),
				'cookies'   => array(),
				'body'      => AISS_Branding::icon_svg(),
				'file'      => null,
				'head_only' => 'HEAD' === $method,
			);
		}
		if ( '/robots.txt' === $path ) {
			return self::plain_response( 200, "User-agent: *\nAllow: /\n", array(), 'HEAD' === $method );
		}

		$trailing = '/' === substr( $path, -1 );
		$segs     = explode( '/', trim( $path, '/' ) );

		// ---- user ----
		$nicename_in = strtolower( $segs[0] );
		$user        = '' !== $nicename_in ? get_user_by( 'slug', $nicename_in ) : false;
		if ( ! $user || ! AISS_Post_Type::user_can_create( $user ) ) {
			return self::not_found_response( 'HEAD' === $method );
		}
		if ( $segs[0] !== $user->user_nicename ) {
			$segs[0] = $user->user_nicename;
			return self::redirect_response( '/' . implode( '/', $segs ) . ( $trailing ? '/' : '' ) . ( '' !== $query ? '?' . $query : '' ), 301 );
		}

		if ( 1 === count( $segs ) ) {
			if ( ! $trailing ) {
				return self::redirect_response( '/' . $user->user_nicename . '/' . ( '' !== $query ? '?' . $query : '' ), 301 );
			}
			return self::profile_response( $user, 'HEAD' === $method, $query );
		}

		// ---- site ----
		$slug = strtolower( $segs[1] );
		if ( ! AISS_Post_Type::is_valid_slug( $slug ) ) {
			return self::not_found_response( 'HEAD' === $method, $user );
		}
		$post = AISS_Post_Type::find( $user->ID, $slug, array( 'publish', 'private' ) );
		if ( ! $post ) {
			return self::not_found_response( 'HEAD' === $method, $user );
		}
		$site_path = '/' . $user->user_nicename . '/' . $slug . '/';
		$is_public = 'publish' === $post->post_status;

		// Authenticate private sites before any canonicalization redirect to avoid existence leaks.
		parse_str( $query, $qs );
		if ( ! $is_public ) {
			if ( isset( $qs[ AISS_Token::QUERY_ARG ] ) ) {
				$token = is_string( $qs[ AISS_Token::QUERY_ARG ] ) ? $qs[ AISS_Token::QUERY_ARG ] : '';
				if ( ! AISS_Token::verify_link_token( $post, $token ) ) {
					return self::not_found_response( 'HEAD' === $method, $user );
				}
				$clean               = self::clean_site_url( $site_path, $segs, $trailing, $qs );
				list( $value, $exp ) = AISS_Token::cookie_value( $post );
				$out_cookies         = array(
					array(
						'name'    => AISS_Token::cookie_name( $post ),
						'value'   => $value,
						'options' => array(
							'expires'  => $exp,
							'path'     => $site_path,
							'secure'   => 'https' === AISS_Settings::get( 'preview_scheme' ),
							'httponly' => true,
							'samesite' => 'Lax',
						),
					),
				);
				return self::redirect_response( $clean, 302, array( 'Cache-Control' => 'no-store' ), $out_cookies );
			}
			if ( ! AISS_Token::verify_cookie( $post, $cookies ) ) {
				return self::not_found_response( 'HEAD' === $method, $user );
			}
		}

		if ( $segs[1] !== $slug ) {
			$segs[1] = $slug;
			return self::redirect_response( '/' . implode( '/', $segs ) . ( $trailing ? '/' : '' ) . ( '' !== $query ? '?' . $query : '' ), 301 );
		}

		if ( $is_public && isset( $qs[ AISS_Token::QUERY_ARG ] ) ) {
			return self::redirect_response( self::clean_site_url( $site_path, $segs, $trailing, $qs ), 302, array( 'Cache-Control' => 'no-store' ) );
		}

		if ( 2 === count( $segs ) && ! $trailing ) {
			return self::redirect_response( $site_path . ( '' !== $query ? '?' . $query : '' ), 301 );
		}

		// ---- file ----
		$rel = array();
		foreach ( array_slice( $segs, 2 ) as $seg ) {
			if ( '' === $seg ) {
				continue;
			}
			$dec = rawurldecode( $seg );
			if ( '' === $dec || '.' === $dec || '..' === $dec || preg_match( '#[/\\\\\x00-\x1f]#', $dec ) ) {
				return self::not_found_response( 'HEAD' === $method, $user );
			}
			$rel[] = $dec;
		}

		$site_dir  = AISS_Storage::site_dir( $post->ID );
		$base_real = realpath( $site_dir );
		if ( false === $base_real ) {
			return self::not_found_response( 'HEAD' === $method, $user );
		}
		$candidate = $base_real . ( $rel ? '/' . implode( '/', $rel ) : '' );
		if ( is_dir( $candidate ) ) {
			if ( ! $trailing && $rel ) {
				return self::redirect_response( $path . '/' . ( '' !== $query ? '?' . $query : '' ), 301 );
			}
			$candidate .= '/index.html';
			$rel[]      = 'index.html';
		} elseif ( $trailing && $rel ) {
			return self::not_found_response( 'HEAD' === $method, $user );
		}
		$real = realpath( $candidate );
		if ( false === $real || 0 !== strpos( $real, $base_real . DIRECTORY_SEPARATOR ) || ! is_file( $real ) ) {
			return self::not_found_response( 'HEAD' === $method, $user );
		}

		return self::serve_response( $post, $real, $rel, $is_public, 'HEAD' === $method, $req_headers );
	}

	/* ------------------------------------------------------------------ */

	private static function serve_response( WP_Post $post, $file, array $rel, $is_public, $head_only, array $req_headers ) {
		if ( $is_public && ! $head_only && array( 'index.html' ) === $rel ) {
			AISS_Post_Type::increment_views( $post->ID );
		}
		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );

		$headers = array(
			'Content-Type'           => self::mime_for( $ext ),
			'X-Content-Type-Options' => 'nosniff',
		);
		if ( $is_public ) {
			$headers['Cache-Control'] = 'public, max-age=300';
		} else {
			$headers['Cache-Control'] = 'private, no-store';
			$headers['X-Robots-Tag']  = 'noindex, nofollow';
		}

		// Optional lightweight Shadow-DOM back-to-creator-profile badge injected only on top-level index.html (<= 2 MB).
		$is_entry_html = array( 'index.html' ) === $rel && in_array( $ext, array( 'html', 'htm' ), true );
		if ( $is_entry_html && (bool) AISS_Settings::get( 'show_site_back_badge' ) ) {
			$size = (int) filesize( $file );
			if ( $size > 0 && $size <= 2 * MB_IN_BYTES ) {
				$raw = @file_get_contents( $file ); // phpcs:ignore
				if ( is_string( $raw ) ) {
					$injected                  = self::inject_back_badge( $raw, $post );
					$headers['Content-Length'] = (string) strlen( $injected );
					return self::response( 200, $headers, $injected, null, (bool) $head_only );
				}
			}
		}

		if ( AISS_Settings::get( 'use_x_accel' ) ) {
			$prefix                      = (string) AISS_Settings::get( 'x_accel_prefix' );
			$parts                       = array_map( 'rawurlencode', $rel );
			$headers['X-Accel-Redirect'] = $prefix . (int) $post->ID . '/' . implode( '/', $parts );
			return self::response( 200, $headers, null, null, (bool) $head_only );
		}

		$size = (int) filesize( $file );
		if ( $is_public ) {
			$mtime                    = (int) filemtime( $file );
			$etag                     = '"' . md5( $file . '|' . $size . '|' . $mtime ) . '"';
			$headers['ETag']          = $etag;
			$headers['Last-Modified'] = gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT';

			$inm = isset( $req_headers['if-none-match'] ) ? trim( (string) $req_headers['if-none-match'] ) : '';
			$ims = isset( $req_headers['if-modified-since'] ) ? strtotime( (string) $req_headers['if-modified-since'] ) : false;
			if ( ( '' !== $inm && $inm === $etag ) || ( '' === $inm && $ims && $ims >= $mtime ) ) {
				return self::response( 304, $headers, null, null, (bool) $head_only );
			}
		}

		$headers['Content-Length'] = (string) $size;
		return self::response( 200, $headers, null, $file, (bool) $head_only );
	}

	/**
	 * Inject a tiny Shadow-DOM floating pill ("← Creator's Profile") into a site's entry HTML.
	 * Skips automatically when embedded inside an iframe; dismissible by the visitor.
	 */
	public static function inject_back_badge( $html, WP_Post $post ) {
		$author = get_userdata( (int) $post->post_author );
		if ( ! $author instanceof WP_User ) {
			return $html;
		}
		$profile_url = '/' . rawurlencode( $author->user_nicename ) . '/';
		$label       = '' !== trim( (string) $author->display_name ) ? (string) $author->display_name : (string) $author->user_nicename;
		$cfg         = wp_json_encode(
			array(
				'href'  => $profile_url,
				'label' => $label,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		$snippet = "\n<script data-aiss-back-badge>(function(){if(window.self!==window.top)return;var c=" . $cfg
			. ";var h=document.createElement('div');h.style.cssText='position:fixed;left:14px;bottom:14px;z-index:2147483000;pointer-events:auto';var s=h.attachShadow?h.attachShadow({mode:'open'}):h;"
			. "s.innerHTML='<style>.p{display:inline-flex;align-items:center;gap:6px;padding:6px 10px 6px 12px;border-radius:999px;background:rgba(20,20,20,.78);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);color:#f6f2ea;font:500 12px/1 -apple-system,BlinkMacSystemFont,\"PingFang SC\",sans-serif;box-shadow:0 4px 16px rgba(0,0,0,.22);border:1px solid rgba(255,255,255,.14);transition:opacity .2s}.p:hover{background:rgba(20,20,20,.94)}.a{color:inherit;text-decoration:none;display:inline-flex;align-items:center;gap:5px;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.x{background:none;border:0;color:rgba(246,242,234,.65);cursor:pointer;padding:0 2px;font-size:14px;line-height:1}.x:hover{color:#fff}</style><div class=\"p\"><a class=\"a\"></a><button type=\"button\" class=\"x\" aria-label=\"关闭\" title=\"收起\">×</button></div>';"
			. "var a=s.querySelector('.a');a.href=c.href;a.textContent='← '+c.label+' 的主页';"
			. "s.querySelector('.x').addEventListener('click',function(){h.remove();});"
			. "(document.body||document.documentElement).appendChild(h);})();</script>";

		if ( preg_match( '#</body>#i', $html ) ) {
			return (string) preg_replace( '#</body>#i', str_replace( array( '\\', '$' ), array( '\\\\', '\\$' ), $snippet ) . "\n</body>", $html, 1 );
		}
		return $html . $snippet;
	}

	private static function profile_response( WP_User $user, $head_only = false, $query = '' ) {
		parse_str( (string) $query, $qs );
		$page     = isset( $qs['page'] ) ? (int) $qs['page'] : 1;
		$per_page = isset( $qs['per_page'] ) ? (int) $qs['per_page'] : AISS_Profile::DEFAULT_PER_PAGE;
		$payload  = AISS_Profile::build_payload( $user, $page, $per_page );

		$headers = array(
			'Content-Type'           => 'text/html; charset=utf-8',
			'X-Content-Type-Options' => 'nosniff',
			'Cache-Control'          => 'no-cache, must-revalidate',
			'Referrer-Policy'        => 'strict-origin-when-cross-origin',
		);

		$body = AISS_Profile::render_html( $user, $payload );

		return self::response( 200, $headers, $body, null, (bool) $head_only );
	}

	private static function clean_site_url( $site_path, array $segs, $trailing, array $qs ) {
		unset( $qs[ AISS_Token::QUERY_ARG ] );
		$clean = $site_path . ( count( $segs ) > 2 ? implode( '/', array_slice( $segs, 2 ) ) . ( $trailing ? '/' : '' ) : '' );
		if ( $qs ) {
			$clean .= '?' . http_build_query( $qs );
		}
		return $clean;
	}

	private static function response( $status, array $headers = array(), $body = null, $file = null, $head_only = false, array $cookies = array() ) {
		return array(
			'status'    => (int) $status,
			'headers'   => $headers,
			'cookies'   => $cookies,
			'body'      => $body,
			'file'      => $file,
			'head_only' => (bool) $head_only,
		);
	}

	private static function not_found_response( $head_only = false, $creator = null ) {
		$actions = '';
		if ( $creator instanceof WP_User ) {
			$profile_url = '/' . rawurlencode( $creator->user_nicename ) . '/';
			$label       = '' !== trim( (string) $creator->display_name ) ? (string) $creator->display_name : (string) $creator->user_nicename;
			$actions    .= '<a class="btn primary" href="' . esc_attr( $profile_url ) . '">返回 ' . esc_html( $label ) . ' 的主页</a>';
		}
		$actions .= '<a class="btn" href="/">返回作品目录</a>';
		$html     = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<title>404 Not Found</title>'
			. '<style>body{margin:0;font:16px/1.6 -apple-system,BlinkMacSystemFont,"PingFang SC",system-ui,sans-serif;display:grid;place-items:center;min-height:90vh;color:#444;background:#fafaf9;padding:24px;box-sizing:border-box}'
			. '.card{text-align:center;max-width:420px}h1{margin:0 0 6px;font-size:42px;color:#111;letter-spacing:-0.02em}p{margin:0 0 22px;color:#666}'
			. '.acts{display:flex;gap:10px;justify-content:center;flex-wrap:wrap}'
			. '.btn{display:inline-block;padding:8px 16px;border-radius:999px;border:1px solid #d4d4d8;color:#27272a;text-decoration:none;font-size:14px;background:#fff}'
			. '.btn:hover{border-color:#71717a}.btn.primary{background:#18181b;border-color:#18181b;color:#fff}.btn.primary:hover{background:#3f3f46;border-color:#3f3f46}</style>'
			. '</head><body><div class="card"><h1>404</h1><p>页面不存在或暂未公开。</p><div class="acts">' . $actions . '</div></div></body></html>';

		return self::plain_response(
			404,
			$html,
			array( 'Content-Type' => 'text/html; charset=utf-8' ),
			$head_only
		);
	}

	private static function plain_response( $status, $body, array $extra_headers = array(), $head_only = false ) {
		$headers = array_merge(
			array(
				'Content-Type'           => 'text/plain; charset=utf-8',
				'X-Content-Type-Options' => 'nosniff',
				'Cache-Control'          => 'no-store',
			),
			$extra_headers
		);
		return self::response( $status, $headers, (string) $body, null, (bool) $head_only );
	}

	private static function redirect_response( $location, $status, array $extra_headers = array(), array $cookies = array() ) {
		$headers = array_merge(
			array(
				'Location'               => (string) $location,
				'X-Content-Type-Options' => 'nosniff',
			),
			$extra_headers
		);
		return self::response( $status, $headers, null, null, false, $cookies );
	}

	public static function emit_public_response( array $response ) {
		self::emit( $response );
	}

	private static function emit( array $response ) {
		self::clean_buffers();
		status_header( (int) $response['status'] );
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		foreach ( $response['cookies'] as $cookie ) {
			setcookie( $cookie['name'], $cookie['value'], $cookie['options'] );
		}
		if ( empty( $response['head_only'] ) ) {
			if ( null !== $response['file'] ) {
				readfile( $response['file'] ); // phpcs:ignore
			} elseif ( null !== $response['body'] ) {
				echo $response['body']; // phpcs:ignore
			}
		}
	}

	private static function clean_buffers() {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		header_remove( 'X-Pingback' );
		header_remove( 'Link' );
	}
}
