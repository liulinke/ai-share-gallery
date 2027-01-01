<?php
declare(strict_types=1);

final class RouterResponseTest extends AISS_TestCase {

	/**
	 * Helper to create a creator and a static site with files, returning [WP_User, WP_Post].
	 *
	 * @param array<string, string> $files
	 * @return array{0: WP_User, 1: WP_Post}
	 */
	private function create_creator_and_site( string $status, array $files, string $slug = 'demo' ): array {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
			)
		);

		$post = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => $status,
				'post_title'  => 'Demo Site',
				'slug'        => $slug,
			),
			$files
		);

		return array( $creator, $post );
	}

	/**
	 * Helper to build a valid preview cookie header map for a private static site.
	 *
	 * @return array<string, string>
	 */
	private function preview_cookies_for( WP_Post $post ): array {
		list( $value ) = AISS_Token::cookie_value( $post );
		return array(
			AISS_Token::cookie_name( $post ) => $value,
		);
	}

	public function test_private_site_php_fallback_omits_validators_and_never_returns_304(): void {
		list( , $post ) = $this->create_creator_and_site(
			'private',
			array(
				'index.html' => '<h1>Private Page</h1>',
			)
		);

		$cookies = $this->preview_cookies_for( $post );

		$first = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/demo/',
				'cookies' => $cookies,
			)
		);

		$this->assertSame( 200, $first['status'] );
		$this->assertSame( 'private, no-store', $first['headers']['Cache-Control'] ?? null );
		$this->assertSame( 'noindex, nofollow', $first['headers']['X-Robots-Tag'] ?? null );
		$this->assertSame( 'nosniff', $first['headers']['X-Content-Type-Options'] ?? null );
		$this->assertArrayNotHasKey( 'ETag', $first['headers'] );
		$this->assertArrayNotHasKey( 'Last-Modified', $first['headers'] );
		$this->assertNotNull( $first['file'] );

		// Even if client sends If-None-Match (matching the would-be ETag) or future If-Modified-Since,
		// private static site responses must NEVER return 304.
		$file          = $first['file'];
		$would_be_etag = '"' . md5( $file . '|' . filesize( $file ) . '|' . filemtime( $file ) ) . '"';

		$with_inm = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/demo/',
				'cookies' => $cookies,
				'headers' => array(
					'If-None-Match' => $would_be_etag,
				),
			)
		);
		$this->assertSame( 200, $with_inm['status'] );
		$this->assertArrayNotHasKey( 'ETag', $with_inm['headers'] );
		$this->assertArrayNotHasKey( 'Last-Modified', $with_inm['headers'] );

		$with_ims = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/demo/',
				'cookies' => $cookies,
				'headers' => array(
					'If-Modified-Since' => gmdate( 'D, d M Y H:i:s', time() + 3600 ) . ' GMT',
				),
			)
		);
		$this->assertSame( 200, $with_ims['status'] );
		$this->assertArrayNotHasKey( 'ETag', $with_ims['headers'] );
		$this->assertArrayNotHasKey( 'Last-Modified', $with_ims['headers'] );
	}

	public function test_public_site_php_fallback_emits_validators_and_returns_304_on_match(): void {
		$this->create_creator_and_site(
			'publish',
			array(
				'index.html' => '<h1>Public Page</h1>',
			)
		);

		$first = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/',
			)
		);

		$this->assertSame( 200, $first['status'] );
		$this->assertSame( 'public, max-age=300', $first['headers']['Cache-Control'] ?? null );
		$this->assertArrayNotHasKey( 'X-Robots-Tag', $first['headers'] );
		$this->assertArrayHasKey( 'ETag', $first['headers'] );
		$this->assertArrayHasKey( 'Last-Modified', $first['headers'] );
		$this->assertNotEmpty( $first['headers']['ETag'] );
		$this->assertNotEmpty( $first['headers']['Last-Modified'] );
		$this->assertNotNull( $first['file'] );

		$etag          = $first['headers']['ETag'];
		$last_modified = $first['headers']['Last-Modified'];

		// Matching If-None-Match → 304 with no body/file.
		$not_modified_etag = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/demo/',
				'headers' => array(
					'If-None-Match' => $etag,
				),
			)
		);
		$this->assertSame( 304, $not_modified_etag['status'] );
		$this->assertNull( $not_modified_etag['file'] );
		$this->assertNull( $not_modified_etag['body'] );
		$this->assertSame( $etag, $not_modified_etag['headers']['ETag'] ?? null );

		// Matching If-Modified-Since → 304 with no body/file.
		$not_modified_ims = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/demo/',
				'headers' => array(
					'If-Modified-Since' => $last_modified,
				),
			)
		);
		$this->assertSame( 304, $not_modified_ims['status'] );
		$this->assertNull( $not_modified_ims['file'] );
		$this->assertNull( $not_modified_ims['body'] );

		// Non-matching If-None-Match → 200 even if If-Modified-Since matches.
		$mismatch = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/demo/',
				'headers' => array(
					'If-None-Match'     => '"different-etag"',
					'If-Modified-Since' => $last_modified,
				),
			)
		);
		$this->assertSame( 200, $mismatch['status'] );
		$this->assertNotNull( $mismatch['file'] );
	}

	public function test_x_accel_redirect_mode_emits_internal_path_and_visibility_headers(): void {
		update_option(
			AISS_Settings::OPTION,
			array(
				'use_x_accel'    => 1,
				'x_accel_prefix' => '/_internal_sites/',
			)
		);

		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
			)
		);

		$public_post = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'publish',
				'slug'        => 'pub',
			),
			array(
				'assets/app main.js' => 'console.log(1);',
			)
		);

		$private_post = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'slug'        => 'priv',
			),
			array(
				'index.html' => '<h1>Secret</h1>',
			)
		);

		$pub_res = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/pub/assets/app%20main.js',
			)
		);

		$this->assertSame( 200, $pub_res['status'] );
		$this->assertSame( '/_internal_sites/' . $public_post->ID . '/assets/app%20main.js', $pub_res['headers']['X-Accel-Redirect'] ?? null );
		$this->assertSame( 'text/javascript; charset=utf-8', $pub_res['headers']['Content-Type'] ?? null );
		$this->assertSame( 'nosniff', $pub_res['headers']['X-Content-Type-Options'] ?? null );
		$this->assertSame( 'public, max-age=300', $pub_res['headers']['Cache-Control'] ?? null );
		$this->assertArrayNotHasKey( 'X-Robots-Tag', $pub_res['headers'] );
		$this->assertNull( $pub_res['file'] );
		$this->assertNull( $pub_res['body'] );

		$priv_res = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/priv/',
				'cookies' => $this->preview_cookies_for( $private_post ),
			)
		);

		$this->assertSame( 200, $priv_res['status'] );
		$this->assertSame( '/_internal_sites/' . $private_post->ID . '/index.html', $priv_res['headers']['X-Accel-Redirect'] ?? null );
		$this->assertSame( 'text/html; charset=utf-8', $priv_res['headers']['Content-Type'] ?? null );
		$this->assertSame( 'nosniff', $priv_res['headers']['X-Content-Type-Options'] ?? null );
		$this->assertSame( 'private, no-store', $priv_res['headers']['Cache-Control'] ?? null );
		$this->assertSame( 'noindex, nofollow', $priv_res['headers']['X-Robots-Tag'] ?? null );
		$this->assertNull( $priv_res['file'] );
		$this->assertNull( $priv_res['body'] );
	}

	public function test_mime_resolution_prefers_builtin_map_then_wp_mime_types_then_octet_stream(): void {
		// Built-in MIME map wins over wp_get_mime_types() (which maps js|mjs to application/javascript).
		$this->assertSame( 'text/javascript; charset=utf-8', AISS_Router::mime_for( 'js' ) );

		// Pipe-separated key in wp_get_mime_types() (jpg|jpeg|jpe => image/jpeg).
		$this->assertSame( 'image/jpeg', AISS_Router::mime_for( 'jpe' ) );
		$this->assertSame( 'image/jpeg', AISS_Router::mime_for( 'JPE' ) );

		// Exact key in wp_get_mime_types() (zip => application/zip).
		$this->assertSame( 'application/zip', AISS_Router::mime_for( 'zip' ) );

		// Unknown or empty extension falls back to application/octet-stream.
		$this->assertSame( 'application/octet-stream', AISS_Router::mime_for( 'ktx2' ) );
		$this->assertSame( 'application/octet-stream', AISS_Router::mime_for( '' ) );

		// End-to-end dispatch check for extra whitelisted extensions with nosniff.
		$this->create_creator_and_site(
			'publish',
			array(
				'photo.jpe'  => 'fake-jpeg-bytes',
				'bundle.zip' => 'PK-fake-zip',
				'tex.ktx2'   => 'fake-ktx2-bytes',
			)
		);

		$jpe = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/photo.jpe',
			)
		);
		$this->assertSame( 200, $jpe['status'] );
		$this->assertSame( 'image/jpeg', $jpe['headers']['Content-Type'] ?? null );
		$this->assertSame( 'nosniff', $jpe['headers']['X-Content-Type-Options'] ?? null );

		$zip = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/bundle.zip',
			)
		);
		$this->assertSame( 200, $zip['status'] );
		$this->assertSame( 'application/zip', $zip['headers']['Content-Type'] ?? null );
		$this->assertSame( 'nosniff', $zip['headers']['X-Content-Type-Options'] ?? null );

		$ktx2 = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/tex.ktx2',
			)
		);
		$this->assertSame( 200, $ktx2['status'] );
		$this->assertSame( 'application/octet-stream', $ktx2['headers']['Content-Type'] ?? null );
		$this->assertSame( 'nosniff', $ktx2['headers']['X-Content-Type-Options'] ?? null );
	}

	public function test_trailing_slash_on_file_returns_404_and_directory_without_slash_redirects_301(): void {
		$this->create_creator_and_site(
			'publish',
			array(
				'app.js'          => 'console.log("ok");',
				'docs/index.html' => '<h1>Docs Index</h1>',
				'docs/guide.html' => '<h1>Guide</h1>',
			)
		);

		// Non-directory file path with trailing slash → 404.
		$file_slash = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/app.js/',
			)
		);
		$this->assertSame( 404, $file_slash['status'] );
		$this->assertNull( $file_slash['file'] );

		// Nested non-directory file path with trailing slash → 404.
		$nested_file_slash = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/docs/guide.html/',
			)
		);
		$this->assertSame( 404, $nested_file_slash['status'] );
		$this->assertNull( $nested_file_slash['file'] );

		// File path without trailing slash → 200.
		$file_ok = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/app.js',
			)
		);
		$this->assertSame( 200, $file_ok['status'] );
		$this->assertNotNull( $file_ok['file'] );

		// Directory path without trailing slash → 301 to directory with trailing slash.
		$dir_no_slash = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/docs',
			)
		);
		$this->assertSame( 301, $dir_no_slash['status'] );
		$this->assertSame( '/alice/demo/docs/', $dir_no_slash['headers']['Location'] ?? null );

		// Directory path without trailing slash preserves query string on 301.
		$dir_no_slash_qs = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/docs?v=1',
			)
		);
		$this->assertSame( 301, $dir_no_slash_qs['status'] );
		$this->assertSame( '/alice/demo/docs/?v=1', $dir_no_slash_qs['headers']['Location'] ?? null );

		// Directory path with trailing slash → 200 serving index.html.
		$dir_ok = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/demo/docs/',
			)
		);
		$this->assertSame( 200, $dir_ok['status'] );
		$this->assertNotNull( $dir_ok['file'] );
		$this->assertSame( '<h1>Docs Index</h1>', file_get_contents( $dir_ok['file'] ) );
	}

	public function test_404_page_links_back_to_directory_and_creator_without_private_existence_leak(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'display_name'  => 'Alice <Lab>',
				'role'          => 'author',
			)
		);
		WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'slug'        => 'secret-work',
			),
			array( 'index.html' => '<h1>Secret</h1>' )
		);

		$unknown_creator = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/nobody/missing/' ) );
		$this->assertSame( 404, $unknown_creator['status'] );
		$this->assertStringContainsString( 'href="/"', (string) $unknown_creator['body'] );
		$this->assertStringContainsString( '返回作品目录', (string) $unknown_creator['body'] );
		$this->assertStringNotContainsString( '的主页', (string) $unknown_creator['body'] );

		$missing_site = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/alice/no-such-site/' ) );
		$private_site = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/alice/secret-work/' ) );
		$this->assertSame( 404, $missing_site['status'] );
		$this->assertSame( 404, $private_site['status'] );
		// Identical response body avoids leaking whether a private slug exists.
		$this->assertSame( $missing_site['body'], $private_site['body'] );
		$this->assertStringContainsString( 'href="/alice/"', (string) $missing_site['body'] );
		$this->assertStringContainsString( '返回 Alice &lt;Lab&gt; 的主页', (string) $missing_site['body'] );
		$this->assertStringContainsString( 'href="/"', (string) $missing_site['body'] );
	}
}
