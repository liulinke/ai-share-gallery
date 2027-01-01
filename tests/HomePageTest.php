<?php
declare(strict_types=1);

final class HomePageTest extends AISS_TestCase {

	public function test_home_json_lists_only_creators_with_public_sites_ordered_by_latest_modified(): void {
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'display_name' => 'Alice', 'role' => 'author' ) );
		$bob   = WpTestEnv::create_user( array( 'user_login' => 'bob', 'user_nicename' => 'bob', 'display_name' => 'Bob', 'role' => 'author' ) );
		$priv  = WpTestEnv::create_user( array( 'user_login' => 'privuser', 'user_nicename' => 'privuser', 'display_name' => 'Private Only', 'role' => 'author' ) );
		WpTestEnv::create_user( array( 'user_login' => 'new_tester_0', 'user_nicename' => 'new_tester_0', 'display_name' => 'Empty User', 'role' => 'author' ) );

		// Media library attachment takes precedence over fallback URL.
		WpTestEnv::$attachments[77] = 'https://main.example.com/wp-content/uploads/alice-cover.jpg';
		update_user_meta( $alice->ID, AISS_Home::USER_META_COVER_ID, 77 );
		update_user_meta( $alice->ID, AISS_Home::USER_META_COVER_URL, 'https://cdn.example.com/fallback.jpg' );
		update_user_meta( $bob->ID, AISS_Home::USER_META_COVER_URL, 'https://cdn.example.com/bob-cover.jpg' );

		// Alice has 4 public sites (oldest -> newest); default sites_per_creator is 3.
		WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'publish', 'post_title' => 'Alice 1', 'slug' => 'a1', 'post_modified' => '2026-12-01 10:00:00' ) );
		WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'publish', 'post_title' => 'Alice 2', 'slug' => 'a2', 'post_modified' => '2026-12-02 10:00:00' ) );
		WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'publish', 'post_title' => 'Alice 3', 'slug' => 'a3', 'post_modified' => '2026-12-03 10:00:00' ) );
		WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'publish', 'post_title' => 'Alice 4', 'slug' => 'a4', 'post_modified' => '2026-12-04 10:00:00' ) );
		WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'private', 'post_title' => 'Alice Secret', 'slug' => 'a-secret', 'post_modified' => '2026-12-20 10:00:00' ) );

		// Bob has a newer public site -> should appear before Alice.
		WpTestEnv::create_site( array( 'post_author' => $bob->ID, 'post_status' => 'publish', 'post_title' => 'Bob Latest', 'slug' => 'b1', 'post_modified' => '2026-12-10 10:00:00' ) );

		// Private-only creator must be excluded.
		WpTestEnv::create_site( array( 'post_author' => $priv->ID, 'post_status' => 'private', 'post_title' => 'Hidden', 'slug' => 'hidden', 'post_modified' => '2026-12-25 10:00:00' ) );

		$res = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/home.json' ) );
		$this->assertSame( 200, $res['status'] );
		$this->assertSame( 'application/json; charset=utf-8', $res['headers']['Content-Type'] ?? null );

		$data = json_decode( (string) $res['body'], true );
		$this->assertIsArray( $data );
		$this->assertSame( 2, $data['total_creators'] );
		$this->assertFalse( $data['has_more'] );
		$this->assertCount( 2, $data['creators'] );

		// Bob first, Alice second.
		$this->assertSame( 'bob', $data['creators'][0]['nicename'] );
		$this->assertSame( '/bob/', $data['creators'][0]['profile_url'] );
		$this->assertSame( 'https://cdn.example.com/bob-cover.jpg', $data['creators'][0]['cover_url'] );
		$this->assertSame( 1, $data['creators'][0]['site_count'] );

		$this->assertSame( 'alice', $data['creators'][1]['nicename'] );
		$this->assertSame( 'https://main.example.com/wp-content/uploads/alice-cover.jpg', $data['creators'][1]['cover_url'] );
		$this->assertSame( 4, $data['creators'][1]['site_count'] );
		$this->assertCount( 3, $data['creators'][1]['sites'] );
		$this->assertSame( array( 'Alice 4', 'Alice 3', 'Alice 2' ), array_column( $data['creators'][1]['sites'], 'title' ) );
		$this->assertSame( '/alice/a4/', $data['creators'][1]['sites'][0]['url'] );
		// Older published site beyond top-3 must still be searchable via search_keywords, while private sites are excluded.
		$this->assertStringContainsString( 'Alice 1', (string) $data['creators'][1]['search_keywords'] );
		$this->assertStringContainsString( 'a1', (string) $data['creators'][1]['search_keywords'] );
		$this->assertStringNotContainsString( 'Alice Secret', (string) $data['creators'][1]['search_keywords'] );

		// Pagination: per_page=1 -> page 1 has_more=true, page 2 has_more=false.
		$p1 = json_decode( (string) AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/home.json?page=1&per_page=1' ) )['body'], true );
		$p2 = json_decode( (string) AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/home.json?page=2&per_page=1' ) )['body'], true );
		$this->assertTrue( $p1['has_more'] );
		$this->assertSame( array( 'bob' ), array_column( $p1['creators'], 'nicename' ) );
		$this->assertFalse( $p2['has_more'] );
		$this->assertSame( array( 'alice' ), array_column( $p2['creators'], 'nicename' ) );
	}

	public function test_home_supports_both_builtin_presets_and_custom_template_with_xss_safe_json_injection(): void {
		WpTestEnv::$blog_description = '记录与分享你与 AI 共同创作的作品';
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'display_name' => 'Alice </script><script>alert(1)</script>', 'role' => 'author' ) );
		WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'publish', 'post_title' => 'Safe Title', 'slug' => 'safe' ) );

		// Preset 1: editorial-dark (default).
		$dark = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/' ) );
		$this->assertSame( 200, $dark['status'] );
		$this->assertStringContainsString( '--bg: #101010;', (string) $dark['body'] );
		$this->assertStringContainsString( 'id="aiss-home-data"', (string) $dark['body'] );
		$this->assertStringContainsString( 'id="site-subtitle"', (string) $dark['body'] );
		$this->assertStringContainsString( '记录与分享你与 AI 共同创作的作品', (string) $dark['body'] );
		$this->assertStringContainsString( 'creator.search_keywords', (string) $dark['body'] );
		$this->assertStringContainsString( 'data-keywords', (string) $dark['body'] );
		// Raw </script> must be hex-escaped inside JSON payload.
		$this->assertStringNotContainsString( 'Alice </script><script>', (string) $dark['body'] );

		// Preset 2: paper-magazine.
		update_option(
			AISS_Settings::OPTION,
			array(
				'home_template_mode'   => 'preset',
				'home_template_preset' => 'paper-magazine',
			)
		);
		$paper = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/' ) );
		$this->assertSame( 200, $paper['status'] );
		$this->assertStringContainsString( '--paper: #f6f2ea;', (string) $paper['body'] );
		$this->assertStringContainsString( '<div class="kicker">创作者目录</div>', (string) $paper['body'] );
		$this->assertStringContainsString( 'creator.search_keywords', (string) $paper['body'] );
		$this->assertStringContainsString( 'data-keywords', (string) $paper['body'] );

		// Custom template without placeholder still gets #aiss-home-data injected before </body>.
		update_option(
			AISS_Settings::OPTION,
			array(
				'home_template_mode'   => 'custom',
				'home_template_custom' => '<!doctype html><html><body><div id="custom-ui">My Custom Home</div></body></html>',
			)
		);
		$custom = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/' ) );
		$this->assertSame( 200, $custom['status'] );
		$this->assertStringContainsString( 'My Custom Home', (string) $custom['body'] );
		$this->assertStringContainsString( '<script type="application/json" id="aiss-home-data">', (string) $custom['body'] );

		// Sanitize with home_template_reset=1 restores preset mode and clears custom template.
		$sanitized = AISS_Settings::sanitize(
			array(
				'home_sites_per_creator' => 50,
				'home_template_mode'     => 'custom',
				'home_template_preset'   => 'paper-magazine',
				'home_template_custom'   => '<html>custom</html>',
				'home_template_reset'    => '1',
			)
		);
		$this->assertSame( 10, $sanitized['home_sites_per_creator'] );
		$this->assertSame( 'preset', $sanitized['home_template_mode'] );
		$this->assertSame( 'paper-magazine', $sanitized['home_template_preset'] );
		$this->assertSame( '', $sanitized['home_template_custom'] );
	}

	public function test_local_custom_avatar_overrides_gravatar_in_wp_home_and_profile(): void {
		AISS_Home::init();
		$alice = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'user_email'    => 'alice@example.com',
				'display_name'  => 'Alice',
				'role'          => 'author',
			)
		);
		WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'publish', 'post_title' => 'Demo', 'slug' => 'demo' ) );

		// Without custom avatar, falls back to Gravatar.
		$this->assertStringContainsString( 'secure.gravatar.com', get_avatar_url( $alice->ID ) );

		// Save custom avatar via profile save handler (Media Library attachment takes precedence over URL).
		WpTestEnv::$current_user_id = $alice->ID;
		WpTestEnv::$attachments[88] = 'https://main.example.com/wp-content/uploads/alice-avatar.png';
		$_POST                      = array(
			'aiss_cover_nonce' => wp_create_nonce( AISS_Home::PROFILE_NONCE ),
			'aiss_avatar_id'   => '88',
			'aiss_avatar_url'  => 'https://cdn.example.com/ignored-avatar.png',
			'aiss_cover_id'    => '0',
			'aiss_cover_url'   => '',
		);
		AISS_Home::save_profile_cover_field( $alice->ID );

		$this->assertSame( 'https://main.example.com/wp-content/uploads/alice-avatar.png', AISS_Home::avatar_url( $alice->ID ) );
		$this->assertSame( 'https://main.example.com/wp-content/uploads/alice-avatar.png', get_avatar_url( $alice->ID ) );
		$this->assertSame( 'https://main.example.com/wp-content/uploads/alice-avatar.png', get_avatar_url( $alice ) );
		$this->assertSame( 'https://main.example.com/wp-content/uploads/alice-avatar.png', get_avatar_url( 'alice@example.com' ) );

		$home_data = AISS_Home::build_payload();
		$this->assertSame( 'https://main.example.com/wp-content/uploads/alice-avatar.png', $home_data['creators'][0]['avatar'] );

		$profile_data = AISS_Profile::build_payload( $alice );
		$this->assertSame( 'https://main.example.com/wp-content/uploads/alice-avatar.png', $profile_data['creator']['avatar'] );

		// Clearing avatar restores Gravatar fallback.
		$_POST = array(
			'aiss_cover_nonce' => wp_create_nonce( AISS_Home::PROFILE_NONCE ),
			'aiss_avatar_id'   => '0',
			'aiss_avatar_url'  => '',
			'aiss_cover_id'    => '0',
			'aiss_cover_url'   => '',
		);
		AISS_Home::save_profile_cover_field( $alice->ID );
		$this->assertSame( '', AISS_Home::avatar_url( $alice->ID ) );
		$this->assertStringContainsString( 'secure.gravatar.com', get_avatar_url( $alice->ID ) );
		$_POST = array();
	}
}
