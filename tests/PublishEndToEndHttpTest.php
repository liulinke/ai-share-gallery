<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Real local HTTP end-to-end integration tests connecting
 * skills/publish-static-site/scripts/publish.sh with the real
 * AISS_REST, AISS_Uploader, AISS_Router, and AISS_Token classes
 * over localhost TCP (zero mocks on the wire).
 */
final class PublishEndToEndHttpTest extends TestCase {

	private string $scriptPath;
	private string $routerPath;
	private string $tmpDir;
	private string $stateFile;
	private string $uploadDir;
	private int $port;
	private string $baseUrl;

	/** @var resource|null */
	private $serverProc = null;

	/** @var array<int, resource> */
	private array $serverPipes = array();

	private string $username = 'alice';
	private string $appPassword = 'test-app-pass-e2e-1234';

	protected function setUp(): void {
		parent::setUp();

		$root             = dirname( __DIR__ );
		$this->scriptPath = $root . '/skills/publish-static-site/scripts/publish.sh';
		$this->routerPath = __DIR__ . '/Support/local-http-router.php';
		$this->tmpDir     = rtrim( sys_get_temp_dir(), '/\\' ) . '/aiss-e2e-http-' . bin2hex( random_bytes( 6 ) );
		$this->uploadDir  = $this->tmpDir . '/uploads';
		$this->stateFile  = $this->tmpDir . '/state.json';

		mkdir( $this->uploadDir, 0777, true );
		mkdir( $this->tmpDir . '/home', 0777, true );

		$this->port    = $this->findFreePort();
		$this->baseUrl = 'http://127.0.0.1:' . $this->port;

		$this->seedInitialState();
		$this->startHttpServer();
	}

	protected function tearDown(): void {
		$this->stopHttpServer();
		$this->removeDir( $this->tmpDir );
		parent::tearDown();
	}

	private function findFreePort(): int {
		$sock = @stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
		if ( false === $sock ) {
			$this->fail( "Unable to bind ephemeral port: {$errstr} ({$errno})" );
		}
		$name = stream_socket_get_name( $sock, false );
		fclose( $sock );
		$parts = explode( ':', (string) $name );
		return (int) end( $parts );
	}

