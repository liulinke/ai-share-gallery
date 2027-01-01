<?php
declare(strict_types=1);

final class ProfilePageTest extends AISS_TestCase {

	public function test_profile_json_returns_creator_meta_paginated_public_sites_and_404_for_invalid_user(): void {
		$alice = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'display_name'  => 'Alice Writer',
				'role'          => 'author',
			)
		);
		update_user_meta( $alice->ID, 'description', 'Independent AI web creator.' );
		update_user_meta( $alice->ID, AISS_Home::USER_META_COVER_URL, 'https://cdn.example.com/alice-banner.jpg' );

		WpTestEnv::create_site(
			array(
				'post_author'   => $alice->ID,
				'post_status'   => 'publish',
				'post_title'    => 'First Site',
				'post_excerpt'  => 'First desc',
				'slug'          => 'first',
				'post_modified' => '2026-12-01 10:00:00',
			),
			array( 'index.html' => '<h1>1</h1>' )
		);
		WpTestEnv::create_site(
			array(
				'post_author'   => $alice->ID,
				'post_status'   => 'publish',
				'post_title'    => 'Second Site',
				'post_excerpt'  => 'Second desc',
				'slug'          => 'second',
				'post_modified' => '2026-12-05 10:00:00',
			),
			array( 'index.html' => '<h1>2</h1>' )
		);
		// Private site and site without uploaded files must not appear in public profile JSON.
		WpTestEnv::create_site(
			array(
				'post_author'   => $alice->ID,
				'post_status'   => 'private',
				'post_title'    => 'Secret Site',
				'slug'          => 'secret',
				'post_modified' => '2026-12-10 10:00:00',
			),
			array( 'index.html' => '<h1>secret</h1>' )
		);
		WpTestEnv::create_site(
			array(
				'post_author'   => $alice->ID,
				'post_status'   => 'publish',
				'post_title'    => 'No Files Yet',
				'slug'          => 'no-files',
				'post_modified' => '2026-12-12 10:00:00',
			)
		);

		$res = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/profile/alice.json?page=1&per_page=1' ) );
		$this->assertSame( 200, $res['status'] );
		$this->assertSame( 'application/json; charset=utf-8', $res['headers']['Content-Type'] ?? null );

		$p1 = json_decode( (string) $res['body'], true );
		$this->assertSame( '/', $p1['home_url'] );
		$this->assertSame( '/_aiss/profile/alice.json', $p1['api_url'] );
		$this->assertSame( 2, $p1['total_sites'] );
		$this->assertTrue( $p1['has_more'] );
		$this->assertSame( 'Alice Writer', $p1['creator']['name'] );
		$this->assertSame( 'Independent AI web creator.', $p1['creator']['bio'] );
		$this->assertSame( 'https://cdn.example.com/alice-banner.jpg', $p1['creator']['cover_url'] );
		$this->assertSame( array( 'Second Site' ), array_column( $p1['sites'], 'title' ) );

		$p2 = json_decode( (string) AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/profile/alice.json?page=2&per_page=1' ) )['body'], true );
		$this->assertFalse( $p2['has_more'] );
		$this->assertSame( array( 'First Site' ), array_column( $p2['sites'], 'title' ) );

		// Unknown creator -> 404.
		$missing = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/profile/nobody.json' ) );
		$this->assertSame( 404, $missing['status'] );
	}

	public function test_profile_two_tier_template_precedence_and_xss_safe_injection(): void {
		$alice = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'display_name'  => 'Alice </script><script>alert(1)</script>',
				'role'          => 'author',
			)
		);
		WpTestEnv::create_site(
			array(
				'post_author' => $alice->ID,
				'post_status' => 'publish',
				'post_title'  => 'Demo Page',
				'slug'        => 'demo',
			),
			array( 'index.html' => '<h1>ok</h1>' )
		);

		// 1. Default follows home preset (editorial-dark).
		$dark = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/alice/' ) );
		$this->assertSame( 200, $dark['status'] );
		$this->assertStringContainsString( '--bg: #101010;', (string) $dark['body'] );
		$this->assertStringContainsString( 'id="aiss-profile-data"', (string) $dark['body'] );
		$this->assertStringNotContainsString( 'Alice </script><script>', (string) $dark['body'] );

		// 2. Switching home preset to paper-magazine automatically updates profile when profile_template_preset='follow_home'.
		update_option(
			AISS_Settings::OPTION,
			array(
				'home_template_preset'        => 'paper-magazine',
				'profile_template_preset'     => 'follow_home',
				'profile_allow_creator_theme' => 1,
			)
		);
		$followed = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/alice/' ) );
		$this->assertStringContainsString( '--paper: #f6f2ea;', (string) $followed['body'] );

		// 3. Admin sets custom HTML template; creator chooses editorial-dark with allow_creator_theme=1 -> creator skin wins.
		update_option(
			AISS_Settings::OPTION,
			array(
				'profile_allow_creator_theme' => 1,
				'profile_template_mode'       => 'custom',
				'profile_template_custom'     => '<!doctype html><html><body><div id="admin-custom-profile">Custom Profile</div></body></html>',
			)
		);
		update_user_meta( $alice->ID, AISS_Profile::USER_META_THEME, 'editorial-dark' );
		$creator_wins = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/alice/' ) );
		$this->assertStringContainsString( '--bg: #101010;', (string) $creator_wins['body'] );
		$this->assertStringNotContainsString( 'admin-custom-profile', (string) $creator_wins['body'] );

		// 4. Admin locks creator theme (profile_allow_creator_theme=0) -> admin custom template wins.
		update_option(
			AISS_Settings::OPTION,
			array(
				'profile_allow_creator_theme' => 0,
				'profile_template_mode'       => 'custom',
				'profile_template_custom'     => '<!doctype html><html><body><div id="admin-custom-profile">Custom Profile</div></body></html>',
			)
		);
		$admin_locked = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/alice/' ) );
		$this->assertStringContainsString( 'admin-custom-profile', (string) $admin_locked['body'] );
		$this->assertStringContainsString( '<script type="application/json" id="aiss-profile-data">', (string) $admin_locked['body'] );

		// 5. Sanitize reset restores preset mode and clears custom template.
		$sanitized = AISS_Settings::sanitize(
			array(
				'profile_allow_creator_theme' => '0',
				'profile_template_mode'       => 'custom',
				'profile_template_preset'     => 'editorial-dark',
				'profile_template_custom'     => '<html>x</html>',
				'profile_template_reset'      => '1',
			)
		);
		$this->assertSame( 0, $sanitized['profile_allow_creator_theme'] );
		$this->assertSame( 'preset', $sanitized['profile_template_mode'] );
		$this->assertSame( '', $sanitized['profile_template_custom'] );
	}

	public function test_kses_encoded_html_entities_decode_cleanly_in_profile_home_and_rest_payloads(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'suyu_atelier',
				'user_nicename' => 'suyu_atelier',
				'display_name'  => 'A &amp; B Studio',
				'role'          => 'author',
			)
		);
		update_user_meta( $creator->ID, 'description', 'UI &amp; UX &lt;Lab&gt;' );

		$site = WpTestEnv::create_site(
			array(
				'post_author'  => $creator->ID,
				'post_status'  => 'publish',
				'post_title'   => '口播时长尺 &amp; 侧栏专注工作台',
				'post_excerpt' => '中岛过道 &lt;800mm 实时红绿告警',
				'slug'         => 'script-timing-focus-studio',
			),
			array( 'index.html' => '<h1>ok</h1>' )
		);

		// Profile JSON returns decoded plain text without literal &amp; or &lt;.
		$profile_json = json_decode( (string) AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/profile/suyu_atelier.json' ) )['body'], true );
		$this->assertSame( 'A & B Studio', $profile_json['creator']['name'] );
		$this->assertSame( 'UI & UX <Lab>', $profile_json['creator']['bio'] );
		$this->assertSame( '口播时长尺 & 侧栏专注工作台', $profile_json['sites'][0]['title'] );
		$this->assertSame( '中岛过道 <800mm 实时红绿告警', $profile_json['sites'][0]['description'] );

		// Profile HTML keeps JSON payload XSS-safe via hex escapes rather than raw &amp; or <Lab>.
		$profile_html = (string) AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/suyu_atelier/' ) )['body'];
		$this->assertStringNotContainsString( '&amp;', $profile_html );
		$this->assertStringContainsString( '\u0026', $profile_html );
		$this->assertStringContainsString( '\u003C800mm', $profile_html );

		// Home JSON & search_keywords decode entities too.
		$home_json = json_decode( (string) AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/home.json' ) )['body'], true );
		$this->assertSame( 'A & B Studio', $home_json['creators'][0]['name'] );
		$this->assertSame( '口播时长尺 & 侧栏专注工作台', $home_json['creators'][0]['sites'][0]['title'] );
		$this->assertSame( '中岛过道 <800mm 实时红绿告警', $home_json['creators'][0]['sites'][0]['excerpt'] );
		$this->assertStringContainsString( '口播时长尺 & 侧栏专注工作台', $home_json['creators'][0]['search_keywords'] );

		// REST API payload also decodes entities.
		$rest = AISS_REST::format_site( $site );
		$this->assertSame( '口播时长尺 & 侧栏专注工作台', $rest['title'] );
		$this->assertSame( '中岛过道 <800mm 实时红绿告警', $rest['excerpt'] );
	}
}
