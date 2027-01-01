<?php
declare(strict_types=1);

final class BrandingAndSupportTest extends AISS_TestCase {

	public function test_support_page_renders_200_without_login_and_reflects_settings(): void {
		wp_set_current_user( 0 );
		WpTestEnv::$blog_name = 'AI 漫游记';
		update_option(
			AISS_Settings::OPTION,
			array(
				'preview_host'   => 'sites.liulinke.com',
				'preview_scheme' => 'https',
				'support_email'  => 'support@example.com',
				'max_zip_mb'     => 25,
				'max_unzip_mb'   => 120,
				'max_files'      => 600,
			)
		);

		$res = AISS_Branding::support_response( '/support' );
		$this->assertIsArray( $res );
		$this->assertSame( 200, $res['status'] );
		$this->assertSame( 'text/html; charset=utf-8', $res['headers']['Content-Type'] ?? null );
		$this->assertStringContainsString( 'AI 漫游记', (string) $res['body'] );
		$this->assertStringContainsString( 'https://sites.liulinke.com', (string) $res['body'] );
		$this->assertStringContainsString( '≤ 25 MB', (string) $res['body'] );
		$this->assertStringContainsString( '≤ 120 MB', (string) $res['body'] );
		$this->assertStringContainsString( '≤ 600 个', (string) $res['body'] );
		$this->assertStringContainsString( 'assets/brand-icon.svg', (string) $res['body'] );
		$this->assertStringContainsString( 'mailto:support@example.com', (string) $res['body'] );
		$this->assertStringNotContainsString( 'Creator Guide', (string) $res['body'] );

		// Home JSON payload also exposes support_email and support_url.
		$home_json = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/home.json' ) );
		$decoded   = json_decode( (string) $home_json['body'], true );
		$this->assertSame( 'support@example.com', $decoded['support_email'] ?? null );
		$this->assertStringEndsWith( '/support', (string) ( $decoded['support_url'] ?? '' ) );

		// Trailing slash also works; unrelated paths return null.
		$slash = AISS_Branding::support_response( '/support/' );
		$this->assertSame( 200, $slash['status'] );
		$this->assertNull( AISS_Branding::support_response( '/other-page' ) );
	}

	public function test_unified_svg_favicon_served_on_both_main_and_preview_hosts(): void {
		$main_fav = AISS_Branding::support_response( '/favicon.ico' );
		$this->assertIsArray( $main_fav );
		$this->assertSame( 200, $main_fav['status'] );
		$this->assertSame( 'image/svg+xml', $main_fav['headers']['Content-Type'] ?? null );
		$this->assertStringContainsString( '<svg', (string) $main_fav['body'] );

		$preview_svg = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/_aiss/favicon.svg' ) );
		$preview_ico = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/favicon.ico' ) );
		$this->assertSame( 200, $preview_svg['status'] );
		$this->assertSame( 200, $preview_ico['status'] );
		$this->assertSame( $main_fav['body'], $preview_svg['body'] );
		$this->assertSame( $main_fav['body'], $preview_ico['body'] );

		// Home and profile templates reference /_aiss/favicon.svg.
		$home = AISS_Router::dispatch( array( 'method' => 'GET', 'uri' => '/' ) );
		$this->assertStringContainsString( 'href="/_aiss/favicon.svg"', (string) $home['body'] );
	}

