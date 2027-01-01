<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PublishScriptTest extends TestCase {

	private string $scriptPath;
	private string $tmpDir;

	protected function setUp(): void {
		parent::setUp();
		$this->scriptPath = dirname( __DIR__ ) . '/skills/publish-static-site/scripts/publish.sh';
		$this->tmpDir     = sys_get_temp_dir() . '/aiss-publish-test-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->tmpDir, 0777, true );
	}

	protected function tearDown(): void {
		$this->removeDir( $this->tmpDir );
		parent::tearDown();
	}

	/**
	 * @param string[]             $args
	 * @param array<string,string> $env
	 * @return array{code:int,stdout:string,stderr:string}
	 */
	private function runScript( array $args, array $env = array() ): array {
		$cmd = array_merge( array( 'bash', $this->scriptPath ), $args );
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);

		$baseEnv = array(
			'PATH' => getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin',
			'HOME' => $this->tmpDir . '/home',
		);
		if ( ! is_dir( $baseEnv['HOME'] ) ) {
			mkdir( $baseEnv['HOME'], 0777, true );
		}

		$process = proc_open( $cmd, $descriptors, $pipes, $this->tmpDir, array_merge( $baseEnv, $env ) );
		$this->assertIsResource( $process );

		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $process );

		return array(
			'code'   => $code,
			'stdout' => is_string( $stdout ) ? $stdout : '',
			'stderr' => is_string( $stderr ) ? $stderr : '',
		);
	}

	private function removeDir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = scandir( $dir );
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$this->removeDir( $path );
			} else {
				@unlink( $path );
			}
		}
		@rmdir( $dir );
	}

	public function test_check_paths_detects_root_relative_local_assets_and_ignores_safe_urls(): void {
		$siteDir = $this->tmpDir . '/site-bad';
		mkdir( $siteDir, 0777, true );
		file_put_contents(
			$siteDir . '/index.html',
			<<<'HTML'
<!doctype html>
<html>
<head>
  <link rel="stylesheet" href="/style.css">
  <link rel="stylesheet" href="https://cdn.example.com/a.css">
  <script src="//cdn.example.com/b.js"></script>
  <script src="./assets/app.js"></script>
  <script src="/assets/app.js"></script>
</head>
<body>
  <a href="#section">Jump</a>
  <a href="/#top">Top</a>
  <a href="/">Home</a>
  <a href="mailto:test@example.com">Mail</a>
  <img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=">
</body>
</html>
HTML
		);

		$result = $this->runScript( array( 'check-paths', $siteDir, '--json' ) );

		$this->assertSame( 2, $result['code'], 'Expected exit code 2 when root-relative paths exist. stderr: ' . $result['stderr'] );
		$decoded = json_decode( $result['stdout'], true );
		$this->assertIsArray( $decoded );
		$this->assertFalse( $decoded['clean'] );
		$this->assertSame( 2, $decoded['count'] );

		$urls = array_column( $decoded['matches'], 'url' );
		$this->assertSame( array( '/style.css', '/assets/app.js' ), $urls );
	}

	public function test_check_paths_exits_zero_when_all_urls_are_relative_or_external(): void {
		$siteDir = $this->tmpDir . '/site-clean';
		mkdir( $siteDir, 0777, true );
		file_put_contents(
			$siteDir . '/index.html',
			<<<'HTML'
<!doctype html>
<html>
<head>
  <link rel="stylesheet" href="./style.css">
  <link rel="stylesheet" href="https://cdn.example.com/a.css">
  <script src="//cdn.example.com/b.js"></script>
</head>
<body>
  <a href="#section">Jump</a>
</body>
</html>
HTML
		);

		$result = $this->runScript( array( 'check-paths', $siteDir, '--json' ) );

		$this->assertSame( 0, $result['code'], 'Expected exit code 0 for clean HTML. stderr: ' . $result['stderr'] );
		$decoded = json_decode( $result['stdout'], true );
		$this->assertIsArray( $decoded );
		$this->assertTrue( $decoded['clean'] );
		$this->assertSame( 0, $decoded['count'] );
	}

	public function test_package_excludes_sensitive_and_junk_files_from_zip(): void {
		$siteDir = $this->tmpDir . '/static-project';
		mkdir( $siteDir . '/assets', 0777, true );
		mkdir( $siteDir . '/.git/objects', 0777, true );
		mkdir( $siteDir . '/node_modules/pkg', 0777, true );
		mkdir( $siteDir . '/.phpunit.cache', 0777, true );
		mkdir( $siteDir . '/__MACOSX', 0777, true );

		file_put_contents( $siteDir . '/index.html', '<h1>Hello</h1>' );
		file_put_contents( $siteDir . '/assets/app.js', 'console.log(1);' );
		file_put_contents( $siteDir . '/.git/HEAD', 'ref: refs/heads/main' );
		file_put_contents( $siteDir . '/node_modules/pkg/index.js', 'module.exports = {};' );
		file_put_contents( $siteDir . '/.DS_Store', 'junk' );
		file_put_contents( $siteDir . '/assets/.DS_Store', 'junk' );
		file_put_contents( $siteDir . '/Thumbs.db', 'junk' );
		file_put_contents( $siteDir . '/desktop.ini', 'junk' );
		file_put_contents( $siteDir . '/.env', 'SECRET=1' );
		file_put_contents( $siteDir . '/.env.local', 'SECRET=2' );
		file_put_contents( $siteDir . '/private.pem', 'KEY' );
		file_put_contents( $siteDir . '/server.key', 'KEY' );
		file_put_contents( $siteDir . '/.phpunit.cache/test-results', '{}' );
		file_put_contents( $siteDir . '/__MACOSX/._index.html', 'junk' );

		$outZip = $this->tmpDir . '/out/site.zip';
		$result = $this->runScript( array( 'package', $siteDir, '--out', $outZip ) );

		$this->assertSame( 0, $result['code'], 'package failed: ' . $result['stderr'] );
		$this->assertFileExists( $outZip );

		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $outZip ) );
		$entries = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( is_string( $name ) && ! str_ends_with( $name, '/' ) ) {
				$entries[] = $name;
			}
		}
		$zip->close();
		sort( $entries );

		$this->assertSame( array( 'assets/app.js', 'index.html' ), $entries );
	}

	public function test_package_auto_detects_dist_when_package_json_present_without_root_index(): void {
		$projDir = $this->tmpDir . '/frontend-app';
		mkdir( $projDir . '/dist/assets', 0777, true );
		mkdir( $projDir . '/src', 0777, true );

		file_put_contents( $projDir . '/package.json', '{"name":"demo"}' );
		file_put_contents( $projDir . '/src/main.ts', 'export {};' );
		file_put_contents( $projDir . '/dist/index.html', '<h1>Built</h1>' );
		file_put_contents( $projDir . '/dist/assets/bundle.js', 'console.log("built");' );

		$outZip = $this->tmpDir . '/frontend.zip';
		$result = $this->runScript( array( 'package', $projDir, '--out', $outZip ) );

		$this->assertSame( 0, $result['code'], 'package auto-dist failed: ' . $result['stderr'] );
		$this->assertFileExists( $outZip );

		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $outZip ) );
		$entries = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( is_string( $name ) && ! str_ends_with( $name, '/' ) ) {
				$entries[] = $name;
			}
		}
		$zip->close();
		sort( $entries );

		$this->assertSame( array( 'assets/bundle.js', 'index.html' ), $entries );
	}

	public function test_vite_project_root_with_root_index_html_resolves_to_dist_in_package_and_check_paths(): void {
		$projDir = $this->tmpDir . '/vite-app';
		mkdir( $projDir . '/dist/assets', 0777, true );
		mkdir( $projDir . '/src', 0777, true );

		file_put_contents( $projDir . '/package.json', '{"name":"vite-demo","scripts":{"build":"vite build"}}' );
		file_put_contents(
			$projDir . '/index.html',
			'<!doctype html><html><body><script type="module" src="/src/main.tsx"></script></body></html>'
		);
		file_put_contents( $projDir . '/src/main.tsx', 'console.log("source");' );
		file_put_contents(
			$projDir . '/dist/index.html',
			'<!doctype html><html><body><script type="module" src="./assets/index.js"></script></body></html>'
		);
		file_put_contents( $projDir . '/dist/assets/index.js', 'console.log("built");' );

		// 1. check-paths resolves to dist/ (clean relative paths -> exit 0).
		$checkRes = $this->runScript( array( 'check-paths', $projDir, '--json' ) );
		$this->assertSame( 0, $checkRes['code'], 'Expected check-paths to resolve dist/ and exit 0. stderr: ' . $checkRes['stderr'] );
		$checkDecoded = json_decode( $checkRes['stdout'], true );
		$this->assertIsArray( $checkDecoded );
		$this->assertTrue( $checkDecoded['clean'] );
		$this->assertSame( 0, $checkDecoded['count'] );

		// 2. check-paths --no-auto-dist scans the root directory and catches /src/main.tsx (exit 2).
		$rawCheckRes = $this->runScript( array( 'check-paths', $projDir, '--no-auto-dist', '--json' ) );
		$this->assertSame( 2, $rawCheckRes['code'], 'Expected --no-auto-dist to scan root index.html. stderr: ' . $rawCheckRes['stderr'] );
		$rawDecoded = json_decode( $rawCheckRes['stdout'], true );
		$this->assertIsArray( $rawDecoded );
		$this->assertFalse( $rawDecoded['clean'] );
		$this->assertContains( '/src/main.tsx', array_column( $rawDecoded['matches'], 'url' ) );

		// 3. package resolves to dist/ even though root index.html exists.
		$outZip = $this->tmpDir . '/vite-dist.zip';
		$pkgRes = $this->runScript( array( 'package', $projDir, '--out', $outZip ) );
		$this->assertSame( 0, $pkgRes['code'], 'package vite root failed: ' . $pkgRes['stderr'] );
		$this->assertFileExists( $outZip );

		$zip = new ZipArchive();
		$this->assertTrue( true === $zip->open( $outZip ) );
		$entries = array();
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( is_string( $name ) && ! str_ends_with( $name, '/' ) ) {
				$entries[] = $name;
			}
		}
		$indexHtml = $zip->getFromName( 'index.html' );
		$zip->close();
		sort( $entries );

		$this->assertSame( array( 'assets/index.js', 'index.html' ), $entries );
		$this->assertIsString( $indexHtml );
		$this->assertStringContainsString( './assets/index.js', $indexHtml );
	}

	public function test_package_single_html_copies_file_to_out(): void {
		$htmlFile = $this->tmpDir . '/landing.html';
		file_put_contents( $htmlFile, '<h1>Landing</h1>' );

		$outFile = $this->tmpDir . '/out/landing.html';
		$result  = $this->runScript( array( 'package', $htmlFile, '--out', $outFile ) );

		$this->assertSame( 0, $result['code'], 'package single html failed: ' . $result['stderr'] );
		$this->assertFileExists( $outFile );
		$this->assertSame( '<h1>Landing</h1>', file_get_contents( $outFile ) );
		$this->assertSame( $outFile, trim( $result['stdout'] ) );
	}

	/**
	 * Creates a fake `curl` executable in a temp bin directory that records invocations
	 * and replays scripted responses from a queue file.
	 *
	 * @param array<int,array{status:int,body:string}> $responses
	 * @return array{binDir:string,logFile:string,cfgLogFile:string}
	 */
	private function createFakeCurl( array $responses ): array {
		$binDir     = $this->tmpDir . '/fake-bin-' . bin2hex( random_bytes( 3 ) );
		$logFile    = $binDir . '/curl.log';
		$cfgLogFile = $binDir . '/curl-cfg.log';
		$respFile   = $binDir . '/responses.json';
		$idxFile    = $binDir . '/idx';
		mkdir( $binDir, 0777, true );
		file_put_contents( $respFile, json_encode( $responses ) );
		file_put_contents( $idxFile, '0' );

		$phpBin = PHP_BINARY;
		$script = <<<BASH
#!/usr/bin/env bash
exec "$phpBin" -r '
\$logFile    = \$argv[1];
\$cfgLogFile = \$argv[2];
\$respFile   = \$argv[3];
\$idxFile    = \$argv[4];
\$args       = array_slice(\$argv, 5);

file_put_contents(\$logFile, json_encode(\$args) . "\n", FILE_APPEND);

\$responses = json_decode(file_get_contents(\$respFile), true);
\$idx = (int) file_get_contents(\$idxFile);
file_put_contents(\$idxFile, (string) (\$idx + 1));
\$resp = \$responses[\$idx] ?? array("status" => 200, "body" => "{}");

\$outFile = null;
\$writeFmt = null;
for (\$i = 0; \$i < count(\$args); \$i++) {
    if (\$args[\$i] === "-o" && isset(\$args[\$i + 1])) {
        \$outFile = \$args[\$i + 1];
        \$i++;
    } elseif (\$args[\$i] === "-w" && isset(\$args[\$i + 1])) {
        \$writeFmt = \$args[\$i + 1];
        \$i++;
    } elseif (\$args[\$i] === "-K" && isset(\$args[\$i + 1])) {
        \$cfgPath = \$args[\$i + 1];
        \$entry = array(
            "path"    => \$cfgPath,
            "perms"   => is_file(\$cfgPath) ? sprintf("%04o", fileperms(\$cfgPath) & 0777) : "",
            "content" => is_file(\$cfgPath) ? (string) file_get_contents(\$cfgPath) : "",
        );
        file_put_contents(\$cfgLogFile, json_encode(\$entry) . "\n", FILE_APPEND);
        \$i++;
    }
}

if (\$outFile !== null && \$outFile !== "/dev/null") {
    file_put_contents(\$outFile, \$resp["body"]);
} elseif (\$outFile === null) {
    echo \$resp["body"];
}

if (\$writeFmt !== null) {
    echo str_replace("%{http_code}", (string) \$resp["status"], \$writeFmt);
}
exit(0);
' "$logFile" "$cfgLogFile" "$respFile" "$idxFile" "\$@"
BASH;

		file_put_contents( $binDir . '/curl', $script );
		chmod( $binDir . '/curl', 0755 );

		return array(
			'binDir'     => $binDir,
			'logFile'    => $logFile,
			'cfgLogFile' => $cfgLogFile,
		);
	}

	public function test_credentials_env_overrides_credentials_file(): void {
		$credFile = $this->tmpDir . '/creds';
		file_put_contents(
			$credFile,
			"AISS_SITE_URL=https://file.example.com/\nAISS_USERNAME=fileuser\nAISS_APP_PASSWORD=\"file pass 1234\"\n"
		);
		chmod( $credFile, 0600 );

		$fake = $this->createFakeCurl(
			array(
				array(
					'status' => 200,
					'body'   => '{"sites":[]}',
				),
			)
		);

		$result = $this->runScript(
			array( 'list' ),
			array(
				'PATH'                 => $fake['binDir'] . ':' . ( getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin' ),
				'AISS_CREDENTIALS_FILE' => $credFile,
				'AISS_USERNAME'        => 'envuser',
			)
		);

		$this->assertSame( 0, $result['code'], 'list failed: ' . $result['stderr'] );
		$this->assertSame( '{"sites":[]}', trim( $result['stdout'] ) );

		$lines = file( $fake['logFile'], FILE_IGNORE_NEW_LINES );
		$this->assertCount( 1, $lines );
		$curlArgs = json_decode( $lines[0], true );
		$this->assertNotContains( '-u', $curlArgs, 'Credentials must not be passed via -u on argv' );
		$this->assertNotContains( 'envuser:file pass 1234', $curlArgs, 'Credentials must not appear in argv' );
		$this->assertContains( '-K', $curlArgs, 'Credentials must be passed via -K config file' );
		$this->assertContains( 'https://file.example.com/wp-json/ai-static-sites/v1/sites', $curlArgs );

		$this->assertFileExists( $fake['cfgLogFile'] );
		$cfgLines = file( $fake['cfgLogFile'], FILE_IGNORE_NEW_LINES );
		$this->assertCount( 1, $cfgLines );
		$cfgEntry = json_decode( $cfgLines[0], true );
		$this->assertSame( '0600', $cfgEntry['perms'] );
		$this->assertSame( "user = \"envuser:file pass 1234\"\n", $cfgEntry['content'] );
		$this->assertFileDoesNotExist( $cfgEntry['path'], 'Temp curl auth config must be cleaned up on exit' );
	}

	public function test_missing_credentials_fails_clearly_without_leaking_secrets(): void {
		$secret = 'super-secret-app-password-xyz';
		$result = $this->runScript(
			array( 'list' ),
			array(
				'AISS_CREDENTIALS_FILE' => $this->tmpDir . '/nonexistent-creds',
				'AISS_APP_PASSWORD'     => $secret,
			)
		);

		$this->assertNotSame( 0, $result['code'] );
		$this->assertStringContainsString( 'AISS_SITE_URL', $result['stderr'] );
		$this->assertStringContainsString( 'AISS_USERNAME', $result['stderr'] );
		$this->assertStringNotContainsString( $secret, $result['stdout'] . $result['stderr'] );
	}

	public function test_publish_defaults_to_public_and_runs_smoke_check(): void {
		$siteDir = $this->tmpDir . '/pub-site';
		mkdir( $siteDir, 0777, true );
		file_put_contents( $siteDir . '/index.html', '<h1>Hi</h1>' );

		$pubResponse = json_encode(
			array(
				'id'         => 42,
				'slug'       => 'pub-site',
				'visibility' => 'publish',
				'public_url' => 'https://pages.example.com/u/alice/pub-site/',
			)
		);

		$fake = $this->createFakeCurl(
			array(
				array( 'status' => 201, 'body' => $pubResponse ),
				array( 'status' => 200, 'body' => '<h1>Hi</h1>' ),
			)
		);

		$result = $this->runScript(
			array( 'publish', $siteDir, '--title', 'Pub Site' ),
			array(
				'PATH'              => $fake['binDir'] . ':' . ( getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin' ),
				'AISS_SITE_URL'     => 'https://wp.example.com',
				'AISS_USERNAME'     => 'alice',
				'AISS_APP_PASSWORD' => 'app-pass',
			)
		);

		$this->assertSame( 0, $result['code'], 'publish failed: ' . $result['stderr'] );
		$decoded = json_decode( $result['stdout'], true );
		$this->assertSame( 42, $decoded['id'] );

		$lines = file( $fake['logFile'], FILE_IGNORE_NEW_LINES );
		$this->assertCount( 2, $lines );
		$pubArgs   = json_decode( $lines[0], true );
		$smokeArgs = json_decode( $lines[1], true );
		$this->assertContains( 'visibility=publish', $pubArgs );
		$this->assertContains( 'on_conflict=error', $pubArgs );
		$this->assertContains( 'title=Pub Site', $pubArgs );
		$this->assertContains( 'https://pages.example.com/u/alice/pub-site/', $smokeArgs );
	}

	public function test_publish_exits_49_and_outputs_conflict_json_on_http_409(): void {
		$htmlFile = $this->tmpDir . '/demo.html';
		file_put_contents( $htmlFile, '<h1>Demo</h1>' );

		$conflictBody = json_encode(
			array(
				'code'          => 'aiss_slug_conflict',
				'message'       => 'Slug already exists',
				'existing_site' => array(
					'id'         => 19,
					'slug'       => 'demo',
					'title'      => 'Demo',
					'public_url' => 'https://pages.example.com/u/alice/demo/',
				),
			)
		);

		$fake = $this->createFakeCurl(
			array(
				array( 'status' => 409, 'body' => $conflictBody ),
			)
		);

		$result = $this->runScript(
			array( 'publish', $htmlFile, '--slug', 'demo' ),
			array(
				'PATH'              => $fake['binDir'] . ':' . ( getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin' ),
				'AISS_SITE_URL'     => 'https://wp.example.com',
				'AISS_USERNAME'     => 'alice',
				'AISS_APP_PASSWORD' => 'app-pass',
			)
		);

		$this->assertSame( 49, $result['code'], 'Expected exit code 49 on 409 conflict' );
		$decoded = json_decode( $result['stdout'], true );
		$this->assertSame( 19, $decoded['existing_site']['id'] );
	}

	public function test_publish_fails_when_public_smoke_check_returns_non_200(): void {
		$htmlFile = $this->tmpDir . '/broken.html';
		file_put_contents( $htmlFile, '<h1>Broken</h1>' );

		$pubResponse = json_encode(
			array(
				'id'         => 55,
				'visibility' => 'publish',
				'public_url' => 'https://pages.example.com/u/alice/broken/',
			)
		);

		$fake = $this->createFakeCurl(
			array(
				array( 'status' => 201, 'body' => $pubResponse ),
				array( 'status' => 404, 'body' => 'Not Found' ),
			)
		);

		$result = $this->runScript(
			array( 'publish', $htmlFile ),
			array(
				'PATH'              => $fake['binDir'] . ':' . ( getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin' ),
				'AISS_SITE_URL'     => 'https://wp.example.com',
				'AISS_USERNAME'     => 'alice',
				'AISS_APP_PASSWORD' => 'app-pass',
			)
		);

		$this->assertNotSame( 0, $result['code'] );
		$this->assertStringContainsString( '404', $result['stderr'] );
	}

	public function test_update_and_delete_call_expected_endpoints(): void {
		$fake = $this->createFakeCurl(
			array(
				array(
					'status' => 200,
					'body'   => '{"id":42,"visibility":"private","preview_url":"https://wp.example.com/?p=42"}',
				),
				array(
					'status' => 200,
					'body'   => '{"deleted":true,"id":42}',
				),
			)
		);

		$env = array(
			'PATH'              => $fake['binDir'] . ':' . ( getenv( 'PATH' ) ?: '/usr/local/bin:/usr/bin:/bin' ),
			'AISS_SITE_URL'     => 'https://wp.example.com',
			'AISS_USERNAME'     => 'alice',
			'AISS_APP_PASSWORD' => 'app-pass',
		);

		$updateRes = $this->runScript( array( 'update', '--post-id', '42', '--visibility', 'private' ), $env );
		$this->assertSame( 0, $updateRes['code'], 'update failed: ' . $updateRes['stderr'] );

		$deleteRes = $this->runScript( array( 'delete', '--post-id', '42', '--force' ), $env );
		$this->assertSame( 0, $deleteRes['code'], 'delete failed: ' . $deleteRes['stderr'] );

		$lines = file( $fake['logFile'], FILE_IGNORE_NEW_LINES );
		$this->assertCount( 2, $lines );
		$updateArgs = json_decode( $lines[0], true );
		$deleteArgs = json_decode( $lines[1], true );

		$this->assertContains( 'https://wp.example.com/wp-json/ai-static-sites/v1/sites/42', $updateArgs );
		$this->assertContains( 'visibility=private', $updateArgs );
		$this->assertContains( 'DELETE', $deleteArgs );
		$this->assertContains( 'https://wp.example.com/wp-json/ai-static-sites/v1/sites/42?force=true', $deleteArgs );
	}
}
