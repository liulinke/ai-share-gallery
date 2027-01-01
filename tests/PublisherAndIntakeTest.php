<?php
declare(strict_types=1);

final class PublisherAndIntakeTest extends AISS_TestCase {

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

		$this->fixtures_dir = WpTestEnv::upload_basedir() . '/publisher-fixtures';
		mkdir( $this->fixtures_dir, 0777, true );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function make_html_upload( string $filename, string $html ): array {
		$path = $this->fixtures_dir . '/' . uniqid( 'pub-', true ) . '-' . $filename;
		file_put_contents( $path, $html );
		return array(
			'name'     => $filename,
			'type'     => 'text/html',
			'tmp_name' => $path,
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $path ),
		);
	}

	public function test_normalize_upload_handles_optional_missing_php_errors_and_readability(): void {
		// Optional missing or UPLOAD_ERR_NO_FILE -> null.
		$this->assertNull( AISS_Uploader::normalize_upload( null, array( 'required' => false ) ) );
		$this->assertNull(
			AISS_Uploader::normalize_upload(
				array( 'name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE ),
				array( 'required' => false )
			)
		);

		// Required missing -> 400 aiss_missing_package.
		$missing = AISS_Uploader::normalize_upload( null, array( 'required' => true ) );
		$this->assertInstanceOf( WP_Error::class, $missing );
		$this->assertSame( 'aiss_missing_package', $missing->get_error_code() );
		$this->assertSame( 400, $missing->get_error_data()['status'] );

		// PHP upload error -> mapped message + 400.
		$partial = AISS_Uploader::normalize_upload(
			array( 'name' => 'a.html', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL ),
			array( 'required' => false )
		);
		$this->assertInstanceOf( WP_Error::class, $partial );
		$this->assertSame( 'aiss_upload_error', $partial->get_error_code() );
		$this->assertStringContainsString( '一部分', $partial->get_error_message() );
		$this->assertSame( 400, $partial->get_error_data()['status'] );

		// Non-uploaded local file rejected when require_uploaded_file=true, accepted when false.
		$upload = $this->make_html_upload( 'index.html', '<h1>ok</h1>' );
		$strict = AISS_Uploader::normalize_upload( $upload, array( 'require_uploaded_file' => true ) );
		$this->assertInstanceOf( WP_Error::class, $strict );
		$this->assertSame( 'aiss_not_uploaded', $strict->get_error_code() );

		$relaxed = AISS_Uploader::normalize_upload( $upload, array( 'require_uploaded_file' => false ) );
		$this->assertIsArray( $relaxed );
		$this->assertSame( 'index.html', $relaxed['name'] );
		$this->assertSame( $upload['tmp_name'], $relaxed['tmp_name'] );
	}

	public function test_resolve_visibility_and_normalize_post_fields_support_strict_and_admin_policies(): void {
		$limited = WpTestEnv::create_user(
			array(
				'user_login' => 'limited',
				'role'       => 'author',
				'caps'       => array( 'publish_ai_static_sites' => false ),
			)
		);
		wp_set_current_user( $limited->ID );

		// Strict policy (REST): invalid -> 400, unauthorized publish -> 403.
		$invalid = AISS_Publisher::resolve_visibility( 'draft' );
		$this->assertInstanceOf( WP_Error::class, $invalid );
		$this->assertSame( 400, $invalid->get_error_data()['status'] );

		$forbidden = AISS_Publisher::resolve_visibility( 'publish' );
		$this->assertInstanceOf( WP_Error::class, $forbidden );
		$this->assertSame( 403, $forbidden->get_error_data()['status'] );

		// Admin fallback policy: invalid -> private, unauthorized publish -> private, blank title -> DEFAULT_TITLE.
		$fields = AISS_Publisher::normalize_post_fields(
			array(
				'visibility' => 'publish',
				'title'      => '   ',
				'excerpt'    => "Line 1\nLine 2",
			),
			array(
				'on_invalid'      => 'default',
				'on_unauthorized' => 'downgrade',
			)
		);
		$this->assertIsArray( $fields );
		$this->assertSame( 'private', $fields['post_status'] );
		$this->assertSame( AISS_Publisher::DEFAULT_TITLE, $fields['post_title'] );
		$this->assertSame( "Line 1\nLine 2", $fields['post_excerpt'] );
	}

	public function test_finalize_admin_save_resolves_slugs_deploys_package_and_emits_notices(): void {
		$alice = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
			)
		);
		wp_set_current_user( $alice->ID );

		WpTestEnv::create_site(
			array(
				'post_author' => $alice->ID,
				'post_status' => 'publish',
				'post_title'  => 'Existing',
				'slug'        => 'taken',
			)
		);

		$post = WpTestEnv::create_site(
			array(
				'post_author' => $alice->ID,
				'post_status' => 'publish',
				'post_title'  => 'New Site',
				'slug'        => '',
			)
		);

		// 1. Invalid characters + conflict + no package on published site -> 3 warnings.
		$res1 = AISS_Publisher::finalize_admin_save( $post, 'Taken!!', null, array( 'require_uploaded_file' => false ) );
		$this->assertSame( 'taken-2', $res1['slug'] );
		$this->assertSame( 'taken-2', AISS_Post_Type::get_slug( $post->ID ) );
		$this->assertNull( $res1['deploy'] );
		$this->assertCount( 3, $res1['notices'] );
		$this->assertSame( 'warning', $res1['notices'][0]['type'] );
		$this->assertSame( 'warning', $res1['notices'][1]['type'] );
		$this->assertSame( 'warning', $res1['notices'][2]['type'] );
		$this->assertStringContainsString( '404', $res1['notices'][2]['message'] );

		// 2. Uploading a valid Static Package succeeds and emits success notice.
		$html = $this->make_html_upload( 'page.html', '<h1>Admin Deploy</h1>' );
		$res2 = AISS_Publisher::finalize_admin_save( $post, 'taken-2', $html, array( 'require_uploaded_file' => false ) );
		$this->assertIsArray( $res2['deploy'] );
		$this->assertSame( 1, $res2['deploy']['files'] );
		$this->assertCount( 1, $res2['notices'] );
		$this->assertSame( 'success', $res2['notices'][0]['type'] );
		$this->assertSame( '<h1>Admin Deploy</h1>', file_get_contents( AISS_Storage::site_dir( $post->ID ) . '/index.html' ) );
	}

	public function test_publisher_create_and_update_work_directly_without_rest_plumbing(): void {
		$alice = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
			)
		);
		wp_set_current_user( $alice->ID );

		$v1 = $this->make_html_upload( 'v1.html', '<h1>v1</h1>' );
		$c  = AISS_Publisher::create(
			$alice->ID,
			array(
				'title'   => 'Direct Site',
				'slug'    => 'direct',
				'package' => $v1,
			)
		);
		$this->assertIsArray( $c );
		$this->assertTrue( $c['created'] );
		$this->assertSame( 'direct', AISS_Post_Type::get_slug( $c['post']->ID ) );
		$this->assertSame( 'private', $c['post']->post_status );

		// Conflict returns existing_post (domain object, not REST-formatted).
		$v2  = $this->make_html_upload( 'v2.html', '<h1>v2</h1>' );
		$err = AISS_Publisher::create(
			$alice->ID,
			array(
				'slug'    => 'direct',
				'package' => $v2,
			)
		);
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'aiss_slug_conflict', $err->get_error_code() );
		$this->assertInstanceOf( WP_Post::class, $err->get_error_data()['existing_post'] );
		$this->assertSame( $c['post']->ID, $err->get_error_data()['existing_post']->ID );

		// Overwrite delegates to update and returns created=false.
		$over = AISS_Publisher::create(
			$alice->ID,
			array(
				'slug'       => 'direct',
				'visibility' => 'publish',
				'package'    => $v2,
			),
			array( 'on_conflict' => 'overwrite' )
		);
		$this->assertIsArray( $over );
		$this->assertFalse( $over['created'] );
		$this->assertSame( $c['post']->ID, $over['post']->ID );
		$this->assertSame( 'publish', $over['post']->post_status );
		$this->assertSame( 'Direct Site', $over['post']->post_title );
		$this->assertSame( '<h1>v2</h1>', file_get_contents( AISS_Storage::site_dir( $c['post']->ID ) . '/index.html' ) );
	}
}
