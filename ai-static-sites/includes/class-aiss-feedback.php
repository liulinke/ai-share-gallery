<?php
defined( 'ABSPATH' ) || exit;

/**
 * Beta feedback module for logged-in creators and administrators:
 *  - Creators submit feedback (category, title, description, optional related site, up to 3 screenshots).
 *  - Creators view only their own submission history, processing status, and admin replies.
 *  - Administrators filter, inspect screenshots, update status/reply, and delete feedback.
 *  - Screenshots are stored under {uploads}/ai-sites/.feedback/{id}/ (blocked by Nginx) and served via authenticated admin-post endpoint.
 */
class AISS_Feedback {

	const POST_TYPE = 'aiss_feedback';

	const META_CATEGORY    = '_aiss_fb_category';
	const META_STATUS      = '_aiss_fb_status';
	const META_SITE_ID     = '_aiss_fb_site_id';
	const META_REPLY       = '_aiss_fb_reply';
	const META_REPLIED_AT  = '_aiss_fb_replied_at';
	const META_REPLIED_BY  = '_aiss_fb_replied_by';
	const META_ATTACHMENTS = '_aiss_fb_attachments';

	const MAX_IMAGES        = 3;
	const MAX_IMAGE_BYTES   = 5242880; // 5 MB
	const MAX_TITLE_LEN     = 120;
	const MAX_BODY_LEN      = 5000;
	const RATE_LIMIT_MAX    = 5;
	const RATE_LIMIT_WINDOW = 3600; // 1 hour

