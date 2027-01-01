<?php
declare(strict_types=1);

final class RestApiTest extends AISS_TestCase {

	private string $fixtures_dir = '';

	protected function setUp(): void {
		parent::setUp();
		update_option(
			AISS_Settings::OPTION,
			array(
				'preview_host' => 'sites.example.com',
				'max_zip_mb'   => 20,
				'max_unzip_mb' => 50,
				'max_files'    => 500,
			)
		);
		AISS_Post_Type::init();
		do_action( 'init' );
		if ( class_exists( 'AISS_REST', false ) ) {
			AISS_REST::init();
		}
		do_action( 'rest_api_init' );

		$this->fixtures_dir = WpTestEnv::upload_basedir() . '/rest-fixtures';
		mkdir( $this->fixtures_dir, 0777, true );
	}

	/**
	 * Dispatch a request against registered REST routes, mirroring WP_REST_Server.
	 *
	 * @param array<string, mixed>               $params
	 * @param array<string, array<string,mixed>> $files
	 */
	private function dispatch( string $method, string $route, array $params = array(), array $files = array() ): WP_REST_Response|WP_Error {
		$request = new WP_REST_Request( strtoupper( $method ), $route );
		foreach ( $params as $k => $v ) {
			$request->set_param( (string) $k, $v );
		}
		if ( $files ) {
			$request->set_file_params( $files );
		}

		return WpTestEnv::dispatch_rest( $request );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function make_html_upload( string $filename, string $html ): array {
		$path = $this->fixtures_dir . '/' . uniqid( 'up-', true ) . '-' . $filename;
		file_put_contents( $path, $html );
		return array(
			'name'     => $filename,
			'type'     => 'text/html',
			'tmp_name' => $path,
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $path ),
		);
	}

	/**
	 * @param array<string, string> $entries
	 * @return array<string, mixed>
	 */
	private function make_zip_upload( string $filename, array $entries ): array {
		$path = $this->fixtures_dir . '/' . uniqid( 'zip-', true ) . '-' . $filename;
		$zip  = new ZipArchive();
		$ok   = $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$this->assertTrue( $ok );
		foreach ( $entries as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		$zip->close();

		return array(
			'name'     => $filename,
			'type'     => 'application/zip',
			'tmp_name' => $path,
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $path ),
		);
	}