	public function test_terms_page_renders_200_and_login_requires_checkbox(): void {
		wp_set_current_user( 0 );
		WpTestEnv::$blog_name = 'AI 漫游记';
		update_option( AISS_Settings::OPTION, array( 'support_email' => 'support@example.com' ) );

		$res = AISS_Branding::support_response( '/terms' );
		$this->assertIsArray( $res );
		$this->assertSame( 200, $res['status'] );
		$this->assertSame( 'text/html; charset=utf-8', $res['headers']['Content-Type'] ?? null );
		$this->assertStringContainsString( '创作者协议', (string) $res['body'] );
		$this->assertStringContainsString( '中华人民共和国', (string) $res['body'] );
		$this->assertStringContainsString( 'support@example.com', (string) $res['body'] );

		$user = new WP_User( 1, 'admin', 'admin' );

		// Interactive login POST without checkbox is blocked server-side.
		$_POST = array( 'log' => 'admin', 'pwd' => 'secret', 'wp-submit' => '登录' );
		$blocked = AISS_Branding::enforce_login_terms_acceptance( $user, 'admin', 'secret' );
		$this->assertInstanceOf( WP_Error::class, $blocked );
		$this->assertSame( 'aiss_terms_required', $blocked->get_error_code() );

		// Checking aiss_accept_terms=1 allows login to proceed.
		$_POST['aiss_accept_terms'] = '1';
		$allowed = AISS_Branding::enforce_login_terms_acceptance( $user, 'admin', 'secret' );
		$this->assertSame( $user, $allowed );

		// Once a user has accepted the current terms version, subsequent logins succeed without re-checking.
		$registered = WpTestEnv::create_user( array( 'user_login' => 'already_accepted' ) );
		AISS_Governance::record_terms_acceptance( $registered->ID, '127.0.0.1' );
		$_POST = array( 'log' => 'already_accepted', 'pwd' => 'secret', 'wp-submit' => '登录' );
		$returning = AISS_Branding::enforce_login_terms_acceptance( $registered, 'already_accepted', 'secret' );
		$this->assertSame( $registered, $returning );

		// Non-form auth (e.g. REST API Application Password) is unaffected.
		$_POST = array();
		$non_form = AISS_Branding::enforce_login_terms_acceptance( $user, 'admin', 'app-pass' );
		$this->assertSame( $user, $non_form );
	}

	public function test_media_library_isolation_and_post_state_dedup(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login' => 'media_author',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);
		$admin = WpTestEnv::create_user(
			array(
				'user_login' => 'media_admin',
				'caps'       => array( 'manage_options' => true ),
			)
		);

		// Creator media modal query is restricted to own user ID.
		wp_set_current_user( $creator->ID );
		$q_creator = AISS_Admin::restrict_media_ajax( array( 'post_type' => 'attachment' ) );
		$this->assertSame( $creator->ID, $q_creator['author'] ?? null );

		// Admin media modal query is NOT restricted.
		wp_set_current_user( $admin->ID );
		$q_admin = AISS_Admin::restrict_media_ajax( array( 'post_type' => 'attachment' ) );
		$this->assertArrayNotHasKey( 'author', $q_admin );

		// Native "private" post state is stripped on ai_static_site posts.
		$site = WpTestEnv::create_site( array( 'post_author' => $creator->ID, 'slug' => 'priv-s', 'post_status' => 'private' ) );
		$states = AISS_Admin::filter_post_states( array( 'private' => '私密' ), $site );
		$this->assertArrayNotHasKey( 'private', $states );
	}

