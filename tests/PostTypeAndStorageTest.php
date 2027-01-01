<?php
declare(strict_types=1);

final class PostTypeAndStorageTest extends AISS_TestCase {

	public function test_normalize_and_unique_slug_handle_truncation_and_suffixes(): void {
		$this->assertSame( 'hello-world-2026', AISS_Post_Type::normalize_slug( '  Hello, World! 2026  ' ) );
		$this->assertSame( '', AISS_Post_Type::normalize_slug( '中文标题' ) );
		$this->assertSame( 63, strlen( AISS_Post_Type::normalize_slug( str_repeat( 'a', 80 ) ) ) );

		$alice    = WpTestEnv::create_user(
			array(
				'user_login' => 'alice',
				'role'       => 'author',
			)
		);
		$max_slug = str_repeat( 'x', 63 );
		$site1    = WpTestEnv::create_site(
			array(
				'post_author' => $alice->ID,
				'slug'        => $max_slug,
				'post_status' => 'publish',
			)
		);

		$next = AISS_Post_Type::unique_slug( $alice->ID, $max_slug, 0 );
		$this->assertSame( 63, strlen( $next ) );
		$this->assertSame( str_repeat( 'x', 61 ) . '-2', $next );
		$this->assertTrue( AISS_Post_Type::is_valid_slug( $next ) );

		// Excluding the site itself keeps its own slug.
		$this->assertSame( $max_slug, AISS_Post_Type::unique_slug( $alice->ID, $max_slug, $site1->ID ) );
	}

	public function test_sync_role_caps_toggles_extra_roles_and_keeps_admin_caps_exclusive(): void {
		update_option(
			AISS_Settings::OPTION,
			array(
				'extra_roles' => array( 'subscriber' ),
			)
		);
		AISS_Post_Type::sync_role_caps();

		$roles = wp_roles()->role_objects;
		$this->assertTrue( $roles['subscriber']->has_cap( 'edit_ai_static_sites' ) );
		$this->assertFalse( $roles['subscriber']->has_cap( 'edit_others_ai_static_sites' ) );
		$this->assertFalse( $roles['contributor']->has_cap( 'edit_ai_static_sites' ) );
		$this->assertTrue( $roles['author']->has_cap( 'edit_ai_static_sites' ) );
		$this->assertFalse( $roles['author']->has_cap( 'edit_others_ai_static_sites' ) );
		$this->assertTrue( $roles['administrator']->has_cap( 'edit_others_ai_static_sites' ) );

		// Removing subscriber from extra_roles revokes its caps.
		update_option(
			AISS_Settings::OPTION,
			array(
				'extra_roles' => array(),
			)
		);
		AISS_Post_Type::sync_role_caps();
		$this->assertFalse( $roles['subscriber']->has_cap( 'edit_ai_static_sites' ) );
	}

	public function test_rrmdir_refuses_base_dir_external_paths_and_dotdot_traversal_but_cleans_nested_site(): void {
		AISS_Storage::ensure_base_dir();
		$base = AISS_Storage::base_dir();

		// Must refuse empty path, base_dir itself, and sibling directory outside base_dir.
		$outside = dirname( $base ) . '/outside-protected';
		mkdir( $outside, 0755, true );
		file_put_contents( $outside . '/keep.txt', 'keep' );

		$this->assertFalse( AISS_Storage::rrmdir( '' ) );
		$this->assertFalse( AISS_Storage::rrmdir( $base ) );
		$this->assertFalse( AISS_Storage::rrmdir( $outside ) );
		$this->assertFalse( AISS_Storage::rrmdir( $base . '/123/../../outside-protected' ) );
		$this->assertFileExists( $outside . '/keep.txt' );

		// Valid site directory with nested subdir + symlink is cleanly removed without touching symlink target.
		$site_dir = AISS_Storage::site_dir( 99 );
		mkdir( $site_dir . '/assets', 0755, true );
		file_put_contents( $site_dir . '/index.html', '<h1>ok</h1>' );
		file_put_contents( $site_dir . '/assets/app.js', 'console.log(1);' );
		symlink( $outside . '/keep.txt', $site_dir . '/link.txt' );

		$this->assertTrue( AISS_Storage::rrmdir( $site_dir ) );
		$this->assertDirectoryDoesNotExist( $site_dir );
		$this->assertFileExists( $outside . '/keep.txt' );
	}

	public function test_record_and_get_deploy_meta_round_trips_sanitized_metadata(): void {
		$alice = WpTestEnv::create_user(
			array(
				'user_login' => 'alice',
				'role'       => 'author',
			)
		);
		$site  = WpTestEnv::create_site(
			array(
				'post_author' => $alice->ID,
				'slug'        => 'meta-demo',
			)
		);

		$empty = AISS_Post_Type::get_deploy_meta( $site->ID );
		$this->assertSame(
			array(
				'files'       => 0,
				'bytes'       => 0,
				'deployed_at' => 0,
				'source'      => '',
			),
			$empty
		);

		AISS_Post_Type::record_deploy( $site->ID, 4, 2048, 'My Demo Site.zip', 1700000123 );
		$meta = AISS_Post_Type::get_deploy_meta( $site->ID );
		$this->assertSame( 4, $meta['files'] );
		$this->assertSame( 2048, $meta['bytes'] );
		$this->assertSame( 1700000123, $meta['deployed_at'] );
		$this->assertSame( 'My-Demo-Site.zip', $meta['source'] );
	}
}