	const NONCE_SUBMIT = 'aiss_feedback_submit';
	const NONCE_UPDATE = 'aiss_feedback_update';
	const NONCE_DELETE = 'aiss_feedback_delete';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
	}

	public static function init_admin() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_aiss_feedback_submit', array( __CLASS__, 'handle_submit' ) );
		add_action( 'admin_post_aiss_feedback_update', array( __CLASS__, 'handle_update' ) );
		add_action( 'admin_post_aiss_feedback_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_aiss_feedback_image', array( __CLASS__, 'handle_image' ) );
	}

	public static function register_post_type() {
		if ( ! function_exists( 'register_post_type' ) ) {
			return;
		}
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => '内测反馈',
					'singular_name' => '内测反馈',
				),
				'public'          => false,
				'show_ui'         => false,
				'show_in_menu'    => false,
				'show_in_rest'    => false,
				'rewrite'         => false,
				'query_var'       => false,
				'supports'        => array( 'title', 'editor', 'author' ),
				'capability_type' => 'post',
				'map_meta_cap'    => true,
			)
		);
	}

	/** Whether beta feedback is enabled for non-admin creators. */
	public static function is_enabled() {
		return (bool) AISS_Settings::get( 'enable_beta_feedback' );
	}

	/** @return array<string, string> */
	public static function categories() {
		return array(
			'bug'     => 'Bug 报告',
			'feature' => '功能建议',
			'ux'      => '体验问题',
			'other'   => '其他',
		);
	}

	/** @return array<string, string> */
	public static function statuses() {
		return array(
			'open'        => '待处理',
			'in_progress' => '处理中',
			'resolved'    => '已解决',
			'wontfix'     => '暂不采纳',
		);
	}

	/** @return array<string, string> */
	public static function allowed_image_mimes() {
		return array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/webp' => 'webp',
		);
	}

	/* ==================================================================
	 * Storage & Rate Limiting Helpers
	 * ================================================================== */

	public static function base_dir() {
		return AISS_Storage::base_dir() . '/.feedback';
	}

	public static function item_dir( $feedback_id ) {
		return self::base_dir() . '/' . absint( $feedback_id );
	}

	private static function ensure_item_dir( $feedback_id ) {
		AISS_Storage::ensure_base_dir();
		$base = self::base_dir();
		$dir  = self::item_dir( $feedback_id );
		foreach ( array( $base, $dir ) as $d ) {
			if ( ! is_dir( $d ) ) {
				wp_mkdir_p( $d );
			}
		}
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			@file_put_contents( $base . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
		}
		if ( ! file_exists( $base . '/index.php' ) ) {
			@file_put_contents( $base . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore
		}
		return is_dir( $dir ) && wp_is_writable( $dir );
	}

	private static function rate_key( $user_id ) {
		return 'aiss_fb_rl_' . absint( $user_id );
	}

	public static function is_user_rate_limited( $user_id ) {
		return (int) get_transient( self::rate_key( $user_id ) ) >= self::RATE_LIMIT_MAX;
	}

	private static function hit_user_rate_limit( $user_id ) {
		$key   = self::rate_key( $user_id );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, self::RATE_LIMIT_WINDOW );
		return $count;
	}

	/* ==================================================================
	 * Core Business Operations
	 * ================================================================== */

	/**
	 * Validate and persist a beta feedback submission.
	 *
	 * @param int   $user_id Submitter user ID.
	 * @param array $data    Keys: category, title, body, site_id.
	 * @param array $files   Either PHP multi-file $_FILES['images'] structure or a list of {name, tmp_name, error, size}.
	 * @return int|WP_Error  Created feedback post ID on success.
	 */
	public static function submit( $user_id, array $data, array $files = array() ) {
		$user_id = absint( $user_id );
		$user    = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'aiss_fb_unauth', '请先登录后再提交反馈。' );
		}

		$is_admin = user_can( $user_id, 'manage_options' );
		if ( ! $is_admin && ! user_can( $user_id, 'edit_ai_static_sites' ) ) {
			return new WP_Error( 'aiss_fb_forbidden', '当前账号无权提交内测反馈。' );
		}
		if ( ! $is_admin && ! self::is_enabled() ) {
			return new WP_Error( 'aiss_fb_disabled', '内测反馈通道当前已关闭。' );
		}
		if ( ! $is_admin && self::is_user_rate_limited( $user_id ) ) {
			return new WP_Error( 'aiss_fb_rate_limited', '提交过于频繁，每小时最多提交 ' . self::RATE_LIMIT_MAX . ' 条反馈，请稍后再试。' );
		}

		$categories = self::categories();
		$category   = isset( $data['category'] ) ? sanitize_key( (string) $data['category'] ) : 'bug';
		if ( ! isset( $categories[ $category ] ) ) {
			$category = 'other';
		}

		$title = isset( $data['title'] ) ? trim( sanitize_text_field( (string) $data['title'] ) ) : '';
		if ( '' === $title ) {
			return new WP_Error( 'aiss_fb_title_empty', '请填写反馈标题。' );
		}
		if ( self::str_len( $title ) > self::MAX_TITLE_LEN ) {
			return new WP_Error( 'aiss_fb_title_long', '反馈标题不能超过 ' . self::MAX_TITLE_LEN . ' 个字。' );
		}

		$body = isset( $data['body'] ) ? trim( self::sanitize_multiline( (string) $data['body'] ) ) : '';
		if ( '' === $body ) {
			return new WP_Error( 'aiss_fb_body_empty', '请填写详细描述。' );
		}
		if ( self::str_len( $body ) > self::MAX_BODY_LEN ) {
			return new WP_Error( 'aiss_fb_body_long', '详细描述不能超过 ' . self::MAX_BODY_LEN . ' 个字。' );
		}

		$site_id = isset( $data['site_id'] ) ? absint( $data['site_id'] ) : 0;
		if ( $site_id > 0 ) {
			$site = get_post( $site_id );
			if ( ! $site || AISS_POST_TYPE !== $site->post_type || ( ! $is_admin && (int) $site->post_author !== $user_id ) ) {
				$site_id = 0;
			}
		}

		// Validate uploaded screenshots before creating the post.
		$validated_images = self::validate_uploaded_images( $files );
		if ( is_wp_error( $validated_images ) ) {
			return $validated_images;
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'private',
				'post_author'  => $user_id,
				'post_title'   => $title,
				'post_content' => $body,
			),
			true
		);
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return is_wp_error( $post_id ) ? $post_id : new WP_Error( 'aiss_fb_save_failed', '保存反馈失败，请重试。' );
		}

		$saved_attachments = array();
		if ( ! empty( $validated_images ) ) {
			if ( ! self::ensure_item_dir( $post_id ) ) {
				wp_delete_post( $post_id, true );
				return new WP_Error( 'aiss_fb_storage_failed', '无法创建截图存储目录，请联系管理员。' );
			}
			$dir = self::item_dir( $post_id );
			foreach ( $validated_images as $idx => $img ) {
				$token    = bin2hex( random_bytes( 8 ) );
				$filename = sprintf( 'img-%d-%s.%s', $idx + 1, $token, $img['ext'] );
				$dest     = $dir . '/' . $filename;
				$copied   = is_uploaded_file( $img['tmp_name'] )
					? @move_uploaded_file( $img['tmp_name'], $dest ) // phpcs:ignore
					: @copy( $img['tmp_name'], $dest ); // phpcs:ignore
				if ( ! $copied ) {
					AISS_Storage::rrmdir( $dir );
					wp_delete_post( $post_id, true );
					return new WP_Error( 'aiss_fb_copy_failed', '保存截图失败，请重试。' );
				}
				$saved_attachments[] = array(
					'file' => $filename,
					'name' => $img['name'],
					'mime' => $img['mime'],
					'size' => (int) filesize( $dest ),
				);
			}
		}

		update_post_meta( $post_id, self::META_CATEGORY, $category );
		update_post_meta( $post_id, self::META_STATUS, 'open' );
		update_post_meta( $post_id, self::META_SITE_ID, $site_id );
		update_post_meta( $post_id, self::META_REPLY, '' );
		if ( ! empty( $saved_attachments ) ) {
			update_post_meta( $post_id, self::META_ATTACHMENTS, $saved_attachments );
		}

		if ( ! $is_admin ) {
			self::hit_user_rate_limit( $user_id );
		}

		self::notify_admin( $post_id );

		return (int) $post_id;
	}

	/**
	 * Normalize and validate uploaded screenshot files without moving them yet.
	 *
	 * @param array $files Raw $_FILES['images'] or list of file arrays.
	 * @return array<int, array{tmp_name:string,name:string,mime:string,ext:string,size:int}>|WP_Error
	 */
	public static function validate_uploaded_images( array $files ) {
		$items = self::normalize_files( $files );
		if ( empty( $items ) ) {
			return array();
		}
		if ( count( $items ) > self::MAX_IMAGES ) {
			return new WP_Error( 'aiss_fb_too_many_images', '最多只能上传 ' . self::MAX_IMAGES . ' 张截图。' );
		}

		$allowed   = self::allowed_image_mimes();
		$validated = array();
		foreach ( $items as $item ) {
			$err = isset( $item['error'] ) ? (int) $item['error'] : UPLOAD_ERR_NO_FILE;
			if ( UPLOAD_ERR_NO_FILE === $err ) {
				continue;
			}
			if ( UPLOAD_ERR_OK !== $err ) {
				return new WP_Error( 'aiss_fb_upload_err', '截图上传失败（错误码 ' . $err . '），请重试。' );
			}
			$tmp = isset( $item['tmp_name'] ) ? (string) $item['tmp_name'] : '';
			if ( '' === $tmp || ! is_file( $tmp ) ) {
				return new WP_Error( 'aiss_fb_upload_missing', '上传的截图临时文件不存在。' );
			}
			$size = (int) filesize( $tmp );
			if ( $size <= 0 ) {
				return new WP_Error( 'aiss_fb_image_empty', '截图文件为空。' );
			}
			if ( $size > self::MAX_IMAGE_BYTES ) {
				return new WP_Error( 'aiss_fb_image_large', '单张截图不能超过 5 MB。' );
			}

			$mime = self::detect_image_mime( $tmp );
			if ( ! isset( $allowed[ $mime ] ) ) {
				return new WP_Error( 'aiss_fb_image_type', '截图仅支持 JPG、PNG、WebP 格式。' );
			}

			$orig_name   = isset( $item['name'] ) ? sanitize_file_name( (string) $item['name'] ) : '';
			$validated[] = array(
				'tmp_name' => $tmp,
				'name'     => '' !== $orig_name ? $orig_name : ( 'screenshot.' . $allowed[ $mime ] ),
				'mime'     => $mime,
				'ext'      => $allowed[ $mime ],
				'size'     => $size,
			);
		}
		return $validated;
	}

	/**
	 * Admin updates status and reply for a feedback item.
	 *
	 * @return true|WP_Error
	 */
	public static function update_admin_response( $feedback_id, $status, $reply, $admin_id ) {
		$admin_id = absint( $admin_id );
		if ( ! user_can( $admin_id, 'manage_options' ) ) {
			return new WP_Error( 'aiss_fb_forbidden', '仅管理员可以更新反馈状态与回复。' );
		}
		$post = get_post( absint( $feedback_id ) );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'aiss_fb_not_found', '反馈不存在。' );
		}

		$statuses = self::statuses();
		$status   = sanitize_key( (string) $status );
		if ( ! isset( $statuses[ $status ] ) ) {
			return new WP_Error( 'aiss_fb_bad_status', '无效的处理状态。' );
		}

		$reply = trim( self::sanitize_multiline( (string) $reply ) );
		if ( self::str_len( $reply ) > self::MAX_BODY_LEN ) {
			return new WP_Error( 'aiss_fb_reply_long', '回复内容过长。' );
		}

		update_post_meta( $post->ID, self::META_STATUS, $status );
		update_post_meta( $post->ID, self::META_REPLY, $reply );
		if ( '' !== $reply ) {
			$now = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
			update_post_meta( $post->ID, self::META_REPLIED_AT, $now );
			update_post_meta( $post->ID, self::META_REPLIED_BY, $admin_id );
		}
		return true;
	}

	/**
	 * Admin deletes a feedback item and its screenshot directory.
	 *
	 * @return true|WP_Error
	 */
	public static function delete_feedback( $feedback_id, $admin_id ) {
		$admin_id = absint( $admin_id );
		if ( ! user_can( $admin_id, 'manage_options' ) ) {
			return new WP_Error( 'aiss_fb_forbidden', '仅管理员可以删除反馈。' );
		}
		$post = get_post( absint( $feedback_id ) );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'aiss_fb_not_found', '反馈不存在。' );
		}
		$dir = self::item_dir( $post->ID );
		if ( is_dir( $dir ) ) {
			AISS_Storage::rrmdir( $dir );
		}
		wp_delete_post( $post->ID, true );
		return true;
	}

	/** Whether $user_id may view the feedback item and its screenshots. */
	public static function can_view_feedback( $feedback_id, $user_id ) {
		$user_id = absint( $user_id );
		if ( $user_id <= 0 ) {
			return false;
		}
		$post = get_post( absint( $feedback_id ) );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		return (int) $post->post_author === $user_id;
	}

	/**
	 * Resolve a feedback screenshot path after permission and whitelist checks.
	 *
	 * @return array{path:string,mime:string,name:string}|WP_Error
	 */
	public static function resolve_attachment( $feedback_id, $filename, $user_id ) {
		$feedback_id = absint( $feedback_id );
		if ( ! self::can_view_feedback( $feedback_id, $user_id ) ) {
			return new WP_Error( 'aiss_fb_forbidden', '无权查看此截图。' );
		}
		$filename = basename( (string) $filename );
		if ( ! preg_match( '/^img-[1-9]-[a-f0-9]{16}\.(jpg|png|webp)$/', $filename ) ) {
			return new WP_Error( 'aiss_fb_bad_file', '无效的截图文件名。' );
		}
		$attachments = get_post_meta( $feedback_id, self::META_ATTACHMENTS, true );
		if ( ! is_array( $attachments ) ) {
			return new WP_Error( 'aiss_fb_not_found', '截图不存在。' );
		}
		$matched = null;
		foreach ( $attachments as $att ) {
			if ( is_array( $att ) && isset( $att['file'] ) && $att['file'] === $filename ) {
				$matched = $att;
				break;
			}
		}
		if ( ! $matched ) {
			return new WP_Error( 'aiss_fb_not_found', '截图不存在。' );
		}
		$path = self::item_dir( $feedback_id ) . '/' . $filename;
		if ( ! is_file( $path ) ) {
			return new WP_Error( 'aiss_fb_not_found', '截图文件已缺失。' );
		}
		return array(
			'path' => $path,
			'mime' => isset( $matched['mime'] ) ? (string) $matched['mime'] : 'image/png',
			'name' => isset( $matched['name'] ) ? (string) $matched['name'] : $filename,
		);
	}

	/**
	 * Query feedback items with optional author / status / category filters.
	 *
	 * @param array $args Keys: author (int), status (string), category (string), limit (int).
	 * @return WP_Post[]
	 */
	public static function list_feedback( array $args = array() ) {
		$q_args = array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => array( 'private', 'publish' ),
			'posts_per_page' => isset( $args['limit'] ) ? (int) $args['limit'] : 100,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		if ( ! empty( $args['author'] ) ) {
			$q_args['author'] = absint( $args['author'] );
		}
		$q        = new WP_Query( $q_args );
		$posts    = is_array( $q->posts ) ? $q->posts : array();
		$status   = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
		$category = isset( $args['category'] ) ? sanitize_key( (string) $args['category'] ) : '';

		if ( '' === $status && '' === $category ) {
			return $posts;
		}
		$filtered = array();
		foreach ( $posts as $post ) {
			$item_status = (string) get_post_meta( $post->ID, self::META_STATUS, true );
			$item_cat    = (string) get_post_meta( $post->ID, self::META_CATEGORY, true );
			if ( '' !== $status && $item_status !== $status ) {
				continue;
			}
			if ( '' !== $category && $item_cat !== $category ) {
				continue;
			}
			$filtered[] = $post;
		}
		return $filtered;
	}

	/** Count feedback items currently in 'open' status. */
	public static function count_open() {
		$items = self::list_feedback(
			array(
				'status' => 'open',
				'limit'  => -1,
			)
		);
		return count( $items );
	}

	/**
	 * Build the admin notification email payload (HTML body + screenshot attachments).
	 *
	 * @return array{to:string,subject:string,message:string,headers:string[],attachments:string[]}|null
	 */
	public static function build_admin_email( $feedback_id ) {
		$to = AISS_Settings::support_email();
		if ( '' === $to ) {
			return null;
		}
		$post = get_post( absint( $feedback_id ) );
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return null;
		}
		$author     = get_userdata( (int) $post->post_author );
		$author_str = $author ? ( $author->display_name . ' (' . $author->user_login . ')' ) : ( 'User #' . (int) $post->post_author );
		$cats       = self::categories();
		$cat_key    = (string) get_post_meta( $post->ID, self::META_CATEGORY, true );
		$cat_label  = isset( $cats[ $cat_key ] ) ? $cats[ $cat_key ] : $cat_key;
		$site_id    = (int) get_post_meta( $post->ID, self::META_SITE_ID, true );
		$site_html  = '';
		if ( $site_id > 0 ) {
			$site = get_post( $site_id );
			if ( $site ) {
				$site_url   = AISS_Post_Type::site_url( $site );
				$site_title = AISS_Post_Type::plain_text( $site->post_title );
				$site_html  = '<tr><td style="padding:6px 10px;color:#64748b;white-space:nowrap">关联站点</td><td style="padding:6px 10px">'
					. ( '' !== $site_url
						? '<a href="' . esc_url( $site_url ) . '">' . esc_html( $site_title ) . '</a> (' . esc_html( $site_url ) . ')'
						: esc_html( $site_title ) )
					. '</td></tr>';
			}
		}

		$atts             = get_post_meta( $post->ID, self::META_ATTACHMENTS, true );
		$attachment_paths = array();
		if ( is_array( $atts ) ) {
			$dir = self::item_dir( $post->ID );
			foreach ( $atts as $att ) {
				if ( is_array( $att ) && ! empty( $att['file'] ) ) {
					$p = $dir . '/' . basename( (string) $att['file'] );
					if ( is_file( $p ) ) {
						$attachment_paths[] = $p;
					}
				}
			}
		}
		$img_count  = count( $attachment_paths );
		$admin_link = admin_url( 'admin.php?page=aiss-feedback' );

		$fb_title = trim( str_replace( array( "\r", "\n" ), ' ', AISS_Post_Type::plain_text( $post->post_title ) ) );
		$subject  = sprintf( '【内测反馈 · %s】%s', $cat_label, $fb_title );
		$body_html = nl2br( esc_html( $post->post_content ) );
		$message = '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,PingFang SC,Microsoft YaHei,sans-serif;color:#1e293b;max-width:680px">'
			. '<h2 style="margin:0 0 12px;font-size:18px">收到一条新的内测反馈 #' . (int) $post->ID . '</h2>'
			. '<table style="border-collapse:collapse;width:100%;margin-bottom:14px;font-size:14px">'
			. '<tr><td style="padding:6px 10px;color:#64748b;width:90px">提交人</td><td style="padding:6px 10px"><strong>' . esc_html( $author_str ) . '</strong></td></tr>'
			. '<tr><td style="padding:6px 10px;color:#64748b">反馈类型</td><td style="padding:6px 10px">' . esc_html( $cat_label ) . '</td></tr>'
			. '<tr><td style="padding:6px 10px;color:#64748b">标题</td><td style="padding:6px 10px"><strong>' . esc_html( $fb_title ) . '</strong></td></tr>'
			. $site_html
			. '<tr><td style="padding:6px 10px;color:#64748b">截图附件</td><td style="padding:6px 10px">' . ( $img_count > 0 ? $img_count . ' 张（已随本邮件附件发送）' : '无' ) . '</td></tr>'
			. '</table>'
			. '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;padding:14px 16px;font-size:14px;line-height:1.7;margin-bottom:16px">' . $body_html . '</div>'
			. '<p style="font-size:13px;color:#475569">前往后台查看并回复：<a href="' . esc_url( $admin_link ) . '">' . esc_html( $admin_link ) . '</a></p>'
			. '</div>';

		return array(
			'to'          => $to,
			'subject'     => $subject,
			'message'     => $message,
			'headers'     => array( 'Content-Type: text/html; charset=UTF-8' ),
			'attachments' => $attachment_paths,
		);
	}

	/**
	 * Send a best-effort email alert (with screenshots attached) to support_email when new feedback arrives.
	 * Failures are silently ignored so submissions never fail due to SMTP issues.
	 */
	public static function notify_admin( $feedback_id ) {
		if ( ! function_exists( 'wp_mail' ) ) {
			return false;
		}
		$mail = self::build_admin_email( $feedback_id );
		if ( ! $mail ) {
			return false;
		}
		return (bool) @wp_mail( $mail['to'], $mail['subject'], $mail['message'], $mail['headers'], $mail['attachments'] ); // phpcs:ignore
	}

	/* ==================================================================
	 * Admin Menu, Handlers & UI
	 * ================================================================== */

	public static function register_menu() {
		$is_admin = current_user_can( 'manage_options' );
		if ( ! $is_admin && ! self::is_enabled() ) {
			return;
		}
		$cap   = $is_admin ? 'manage_options' : 'edit_ai_static_sites';
		$label = '内测反馈';
		if ( $is_admin ) {
			$open = self::count_open();
			if ( $open > 0 ) {
				$label .= ' <span class="awaiting-mod count-' . (int) $open . '"><span class="pending-count">' . (int) $open . '</span></span>';
			}
		}
		add_menu_page(
			'内测反馈',
			$label,
			$cap,
			'aiss-feedback',
			array( __CLASS__, 'render_page' ),
			'dashicons-feedback',
			22
		);
	}

	private static function page_url( array $args = array() ) {
		$base = admin_url( 'admin.php?page=aiss-feedback' );
		return empty( $args ) ? $base : add_query_arg( $args, $base );
	}

	private static function image_url( $feedback_id, $filename ) {
		return admin_url(
			'admin-post.php?action=aiss_feedback_image&id=' . absint( $feedback_id ) . '&file=' . rawurlencode( (string) $filename )
		);
	}

	private static function set_flash( $type, $message ) {
		$uid = get_current_user_id();
		if ( $uid > 0 ) {
			set_transient(
				'aiss_fb_flash_' . $uid,
				array(
					'type'    => 'error' === $type ? 'error' : 'success',
					'message' => (string) $message,
				),
				120
			);
		}
	}

	private static function pop_flash() {
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			return null;
		}
		$key = 'aiss_fb_flash_' . $uid;
		$val = get_transient( $key );
		if ( $val ) {
			delete_transient( $key );
			return is_array( $val ) ? $val : null;
		}
		return null;
	}

	public static function handle_submit() {
		if ( ! is_user_logged_in() ) {
			wp_die( '请先登录。', 403 );
		}
		check_admin_referer( self::NONCE_SUBMIT, '_aiss_fb_nonce' );

		$data = array(
			'category' => isset( $_POST['category'] ) ? wp_unslash( $_POST['category'] ) : 'bug', // phpcs:ignore
			'title'    => isset( $_POST['title'] ) ? wp_unslash( $_POST['title'] ) : '', // phpcs:ignore
			'body'     => isset( $_POST['body'] ) ? wp_unslash( $_POST['body'] ) : '', // phpcs:ignore
			'site_id'  => isset( $_POST['site_id'] ) ? absint( $_POST['site_id'] ) : 0, // phpcs:ignore
		);
		$files = isset( $_FILES['images'] ) && is_array( $_FILES['images'] ) ? $_FILES['images'] : array(); // phpcs:ignore

		$res = self::submit( get_current_user_id(), $data, $files );
		if ( is_wp_error( $res ) ) {
			self::set_flash( 'error', $res->get_error_message() );
		} else {
			self::set_flash( 'success', '感谢你的反馈！已收到，管理员处理后可在此页面查看最新状态与回复。' );
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function handle_update() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '无权操作。', 403 );
		}
		check_admin_referer( self::NONCE_UPDATE, '_aiss_fb_nonce' );

		$id     = isset( $_POST['feedback_id'] ) ? absint( $_POST['feedback_id'] ) : 0; // phpcs:ignore
		$status = isset( $_POST['status'] ) ? wp_unslash( $_POST['status'] ) : 'open'; // phpcs:ignore
		$reply  = isset( $_POST['reply'] ) ? wp_unslash( $_POST['reply'] ) : ''; // phpcs:ignore

		$res = self::update_admin_response( $id, $status, $reply, get_current_user_id() );
		if ( is_wp_error( $res ) ) {
			self::set_flash( 'error', $res->get_error_message() );
		} else {
			self::set_flash( 'success', '已更新反馈状态与回复。' );
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function handle_delete() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '无权操作。', 403 );
		}
		check_admin_referer( self::NONCE_DELETE, '_aiss_fb_nonce' );

		$id  = isset( $_POST['feedback_id'] ) ? absint( $_POST['feedback_id'] ) : 0; // phpcs:ignore
		$res = self::delete_feedback( $id, get_current_user_id() );
		if ( is_wp_error( $res ) ) {
			self::set_flash( 'error', $res->get_error_message() );
		} else {
			self::set_flash( 'success', '已删除该条反馈及关联截图。' );
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function handle_image() {
		if ( ! is_user_logged_in() ) {
			status_header( 403 );
			exit;
		}
		$id   = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore
		$file = isset( $_GET['file'] ) ? (string) wp_unslash( $_GET['file'] ) : ''; // phpcs:ignore
		$res  = self::resolve_attachment( $id, $file, get_current_user_id() );
		if ( is_wp_error( $res ) ) {
			status_header( 'aiss_fb_forbidden' === $res->get_error_code() ? 403 : 404 );
			echo esc_html( $res->get_error_message() );
			exit;
		}
		header( 'Content-Type: ' . $res['mime'] );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, max-age=3600' );
		header( 'Content-Length: ' . (string) filesize( $res['path'] ) );
		readfile( $res['path'] ); // phpcs:ignore
		exit;
	}

	public static function render_page() {
		$is_admin = current_user_can( 'manage_options' );
		if ( ! $is_admin && ( ! current_user_can( 'edit_ai_static_sites' ) || ! self::is_enabled() ) ) {
			wp_die( '当前无法访问内测反馈页面。', 403 );
		}

		$flash      = self::pop_flash();
		$categories = self::categories();
		$statuses   = self::statuses();

		?>
		<div class="wrap" style="max-width:980px">
			<h1>内测反馈</h1>
			<p class="description">
				<?php if ( $is_admin ) : ?>
					查看并回复创作者提交的内部测试反馈。可在 <a href="<?php echo esc_url( admin_url( 'options-general.php?page=ai-static-sites' ) ); ?>">设置 → AI Static Sites</a> 中开关普通创作者的反馈入口。
				<?php else : ?>
					欢迎参与「<?php echo esc_html( get_bloginfo( 'name' ) ?: '本站' ); ?>」内部测试！如果你遇到 Bug、交互不便，或有新功能想法，欢迎在这里直接告诉我们。你提交的内容仅自己和管理员可见。
				<?php endif; ?>
			</p>

			<?php if ( $is_admin && ! (bool) AISS_Settings::get( 'smtp_enabled' ) ) : ?>
				<div class="notice notice-warning">
					<p><strong>提示：</strong>当前尚未启用 SMTP 发信，新的内测反馈不会自动发送邮件到 <code><?php echo esc_html( AISS_Settings::support_email() ?: '客服邮箱' ); ?></code>。请前往 <a href="<?php echo esc_url( admin_url( 'options-general.php?page=ai-static-sites' ) ); ?>">设置 → AI Static Sites</a> 配置并开启 SMTP 发信。</p>
				</div>
			<?php endif; ?>

			<?php if ( $flash ) : ?>
				<div class="notice notice-<?php echo esc_attr( $flash['type'] ); ?> is-dismissible">
					<p><?php echo esc_html( $flash['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<style>
				.aiss-fb-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:18px 20px;margin:16px 0}
				.aiss-fb-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;font-weight:600;line-height:1.5}
				.aiss-fb-st-open{background:#fef3c7;color:#92400e}
				.aiss-fb-st-in_progress{background:#dbeafe;color:#1e40af}
				.aiss-fb-st-resolved{background:#dcfce7;color:#166534}
				.aiss-fb-st-wontfix{background:#f3f4f6;color:#4b5563}
				.aiss-fb-cat{background:#f1f5f9;color:#334155;margin-right:6px}
				.aiss-fb-meta{color:#646970;font-size:12px;margin:6px 0 10px;display:flex;flex-wrap:wrap;gap:12px;align-items:center}
				.aiss-fb-body{white-space:pre-wrap;word-break:break-word;background:#f8fafc;border:1px solid #e2e8f0;border-radius:4px;padding:10px 12px;margin:8px 0;font-size:13px;line-height:1.65}
				.aiss-fb-thumbs{display:flex;flex-wrap:wrap;gap:10px;margin:10px 0}
				.aiss-fb-thumbs a{display:block;border:1px solid #dcdcde;border-radius:4px;overflow:hidden;background:#f6f7f7}
				.aiss-fb-thumbs img{display:block;max-width:160px;max-height:110px;object-fit:cover}
				.aiss-fb-reply-box{background:#f0fdf4;border-left:3px solid #16a34a;padding:10px 12px;margin-top:10px;border-radius:0 4px 4px 0}
				.aiss-fb-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:16px 0}
			</style>

			<?php
			if ( $is_admin ) {
				self::render_admin_view( $categories, $statuses );
			} else {
				self::render_creator_form( $categories );
				self::render_creator_history( $categories, $statuses );
			}
			?>
		</div>
		<?php
	}

	private static function render_creator_form( array $categories ) {
		$my_sites = self::user_sites( get_current_user_id() );
		?>
		<div class="aiss-fb-card">
			<h2 style="margin-top:0">提交新反馈</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="aiss_feedback_submit">
				<?php wp_nonce_field( self::NONCE_SUBMIT, '_aiss_fb_nonce' ); ?>
				<table class="form-table" role="presentation" style="margin-top:0">
					<tr>
						<th scope="row"><label for="aiss_fb_category">反馈类型</label></th>
						<td>
							<select id="aiss_fb_category" name="category">
								<?php foreach ( $categories as $key => $label ) : ?>
									<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aiss_fb_title">标题 <span style="color:#d63638">*</span></label></th>
						<td>
							<input id="aiss_fb_title" name="title" type="text" class="large-text" maxlength="<?php echo (int) self::MAX_TITLE_LEN; ?>" required placeholder="一句话概括遇到的问题或建议">
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aiss_fb_body">详细描述 <span style="color:#d63638">*</span></label></th>
						<td>
							<textarea id="aiss_fb_body" name="body" rows="5" class="large-text" maxlength="<?php echo (int) self::MAX_BODY_LEN; ?>" required placeholder="请尽量说明操作步骤、预期结果与实际现象，方便我们快速复现和改进。"></textarea>
						</td>
					</tr>
					<?php if ( ! empty( $my_sites ) ) : ?>
					<tr>
						<th scope="row"><label for="aiss_fb_site">关联站点（可选）</label></th>
						<td>
							<select id="aiss_fb_site" name="site_id">
								<option value="0">— 不关联具体站点 —</option>
								<?php foreach ( $my_sites as $site ) : ?>
									<?php $site_label = AISS_Post_Type::plain_text( $site->post_title ); ?>
									<option value="<?php echo (int) $site->ID; ?>"><?php echo esc_html( '' !== $site_label ? $site_label : ( '站点 #' . $site->ID ) ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="aiss_fb_images">截图附件（可选）</label></th>
						<td>
							<input id="aiss_fb_images" name="images[]" type="file" accept="image/jpeg,image/png,image/webp" multiple>
							<p class="description">最多上传 <?php echo (int) self::MAX_IMAGES; ?> 张截图，支持 JPG / PNG / WebP，单张不超过 5 MB。</p>
						</td>
					</tr>
				</table>
				<p style="margin-bottom:0">
					<button type="submit" class="button button-primary">提交反馈</button>
				</p>
			</form>
		</div>
		<?php
	}

	private static function render_creator_history( array $categories, array $statuses ) {
		$items = self::list_feedback( array( 'author' => get_current_user_id() ) );
		?>
		<h2 style="margin-top:24px">我的历史反馈（<?php echo count( $items ); ?>）</h2>
		<?php if ( empty( $items ) ) : ?>
			<div class="aiss-fb-card">
				<p style="margin:0;color:#646970">还没有提交过反馈。</p>
			</div>
			<?php return; ?>
		<?php endif; ?>

		<?php foreach ( $items as $post ) : ?>
			<?php self::render_item_card( $post, $categories, $statuses, false ); ?>
		<?php endforeach; ?>
		<?php
	}

	private static function render_admin_view( array $categories, array $statuses ) {
		$filter_status = isset( $_GET['status'] ) ? sanitize_key( (string) wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore
		$filter_cat    = isset( $_GET['category'] ) ? sanitize_key( (string) wp_unslash( $_GET['category'] ) ) : ''; // phpcs:ignore
		if ( '' !== $filter_status && ! isset( $statuses[ $filter_status ] ) ) {
			$filter_status = '';
		}
		if ( '' !== $filter_cat && ! isset( $categories[ $filter_cat ] ) ) {
			$filter_cat = '';
		}

		$items = self::list_feedback(
			array(
				'status'   => $filter_status,
				'category' => $filter_cat,
				'limit'    => 200,
			)
		);
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="aiss-fb-filters">
			<input type="hidden" name="page" value="aiss-feedback">
			<select name="status">
				<option value="">全部状态</option>
				<?php foreach ( $statuses as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filter_status, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<select name="category">
				<option value="">全部类型</option>
				<?php foreach ( $categories as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $filter_cat, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button">筛选</button>
			<?php if ( '' !== $filter_status || '' !== $filter_cat ) : ?>
				<a class="button" href="<?php echo esc_url( self::page_url() ); ?>">重置</a>
			<?php endif; ?>
			<span style="color:#646970;margin-left:auto">共 <?php echo count( $items ); ?> 条反馈（待处理 <?php echo (int) self::count_open(); ?> 条）</span>
		</form>

		<?php if ( empty( $items ) ) : ?>
			<div class="aiss-fb-card">
				<p style="margin:0;color:#646970">当前筛选条件下暂无内测反馈。</p>
			</div>
		<?php else : ?>
			<?php foreach ( $items as $post ) : ?>
				<?php self::render_item_card( $post, $categories, $statuses, true ); ?>
			<?php endforeach; ?>
		<?php endif; ?>

		<details style="margin-top:24px">
			<summary style="cursor:pointer;color:#2271b1;font-weight:600">展开：模拟创作者提交一条测试反馈</summary>
			<?php self::render_creator_form( $categories ); ?>
		</details>
		<?php
	}

	private static function render_item_card( $post, array $categories, array $statuses, $is_admin ) {
		$cat_key    = (string) get_post_meta( $post->ID, self::META_CATEGORY, true );
		$status_key = (string) get_post_meta( $post->ID, self::META_STATUS, true );
		if ( ! isset( $statuses[ $status_key ] ) ) {
			$status_key = 'open';
		}
		$cat_label    = isset( $categories[ $cat_key ] ) ? $categories[ $cat_key ] : '其他';
		$status_label = $statuses[ $status_key ];
		$site_id      = (int) get_post_meta( $post->ID, self::META_SITE_ID, true );
		$site         = $site_id > 0 ? get_post( $site_id ) : null;
		$reply        = (string) get_post_meta( $post->ID, self::META_REPLY, true );
		$replied_at   = (string) get_post_meta( $post->ID, self::META_REPLIED_AT, true );
		$attachments  = get_post_meta( $post->ID, self::META_ATTACHMENTS, true );
		$author       = get_userdata( (int) $post->post_author );
		?>
		<div class="aiss-fb-card">
			<div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap">
				<h3 style="margin:0;font-size:15px">
					<span class="aiss-fb-badge aiss-fb-cat"><?php echo esc_html( $cat_label ); ?></span>
					<?php echo esc_html( AISS_Post_Type::plain_text( $post->post_title ) ); ?>
				</h3>
				<span class="aiss-fb-badge aiss-fb-st-<?php echo esc_attr( $status_key ); ?>"><?php echo esc_html( $status_label ); ?></span>
			</div>

			<div class="aiss-fb-meta">
				<span>#<?php echo (int) $post->ID; ?></span>
				<?php if ( $is_admin ) : ?>
					<span>提交人：<strong><?php echo esc_html( $author ? $author->display_name . ' (' . $author->user_login . ')' : 'User #' . (int) $post->post_author ); ?></strong></span>
				<?php endif; ?>
				<span>提交时间：<?php echo esc_html( $post->post_date ); ?></span>
				<?php if ( $site && AISS_POST_TYPE === $site->post_type ) : ?>
					<?php $site_url = AISS_Post_Type::site_url( $site ); ?>
					<span>关联站点：
						<?php if ( $site_url ) : ?>
							<a href="<?php echo esc_url( $site_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( AISS_Post_Type::plain_text( $site->post_title ) ); ?></a>
						<?php else : ?>
							<?php echo esc_html( AISS_Post_Type::plain_text( $site->post_title ) ); ?>
						<?php endif; ?>
					</span>
				<?php endif; ?>
			</div>

			<div class="aiss-fb-body"><?php echo esc_html( $post->post_content ); ?></div>

			<?php if ( is_array( $attachments ) && ! empty( $attachments ) ) : ?>
				<div class="aiss-fb-thumbs">
					<?php foreach ( $attachments as $att ) : ?>
						<?php
						if ( ! is_array( $att ) || empty( $att['file'] ) ) {
							continue;
						}
						$url = self::image_url( $post->ID, $att['file'] );
						?>
						<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener" title="<?php echo esc_attr( isset( $att['name'] ) ? $att['name'] : '查看原图' ); ?>">
							<img src="<?php echo esc_url( $url ); ?>" alt="反馈截图" loading="lazy">
						</a>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! $is_admin && '' !== $reply ) : ?>
				<div class="aiss-fb-reply-box">
					<div style="font-size:12px;color:#166534;font-weight:600;margin-bottom:4px">
						管理员回复<?php echo '' !== $replied_at ? ' · ' . esc_html( $replied_at ) : ''; ?>
					</div>
					<div style="white-space:pre-wrap;font-size:13px;line-height:1.6"><?php echo esc_html( $reply ); ?></div>
				</div>
			<?php endif; ?>

			<?php if ( $is_admin ) : ?>
				<div style="margin-top:12px;padding-top:12px;border-top:1px solid #f0f0f1">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;flex-direction:column;gap:8px">
						<input type="hidden" name="action" value="aiss_feedback_update">
						<input type="hidden" name="feedback_id" value="<?php echo (int) $post->ID; ?>">
						<?php wp_nonce_field( self::NONCE_UPDATE, '_aiss_fb_nonce' ); ?>
						<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
							<label><strong>状态：</strong>
								<select name="status">
									<?php foreach ( $statuses as $s_key => $s_label ) : ?>
										<option value="<?php echo esc_attr( $s_key ); ?>" <?php selected( $status_key, $s_key ); ?>><?php echo esc_html( $s_label ); ?></option>
									<?php endforeach; ?>
								</select>
							</label>
							<?php if ( '' !== $replied_at ) : ?>
								<span style="color:#646970;font-size:12px">上次回复：<?php echo esc_html( $replied_at ); ?></span>
							<?php endif; ?>
						</div>
						<textarea name="reply" rows="2" class="large-text" placeholder="填写给创作者的回复（作者在「内测反馈」页面可见）"><?php echo esc_textarea( $reply ); ?></textarea>
						<div style="display:flex;justify-content:space-between;align-items:center">
							<button type="submit" class="button button-primary button-small">保存状态与回复</button>
						</div>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:-28px;text-align:right" onsubmit="return confirm('确定删除这条反馈及关联截图吗？此操作不可撤销。');">
						<input type="hidden" name="action" value="aiss_feedback_delete">
						<input type="hidden" name="feedback_id" value="<?php echo (int) $post->ID; ?>">
						<?php wp_nonce_field( self::NONCE_DELETE, '_aiss_fb_nonce' ); ?>
						<button type="submit" class="button-link-delete" style="font-size:12px">删除反馈</button>
					</form>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ==================================================================
	 * Internal Utilities
	 * ================================================================== */

	private static function user_sites( $user_id ) {
		$q = new WP_Query(
			array(
				'post_type'      => AISS_POST_TYPE,
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'author'         => absint( $user_id ),
				'posts_per_page' => 50,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);
		return is_array( $q->posts ) ? $q->posts : array();
	}

	/**
	 * Normalize PHP multi-file $_FILES['images'] format into a list of single-file entries.
	 *
	 * @param array $files
	 * @return array<int, array<string, mixed>>
	 */
	private static function normalize_files( array $files ) {
		if ( empty( $files ) ) {
			return array();
		}
		// Standard PHP multi-file array: ['name' => [...], 'tmp_name' => [...], 'error' => [...]]
		if ( isset( $files['name'] ) && is_array( $files['name'] ) ) {
			$out   = array();
			$count = count( $files['name'] );
			for ( $i = 0; $i < $count; $i++ ) {
				$err = isset( $files['error'][ $i ] ) ? (int) $files['error'][ $i ] : UPLOAD_ERR_NO_FILE;
				if ( UPLOAD_ERR_NO_FILE === $err ) {
					continue;
				}
				$out[] = array(
					'name'     => isset( $files['name'][ $i ] ) ? $files['name'][ $i ] : '',
					'tmp_name' => isset( $files['tmp_name'][ $i ] ) ? $files['tmp_name'][ $i ] : '',
					'error'    => $err,
					'size'     => isset( $files['size'][ $i ] ) ? (int) $files['size'][ $i ] : 0,
				);
			}
			return $out;
		}
		// Single file array: ['name' => '...', 'tmp_name' => '...', 'error' => 0]
		if ( isset( $files['tmp_name'] ) && is_string( $files['tmp_name'] ) ) {
			$err = isset( $files['error'] ) ? (int) $files['error'] : UPLOAD_ERR_NO_FILE;
			return UPLOAD_ERR_NO_FILE === $err ? array() : array( $files );
		}
		// Already a list of single-file arrays.
		$out = array();
		foreach ( $files as $f ) {
			if ( is_array( $f ) && isset( $f['tmp_name'] ) ) {
				$err = isset( $f['error'] ) ? (int) $f['error'] : UPLOAD_ERR_OK;
				if ( UPLOAD_ERR_NO_FILE !== $err ) {
					$out[] = $f;
				}
			}
		}
		return $out;
	}

	private static function detect_image_mime( $path ) {
		$info = @getimagesize( $path ); // phpcs:ignore
		if ( is_array( $info ) && ! empty( $info['mime'] ) ) {
			return strtolower( (string) $info['mime'] );
		}
		if ( function_exists( 'finfo_open' ) ) {
			$f = @finfo_open( FILEINFO_MIME_TYPE ); // phpcs:ignore
			if ( $f ) {
				$m = @finfo_file( $f, $path ); // phpcs:ignore
				@finfo_close( $f ); // phpcs:ignore
				if ( is_string( $m ) && '' !== $m ) {
					return strtolower( $m );
				}
			}
		}
		return '';
	}

	private static function sanitize_multiline( $text ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		// Strip NUL and non-printable control chars (keep \n and \t), preserving literal angle brackets like <用户名>.
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
		return trim( is_string( $text ) ? $text : '' );
	}

	private static function str_len( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $s, 'UTF-8' ) : strlen( (string) $s );
	}
}