	private function seedInitialState(): void {
		$state = array(
			'home_url'      => $this->baseUrl,
			'blog_name'     => 'E2E Test WordPress',
			'options'       => array(
				AISS_Settings::OPTION => array(
					'preview_host'   => '127.0.0.1:' . $this->port,
					'preview_scheme' => 'http',
					'max_zip_mb'     => 20,
					'max_unzip_mb'   => 50,
					'max_files'      => 500,
				),
			),
			'salts'         => array(
				'auth'        => 'e2e-auth-salt-0123456789abcdef',
				'secure_auth' => 'e2e-secure-auth-salt-0123456789abcdef',
				'logged_in'   => 'e2e-logged-in-salt-0123456789abcdef',
				'nonce'       => 'e2e-nonce-salt-0123456789abcdef',
			),
			'app_passwords' => array(
				$this->username => $this->appPassword,
			),
			'next_user_id'  => 2,
			'next_post_id'  => 1,
			'users'         => array(
				array(
					'ID'            => 1,
					'user_login'    => $this->username,
					'user_nicename' => $this->username,
					'display_name'  => 'Alice Creator',
					'user_email'    => 'alice@example.com',
					'roles'         => array( 'author' ),
					'caps'          => array(),
				),
			),
			'posts'         => array(),
			'post_meta'     => array(),
		);

		file_put_contents( $this->stateFile, json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	private function startHttpServer(): void {
		$this->assertFileExists( $this->routerPath, 'local-http-router.php must exist' );

		$cmd = array(
			PHP_BINARY,
			'-S',
			'127.0.0.1:' . $this->port,
			$this->routerPath,
		);

		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$env = array_merge(
			$_ENV,
			array(
				'PATH'                => getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin',
				'AISS_E2E_STATE_FILE' => $this->stateFile,
				'AISS_E2E_UPLOAD_DIR' => $this->uploadDir,
			)
		);

		$proc = proc_open( $cmd, $descriptors, $pipes, dirname( __DIR__ ), $env );
		$this->assertIsResource( $proc, 'Failed to start php -S server' );

		fclose( $pipes[0] );
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$this->serverProc  = $proc;
		$this->serverPipes = $pipes;

		$deadline = microtime( true ) + 3.0;
		while ( microtime( true ) < $deadline ) {
			$status = proc_get_status( $proc );
			if ( ! $status['running'] ) {
				$stderr = stream_get_contents( $pipes[2] );
				$this->fail( 'php -S exited prematurely: ' . (string) $stderr );
			}
			$conn = @fsockopen( '127.0.0.1', $this->port, $errno, $errstr, 0.1 );
			if ( false !== $conn ) {
				fclose( $conn );
				return;
			}
			usleep( 25000 );
		}

		$this->fail( 'Timed out waiting for php -S on 127.0.0.1:' . $this->port );
	}

	private function stopHttpServer(): void {
		if ( is_resource( $this->serverProc ) ) {
			proc_terminate( $this->serverProc );
			foreach ( $this->serverPipes as $pipe ) {
				if ( is_resource( $pipe ) ) {
					@fclose( $pipe );
				}
			}
			$this->serverPipes = array();
			proc_close( $this->serverProc );
			$this->serverProc = null;
		}
	}

	/**
	 * @param string[]             $args
	 * @param array<string,string> $extraEnv
	 * @return array{code:int,stdout:string,stderr:string}
	 */
	private function runPublish( array $args, array $extraEnv = array() ): array {
		$cmd         = array_merge( array( 'bash', $this->scriptPath ), $args );
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$env = array_merge(
			array(
				'PATH'              => getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin',
				'HOME'              => $this->tmpDir . '/home',
				'AISS_SITE_URL'     => $this->baseUrl,
				'AISS_USERNAME'     => $this->username,
				'AISS_APP_PASSWORD' => $this->appPassword,
			),
			$extraEnv
		);

		$proc = proc_open( $cmd, $descriptors, $pipes, $this->tmpDir, $env );
		$this->assertIsResource( $proc );

		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $proc );

		return array(
			'code'   => $code,
			'stdout' => is_string( $stdout ) ? $stdout : '',
			'stderr' => is_string( $stderr ) ? $stderr : '',
		);
	}

	/**
	 * Execute curl against the live local server and return status, headers, and body.
	 *
	 * @param string[] $extraArgs
	 * @return array{code:int,status:int,headers:string,body:string,stderr:string}
	 */
	private function runCurl( string $url, array $extraArgs = array() ): array {
		$hdrFile  = $this->tmpDir . '/curl-hdr-' . bin2hex( random_bytes( 4 ) );
		$bodyFile = $this->tmpDir . '/curl-body-' . bin2hex( random_bytes( 4 ) );

		$cmd = array_merge(
			array( 'curl', '--noproxy', '*', '-sS', '-D', $hdrFile, '-o', $bodyFile, '-w', '%{http_code}' ),
			$extraArgs,
			array( $url )
		);

		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$env = array(
			'PATH' => getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin',
			'HOME' => $this->tmpDir . '/home',
		);

		$proc = proc_open( $cmd, $descriptors, $pipes, $this->tmpDir, $env );
		$this->assertIsResource( $proc );

		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $proc );

		$headers = is_file( $hdrFile ) ? (string) file_get_contents( $hdrFile ) : '';
		$body    = is_file( $bodyFile ) ? (string) file_get_contents( $bodyFile ) : '';
		@unlink( $hdrFile );
		@unlink( $bodyFile );

		return array(
			'code'    => $code,
			'status'  => (int) trim( (string) $stdout ),
			'headers' => $headers,
			'body'    => $body,
			'stderr'  => is_string( $stderr ) ? $stderr : '',
		);
	}

	private function removeDir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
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

	public function test_single_html_public_publish_passes_automatic_smoke_check_and_serves_content(): void {
		$htmlFile = $this->tmpDir . '/demo.html';
		$html     = "<!doctype html><html><body><h1>Hello E2E World</h1></body></html>\n";
		file_put_contents( $htmlFile, $html );

		$res = $this->runPublish(
			array( 'publish', $htmlFile, '--slug', 'my-demo', '--title', 'My Demo' )
		);

		$this->assertSame( 0, $res['code'], 'publish failed. stderr: ' . $res['stderr'] . ' stdout: ' . $res['stdout'] );
		$data = json_decode( $res['stdout'], true );
		$this->assertIsArray( $data );
		$this->assertGreaterThan( 0, $data['id'] );
		$this->assertSame( 'my-demo', $data['slug'] );
		$this->assertSame( 'My Demo', $data['title'] );
		$this->assertSame( 'publish', $data['visibility'] );
		$this->assertSame( $this->baseUrl . '/alice/my-demo/', $data['public_url'] );

		$fetched = $this->runCurl( $data['public_url'] );
		$this->assertSame( 0, $fetched['code'], 'curl failed: ' . $fetched['stderr'] );
		$this->assertSame( 200, $fetched['status'] );
		$this->assertSame( $html, $fetched['body'] );
	}