	public function test_admin_bulk_messages_notices_and_slug_validation_hints(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login' => 'notice_author',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);
		wp_set_current_user( $creator->ID );
		WpTestEnv::$current_screen = (object) array(
			'id'        => AISS_POST_TYPE,
			'post_type' => AISS_POST_TYPE,
		);

		// Bulk trash / restore notices use "站点" wording rather than "文章".
		$bulk = AISS_Admin::bulk_messages(
			array(),
			array( 'updated' => 2, 'locked' => 1, 'deleted' => 3, 'trashed' => 1, 'untrashed' => 2 )
		);
		$this->assertSame( '已将 1 个站点移至回收站。', $bulk[ AISS_POST_TYPE ]['trashed'] );
		$this->assertSame( '已从回收站恢复 2 个站点。', $bulk[ AISS_POST_TYPE ]['untrashed'] );

		// Upload failure suppresses duplicate green "站点已保存。" banner and prints neutral info notice.
		$_GET['message'] = '1';
		set_transient( 'aiss_notices_' . $creator->ID, array( array( 'error', '上传失败：缺少 index.html（原有文件未改动）' ) ), 120 );
		ob_start();
		AISS_Admin::notices();
		$err_html = (string) ob_get_clean();
		$this->assertStringContainsString( '上传失败：缺少 index.html', $err_html );
		$this->assertStringContainsString( '基本信息已保存，但文件部署未变更。', $err_html );
		$err_msgs = AISS_Admin::messages( array() );
		$this->assertSame( '', $err_msgs[ AISS_POST_TYPE ][1] );

		// Deploy success suppresses duplicate green "站点已保存。" banner.
		set_transient( 'aiss_notices_' . $creator->ID, array( array( 'success', '部署成功：2 个文件，共 1 KB。' ) ), 120 );
		ob_start();
		AISS_Admin::notices();
		$ok_html = (string) ob_get_clean();
		$this->assertStringContainsString( '部署成功：2 个文件，共 1 KB。', $ok_html );
		$ok_msgs = AISS_Admin::messages( array() );
		$this->assertSame( '', $ok_msgs[ AISS_POST_TYPE ][1] );

		// Regular save without upload/deploy notice keeps "站点已保存。".
		ob_start();
		AISS_Admin::notices();
		ob_end_clean();
		$plain_msgs = AISS_Admin::messages( array() );
		$this->assertSame( '站点已保存。', $plain_msgs[ AISS_POST_TYPE ][1] );
		unset( $_GET['message'] );

		// box_main renders explicit title/pattern and inline hint element for slug validation.
		$site = WpTestEnv::create_site( array( 'post_author' => $creator->ID, 'slug' => 'demo-slug' ) );
		ob_start();
		AISS_Admin::box_main( $site );
		$form_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'pattern="[a-z0-9][a-z0-9-]{0,62}"', $form_html );
		$this->assertStringContainsString( 'title="仅支持小写字母、数字和短横线，且需以字母或数字开头"', $form_html );
		$this->assertStringContainsString( 'id="aiss_slug_hint"', $form_html );

		// admin_css enforces mobile ordering so 站点设置与文件 appears before 保存与可见性 and avoids mid-word URL breaks.
		ob_start();
		AISS_Admin::admin_css();
		$css_html = (string) ob_get_clean();
		$this->assertStringContainsString( '#postbox-container-2{order:2', $css_html );
		$this->assertStringContainsString( '#postbox-container-1{order:3', $css_html );
		$this->assertStringContainsString( 'white-space:nowrap;overflow-x:auto', $css_html );
	}

	public function test_admin_guide_requires_admin_login(): void {
		// Guest is redirected to wp-login.php.
		wp_set_current_user( 0 );
		$guest = AISS_Branding::support_response( '/admin_guide' );
		$this->assertIsArray( $guest );
		$this->assertSame( 302, $guest['status'] );
		$this->assertStringContainsString( 'wp-login.php', (string) ( $guest['headers']['Location'] ?? '' ) );

		// Logged-in non-admin creator gets 403.
		$creator = WpTestEnv::create_user(
			array(
				'user_login' => 'creator_g',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);
		wp_set_current_user( $creator->ID );
		$forbidden = AISS_Branding::support_response( '/admin_guide' );
		$this->assertSame( 403, $forbidden['status'] );

		// Logged-in administrator gets 200 handbook HTML.
		$admin = WpTestEnv::create_user(
			array(
				'user_login' => 'admin_g',
				'caps'       => array( 'manage_options' => true ),
			)
		);
		wp_set_current_user( $admin->ID );
		$ok = AISS_Branding::support_response( '/admin_guide' );
		$this->assertSame( 200, $ok['status'] );
		$this->assertStringContainsString( '管理员运维手册', (string) $ok['body'] );
		$this->assertStringContainsString( 'private, no-store', (string) ( $ok['headers']['Cache-Control'] ?? '' ) );
	}
}
