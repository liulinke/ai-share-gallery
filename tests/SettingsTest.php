<?php
declare(strict_types=1);

final class SettingsTest extends AISS_TestCase {

	public function test_sanitize_normalizes_valid_preview_host_and_rejects_invalid_or_same_as_main(): void {
		$valid = AISS_Settings::sanitize(
			array(
				'preview_host'   => '  HTTPS://Sites.Example.COM/ ',
				'preview_scheme' => 'http',
			)
		);
		$this->assertSame( 'sites.example.com', $valid['preview_host'] );
		$this->assertSame( 'http', $valid['preview_scheme'] );
		$this->assertSame( array(), get_settings_errors( AISS_Settings::OPTION ) );

		$invalid = AISS_Settings::sanitize(
			array(
				'preview_host'   => 'not a host:8080',
				'preview_scheme' => 'ftp',
			)
		);
		$this->assertSame( '', $invalid['preview_host'] );
		$this->assertSame( 'https', $invalid['preview_scheme'] );
		$codes = array_column( get_settings_errors( AISS_Settings::OPTION ), 'code' );
		$this->assertContains( 'host', $codes );

		// Main site in WpTestEnv is https://main.example.com
		WpTestEnv::reset();
		$same = AISS_Settings::sanitize(
			array(
				'preview_host' => 'https://main.example.com/',
			)
		);
		$this->assertSame( '', $same['preview_host'] );
		$codes = array_column( get_settings_errors( AISS_Settings::OPTION ), 'code' );
		$this->assertContains( 'host_same', $codes );
	}

	public function test_sanitize_clamps_quotas_filters_roles_and_rejects_dangerous_extra_extensions(): void {
		$out = AISS_Settings::sanitize(
			array(
				'extra_roles'      => array( 'contributor', 'administrator', 'unknown', 'subscriber' ),
				'max_zip_mb'       => 0,
				'max_unzip_mb'     => 99999,
				'max_files'        => -5,
				'extra_extensions' => '.kml, YAML; .php, phtml, .bad-ext, kml, tsv',
				'use_x_accel'      => '1',
				'x_accel_prefix'   => '/custom_internal/',
			)
		);

		$this->assertSame( array( 'contributor', 'subscriber' ), $out['extra_roles'] );
		$this->assertSame( 1, $out['max_zip_mb'] );
		$this->assertSame( 8192, $out['max_unzip_mb'] );
		$this->assertSame( 1, $out['max_files'] );
		$this->assertSame( 'kml yaml tsv', $out['extra_extensions'] );
		$this->assertSame( 1, $out['use_x_accel'] );
		$this->assertSame( '/custom_internal/', $out['x_accel_prefix'] );

		$codes = array_column( get_settings_errors( AISS_Settings::OPTION ), 'code' );
		$this->assertContains( 'ext_php', $codes );
		$this->assertContains( 'ext_phtml', $codes );

		// Invalid x_accel_prefix (missing trailing slash or containing ..) falls back to default.
		$fallback = AISS_Settings::sanitize(
			array(
				'use_x_accel'    => 0,
				'x_accel_prefix' => '/../escape/',
			)
		);
		$this->assertSame( 0, $fallback['use_x_accel'] );
		$this->assertSame( '/_ai_sites_internal/', $fallback['x_accel_prefix'] );
	}
}
