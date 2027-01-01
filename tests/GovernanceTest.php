<?php
declare(strict_types=1);

final class GovernanceTest extends AISS_TestCase {

	public function test_invite_code_generation_registration_and_exhaustion(): void {
		$codes = AISS_Governance::generate_invites( 1, 1, '内测批次' );
		$this->assertCount( 1, $codes );
		$code = $codes[0];

		// Missing terms acceptance is rejected without consuming the invite.
		$err = AISS_Governance::register_creator(
			array(
				'invite_code'  => $code,
				'username'     => 'creator_a',
				'email'        => 'creator_a@example.com',
				'password'     => 'StrongPass123',
				'accept_terms' => '0',
				'ip'           => '203.0.113.10',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $err );
		$this->assertSame( 'aiss_terms_required', $err->get_error_code() );

		// Valid registration succeeds, creates author user, consumes invite, records terms audit trail.
		$ok = AISS_Governance::register_creator(
			array(
				'invite_code'  => $code,
				'username'     => 'creator_a',
				'display_name' => '创作者 A',
				'email'        => 'creator_a@example.com',
				'password'     => 'StrongPass123',
				'accept_terms' => '1',
				'ip'           => '203.0.113.10',
			)
		);
		$this->assertIsArray( $ok );
		$this->assertSame( 'creator_a', $ok['username'] );

		$rec = AISS_Governance::get_terms_record( $ok['user_id'] );
		$this->assertSame( AISS_Governance::TERMS_VERSION, $rec['version'] );
		$this->assertSame( '203.0.113.10', $rec['ip'] );
		$this->assertNotSame( '', $rec['accepted_at'] );

		// Reusing exhausted single-use invite fails.
		$again = AISS_Governance::register_creator(
			array(
				'invite_code'  => $code,
				'username'     => 'creator_b',
				'email'        => 'creator_b@example.com',
				'password'     => 'StrongPass123',
				'accept_terms' => '1',
				'ip'           => '203.0.113.11',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'aiss_invite_exhausted', $again->get_error_code() );
	}

	public function test_moderation_lock_forces_private_and_blocks_creator_republish(): void {
		$author = WpTestEnv::create_user(
			array(
				'user_login' => 'author1',
				'caps'       => array( 'edit_ai_static_sites' => true, 'publish_ai_static_sites' => true ),
			)
		);
		wp_set_current_user( $author->ID );

		$post = WpTestEnv::create_site(
			array(
				'post_author' => $author->ID,
				'slug'        => 'demo-site',
				'post_status' => 'publish',
			),
			array( 'index.html' => '<h1>ok</h1>' )
		);
		$this->assertSame( 'publish', get_post( $post->ID )->post_status );

		// Admin locks the site: status forced to private.
		$this->assertTrue( AISS_Governance::lock_site( $post->ID, '违规测试' ) );
		$this->assertTrue( AISS_Governance::is_locked( $post->ID ) );
		$this->assertSame( 'private', get_post( $post->ID )->post_status );

		// Creator attempting to re-publish via Publisher::update() is blocked.
		$res = AISS_Publisher::update( get_post( $post->ID ), array( 'visibility' => 'publish' ) );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'aiss_mod_locked', $res->get_error_code() );

		// Unlocking allows creator to publish again.
		AISS_Governance::unlock_site( $post->ID );
		$res2 = AISS_Publisher::update( get_post( $post->ID ), array( 'visibility' => 'publish' ) );
		$this->assertIsArray( $res2 );
		$this->assertSame( 'publish', $res2['post']->post_status );
	}

	public function test_per_user_quota_enforced_for_creators_and_exempt_for_admins(): void {
		update_option(
			AISS_Settings::OPTION,
			array(
				'max_sites_per_user'  => 1,
				'max_user_storage_mb' => 1,
			)
		);

		$creator = WpTestEnv::create_user(
			array(
				'user_login' => 'creator_q',
				'caps'       => array( 'edit_ai_static_sites' => true, 'publish_ai_static_sites' => true ),
			)
		);
		$admin   = WpTestEnv::create_user(
			array(
				'user_login' => 'admin_q',
				'caps'       => array( 'manage_options' => true, 'edit_ai_static_sites' => true, 'publish_ai_static_sites' => true ),
			)
		);

		WpTestEnv::create_site(
			array(
				'post_author' => $creator->ID,
				'slug'        => 'site-1',
				'post_status' => 'publish',
			),
			array( 'index.html' => '<h1>1</h1>' )
		);

		// Second site for creator hits site-count quota.
		$q_err = AISS_Governance::check_user_quota( $creator->ID, 0, 0, true );
		$this->assertInstanceOf( WP_Error::class, $q_err );
		$this->assertSame( 'aiss_user_site_quota', $q_err->get_error_code() );

		// Exceeding storage quota (2 MB > 1 MB) fails even on update.
		$s_err = AISS_Governance::check_user_quota( $creator->ID, 2 * MB_IN_BYTES, 0, false );
		$this->assertInstanceOf( WP_Error::class, $s_err );
		$this->assertSame( 'aiss_user_storage_quota', $s_err->get_error_code() );

		// Admin is exempt from both quotas.
		$this->assertTrue( AISS_Governance::check_user_quota( $admin->ID, 10 * MB_IN_BYTES, 0, true ) );
	}

	public function test_rate_limit_blocks_after_threshold(): void {
		$ip = '198.51.100.42';
		AISS_Governance::clear_rate_limit( 'login', $ip );
		$this->assertFalse( AISS_Governance::is_rate_limited( 'login', 3, $ip ) );

		AISS_Governance::hit_rate_limit( 'login', 900, $ip );
		AISS_Governance::hit_rate_limit( 'login', 900, $ip );
		AISS_Governance::hit_rate_limit( 'login', 900, $ip );
		$this->assertTrue( AISS_Governance::is_rate_limited( 'login', 3, $ip ) );

		AISS_Governance::clear_rate_limit( 'login', $ip );
		$this->assertFalse( AISS_Governance::is_rate_limited( 'login', 3, $ip ) );
	}

	public function test_invite_request_validation_email_payload_and_rate_limit(): void {
		$ip = '203.0.113.77';
		AISS_Governance::clear_rate_limit( 'invite_req', $ip );
		update_option( AISS_Settings::OPTION, array( 'invite_request_email' => 'invites@example.com' ) );

		$bad = AISS_Governance::submit_invite_request(
			array(
				'email' => 'not-an-email',
				'ip'    => $ip,
			)
		);
		$this->assertInstanceOf( WP_Error::class, $bad );
		$this->assertSame( 'aiss_invalid_email', $bad->get_error_code() );

		$ok = AISS_Governance::submit_invite_request(
			array(
				'email' => 'alice.creator@example.com',
				'note'  => '想用 DeepSeek 发布互动教学网页',
				'ip'    => $ip,
			)
		);
		$this->assertIsArray( $ok );
		$this->assertSame( 'alice.creator@example.com', $ok['email'] );
		$this->assertSame( 'invites@example.com', $ok['mail']['to'] );
		$this->assertSame( '申请邀请码', $ok['mail']['subject'] );
		$this->assertStringContainsString( 'alice.creator@example.com', $ok['mail']['message'] );
		$this->assertStringContainsString( 'DeepSeek', $ok['mail']['message'] );

		// Exhaust remaining quota up to INVITE_REQUEST_LIMIT and confirm next attempt is blocked.
		for ( $i = 1; $i < AISS_Governance::INVITE_REQUEST_LIMIT; $i++ ) {
			$r = AISS_Governance::submit_invite_request(
				array(
					'email' => 'u' . $i . '@example.com',
					'ip'    => $ip,
				)
			);
			$this->assertIsArray( $r );
		}
		$limited = AISS_Governance::submit_invite_request(
			array(
				'email' => 'blocked@example.com',
				'ip'    => $ip,
			)
		);
		$this->assertInstanceOf( WP_Error::class, $limited );
		$this->assertSame( 'aiss_rate_limited', $limited->get_error_code() );
	}
}
