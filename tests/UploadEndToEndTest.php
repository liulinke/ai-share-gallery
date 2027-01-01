<?php
declare(strict_types=1);

final class UploadEndToEndTest extends AISS_TestCase {

	/** @var array<int, string> */
	private array $temp_dirs = array();

	protected function tearDown(): void {
		foreach ( $this->temp_dirs as $dir ) {
			if ( is_dir( $dir ) ) {
				$it = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::CHILD_FIRST
				);
				foreach ( $it as $f ) {
					if ( $f->isDir() && ! $f->isLink() ) {
						@rmdir( $f->getPathname() );
					} else {
						@unlink( $f->getPathname() );
					}
				}
				@rmdir( $dir );
			}
		}
		$this->temp_dirs = array();
		parent::tearDown();
	}

	private function write_temp_file( string $filename, string $contents ): string {
		$dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/aiss-upload-fixtures-' . bin2hex( random_bytes( 6 ) );
		mkdir( $dir, 0777, true );
		$this->temp_dirs[] = $dir;
		$path              = $dir . '/' . $filename;
		file_put_contents( $path, $contents );
		return $path;
	}

	/**
	 * Build a ZIP archive on disk.
	 *
	 * @param array<string, string|array{content:string,symlink?:bool}> $entries
	 */
	private function build_zip_fixture( string $filename, array $entries ): string {
		$dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/aiss-zip-fixtures-' . bin2hex( random_bytes( 6 ) );
		mkdir( $dir, 0777, true );
		$this->temp_dirs[] = $dir;
		$path              = $dir . '/' . $filename;

		$zip = new ZipArchive();
		$res = $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
		$this->assertTrue( $res, 'Failed to create ZIP fixture at ' . $path );

		foreach ( $entries as $entry_name => $spec ) {
			if ( is_array( $spec ) ) {
				$zip->addFromString( $entry_name, $spec['content'] );
				if ( ! empty( $spec['symlink'] ) ) {
					$zip->setExternalAttributesName( $entry_name, ZipArchive::OPSYS_UNIX, ( 0120777 << 16 ) );
				}
			} else {
				$zip->addFromString( $entry_name, $spec );
			}
		}
		$zip->close();
		return $path;
	}

	private function assert_no_leftover_temp_files(): void {
		$tmp = AISS_Storage::tmp_dir();
		if ( ! is_dir( $tmp ) ) {
			return;
		}
		$entries = array_values( array_diff( (array) scandir( $tmp ), array( '.', '..' ) ) );
		$this->assertSame( array(), $entries, 'Expected no leftover staging/temp entries in ' . $tmp );
	}

	public function test_single_file_html_quota_enforces_min_of_max_zip_and_max_unzip(): void {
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
				'post_status' => 'private',
				'post_title'  => 'Large Single HTML',
				'slug'        => 'large-html',
			)
		);

		// Admin sets max_zip_mb > max_unzip_mb: single HTML must still be capped by max_unzip_mb (1 MB).
		update_option(
			AISS_Settings::OPTION,
			array(
				'max_zip_mb'   => 5,
				'max_unzip_mb' => 1,
			)
		);

		$oversized_html = '<!doctype html><html><body>' . str_repeat( 'a', MB_IN_BYTES + 1024 ) . '</body></html>';
		$html_path      = $this->write_temp_file( 'oversized.html', $oversized_html );
		$htm_path       = $this->write_temp_file( 'oversized.htm', $oversized_html );

		$res_html = AISS_Uploader::deploy_file( $post->ID, $html_path, 'oversized.html' );
		$this->assertInstanceOf( WP_Error::class, $res_html );
		$this->assertSame( 'aiss_too_big', $res_html->get_error_code() );
		$this->assertFalse( AISS_Storage::has_site( $post->ID ) );

		$res_htm = AISS_Uploader::deploy_file( $post->ID, $htm_path, 'oversized.htm' );
		$this->assertInstanceOf( WP_Error::class, $res_htm );
		$this->assertSame( 'aiss_too_big', $res_htm->get_error_code() );
		$this->assertFalse( AISS_Storage::has_site( $post->ID ) );

		// Reverse: max_zip_mb < max_unzip_mb -> capped by max_zip_mb (1 MB).
		update_option(
			AISS_Settings::OPTION,
			array(
				'max_zip_mb'   => 1,
				'max_unzip_mb' => 5,
			)
		);
		$res_zip_cap = AISS_Uploader::deploy_file( $post->ID, $html_path, 'oversized.html' );
		$this->assertInstanceOf( WP_Error::class, $res_zip_cap );
		$this->assertSame( 'aiss_too_big', $res_zip_cap->get_error_code() );

		$this->assert_no_leftover_temp_files();
	}

	public function test_dangerous_zip_packages_are_rejected_as_a_whole_without_disturbing_live_site(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'secuser',
				'user_nicename' => 'secuser',
				'role'          => 'author',
			)
		);
		$post = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'publish',
				'post_title'  => 'Live Safe Site',
				'slug'        => 'safe-site',
			)
		);

		$live_html = '<!doctype html><html><body><h1>Live v1</h1></body></html>';
		$v1_path   = $this->write_temp_file( 'v1.html', $live_html );
		$deployed  = AISS_Uploader::deploy_file( $post->ID, $v1_path, 'v1.html' );
		$this->assertIsArray( $deployed );
		$this->assertSame( 1, $deployed['files'] );

		// Dangerous files (.php, .sh, double ext, .htaccess) are skipped cleanly with warning list and never written to disk.
		$skippable_cases = array(
			'php_script'     => array(
				'entries' => array(
					'index.html' => '<!doctype html><html><body>Safe v2</body></html>',
					'shell.php'  => '<?php echo "pwn";',
				),
				'skipped' => 'shell.php',
			),
			'sh_script'      => array(
				'entries' => array(
					'index.html' => '<!doctype html><html><body>Safe v3</body></html>',
					'deploy.sh'  => '#!/bin/sh\necho hi',
				),
				'skipped' => 'deploy.sh',
			),
			'double_ext_php' => array(
				'entries' => array(
					'index.html'     => '<!doctype html><html><body>Safe v4</body></html>',
					'avatar.php.png' => '<?php echo "pwn";',
				),
				'skipped' => 'avatar.php.png',
			),
			'htaccess'       => array(
				'entries' => array(
					'index.html' => '<!doctype html><html><body>Safe v5</body></html>',
					'.htaccess'  => 'AddType application/x-httpd-php .html',
				),
				'skipped' => '.htaccess',
			),
		);

		$site_dir = AISS_Storage::site_dir( $post->ID );
		foreach ( $skippable_cases as $label => $case ) {
			$zip_path = $this->build_zip_fixture( $label . '.zip', $case['entries'] );
			$res      = AISS_Uploader::deploy_file( $post->ID, $zip_path, $label . '.zip' );

			$this->assertIsArray( $res, 'Expected deploy with skipped warning for case: ' . $label );
			$this->assertSame( 1, $res['files'] );
			$this->assertContains( $case['skipped'], $res['skipped'] );
			$this->assertFileDoesNotExist( $site_dir . '/' . $case['skipped'] );
			$this->assert_no_leftover_temp_files();
		}

		// Reset to known v1 before testing structural attacks that MUST reject the whole package.
		$v1_again = $this->write_temp_file( 'v1-again.html', $live_html );
		$this->assertIsArray( AISS_Uploader::deploy_file( $post->ID, $v1_again, 'v1.html' ) );

		$malicious_cases = array(
			'symlink'        => array(
				'index.html' => '<!doctype html><html><body>Hacked</body></html>',
				'link.txt'   => array(
					'content' => '/etc/passwd',
					'symlink' => true,
				),
			),
			'path_traversal' => array(
				'index.html'   => '<!doctype html><html><body>Hacked</body></html>',
				'../evil.html' => '<!doctype html><html><body>Escaped</body></html>',
			),
		);

		foreach ( $malicious_cases as $label => $entries ) {
			$zip_path = $this->build_zip_fixture( $label . '.zip', $entries );
			$res      = AISS_Uploader::deploy_file( $post->ID, $zip_path, $label . '.zip' );

			$this->assertInstanceOf( WP_Error::class, $res, 'Expected whole-package rejection for case: ' . $label );
			$this->assertSame( 'aiss_rejected', $res->get_error_code(), 'Expected aiss_rejected for case: ' . $label );

			// Previous live version must remain completely untouched.
			$this->assertSame( $live_html, file_get_contents( $site_dir . '/index.html' ) );
			$stats = AISS_Storage::stats( $site_dir );
			$this->assertSame( 1, $stats['files'], 'Live site file count must not change after rejected case: ' . $label );
			$this->assert_no_leftover_temp_files();
		}
	}

	public function test_case_1_single_file_html_full_lifecycle(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'alice',
				'user_nicename' => 'alice',
				'display_name'  => 'Alice Creator',
				'role'          => 'author',
			)
		);
		$post = WpTestEnv::create_site(
			array(
				'post_author'  => $creator->ID,
				'post_status'  => 'private',
				'post_title'   => 'Single Page Demo',
				'post_excerpt' => 'A single HTML static site.',
				'slug'         => 'single-demo',
			)
		);

		// 1. Creator uploads a single .html file via AISS_Uploader::deploy_file().
		$html_v1 = '<!doctype html><html><head><meta charset="utf-8"><title>Demo v1</title></head><body><h1>Version 1</h1></body></html>';
		$v1_file = $this->write_temp_file( 'landing.html', $html_v1 );
		$deploy  = AISS_Uploader::deploy_file( $post->ID, $v1_file, 'landing.html' );

		$this->assertIsArray( $deploy );
		$this->assertSame( 1, $deploy['files'] );
		$this->assertSame( strlen( $html_v1 ), $deploy['bytes'] );
		$this->assertSame( array(), $deploy['skipped'] );
		$this->assertFileExists( AISS_Storage::site_dir( $post->ID ) . '/index.html' );
		$this->assertSame( $html_v1, file_get_contents( AISS_Storage::site_dir( $post->ID ) . '/index.html' ) );
		$this->assertSame( 1, (int) get_post_meta( $post->ID, AISS_Post_Type::META_FILES, true ) );
		$this->assertSame( strlen( $html_v1 ), (int) get_post_meta( $post->ID, AISS_Post_Type::META_BYTES, true ) );
		$this->assertSame( 'landing.html', (string) get_post_meta( $post->ID, AISS_Post_Type::META_SOURCE, true ) );
		$this->assert_no_leftover_temp_files();

		// 2. Default private status -> unauthenticated visitor gets 404, Creator Profile does NOT list it.
		$anon_private = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/single-demo/',
			)
		);
		$this->assertSame( 404, $anon_private['status'] );

		$profile_private = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/',
			)
		);
		$this->assertSame( 200, $profile_private['status'] );
		$this->assertStringNotContainsString( 'Single Page Demo', (string) $profile_private['body'] );
		$this->assertStringNotContainsString( '/alice/single-demo/', (string) $profile_private['body'] );

		// 3. Main site issues preview link token -> preview subdomain exchanges it for path-scoped HttpOnly preview cookie (302) -> clean URL returns 200.
		$link_token = AISS_Token::link_token( $post );
		$exchange   = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/single-demo/?' . AISS_Token::QUERY_ARG . '=' . rawurlencode( $link_token ),
			)
		);
		$this->assertSame( 302, $exchange['status'] );
		$this->assertSame( '/alice/single-demo/', $exchange['headers']['Location'] ?? null );
		$this->assertCount( 1, $exchange['cookies'] );

		$preview_cookie = $exchange['cookies'][0];
		$this->assertSame( AISS_Token::cookie_name( $post ), $preview_cookie['name'] );
		$this->assertSame( '/alice/single-demo/', $preview_cookie['options']['path'] );
		$this->assertTrue( $preview_cookie['options']['httponly'] );

		$private_preview = AISS_Router::dispatch(
			array(
				'method'  => 'GET',
				'uri'     => '/alice/single-demo/',
				'cookies' => array(
					$preview_cookie['name'] => $preview_cookie['value'],
				),
			)
		);
		$this->assertSame( 200, $private_preview['status'] );
		$this->assertSame( 'text/html; charset=utf-8', $private_preview['headers']['Content-Type'] ?? null );
		$this->assertSame( 'nosniff', $private_preview['headers']['X-Content-Type-Options'] ?? null );
		$this->assertNotNull( $private_preview['file'] );
		$this->assertSame( $html_v1, file_get_contents( $private_preview['file'] ) );

		// 4. Switch to publish -> unauthenticated visitor gets 200, Creator Profile lists the site.
		$post->post_status = 'publish';

		$anon_public = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/single-demo/',
			)
		);
		$this->assertSame( 200, $anon_public['status'] );
		$this->assertNotNull( $anon_public['file'] );
		$this->assertSame( $html_v1, file_get_contents( $anon_public['file'] ) );

		$profile_public = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/',
			)
		);
		$this->assertSame( 200, $profile_public['status'] );
		$this->assertStringContainsString( 'Single Page Demo', (string) $profile_public['body'] );
		$this->assertStringContainsString( '/alice/single-demo/', (string) $profile_public['body'] );

		// 5. Re-uploading a new HTML version atomically replaces content.
		$html_v2   = '<!doctype html><html><head><meta charset="utf-8"><title>Demo v2</title></head><body><h1>Version 2 Updated</h1></body></html>';
		$v2_file   = $this->write_temp_file( 'landing-v2.html', $html_v2 );
		$deploy_v2 = AISS_Uploader::deploy_file( $post->ID, $v2_file, 'landing-v2.html' );

		$this->assertIsArray( $deploy_v2 );
		$this->assertSame( 1, $deploy_v2['files'] );
		$this->assertSame( strlen( $html_v2 ), $deploy_v2['bytes'] );

		$after_v2 = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/single-demo/',
			)
		);
		$this->assertSame( 200, $after_v2['status'] );
		$this->assertNotNull( $after_v2['file'] );
		$this->assertSame( $html_v2, file_get_contents( $after_v2['file'] ) );

		// 6. Re-uploading an invalid/dangerous package fails cleanly while keeping v2 live.
		$invalid_html = $this->write_temp_file( 'broken.html', "\x00\x01\x02not-html" );
		$bad_res      = AISS_Uploader::deploy_file( $post->ID, $invalid_html, 'broken.html' );
		$this->assertInstanceOf( WP_Error::class, $bad_res );

		$after_bad = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/alice/single-demo/',
			)
		);
		$this->assertSame( 200, $after_bad['status'] );
		$this->assertNotNull( $after_bad['file'] );
		$this->assertSame( $html_v2, file_get_contents( $after_bad['file'] ) );
		$this->assert_no_leftover_temp_files();
	}

	public function test_case_2_multi_file_zip_hoisting_normalization_and_private_subassets(): void {
		$creator = WpTestEnv::create_user(
			array(
				'user_login'    => 'bob',
				'user_nicename' => 'bob',
				'display_name'  => 'Bob Builder',
				'role'          => 'author',
			)
		);
		$post = WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'post_status' => 'private',
				'post_title'  => 'Multi-Asset App',
				'slug'        => 'zip-app',
			)
		);

		$index_html = '<!doctype html><html><head><link rel="stylesheet" href="./assets/style.css"></head><body><img src="./assets/logo.png"><script src="./assets/app.js"></script></body></html>';
		$style_css  = 'body { background: #fafafa; color: #222; }';
		$app_js     = 'console.log("hello from zip app");';
		// Minimal valid 1x1 PNG binary.
		$logo_png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
		$this->assertIsString( $logo_png );

		$zip_path = $this->build_zip_fixture(
			'my-app.zip',
			array(
				'__MACOSX/my-app/._index.htm' => 'mac resource fork junk',
				'.DS_Store'                   => 'finder junk',
				'my-app/.DS_Store'            => 'finder junk inside folder',
				'my-app/index.htm'            => $index_html,
				'my-app/assets/style.css'     => $style_css,
				'my-app/assets/app.js'        => $app_js,
				'my-app/assets/logo.png'      => $logo_png,
			)
		);

		$deploy = AISS_Uploader::deploy_file( $post->ID, $zip_path, 'my-app.zip' );
		$this->assertIsArray( $deploy );
		$this->assertSame( 4, $deploy['files'] );
		$this->assertSame(
			strlen( $index_html ) + strlen( $style_css ) + strlen( $app_js ) + strlen( $logo_png ),
			$deploy['bytes']
		);
		$this->assert_no_leftover_temp_files();

		$site_dir = AISS_Storage::site_dir( $post->ID );
		// Junk ignored, single top-level directory hoisted, index.htm normalized to index.html.
		$this->assertFileExists( $site_dir . '/index.html' );
		$this->assertFileDoesNotExist( $site_dir . '/index.htm' );
		$this->assertDirectoryDoesNotExist( $site_dir . '/my-app' );
		$this->assertDirectoryDoesNotExist( $site_dir . '/__MACOSX' );
		$this->assertFileDoesNotExist( $site_dir . '/.DS_Store' );
		$this->assertFileExists( $site_dir . '/assets/style.css' );
		$this->assertFileExists( $site_dir . '/assets/app.js' );
		$this->assertFileExists( $site_dir . '/assets/logo.png' );

		// In private status, unauthenticated access to entry and sub-assets returns 404.
		foreach ( array( '/bob/zip-app/', '/bob/zip-app/assets/style.css', '/bob/zip-app/assets/app.js', '/bob/zip-app/assets/logo.png' ) as $uri ) {
			$denied = AISS_Router::dispatch(
				array(
					'method' => 'GET',
					'uri'    => $uri,
				)
			);
			$this->assertSame( 404, $denied['status'], 'Expected 404 for unauthenticated private request: ' . $uri );
		}

		// Exchange preview link token for path-scoped HttpOnly preview cookie.
		$token    = AISS_Token::link_token( $post );
		$exchange = AISS_Router::dispatch(
			array(
				'method' => 'GET',
				'uri'    => '/bob/zip-app/?' . AISS_Token::QUERY_ARG . '=' . rawurlencode( $token ),
			)
		);
		$this->assertSame( 302, $exchange['status'] );
		$this->assertSame( '/bob/zip-app/', $exchange['headers']['Location'] ?? null );
		$this->assertCount( 1, $exchange['cookies'] );

		$cookie = $exchange['cookies'][0];
		$this->assertSame( '/bob/zip-app/', $cookie['options']['path'] );
		$this->assertTrue( $cookie['options']['httponly'] );

		$auth_cookies = array(
			$cookie['name'] => $cookie['value'],
		);

		// With preview cookie, BOTH the entry page and all sub-assets return 200 with proper Content-Type.
		$expected_assets = array(
			'/bob/zip-app/'                 => array(
				'mime'    => 'text/html; charset=utf-8',
				'content' => $index_html,
			),
			'/bob/zip-app/assets/style.css' => array(
				'mime'    => 'text/css; charset=utf-8',
				'content' => $style_css,
			),
			'/bob/zip-app/assets/app.js'    => array(
				'mime'    => 'text/javascript; charset=utf-8',
				'content' => $app_js,
			),
			'/bob/zip-app/assets/logo.png'  => array(
				'mime'    => 'image/png',
				'content' => $logo_png,
			),
		);

		foreach ( $expected_assets as $uri => $spec ) {
			$res = AISS_Router::dispatch(
				array(
					'method'  => 'GET',
					'uri'     => $uri,
					'cookies' => $auth_cookies,
				)
			);
			$this->assertSame( 200, $res['status'], 'Expected 200 for authorized private asset: ' . $uri );
			$this->assertSame( $spec['mime'], $res['headers']['Content-Type'] ?? null, 'Unexpected Content-Type for: ' . $uri );
			$this->assertSame( 'nosniff', $res['headers']['X-Content-Type-Options'] ?? null );
			$this->assertNotNull( $res['file'] );
			$this->assertSame( $spec['content'], file_get_contents( $res['file'] ) );
		}
	}
}