	public function test_slug_conflict_returns_49_with_existing_site_and_on_conflict_rename_creates_suffix(): void {
		$v1File = $this->tmpDir . '/v1.html';
		$v2File = $this->tmpDir . '/v2.html';
		$v1Html = "<!doctype html><h1>Version 1</h1>\n";
		$v2Html = "<!doctype html><h1>Version 2</h1>\n";
		file_put_contents( $v1File, $v1Html );
		file_put_contents( $v2File, $v2Html );

		// Initial publish establishes `my-demo`.
		$first = $this->runPublish(
			array( 'publish', $v1File, '--slug', 'my-demo', '--title', 'My Demo' )
		);
		$this->assertSame( 0, $first['code'], 'initial publish failed: ' . $first['stderr'] );
		$firstData = json_decode( $first['stdout'], true );
		$this->assertIsArray( $firstData );
		$firstId = (int) $firstData['id'];

		// Second publish with same slug triggers HTTP 409 -> exit code 49.
		$conflict = $this->runPublish(
			array( 'publish', $v2File, '--slug', 'my-demo', '--title', 'My Demo Duplicate' )
		);
		$this->assertSame( 49, $conflict['code'], 'expected exit 49 on 409 conflict. stderr: ' . $conflict['stderr'] );
		$conflictData = json_decode( $conflict['stdout'], true );
		$this->assertIsArray( $conflictData );
		$this->assertSame( 'aiss_slug_conflict', $conflictData['code'] );
		$this->assertSame( 409, $conflictData['data']['status'] );
		$this->assertSame( $firstId, $conflictData['data']['existing_site']['id'] );
		$this->assertSame( 'My Demo', $conflictData['data']['existing_site']['title'] );

		// Re-publish with --on-conflict rename creates `my-demo-2` and passes smoke check.
		$renamed = $this->runPublish(
			array( 'publish', $v2File, '--slug', 'my-demo', '--title', 'My Demo Renamed', '--on-conflict', 'rename' )
		);
		$this->assertSame( 0, $renamed['code'], 'rename publish failed: ' . $renamed['stderr'] );
		$renamedData = json_decode( $renamed['stdout'], true );
		$this->assertIsArray( $renamedData );
		$this->assertSame( 'my-demo-2', $renamedData['slug'] );
		$this->assertSame( $this->baseUrl . '/alice/my-demo-2/', $renamedData['public_url'] );

		$fetchedRenamed = $this->runCurl( $renamedData['public_url'] );
		$this->assertSame( 200, $fetchedRenamed['status'] );
		$this->assertSame( $v2Html, $fetchedRenamed['body'] );
	}

	public function test_same_session_update_replaces_html_content_atomically(): void {
		$v1File = $this->tmpDir . '/app-v1.html';
		$v2File = $this->tmpDir . '/app-v2.html';
		$v1Html = "<!doctype html><h1>Initial Release</h1>\n";
		$v2Html = "<!doctype html><h1>Updated Release v2</h1>\n";
		file_put_contents( $v1File, $v1Html );
		file_put_contents( $v2File, $v2Html );

		$pub = $this->runPublish(
			array( 'publish', $v1File, '--slug', 'live-app', '--title', 'Live App' )
		);
		$this->assertSame( 0, $pub['code'], 'publish failed: ' . $pub['stderr'] );
		$pubData = json_decode( $pub['stdout'], true );
		$postId  = (int) $pubData['id'];

		$upd = $this->runPublish(
			array( 'update', '--post-id', (string) $postId, $v2File )
		);
		$this->assertSame( 0, $upd['code'], 'update failed: ' . $upd['stderr'] . ' stdout: ' . $upd['stdout'] );
		$updData = json_decode( $upd['stdout'], true );
		$this->assertIsArray( $updData );
		$this->assertSame( $postId, $updData['id'] );
		$this->assertSame( 'live-app', $updData['slug'] );

		$fetched = $this->runCurl( $pubData['public_url'] );
		$this->assertSame( 200, $fetched['status'] );
		$this->assertSame( $v2Html, $fetched['body'] );
	}

