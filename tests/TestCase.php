<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase as PhpUnitTestCase;

abstract class AISS_TestCase extends PhpUnitTestCase {

	protected function setUp(): void {
		parent::setUp();
		WpTestEnv::reset();
	}

	protected function tearDown(): void {
		WpTestEnv::cleanup();
		parent::tearDown();
	}
}
