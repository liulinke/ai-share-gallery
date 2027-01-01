<?php
declare(strict_types=1);

require_once __DIR__ . '/Support/WpTestEnv.php';
require_once __DIR__ . '/wp-stubs.php';

WpTestEnv::reset();

require_once dirname( __DIR__ ) . '/ai-static-sites/ai-static-sites.php';
if ( class_exists( 'PHPUnit\Framework\TestCase' ) ) {
	require_once __DIR__ . '/TestCase.php';
}
