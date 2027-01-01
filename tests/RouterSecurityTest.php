<?php
declare(strict_types=1);

final class RouterSecurityTest extends AISS_TestCase {

	private function create_creator( string $nicename = 'alice' ): WP_User {
		return WpTestEnv::create_user(
			array(
				'user_login'    => $nicename,
				'user_nicename' => $nicename,
				'role'          => 'author',
			)
		);
	}

	public function test_unauthorized_private_site_with_uppercase_slug_returns_404_without_301(): void {
		$creator = $this->create_creator( 'alice' );
		WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'post_title'  => 'My Private Site',
				'slug'        => 'myprivate',
			),
			array(
				'index.html' => '<!doctype html><html><body>Secret</body></html>',
			)
		);

		$response = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/MyPrivate/',
			)
		);

		$this->assertSame( 404, $response['status'] );
		$this->assertArrayNotHasKey( 'Location', $response['headers'] );
		$this->assertSame( array(), $response['cookies'] );
		$this->assertNull( $response['file'] );
	}

	public function test_unauthorized_private_site_with_invalid_or_expired_preview_token_returns_404_without_302(): void {
		$creator = $this->create_creator( 'alice' );
		$post    = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'post_title'  => 'My Private Site',
				'slug'        => 'myprivate',
			),
			array(
				'index.html' => '<!doctype html><html><body>Secret</body></html>',
			)
		);

		$valid_token   = AISS_Token::link_token( $post );
		$sig           = substr( $valid_token, (int) strpos( $valid_token, '.' ) + 1 );
		$expired_token = ( time() - 60 ) . '.' . $sig;

		$cases = array(
			'/alice/myprivate/?' . AISS_Token::QUERY_ARG . '=invalid-token',
			'/alice/MyPrivate/?' . AISS_Token::QUERY_ARG . '=invalid-token',
			'/alice/myprivate/?' . AISS_Token::QUERY_ARG . '=' . rawurlencode( $expired_token ),
		);

		foreach ( $cases as $uri ) {
			$response = AISS_Router::dispatch(
				array(
					'method' => 'GET',
					'uri'    => $uri,
				)
			);

			$this->assertSame( 404, $response['status'], "Expected 404 for URI: {$uri}" );
			$this->assertArrayNotHasKey( 'Location', $response['headers'], "Unexpected Location header for URI: {$uri}" );
			$this->assertSame( array(), $response['cookies'], "Unexpected cookies for URI: {$uri}" );
			$this->assertNull( $response['file'] );
		}
	}

	public function test_valid_preview_token_for_private_site_sets_cookie_and_redirects_302_to_clean_lowercase_url(): void {
		$creator = $this->create_creator( 'alice' );
		$post    = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'post_title'  => 'My Private Site',
				'slug'        => 'myprivate',
			),
			array(
				'index.html' => '<!doctype html><html><body>Secret</body></html>',
			)
		);

		$token    = AISS_Token::link_token( $post );
		$response = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/MyPrivate/?' . AISS_Token::QUERY_ARG . '=' . rawurlencode( $token ) . '&tab=2',
			)
		);

		$this->assertSame( 302, $response['status'] );
		$this->assertSame( '/alice/myprivate/?tab=2', $response['headers']['Location'] ?? null );
		$this->assertSame( 'no-store', $response['headers']['Cache-Control'] ?? null );
		$this->assertCount( 1, $response['cookies'] );

		$cookie = $response['cookies'][0];
		$this->assertSame( AISS_Token::cookie_name( $post ), $cookie['name'] );
		$this->assertSame( '/alice/myprivate/', $cookie['options']['path'] );
		$this->assertTrue( $cookie['options']['httponly'] );
		$this->assertSame( 'Lax', $cookie['options']['samesite'] );

		// Cookie authorizes subsequent access to the private static site.
		$follow_up = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/myprivate/',
				'cookies' => array(
					$cookie['name'] => $cookie['value'],
				),
			)
		);
		$this->assertSame( 200, $follow_up['status'] );
	}

	public function test_public_site_with_uppercase_slug_redirects_301_to_lowercase_canonical_path(): void {
		$creator = $this->create_creator( 'alice' );
		WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'publish',
				'post_title'  => 'My Public Site',
				'slug'        => 'mypublic',
			),
			array(
				'index.html' => '<!doctype html><html><body>Public</body></html>',
			)
		);

		$response = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/MyPublic/',
			)
		);

		$this->assertSame( 301, $response['status'] );
		$this->assertSame( '/alice/mypublic/', $response['headers']['Location'] ?? null );
		$this->assertSame( array(), $response['cookies'] );
	}

	public function test_path_traversal_encoded_slash_and_null_byte_paths_return_404(): void {
		$creator = $this->create_creator( 'alice' );
		WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'publish',
				'post_title'  => 'My Public Site',
				'slug'        => 'mypublic',
			),
			array(
				'index.html'      => '<!doctype html><html><body>Public</body></html>',
				'sub/page.html'   => '<!doctype html><html><body>Sub</body></html>',
			)
		);

		$malicious_uris = array(
			'/alice/mypublic/../index.html',
			'/alice/mypublic/sub/../../etc/passwd',
			'/alice/mypublic/%2e%2e/index.html',
			'/alice/mypublic/sub%2fpage.html',
			'/alice/mypublic/sub%2Fpage.html',
			'/alice/mypublic/index.html%00.png',
			'/alice/mypublic/%00',
		);

		foreach ( $malicious_uris as $uri ) {
			$response = AISS_Router::dispatch(
				array(
					'method' => 'GET',
					'uri'    => $uri,
				)
			);

			$this->assertSame( 404, $response['status'], "Expected 404 for malicious URI: {$uri}" );
			$this->assertNull( $response['file'], "Expected null file for malicious URI: {$uri}" );
		}
	}
}
