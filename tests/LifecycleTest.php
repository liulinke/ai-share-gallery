<?php
declare(strict_types=1);

final class LifecycleTest extends AISS_TestCase {

	protected function setUp(): void {
		parent::setUp();
		AISS_Post_Type::init();
		AISS_Admin::init();
	}

	public function test_untrashing_static_site_restores_to_private_and_leaves_other_post_types_unchanged(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
			)
		);

		$published_site = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'publish',
				'post_title'  => 'Published Site',
				'slug'        => 'published-site',
			)
		);

		$private_site = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'post_title'  => 'Private Site',
				'slug'        => 'private-site',
			)
		);

		$normal_post = WpTestEnv::create_post(
			array(
				'post_author' => $creator->ID,
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_title'  => 'Normal Blog Post',
			)
		);

		wp_trash_post( $published_site->ID );
		wp_trash_post( $private_site->ID );
		wp_trash_post( $normal_post->ID );

		$this->assertSame( 'trash', get_post( $published_site->ID )->post_status );
		$this->assertSame( 'trash', get_post( $private_site->ID )->post_status );
		$this->assertSame( 'trash', get_post( $normal_post->ID )->post_status );

		wp_untrash_post( $published_site->ID );
		wp_untrash_post( $private_site->ID );
		wp_untrash_post( $normal_post->ID );

		$this->assertSame( 'private', get_post( $published_site->ID )->post_status );
		$this->assertSame( 'private', get_post( $private_site->ID )->post_status );
		$this->assertSame( 'draft', get_post( $normal_post->ID )->post_status );

		// Filter seam directly with arbitrary $new_status and $previous_status.
		$this->assertSame(
			'private',
			apply_filters( 'wp_untrash_post_status', 'publish', $published_site->ID, 'publish' )
		);
		$this->assertSame(
			'pending',
			apply_filters( 'wp_untrash_post_status', 'pending', $normal_post->ID, 'publish' )
		);
	}

	public function test_trashing_published_or_private_static_site_immediately_returns_404(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'role'          => 'author',
			)
		);

		$published = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'publish',
				'post_title'  => 'Public Demo',
				'slug'        => 'pub-site',
			),
			array(
				'index.html' => '<!doctype html><html><body>Public</body></html>',
			)
		);

		$private = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'post_title'  => 'Private Demo',
				'slug'        => 'priv-site',
			),
			array(
				'index.html' => '<!doctype html><html><body>Private</body></html>',
			)
		);

		// Published site is accessible before trashing.
		$before_pub = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/pub-site/',
			)
		);
		$this->assertSame( 200, $before_pub['status'] );

		// Trashing published site immediately makes it 404.
		wp_trash_post( $published->ID );
		$after_pub = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/pub-site/',
			)
		);
		$this->assertSame( 404, $after_pub['status'] );
		$this->assertNull( $after_pub['file'] );

		// Restoring previously published site falls back to private, so anonymous access stays 404.
		wp_untrash_post( $published->ID );
		$this->assertSame( 'private', get_post( $published->ID )->post_status );
		$restored_pub = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/pub-site/',
			)
		);
		$this->assertSame( 404, $restored_pub['status'] );

		// Private site is accessible with a valid preview cookie before trashing.
		$token    = AISS_Token::link_token( $private );
		$exchange = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/priv-site/?' . AISS_Token::QUERY_ARG . '=' . rawurlencode( $token ),
			)
		);
		$this->assertSame( 302, $exchange['status'] );
		$cookie = $exchange['cookies'][0];

		$before_priv = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/priv-site/',
				'cookies' => array(
					$cookie['name'] => $cookie['value'],
				),
			)
		);
		$this->assertSame( 200, $before_priv['status'] );

		// Trashing private site immediately returns 404 even with a previously valid preview cookie.
		wp_trash_post( $private->ID );
		$after_priv = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/priv-site/',
				'cookies' => array(
					$cookie['name'] => $cookie['value'],
				),
			)
		);
		$this->assertSame( 404, $after_priv['status'] );
		$this->assertNull( $after_priv['file'] );
	}

	public function test_permanently_deleting_static_site_removes_site_directory_on_disk(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'bob',
				'user_nicename' => 'bob',
				'role'          => 'author',
			)
		);

		$doomed = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'publish',
				'post_title'  => 'Doomed Site',
				'slug'        => 'doomed',
			),
			array(
				'index.html'          => '<!doctype html><html><body>Doomed</body></html>',
				'assets/app.js'       => 'console.log("doomed");',
				'assets/img/logo.svg' => '<svg></svg>',
			)
		);

		$survivor = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'post_title'  => 'Survivor Site',
				'slug'        => 'survivor',
			),
			array(
				'index.html' => '<!doctype html><html><body>Survivor</body></html>',
			)
		);

		$normal_post = WpTestEnv::create_post(
			array(
				'post_author' => $creator->ID,
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_title'  => 'Regular Post',
			)
		);

		$doomed_dir   = AISS_Storage::site_dir( $doomed->ID );
		$survivor_dir = AISS_Storage::site_dir( $survivor->ID );

		$this->assertDirectoryExists( $doomed_dir );
		$this->assertFileExists( $doomed_dir . '/assets/img/logo.svg' );
		$this->assertTrue( AISS_Storage::has_site( $doomed->ID ) );
		$this->assertDirectoryExists( $survivor_dir );

		// Moving to trash keeps files on disk (for potential restore).
		wp_trash_post( $doomed->ID );
		$this->assertDirectoryExists( $doomed_dir );

		// Permanently deleting triggers before_delete_post -> AISS_Post_Type::on_delete() -> AISS_Storage::delete_site().
		wp_delete_post( $doomed->ID, true );

		$this->assertDirectoryDoesNotExist( $doomed_dir );
		$this->assertFileDoesNotExist( $doomed_dir );
		$this->assertFalse( AISS_Storage::has_site( $doomed->ID ) );

		// Other static site directory remains completely intact.
		$this->assertDirectoryExists( $survivor_dir );
		$this->assertTrue( AISS_Storage::has_site( $survivor->ID ) );

		// Deleting a normal post does not disturb static site directories.
		wp_delete_post( $normal_post->ID, true );
		$this->assertDirectoryExists( $survivor_dir );
		$this->assertTrue( AISS_Storage::has_site( $survivor->ID ) );
	}
}
