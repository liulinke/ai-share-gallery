<?php
declare(strict_types=1);

final class FeedbackTest extends AISS_TestCase {

	/** Minimal valid 1x1 PNG binary. */
	private function makeTempPng( string $prefix = 'fb_' ): string {
		$png = base64_decode(
			'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
		);
		$tmp = tempnam( sys_get_temp_dir(), $prefix );
		file_put_contents( $tmp, $png );
		return $tmp;
	}

	public function test_creator_submit_with_screenshot_and_site_isolation(): void {
		$admin = WpTestEnv::create_user(
			array(
				'user_login' => 'admin_fb',
				'caps'       => array( 'manage_options' => true ),
			)
		);
		$author_a = WpTestEnv::create_user(
			array(
				'user_login' => 'creator_a',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);
		$author_b = WpTestEnv::create_user(
			array(
				'user_login' => 'creator_b',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);

		$site_a = WpTestEnv::create_site(
			array(
				'post_author' => $author_a->ID,
				'post_title'  => 'A 的作品',
				'slug'        => 'site-a',
			),
			array( 'index.html' => '<h1>A</h1>' )
		);
		$site_b = WpTestEnv::create_site(
			array(
				'post_author' => $author_b->ID,
				'post_title'  => 'B 的作品',
				'slug'        => 'site-b',
			),
			array( 'index.html' => '<h1>B</h1>' )
		);

		$tmp_png = $this->makeTempPng();
		try {
			// Author A submits feedback with valid screenshot + own site.
			$fb_id = AISS_Feedback::submit(
				$author_a->ID,
				array(
					'category' => 'bug',
					'title'    => '上传按钮在 Safari 下对齐偏移',
					'body'     => "复现步骤：\n1. 打开新建站点页面\n2. 访问 /<用户名>/demo/",
					'site_id'  => $site_a->ID,
				),
				array(
					'name'     => array( 'screen.png' ),
					'tmp_name' => array( $tmp_png ),
					'error'    => array( UPLOAD_ERR_OK ),
					'size'     => array( filesize( $tmp_png ) ),
				)
			);
			$this->assertIsInt( $fb_id );
			$this->assertGreaterThan( 0, $fb_id );
			$this->assertSame( 'bug', get_post_meta( $fb_id, AISS_Feedback::META_CATEGORY, true ) );
			$this->assertSame( 'open', get_post_meta( $fb_id, AISS_Feedback::META_STATUS, true ) );
			$this->assertStringContainsString( '<用户名>', get_post( $fb_id )->post_content );
			$this->assertSame( $site_a->ID, (int) get_post_meta( $fb_id, AISS_Feedback::META_SITE_ID, true ) );

			$atts = get_post_meta( $fb_id, AISS_Feedback::META_ATTACHMENTS, true );
			$this->assertIsArray( $atts );
			$this->assertCount( 1, $atts );
			$fname = $atts[0]['file'];

			// Privacy: Author A & admin can view feedback and screenshot; Author B cannot.
			$this->assertTrue( AISS_Feedback::can_view_feedback( $fb_id, $author_a->ID ) );
			$this->assertTrue( AISS_Feedback::can_view_feedback( $fb_id, $admin->ID ) );
			$this->assertFalse( AISS_Feedback::can_view_feedback( $fb_id, $author_b->ID ) );

			$ok_a = AISS_Feedback::resolve_attachment( $fb_id, $fname, $author_a->ID );
			$this->assertIsArray( $ok_a );
			$this->assertFileExists( $ok_a['path'] );

			// Notification email includes both text body and screenshot attachment path.
			update_option( AISS_Settings::OPTION, array( 'support_email' => 'support@example.com' ) );
			$mail = AISS_Feedback::build_admin_email( $fb_id );
			$this->assertIsArray( $mail );
			$this->assertSame( 'support@example.com', $mail['to'] );
			$this->assertStringContainsString( '上传按钮在 Safari 下对齐偏移', $mail['subject'] );
			$this->assertStringContainsString( '打开新建站点页面', $mail['message'] );
			$this->assertSame( array( $ok_a['path'] ), $mail['attachments'] );

			$ok_admin = AISS_Feedback::resolve_attachment( $fb_id, $fname, $admin->ID );
			$this->assertIsArray( $ok_admin );

			$deny_b = AISS_Feedback::resolve_attachment( $fb_id, $fname, $author_b->ID );
			$this->assertInstanceOf( WP_Error::class, $deny_b );
			$this->assertSame( 'aiss_fb_forbidden', $deny_b->get_error_code() );

			// Path traversal attempt is rejected even for owner.
			$bad_file = AISS_Feedback::resolve_attachment( $fb_id, '../index.php', $author_a->ID );
			$this->assertInstanceOf( WP_Error::class, $bad_file );
			$this->assertSame( 'aiss_fb_bad_file', $bad_file->get_error_code() );

			// Trying to attach another creator's site silently resets site_id to 0.
			$fb_id_2 = AISS_Feedback::submit(
				$author_a->ID,
				array(
					'category' => 'ux',
					'title'    => '希望支持深色主题预览',
					'body'     => '详情描述',
					'site_id'  => $site_b->ID,
				)
			);
			$this->assertIsInt( $fb_id_2 );
			$this->assertSame( 0, (int) get_post_meta( $fb_id_2, AISS_Feedback::META_SITE_ID, true ) );
		} finally {
			@unlink( $tmp_png );
		}
	}

	public function test_validation_rejects_empty_fields_non_images_and_too_many_images(): void {
		$author = WpTestEnv::create_user(
			array(
				'user_login' => 'creator_val',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);

		$empty_title = AISS_Feedback::submit(
			$author->ID,
			array(
				'category' => 'bug',
				'title'    => '   ',
				'body'     => '内容',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $empty_title );
		$this->assertSame( 'aiss_fb_title_empty', $empty_title->get_error_code() );

		$empty_body = AISS_Feedback::submit(
			$author->ID,
			array(
				'category' => 'bug',
				'title'    => '标题',
				'body'     => '',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $empty_body );
		$this->assertSame( 'aiss_fb_body_empty', $empty_body->get_error_code() );

		// Disguised non-image file is rejected.
		$fake = tempnam( sys_get_temp_dir(), 'fake_img_' );
		file_put_contents( $fake, "<?php echo 'evil'; ?>" );
		try {
			$bad_img = AISS_Feedback::submit(
				$author->ID,
				array(
					'category' => 'bug',
					'title'    => '测试伪装图片',
					'body'     => '内容',
				),
				array(
					'name'     => array( 'evil.png' ),
					'tmp_name' => array( $fake ),
					'error'    => array( UPLOAD_ERR_OK ),
					'size'     => array( filesize( $fake ) ),
				)
			);
			$this->assertInstanceOf( WP_Error::class, $bad_img );
			$this->assertSame( 'aiss_fb_image_type', $bad_img->get_error_code() );
			$this->assertSame( 0, AISS_Feedback::count_open() );
		} finally {
			@unlink( $fake );
		}

		// More than MAX_IMAGES screenshots rejected.
		$tmps = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$tmps[] = $this->makeTempPng( 'many_' );
		}
		try {
			$too_many = AISS_Feedback::submit(
				$author->ID,
				array(
					'category' => 'bug',
					'title'    => '传 4 张图',
					'body'     => '内容',
				),
				array(
					'name'     => array( '1.png', '2.png', '3.png', '4.png' ),
					'tmp_name' => $tmps,
					'error'    => array( 0, 0, 0, 0 ),
					'size'     => array_map( 'filesize', $tmps ),
				)
			);
			$this->assertInstanceOf( WP_Error::class, $too_many );
			$this->assertSame( 'aiss_fb_too_many_images', $too_many->get_error_code() );
		} finally {
			foreach ( $tmps as $t ) {
				@unlink( $t );
			}
		}
	}

	public function test_admin_response_filtering_deletion_and_cleanup(): void {
		$admin = WpTestEnv::create_user(
			array(
				'user_login' => 'admin_mgr',
				'caps'       => array( 'manage_options' => true ),
			)
		);
		$author = WpTestEnv::create_user(
			array(
				'user_login' => 'creator_mgr',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);

		$tmp_png = $this->makeTempPng( 'del_' );
		try {
			$fb_id = AISS_Feedback::submit(
				$author->ID,
				array(
					'category' => 'feature',
					'title'    => '希望支持导出统计',
					'body'     => '详情描述',
				),
				array(
					'name'     => array( 'shot.png' ),
					'tmp_name' => array( $tmp_png ),
					'error'    => array( UPLOAD_ERR_OK ),
					'size'     => array( filesize( $tmp_png ) ),
				)
			);
			$this->assertIsInt( $fb_id );
			$this->assertSame( 1, AISS_Feedback::count_open() );

			// Non-admin cannot update or delete.
			$deny_upd = AISS_Feedback::update_admin_response( $fb_id, 'resolved', 'hack', $author->ID );
			$this->assertInstanceOf( WP_Error::class, $deny_upd );
			$deny_del = AISS_Feedback::delete_feedback( $fb_id, $author->ID );
			$this->assertInstanceOf( WP_Error::class, $deny_del );

			// Admin updates status and reply.
			$upd = AISS_Feedback::update_admin_response( $fb_id, 'resolved', '已在新版本上线，感谢建议！', $admin->ID );
			$this->assertTrue( $upd );
			$this->assertSame( 'resolved', get_post_meta( $fb_id, AISS_Feedback::META_STATUS, true ) );
			$this->assertSame( '已在新版本上线，感谢建议！', get_post_meta( $fb_id, AISS_Feedback::META_REPLY, true ) );
			$this->assertSame( 0, AISS_Feedback::count_open() );

			// Filtering by status & category works.
			$resolved = AISS_Feedback::list_feedback( array( 'status' => 'resolved', 'category' => 'feature' ) );
			$this->assertCount( 1, $resolved );
			$this->assertSame( $fb_id, $resolved[0]->ID );

			// Admin deletes feedback and screenshot directory is cleaned up.
			$dir = AISS_Feedback::item_dir( $fb_id );
			$this->assertDirectoryExists( $dir );
			$this->assertTrue( AISS_Feedback::delete_feedback( $fb_id, $admin->ID ) );
			$this->assertDirectoryDoesNotExist( $dir );
			$this->assertNull( get_post( $fb_id ) );
		} finally {
			@unlink( $tmp_png );
		}
	}

	public function test_rate_limit_and_feature_toggle(): void {
		$admin = WpTestEnv::create_user(
			array(
				'user_login' => 'admin_rl',
				'caps'       => array( 'manage_options' => true ),
			)
		);
		$author = WpTestEnv::create_user(
			array(
				'user_login' => 'creator_rl',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);

		// Creator can submit up to RATE_LIMIT_MAX (5) times per hour.
		for ( $i = 1; $i <= AISS_Feedback::RATE_LIMIT_MAX; $i++ ) {
			$res = AISS_Feedback::submit(
				$author->ID,
				array(
					'category' => 'other',
					'title'    => '反馈 #' . $i,
					'body'     => '内容 #' . $i,
				)
			);
			$this->assertIsInt( $res );
		}

		// 6th submission is rate-limited.
		$limited = AISS_Feedback::submit(
			$author->ID,
			array(
				'category' => 'other',
				'title'    => '第 6 条',
				'body'     => '应被限频',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $limited );
		$this->assertSame( 'aiss_fb_rate_limited', $limited->get_error_code() );

		// Turning off enable_beta_feedback blocks creators but allows admins.
		update_option( AISS_Settings::OPTION, array( 'enable_beta_feedback' => 0 ) );
		$author2 = WpTestEnv::create_user(
			array(
				'user_login' => 'creator_off',
				'caps'       => array( 'edit_ai_static_sites' => true ),
			)
		);
		$disabled = AISS_Feedback::submit(
			$author2->ID,
			array(
				'category' => 'bug',
				'title'    => '关闭后提交',
				'body'     => '应被拒绝',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $disabled );
		$this->assertSame( 'aiss_fb_disabled', $disabled->get_error_code() );

		$admin_ok = AISS_Feedback::submit(
			$admin->ID,
			array(
				'category' => 'bug',
				'title'    => '管理员测试提交',
				'body'     => '管理员豁免开关限制',
			)
		);
		$this->assertIsInt( $admin_ok );
	}

	public function test_admin_email_decodes_kses_entities_in_subject_without_double_escaping_html(): void {
		$author = WpTestEnv::create_user(
			array(
				'user_login'   => 'entity_creator',
				'display_name' => 'Entity Tester',
				'caps'         => array( 'edit_ai_static_sites' => true ),
			)
		);
		$site = WpTestEnv::create_site(
			array(
				'post_author' => $author->ID,
				'post_status' => 'publish',
				'post_title'  => '口播时长尺 &amp; 侧栏专注工作台',
				'slug'        => 'entity-site',
			)
		);
		$fb_id = wp_insert_post(
			array(
				'post_type'    => AISS_Feedback::POST_TYPE,
				'post_author'  => $author->ID,
				'post_title'   => '标题包含 &amp; 符号',
				'post_content' => '详情',
				'post_status'  => 'private',
			)
		);
		update_post_meta( $fb_id, AISS_Feedback::META_CATEGORY, 'bug' );
		update_post_meta( $fb_id, AISS_Feedback::META_SITE_ID, $site->ID );

		update_option( AISS_Settings::OPTION, array( 'support_email' => 'support@example.com' ) );
		$email = AISS_Feedback::build_admin_email( $fb_id );
		$this->assertIsArray( $email );
		$this->assertSame( '【内测反馈 · Bug 报告】标题包含 & 符号', $email['subject'] );
		$this->assertStringContainsString( '标题包含 &amp; 符号', $email['message'] );
		$this->assertStringNotContainsString( '&amp;amp;', $email['message'] );
		$this->assertStringContainsString( '口播时长尺 &amp; 侧栏专注工作台', $email['message'] );
	}
}
