<?php
declare(strict_types=1);

final class RouterSmokeTest extends AISS_TestCase {

	public function test_public_static_site_returns_200_with_index_html_and_nosniff(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
			)
		);

		$html = '<!doctype html><html><body><h1>Hello AI Static Site</h1></body></html>';
		WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'publish',
				'post_title'  => 'Landing Page',
				'slug'        => 'landing',
			),
			array(
				'index.html' => $html,
			)
		);

		$response = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/landing/',
			)
		);

		$this->assertSame( 200, $response['status'] );
		$this->assertSame( 'nosniff', $response['headers']['X-Content-Type-Options'] ?? null );
		$this->assertSame( 'text/html; charset=utf-8', $response['headers']['Content-Type'] ?? null );
		$this->assertNotNull( $response['file'] );
		$this->assertSame( $html, file_get_contents( $response['file'] ) );
		$this->assertFalse( $response['head_only'] );
	}

	public function test_non_existent_static_site_returns_404(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
			)
		);

		$missing_site = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/' . $creator->user_nicename . '/does-not-exist/',
			)
		);

		$this->assertSame( 404, $missing_site['status'] );
		$this->assertSame( 'nosniff', $missing_site['headers']['X-Content-Type-Options'] ?? null );
		$this->assertNull( $missing_site['file'] );
		$this->assertStringContainsString( '404', (string) $missing_site['body'] );

		$missing_creator = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/nobody/landing/',
			)
		);

		$this->assertSame( 404, $missing_creator['status'] );
	}

	public function test_root_path_renders_creator_directory_homepage(): void {
		WpTestEnv::$home_url  = 'https://blog.example.com';
		WpTestEnv::$blog_name = 'AI Static Sites Demo';

		$response = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/',
			)
		);

		$this->assertSame( 200, $response['status'] );
		$this->assertSame( 'text/html; charset=utf-8', $response['headers']['Content-Type'] ?? null );
		$this->assertSame( 'nosniff', $response['headers']['X-Content-Type-Options'] ?? null );
		$this->assertIsString( $response['body'] );
		$this->assertStringContainsString( 'id="aiss-home-data"', $response['body'] );
		$this->assertStringContainsString( 'AI Static Sites Demo', $response['body'] );
		$this->assertNull( $response['file'] );
	}

	public function test_private_site_preview_cookie_seam_does_not_mutate_superglobal(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'bob',
				'user_nicename' => 'bob',
				'role'          => 'author',
			)
		);

		$secret_html = '<!doctype html><html><body>Secret Draft</body></html>';
		$post        = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'post_title'  => 'Secret Project',
				'slug'        => 'secret',
			),
			array(
				'index.html' => $secret_html,
			)
		);

		$before_cookie = $_COOKIE;

		// Without cookie → 404.
		$denied = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/bob/secret/',
			)
		);
		$this->assertSame( 404, $denied['status'] );

		// Exchange preview link token → 302 with HttpOnly path-scoped preview cookie.
		$token    = AISS_Token::link_token( $post );
		$exchange = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/bob/secret/?' . AISS_Token::QUERY_ARG . '=' . rawurlencode( $token ),
			)
		);
		$this->assertSame( 302, $exchange['status'] );
		$this->assertSame( '/bob/secret/', $exchange['headers']['Location'] ?? null );
		$this->assertCount( 1, $exchange['cookies'] );

		$cookie = $exchange['cookies'][0];
		$this->assertSame( AISS_Token::cookie_name( $post ), $cookie['name'] );
		$this->assertSame( '/bob/secret/', $cookie['options']['path'] );
		$this->assertTrue( $cookie['options']['httponly'] );

		// Subsequent request with preview cookie → 200 with file, without touching $_COOKIE.
		$allowed = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/bob/secret/',
				'cookies' => array(
					$cookie['name'] => $cookie['value'],
				),
			)
		);
		$this->assertSame( 200, $allowed['status'] );
		$this->assertNotNull( $allowed['file'] );
		$this->assertSame( $secret_html, file_get_contents( $allowed['file'] ) );
		$this->assertSame( $before_cookie, $_COOKIE );
	}

	public function test_main_site_root_renders_brand_landing_and_ignores_subpaths_and_queries(): void {
		WpTestEnv::$blog_name = 'AI 漫游记';
		$root = AISS_Router::main_root_redirect_response( '/' );
		$this->assertIsArray( $root );
		$this->assertSame( 200, $root['status'] );
		$this->assertSame( 'text/html; charset=utf-8', $root['headers']['Content-Type'] ?? null );
		$this->assertStringContainsString( 'AI 漫游记', (string) $root['body'] );
		$this->assertStringContainsString( '/register', (string) $root['body'] );
		$this->assertStringContainsString( '/support', (string) $root['body'] );

		$this->assertNull( AISS_Router::main_root_redirect_response( '/sample-page/' ) );
		$this->assertNull( AISS_Router::main_root_redirect_response( '/?p=123' ) );
	}

	public function test_public_index_hit_increments_views_and_ignores_head_and_assets(): void {
		$author = WpTestEnv::create_user( array( 'user_login' => 'pv_creator' ) );
		$post   = WpTestEnv::create_site(
			array(
				'post_author' => $author->ID,
				'slug'        => 'pv-demo',
				'post_status' => 'publish',
			),
			array(
				'index.html' => '<h1>PV</h1>',
				'app.js'     => 'console.log(1);',
			)
		);
		$this->assertSame( 0, AISS_Post_Type::get_views( $post->ID ) );

		// GET index increments views.
		$r1 = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/pv_creator/pv-demo/' ) );
		$this->assertSame( 200, $r1['status'] );
		$this->assertSame( 1, AISS_Post_Type::get_views( $post->ID ) );

		// HEAD index and GET sub-asset do NOT increment views.
		AISS_Router::dispatch( array( 'method' => 'HEAD', 'uri' => '/pv_creator/pv-demo/' ) );
		AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/pv_creator/pv-demo/app.js' ) );
		$this->assertSame( 1, AISS_Post_Type::get_views( $post->ID ) );
	}

	public function test_optional_site_back_badge_injects_only_when_enabled(): void {
		$author = WpTestEnv::create_user(
			array(
				'user_login'   => 'badge_user',
				'display_name' => '小漫游',
			)
		);
		WpTestEnv::create_site(
			array(
				'post_author' => $author->ID,
				'slug'        => 'badge-demo',
				'post_status' => 'publish',
			),
			array(
				'index.html' => '<!doctype html><html><body><h1>Hi</h1></body></html>',
				'app.js'     => 'console.log(1);',
			)
		);

		// Default disabled: index.html is served untouched via file handle.
		$off = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/badge_user/badge-demo/' ) );
		$this->assertSame( 200, $off['status'] );
		$this->assertNotNull( $off['file'] );
		$this->assertNull( $off['body'] );

		// Enabled: index.html injects Shadow-DOM back badge; sub-assets still untouched.
		update_option( AISS_Settings::OPTION, array( 'show_site_back_badge' => 1 ) );
		$on = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/badge_user/badge-demo/' ) );
		$this->assertSame( 200, $on['status'] );
		$this->assertStringContainsString( 'data-aiss-back-badge', (string) $on['body'] );
		$this->assertStringContainsString( '/badge_user/', (string) $on['body'] );
		$this->assertStringContainsString( '小漫游', (string) $on['body'] );

		$asset = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/badge_user/badge-demo/app.js' ) );
		$this->assertSame( 200, $asset['status'] );
		$this->assertNotNull( $asset['file'] );
		$this->assertNull( $asset['body'] );
	}
}