	public function test_private_multifile_directory_preview_link_issues_httponly_cookie_and_serves_subassets(): void {
		$siteDir = $this->tmpDir . '/secret-site';
		mkdir( $siteDir . '/assets', 0777, true );
		$indexHtml = "<!doctype html><html><head><link rel=\"stylesheet\" href=\"./assets/style.css\"></head><body><h1>Secret App</h1></body></html>\n";
		$styleCss  = "body { background: #111; color: #eee; }\n";
		file_put_contents( $siteDir . '/index.html', $indexHtml );
		file_put_contents( $siteDir . '/assets/style.css', $styleCss );

		$pub = $this->runPublish(
			array( 'publish', $siteDir, '--slug', 'secret-app', '--title', 'Secret App', '--visibility', 'private' )
		);
		$this->assertSame( 0, $pub['code'], 'private publish failed: ' . $pub['stderr'] . ' stdout: ' . $pub['stdout'] );
		$data = json_decode( $pub['stdout'], true );
		$this->assertIsArray( $data );
		$this->assertSame( 'private', $data['visibility'] );
		$this->assertSame( 'secret-app', $data['slug'] );
		$this->assertSame( $this->baseUrl . '/alice/secret-app/', $data['public_url'] );
		$this->assertStringContainsString( 'aiss_preview=', $data['preview_url'] );

		// 1. Unauthenticated request to public_url must return 404.
		$unauth = $this->runCurl( $data['public_url'] );
		$this->assertSame( 404, $unauth['status'] );

		// 2. Requesting preview_url returns 302 + path-scoped HttpOnly cookie.
		$cookieJar = $this->tmpDir . '/cookies.txt';
		$exchange  = $this->runCurl( $data['preview_url'], array( '-c', $cookieJar ) );
		$this->assertSame( 302, $exchange['status'], 'Expected 302 from preview_url. headers: ' . $exchange['headers'] );
		$this->assertMatchesRegularExpression( '/^Set-Cookie:\s*aiss_pv_' . (int) $data['id'] . '=/im', $exchange['headers'] );
		$this->assertMatchesRegularExpression( '/^Set-Cookie:.*HttpOnly/im', $exchange['headers'] );

		// 3. Subsequent requests with the cookie jar return 200 for both index.html and assets/style.css.
		$indexResp = $this->runCurl( $data['public_url'], array( '-b', $cookieJar ) );
		$this->assertSame( 200, $indexResp['status'] );
		$this->assertSame( $indexHtml, $indexResp['body'] );

		$cssResp = $this->runCurl( $data['public_url'] . 'assets/style.css', array( '-b', $cookieJar ) );
		$this->assertSame( 200, $cssResp['status'] );
		$this->assertSame( $styleCss, $cssResp['body'] );
		$this->assertMatchesRegularExpression( '/^Content-Type:\s*text\/css/im', $cssResp['headers'] );
	}

	public function test_delete_moves_site_to_trash_and_subsequent_requests_return_404(): void {
		$htmlFile = $this->tmpDir . '/ephemeral.html';
		file_put_contents( $htmlFile, "<!doctype html><h1>Temporary</h1>\n" );

		$pub = $this->runPublish(
			array( 'publish', $htmlFile, '--slug', 'temp-site', '--title', 'Temp Site' )
		);
		$this->assertSame( 0, $pub['code'], 'publish failed: ' . $pub['stderr'] );
		$pubData = json_decode( $pub['stdout'], true );
		$postId  = (int) $pubData['id'];

		$before = $this->runCurl( $pubData['public_url'] );
		$this->assertSame( 200, $before['status'] );

		$del = $this->runPublish(
			array( 'delete', '--post-id', (string) $postId )
		);
		$this->assertSame( 0, $del['code'], 'delete failed: ' . $del['stderr'] . ' stdout: ' . $del['stdout'] );
		$delData = json_decode( $del['stdout'], true );
		$this->assertIsArray( $delData );
		$this->assertTrue( $delData['deleted'] );
		$this->assertTrue( $delData['trashed'] );
		$this->assertSame( $postId, $delData['id'] );

		$after = $this->runCurl( $pubData['public_url'] );
		$this->assertSame( 404, $after['status'] );
	}
}