	private function error_status( WP_Error $err ): int {
		$data = $err->get_error_data();
		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/* ===================== Slice 1: CPT + GET /sites ===================== */

	public function test_cpt_keeps_show_in_rest_false_while_custom_namespace_is_registered(): void {
		$this->assertArrayHasKey( AISS_POST_TYPE, WpTestEnv::$registered_post_types );
		$this->assertFalse( WpTestEnv::$registered_post_types[ AISS_POST_TYPE ]['show_in_rest'] );
		$this->assertArrayHasKey( '/ai-static-sites/v1/sites', WpTestEnv::$rest_routes );
		$this->assertArrayHasKey( '/ai-static-sites/v1/sites/(?P<id>\d+)', WpTestEnv::$rest_routes );
	}

	public function test_get_sites_requires_auth_and_capability(): void {
		// Unauthenticated -> 401.
		wp_set_current_user( 0 );
		$res = $this->dispatch( 'GET', '/ai-static-sites/v1/sites' );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 401, $this->error_status( $res ) );

		// Subscriber without edit_ai_static_sites -> 403.
		$sub = WpTestEnv::create_user( array( 'user_login' => 'sub', 'role' => 'subscriber' ) );
		wp_set_current_user( $sub->ID );
		$res = $this->dispatch( 'GET', '/ai-static-sites/v1/sites' );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 403, $this->error_status( $res ) );
	}

	public function test_get_sites_scopes_by_role_and_supports_mine_slug_and_per_page(): void {
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'role' => 'author' ) );
		$bob   = WpTestEnv::create_user( array( 'user_login' => 'bob', 'user_nicename' => 'bob', 'role' => 'author' ) );
		$admin = WpTestEnv::create_user( array( 'user_login' => 'admin', 'user_nicename' => 'admin', 'role' => 'administrator' ) );

		$a1 = WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'publish', 'post_title' => 'Alice Pub', 'slug' => 'alpha' ) );
		$a2 = WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'private', 'post_title' => 'Alice Priv', 'slug' => 'beta' ) );
		WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'trash', 'post_title' => 'Alice Trash', 'slug' => 'trashed' ) );
		$b1 = WpTestEnv::create_site( array( 'post_author' => $bob->ID, 'post_status' => 'publish', 'post_title' => 'Bob Pub', 'slug' => 'alpha' ) );
		$m1 = WpTestEnv::create_site( array( 'post_author' => $admin->ID, 'post_status' => 'private', 'post_title' => 'Admin Site', 'slug' => 'ops' ) );

		// Non-admin sees only own publish & private sites.
		wp_set_current_user( $alice->ID );
		$res = $this->dispatch( 'GET', '/ai-static-sites/v1/sites' );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 2, $data['total'] );
		$ids = array_column( $data['sites'], 'id' );
		sort( $ids );
		$this->assertSame( array( $a1->ID, $a2->ID ), $ids );

		// Uniform site payload check (public vs private preview_url).
		$by_id = array();
		foreach ( $data['sites'] as $row ) {
			$by_id[ $row['id'] ] = $row;
		}
		$this->assertSame( 'publish', $by_id[ $a1->ID ]['visibility'] );
		$this->assertSame( 'https://sites.example.com/alice/alpha/', $by_id[ $a1->ID ]['public_url'] );
		$this->assertSame( '', $by_id[ $a1->ID ]['preview_url'] );
		$this->assertSame( 'https://sites.example.com/alice/', $by_id[ $a1->ID ]['profile_url'] );
		$this->assertSame( 'https://main.example.com/wp-admin/post.php?post=' . $a1->ID . '&action=edit', $by_id[ $a1->ID ]['admin_edit_url'] );
		$this->assertSame( array(), $by_id[ $a1->ID ]['skipped'] );

		$this->assertSame( 'private', $by_id[ $a2->ID ]['visibility'] );
		$this->assertStringStartsWith( 'https://sites.example.com/alice/beta/?aiss_preview=', $by_id[ $a2->ID ]['preview_url'] );

		// Exact slug filter for non-admin.
		$res = $this->dispatch( 'GET', '/ai-static-sites/v1/sites', array( 'slug' => 'beta' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 1, $res->get_data()['total'] );
		$this->assertSame( $a2->ID, $res->get_data()['sites'][0]['id'] );

		// Admin sees all 4 active sites by default.
		wp_set_current_user( $admin->ID );
		$res = $this->dispatch( 'GET', '/ai-static-sites/v1/sites' );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 4, $res->get_data()['total'] );

		// Admin with mine=1 sees only own site.
		$res = $this->dispatch( 'GET', '/ai-static-sites/v1/sites', array( 'mine' => '1' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 1, $res->get_data()['total'] );
		$this->assertSame( $m1->ID, $res->get_data()['sites'][0]['id'] );

		// Admin per_page limits returned items while total reflects all matching sites.
		$res = $this->dispatch( 'GET', '/ai-static-sites/v1/sites', array( 'per_page' => 2 ) );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertCount( 2, $res->get_data()['sites'] );
		$this->assertSame( 4, $res->get_data()['total'] );
	}

	/* ===================== Slice 2: POST /sites creation ===================== */

	public function test_post_sites_requires_auth_cap_and_valid_package(): void {
		wp_set_current_user( 0 );
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites' );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 401, $this->error_status( $res ) );

		$sub = WpTestEnv::create_user( array( 'user_login' => 'sub', 'role' => 'subscriber' ) );
		wp_set_current_user( $sub->ID );
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites' );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 403, $this->error_status( $res ) );

		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'role' => 'author' ) );
		wp_set_current_user( $alice->ID );

		// Missing package -> 400.
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites', array( 'title' => 'No File' ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 400, $this->error_status( $res ) );

		// Upload error -> 400.
		$res = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array( 'title' => 'Err File' ),
			array( 'package' => array( 'name' => 'index.html', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 0 ) )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 400, $this->error_status( $res ) );
	}

	public function test_post_sites_creates_private_site_by_default_and_handles_zip_and_slug_fallbacks(): void {
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'role' => 'author' ) );
		wp_set_current_user( $alice->ID );

		// 1. Single HTML upload with default visibility ('private') and slug derived from title.
		$html = $this->make_html_upload( 'landing.html', '<!doctype html><h1>Hello</h1>' );
		$res  = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'title'   => 'My Landing Page!',
				'excerpt' => 'Short summary',
			),
			array( 'package' => $html )
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 201, $res->get_status() );
		$data = $res->get_data();
		$this->assertSame( 'My Landing Page!', $data['title'] );
		$this->assertSame( 'my-landing-page', $data['slug'] );
		$this->assertSame( 'Short summary', $data['excerpt'] );
		$this->assertSame( 'private', $data['visibility'] );
		$this->assertSame( 'https://sites.example.com/alice/my-landing-page/', $data['public_url'] );
		$this->assertStringStartsWith( 'https://sites.example.com/alice/my-landing-page/?aiss_preview=', $data['preview_url'] );
		$this->assertSame( 1, $data['files'] );
		$this->assertGreaterThan( 0, $data['bytes'] );
		$this->assertGreaterThan( 0, $data['deployed_at'] );
		$this->assertSame( 'landing.html', $data['source'] );
		$this->assertTrue( is_file( AISS_Storage::site_dir( $data['id'] ) . '/index.html' ) );

		// 2. ZIP upload with explicit publish visibility and Chinese-only title -> fallback slug 'site-{id}'.
		$zip = $this->make_zip_upload(
			'bundle.zip',
			array(
				'index.html' => '<h1>Zip Home</h1>',
				'notes.xyz'  => 'disallowed extension skipped',
			)
		);
		$res = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'title'      => '中文标题',
				'visibility' => 'publish',
			),
			array( 'package' => $zip )
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 201, $res->get_status() );
		$data2 = $res->get_data();
		$this->assertSame( 'site-' . $data2['id'], $data2['slug'] );
		$this->assertSame( 'publish', $data2['visibility'] );
		$this->assertSame( '', $data2['preview_url'] );
		$this->assertSame( array( 'notes.xyz' ), $data2['skipped'] );

		// 3. Private preview_url is empty when preview host is not configured.
		update_option( AISS_Settings::OPTION, array( 'preview_host' => '' ) );
		$html2 = $this->make_html_upload( 'nohost.html', '<h1>No Host</h1>' );
		$res   = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array( 'slug' => 'no-host-site' ),
			array( 'package' => $html2 )
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 201, $res->get_status() );
		$this->assertSame( '', $res->get_data()['preview_url'] );
	}

	public function test_post_sites_rejects_publish_without_cap_and_rolls_back_on_failed_upload(): void {
		$limited = WpTestEnv::create_user(
			array(
				'user_login'    => 'limited',
				'user_nicename' => 'limited',
				'role'          => 'author',
				'caps'          => array( 'publish_ai_static_sites' => false ),
			)
		);
		wp_set_current_user( $limited->ID );

		$html = $this->make_html_upload( 'index.html', '<h1>Hi</h1>' );
		$res  = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'title'      => 'Cannot Publish',
				'slug'       => 'cannot-pub',
				'visibility' => 'publish',
			),
			array( 'package' => $html )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 403, $this->error_status( $res ) );
		$this->assertEmpty( WpTestEnv::$posts );

		// Failed upload (path traversal in zip) rolls back the newly created post.
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'role' => 'author' ) );
		wp_set_current_user( $alice->ID );

		$bad_zip = $this->make_zip_upload(
			'evil.zip',
			array(
				'index.html'   => '<h1>Hi</h1>',
				'../evil.html' => '<h1>Escape</h1>',
			)
		);
		$res = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'title' => 'Evil Site',
				'slug'  => 'evil-site',
			),
			array( 'package' => $bad_zip )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 422, $this->error_status( $res ) );
		$this->assertEmpty( WpTestEnv::$posts, 'Failed deploy must roll back newly inserted post.' );
	}

	/* ===================== Slice 3: POST /sites conflicts ===================== */

	public function test_post_sites_slug_conflict_error_rename_and_overwrite(): void {
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'role' => 'author' ) );
		wp_set_current_user( $alice->ID );

		$existing = WpTestEnv::create_site(
			array(
				'post_author'  => $alice->ID,
				'post_status'  => 'publish',
				'post_title'   => 'Original Title',
				'post_excerpt' => 'Original Excerpt',
				'slug'         => 'demo',
			),
			array( 'index.html' => '<h1>v1</h1>' )
		);

		// 1. Default on_conflict='error' -> 409 with existing_site.
		$html = $this->make_html_upload( 'v2.html', '<h1>v2</h1>' );
		$res  = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'title' => 'New Title',
				'slug'  => 'demo',
			),
			array( 'package' => $html )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'aiss_slug_conflict', $res->get_error_code() );
		$this->assertSame( 409, $this->error_status( $res ) );
		$err_data = $res->get_error_data();
		$this->assertIsArray( $err_data );
		$this->assertArrayHasKey( 'existing_site', $err_data );
		$this->assertSame( $existing->ID, $err_data['existing_site']['id'] );
		$this->assertSame( 'demo', $err_data['existing_site']['slug'] );
		$this->assertSame( '<h1>v1</h1>', file_get_contents( AISS_Storage::site_dir( $existing->ID ) . '/index.html' ) );

		// 2. on_conflict='rename' -> 201 with 'demo-2'.
		$html2 = $this->make_html_upload( 'v2.html', '<h1>v2-renamed</h1>' );
		$res   = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'title'       => 'Renamed Site',
				'slug'        => 'demo',
				'on_conflict' => 'rename',
			),
			array( 'package' => $html2 )
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 201, $res->get_status() );
		$renamed = $res->get_data();
		$this->assertNotSame( $existing->ID, $renamed['id'] );
		$this->assertSame( 'demo-2', $renamed['slug'] );
		$this->assertSame( '<h1>v2-renamed</h1>', file_get_contents( AISS_Storage::site_dir( $renamed['id'] ) . '/index.html' ) );

		// 3. on_conflict='overwrite' without title/excerpt/visibility preserves existing post fields and replaces files.
		$html3 = $this->make_html_upload( 'v3.html', '<h1>v3-overwritten</h1>' );
		$res   = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'slug'        => 'demo',
				'on_conflict' => 'overwrite',
			),
			array( 'package' => $html3 )
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$over = $res->get_data();
		$this->assertSame( $existing->ID, $over['id'] );
		$this->assertSame( 'Original Title', $over['title'] );
		$this->assertSame( 'Original Excerpt', $over['excerpt'] );
		$this->assertSame( 'publish', $over['visibility'] );
		$this->assertSame( '<h1>v3-overwritten</h1>', file_get_contents( AISS_Storage::site_dir( $existing->ID ) . '/index.html' ) );

		// 4. on_conflict='overwrite' WITH title/excerpt/visibility updates them.
		$html4 = $this->make_html_upload( 'v4.html', '<h1>v4</h1>' );
		$res   = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'slug'        => 'demo',
				'on_conflict' => 'overwrite',
				'title'       => 'Updated Title',
				'excerpt'     => 'Updated Excerpt',
				'visibility'  => 'private',
			),
			array( 'package' => $html4 )
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$over2 = $res->get_data();
		$this->assertSame( 'Updated Title', $over2['title'] );
		$this->assertSame( 'Updated Excerpt', $over2['excerpt'] );
		$this->assertSame( 'private', $over2['visibility'] );
		$this->assertStringStartsWith( 'https://sites.example.com/alice/demo/?aiss_preview=', $over2['preview_url'] );

		// 5. Invalid on_conflict -> 400.
		$res = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'slug'        => 'demo',
				'on_conflict' => 'unknown',
			),
			array( 'package' => $html4 )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 400, $this->error_status( $res ) );
	}

	public function test_post_sites_overwrite_checks_edit_post_cap_and_preserves_old_version_on_bad_upload(): void {
		$alice = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
				'caps'          => array( 'edit_published_ai_static_sites' => false ),
			)
		);
		wp_set_current_user( $alice->ID );

		$pub = WpTestEnv::create_site(
			array(
				'post_author' => $alice->ID,
				'post_status' => 'publish',
				'post_title'  => 'Locked Published',
				'slug'        => 'locked',
			),
			array( 'index.html' => '<h1>original</h1>' )
		);

		$html = $this->make_html_upload( 'new.html', '<h1>new</h1>' );
		$res  = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'slug'        => 'locked',
				'on_conflict' => 'overwrite',
			),
			array( 'package' => $html )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 403, $this->error_status( $res ) );
		$this->assertSame( '<h1>original</h1>', file_get_contents( AISS_Storage::site_dir( $pub->ID ) . '/index.html' ) );

		// Restore cap and try overwriting with an invalid zip (missing index.html) -> 422, old files intact.
		$alice->add_cap( 'edit_published_ai_static_sites', true );
		$bad_zip = $this->make_zip_upload( 'no-index.zip', array( 'readme.txt' => 'no index here' ) );
		$res     = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites',
			array(
				'slug'        => 'locked',
				'on_conflict' => 'overwrite',
				'title'       => 'Should Not Change',
			),
			array( 'package' => $bad_zip )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 422, $this->error_status( $res ) );
		$this->assertSame( '<h1>original</h1>', file_get_contents( AISS_Storage::site_dir( $pub->ID ) . '/index.html' ) );
		$this->assertSame( 'Locked Published', get_post( $pub->ID )->post_title );
	}

	/* ===================== Slice 4: POST /sites/{id} ===================== */

	public function test_post_site_by_id_enforces_auth_404_and_403(): void {
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'role' => 'author' ) );
		$bob   = WpTestEnv::create_user( array( 'user_login' => 'bob', 'user_nicename' => 'bob', 'role' => 'author' ) );
		$admin = WpTestEnv::create_user( array( 'user_login' => 'admin', 'user_nicename' => 'admin', 'role' => 'administrator' ) );

		$site    = WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'private', 'slug' => 'mine' ) );
		$trashed = WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'trash', 'slug' => 'gone' ) );
		$blog    = WpTestEnv::create_post( array( 'post_author' => $alice->ID, 'post_type' => 'post', 'post_status' => 'publish' ) );

		// Unauthenticated -> 401.
		wp_set_current_user( 0 );
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites/' . $site->ID, array( 'title' => 'X' ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 401, $this->error_status( $res ) );

		// Non-existent -> 404.
		wp_set_current_user( $alice->ID );
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites/99999', array( 'title' => 'X' ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 404, $this->error_status( $res ) );

		// Non-ai_static_site post -> 404.
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites/' . $blog->ID, array( 'title' => 'X' ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 404, $this->error_status( $res ) );

		// Trashed site -> 404.
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites/' . $trashed->ID, array( 'title' => 'X' ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 404, $this->error_status( $res ) );

		// Another author -> 403.
		wp_set_current_user( $bob->ID );
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites/' . $site->ID, array( 'title' => 'Hack' ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 403, $this->error_status( $res ) );

		// Admin can edit Alice's site -> 200.
		wp_set_current_user( $admin->ID );
		$res = $this->dispatch( 'POST', '/ai-static-sites/v1/sites/' . $site->ID, array( 'title' => 'Admin Edited' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'Admin Edited', $res->get_data()['title'] );
	}

	public function test_post_site_by_id_updates_metadata_visibility_slug_and_package_atomically(): void {
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'role' => 'author' ) );
		wp_set_current_user( $alice->ID );

		$s1 = WpTestEnv::create_site(
			array(
				'post_author'  => $alice->ID,
				'post_status'  => 'private',
				'post_title'   => 'Site One',
				'post_excerpt' => 'Desc 1',
				'slug'         => 'one',
			),
			array( 'index.html' => '<h1>v1</h1>' )
		);
		WpTestEnv::create_site(
			array(
				'post_author' => $alice->ID,
				'post_status' => 'publish',
				'post_title'  => 'Site Two',
				'slug'        => 'two',
			)
		);

		// Toggle visibility to publish + update excerpt only (title & slug untouched).
		$res = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites/' . $s1->ID,
			array(
				'visibility' => 'publish',
				'excerpt'    => 'Updated Desc',
			)
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$d = $res->get_data();
		$this->assertSame( 'Site One', $d['title'] );
		$this->assertSame( 'one', $d['slug'] );
		$this->assertSame( 'Updated Desc', $d['excerpt'] );
		$this->assertSame( 'publish', $d['visibility'] );
		$this->assertSame( '', $d['preview_url'] );

		// Slug conflict against another site of the same author -> 409.
		$res = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites/' . $s1->ID,
			array( 'slug' => 'two' )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'aiss_slug_conflict', $res->get_error_code() );
		$this->assertSame( 409, $this->error_status( $res ) );

		// Valid slug rename + atomic package replacement -> 200.
		$html = $this->make_html_upload( 'next.html', '<h1>v2-updated</h1>' );
		$res  = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites/' . $s1->ID,
			array(
				'slug'       => 'one-renamed',
				'visibility' => 'private',
			),
			array( 'package' => $html )
		);
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$d2 = $res->get_data();
		$this->assertSame( 'one-renamed', $d2['slug'] );
		$this->assertSame( 'private', $d2['visibility'] );
		$this->assertStringStartsWith( 'https://sites.example.com/alice/one-renamed/?aiss_preview=', $d2['preview_url'] );
		$this->assertSame( 'next.html', $d2['source'] );
		$this->assertSame( '<h1>v2-updated</h1>', file_get_contents( AISS_Storage::site_dir( $s1->ID ) . '/index.html' ) );

		// Failed package replacement keeps old files & title intact -> 422.
		$bad_zip = $this->make_zip_upload( 'bad.zip', array( 'index.html' => '<h1>x</h1>', '../hack.html' => '<h1>escape</h1>' ) );
		$res     = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites/' . $s1->ID,
			array( 'title' => 'Should Not Apply' ),
			array( 'package' => $bad_zip )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 422, $this->error_status( $res ) );
		$this->assertSame( '<h1>v2-updated</h1>', file_get_contents( AISS_Storage::site_dir( $s1->ID ) . '/index.html' ) );
		$this->assertSame( 'Site One', get_post( $s1->ID )->post_title );

		// Visibility to publish without publish_ai_static_sites -> 403.
		$alice->add_cap( 'publish_ai_static_sites', false );
		$res = $this->dispatch(
			'POST',
			'/ai-static-sites/v1/sites/' . $s1->ID,
			array( 'visibility' => 'publish' )
		);
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 403, $this->error_status( $res ) );
	}

	/* ===================== Slice 5: DELETE /sites/{id} ===================== */

	public function test_delete_site_enforces_auth_404_403_and_supports_trash_and_force_delete(): void {
		$alice = WpTestEnv::create_user( array( 'user_login' => 'alice', 'user_nicename' => 'alice', 'role' => 'author' ) );
		$bob   = WpTestEnv::create_user( array( 'user_login' => 'bob', 'user_nicename' => 'bob', 'role' => 'author' ) );
		$admin = WpTestEnv::create_user( array( 'user_login' => 'admin', 'user_nicename' => 'admin', 'role' => 'administrator' ) );

		$s1   = WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'publish', 'slug' => 'del-one' ), array( 'index.html' => '<h1>1</h1>' ) );
		$s2   = WpTestEnv::create_site( array( 'post_author' => $alice->ID, 'post_status' => 'private', 'slug' => 'del-two' ), array( 'index.html' => '<h1>2</h1>' ) );
		$blog = WpTestEnv::create_post( array( 'post_author' => $alice->ID, 'post_type' => 'post', 'post_status' => 'publish' ) );

		// Unauthenticated -> 401.
		wp_set_current_user( 0 );
		$res = $this->dispatch( 'DELETE', '/ai-static-sites/v1/sites/' . $s1->ID );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 401, $this->error_status( $res ) );

		// Non-existent -> 404.
		wp_set_current_user( $alice->ID );
		$res = $this->dispatch( 'DELETE', '/ai-static-sites/v1/sites/99999' );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 404, $this->error_status( $res ) );

		// Non-ai_static_site -> 404.
		$res = $this->dispatch( 'DELETE', '/ai-static-sites/v1/sites/' . $blog->ID );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 404, $this->error_status( $res ) );

		// Bob cannot delete Alice's site -> 403.
		wp_set_current_user( $bob->ID );
		$res = $this->dispatch( 'DELETE', '/ai-static-sites/v1/sites/' . $s1->ID );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 403, $this->error_status( $res ) );

		// Alice trashes s1 (default force=false): post becomes 'trash', files remain on disk.
		wp_set_current_user( $alice->ID );
		$res = $this->dispatch( 'DELETE', '/ai-static-sites/v1/sites/' . $s1->ID );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame(
			array(
				'deleted' => true,
				'trashed' => true,
				'id'      => $s1->ID,
			),
			$res->get_data()
		);
		$this->assertSame( 'trash', get_post( $s1->ID )->post_status );
		$this->assertTrue( is_file( AISS_Storage::site_dir( $s1->ID ) . '/index.html' ) );

		// Alice force-deletes already-trashed s1: post removed and disk cleaned.
		$res = $this->dispatch( 'DELETE', '/ai-static-sites/v1/sites/' . $s1->ID, array( 'force' => 'true' ) );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame(
			array(
				'deleted' => true,
				'trashed' => false,
				'id'      => $s1->ID,
			),
			$res->get_data()
		);
		$this->assertNull( get_post( $s1->ID ) );
		$this->assertFalse( is_dir( AISS_Storage::site_dir( $s1->ID ) ) );

		// Admin force-deletes Alice's active site s2 directly: post removed and disk cleaned.
		wp_set_current_user( $admin->ID );
		$res = $this->dispatch( 'DELETE', '/ai-static-sites/v1/sites/' . $s2->ID, array( 'force' => true ) );
		$this->assertInstanceOf( WP_REST_Response::class, $res );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame(
			array(
				'deleted' => true,
				'trashed' => false,
				'id'      => $s2->ID,
			),
			$res->get_data()
		);
		$this->assertNull( get_post( $s2->ID ) );
		$this->assertFalse( is_dir( AISS_Storage::site_dir( $s2->ID ) ) );
	}
}
