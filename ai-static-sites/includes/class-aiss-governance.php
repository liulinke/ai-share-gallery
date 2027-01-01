<?php
defined( 'ABSPATH' ) || exit;

/**
 * Operational governance, security & onboarding module:
 *  - Invite-code self-registration (/register) + admin invite management.
 *  - Creator agreement consent audit trail (version, timestamp, IP).
 *  - Admin moderation lock (force-private & block creator re-publishing).
 *  - Per-user total site count & storage quotas (admins exempt).
 *  - IP-based rate limiting for login failures and registration attempts.
 *  - Built-in lightweight SMTP mailer hook (phpmailer_init) + admin test email.
 */
class AISS_Governance {

	const TERMS_VERSION = '2026-12-28';

	const OPTION_INVITES         = 'aiss_invite_codes';
	const OPTION_INVITE_REQUESTS = 'aiss_invite_requests';
	const INVITE_REQUEST_SUBJECT = '申请邀请码';
	const INVITE_REQUEST_LIMIT   = 5;

	const USER_META_TERMS_VERSION = '_aiss_terms_version';
	const USER_META_TERMS_AT      = '_aiss_terms_accepted_at';
	const USER_META_TERMS_IP      = '_aiss_terms_accepted_ip';
	const USER_META_INVITE_USED   = '_aiss_invite_code';

	const POST_META_LOCKED    = '_aiss_mod_locked';
	const POST_META_LOCKED_AT = '_aiss_mod_locked_at';
	const POST_META_REASON    = '_aiss_mod_reason';

	const LOGIN_FAIL_LIMIT    = 10;
	const LOGIN_WINDOW_SEC    = 900; // 15 minutes
	const REGISTER_LIMIT      = 5;
	const REGISTER_WINDOW_SEC = 900; // 15 minutes

	public static function init() {
		add_action( 'phpmailer_init', array( __CLASS__, 'configure_phpmailer' ) );
		add_filter( 'authenticate', array( __CLASS__, 'check_login_rate_limit' ), 15, 3 );
		add_action( 'wp_login_failed', array( __CLASS__, 'record_login_failure' ) );
		add_action( 'wp_login', array( __CLASS__, 'on_wp_login' ), 10, 2 );
	}

	public static function init_admin() {
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_menus' ) );
		add_action( 'admin_post_aiss_invites_action', array( __CLASS__, 'handle_invites_action' ) );
		add_action( 'admin_post_aiss_mod_toggle', array( __CLASS__, 'handle_mod_toggle' ) );
		add_action( 'admin_post_aiss_test_smtp', array( __CLASS__, 'handle_test_smtp' ) );

		add_filter( 'manage_users_columns', array( __CLASS__, 'add_user_terms_column' ) );
		add_filter( 'manage_users_custom_column', array( __CLASS__, 'render_user_terms_column' ), 10, 3 );
	}

	/* ==================================================================
	 * 1. Client IP & Rate Limiting
	 * ================================================================== */

	public static function client_ip() {
		$candidates = array();
		if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) { // phpcs:ignore
			$candidates[] = trim( (string) $_SERVER['HTTP_X_REAL_IP'] ); // phpcs:ignore
		}
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) { // phpcs:ignore
			$candidates[] = trim( (string) $_SERVER['REMOTE_ADDR'] ); // phpcs:ignore
		}
		foreach ( $candidates as $ip ) {
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}
		return '0.0.0.0';
	}

	private static function rate_key( $bucket, $ip ) {
		return 'aiss_rl_' . sanitize_key( (string) $bucket ) . '_' . md5( (string) $ip );
	}

	public static function is_rate_limited( $bucket, $limit, $ip = null ) {
		$ip    = null === $ip ? self::client_ip() : (string) $ip;
		$count = (int) get_transient( self::rate_key( $bucket, $ip ) );
		return $count >= (int) $limit;
	}

	public static function hit_rate_limit( $bucket, $window_sec, $ip = null ) {
		$ip    = null === $ip ? self::client_ip() : (string) $ip;
		$key   = self::rate_key( $bucket, $ip );
		$count = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, max( 60, (int) $window_sec ) );
		return $count;
	}

	public static function clear_rate_limit( $bucket, $ip = null ) {
		$ip = null === $ip ? self::client_ip() : (string) $ip;
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::rate_key( $bucket, $ip ) );
		} else {
			set_transient( self::rate_key( $bucket, $ip ), 0, 1 );
		}
	}

	public static function check_login_rate_limit( $user, $username, $password ) {
		if ( '' === (string) $username && '' === (string) $password ) {
			return $user;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return $user;
		}
		if ( ! isset( $_POST['log'] ) && ! isset( $_POST['wp-submit'] ) ) { // phpcs:ignore
			return $user;
		}
		if ( self::is_rate_limited( 'login', self::LOGIN_FAIL_LIMIT ) ) {
			return new WP_Error( 'aiss_rate_limited', '登录尝试过于频繁，请 15 分钟后再试。' );
		}
		return $user;
	}

	public static function record_login_failure( $username ) { // phpcs:ignore
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return;
		}
		self::hit_rate_limit( 'login', self::LOGIN_WINDOW_SEC );
	}

	/* ==================================================================
	 * 2. Terms Consent Audit Trail
	 * ================================================================== */

	public static function record_terms_acceptance( $user_id, $ip = null ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}
		$ip = null === $ip ? self::client_ip() : (string) $ip;
		update_user_meta( $user_id, self::USER_META_TERMS_VERSION, self::TERMS_VERSION );
		update_user_meta( $user_id, self::USER_META_TERMS_AT, gmdate( 'Y-m-d H:i:s' ) . ' UTC' );
		update_user_meta( $user_id, self::USER_META_TERMS_IP, $ip );
	}

	public static function get_terms_record( $user_id ) {
		$user_id = (int) $user_id;
		return array(
			'version'     => (string) get_user_meta( $user_id, self::USER_META_TERMS_VERSION, true ),
			'accepted_at' => (string) get_user_meta( $user_id, self::USER_META_TERMS_AT, true ),
			'ip'          => (string) get_user_meta( $user_id, self::USER_META_TERMS_IP, true ),
		);
	}

	public static function on_wp_login( $user_login, $user ) { // phpcs:ignore
		self::clear_rate_limit( 'login' );
		if ( $user instanceof WP_User && isset( $_POST['aiss_accept_terms'] ) && '1' === (string) $_POST['aiss_accept_terms'] ) { // phpcs:ignore
			self::record_terms_acceptance( $user->ID );
		}
	}

	public static function add_user_terms_column( $columns ) {
		$columns['aiss_terms'] = '创作者协议';
		return $columns;
	}

	public static function render_user_terms_column( $output, $column_name, $user_id ) {
		if ( 'aiss_terms' !== $column_name ) {
			return $output;
		}
		$rec = self::get_terms_record( (int) $user_id );
		if ( '' === $rec['version'] ) {
			return '<span style="color:#8c8f94">未记录</span>';
		}
		return '<strong>v' . esc_html( $rec['version'] ) . '</strong><br><span style="color:#646970;font-size:12px">' . esc_html( $rec['accepted_at'] ) . '</span>';
	}

	/* ==================================================================
	 * 3. Moderation Lock (Force-Private & Block Creator Republishing)
	 * ================================================================== */

	public static function is_locked( $post_id ) {
		return '1' === (string) get_post_meta( (int) $post_id, self::POST_META_LOCKED, true );
	}

	public static function lock_reason( $post_id ) {
		return (string) get_post_meta( (int) $post_id, self::POST_META_REASON, true );
	}

	public static function lock_site( $post_id, $reason = '' ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || AISS_POST_TYPE !== $post->post_type ) {
			return false;
		}
		update_post_meta( $post_id, self::POST_META_LOCKED, '1' );
		update_post_meta( $post_id, self::POST_META_LOCKED_AT, gmdate( 'Y-m-d H:i:s' ) . ' UTC' );
		update_post_meta( $post_id, self::POST_META_REASON, sanitize_text_field( (string) $reason ) );
		if ( 'publish' === $post->post_status ) {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'private',
				)
			);
		}
		return true;
	}

	public static function unlock_site( $post_id ) {
		$post_id = (int) $post_id;
		delete_post_meta( $post_id, self::POST_META_LOCKED );
		delete_post_meta( $post_id, self::POST_META_LOCKED_AT );
		delete_post_meta( $post_id, self::POST_META_REASON );
		return true;
	}

	public static function handle_mod_toggle() {
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0; // phpcs:ignore
		$mode    = isset( $_GET['mode'] ) ? sanitize_key( (string) $_GET['mode'] ) : 'lock'; // phpcs:ignore
		if ( ! $post_id || ! current_user_can( 'manage_options' ) ) {
			wp_die( '无权执行该操作。', 403 );
		}
		check_admin_referer( 'aiss_mod_' . $post_id );

		if ( 'unlock' === $mode ) {
			self::unlock_site( $post_id );
		} else {
			$reason = isset( $_GET['reason'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['reason'] ) ) : '涉嫌违反《创作者协议》，已由管理员下架锁定。'; // phpcs:ignore
			self::lock_site( $post_id, $reason );
		}

		$back = admin_url( 'edit.php?post_type=' . AISS_POST_TYPE );
		wp_safe_redirect( $back );
		exit;
	}

	/* ==================================================================
	 * 4. Per-User Total Quotas (Site Count & Storage Bytes)
	 * ================================================================== */

	/**
	 * Compute a creator's active Static Site count and total deployed bytes.
	 *
	 * @param int $user_id
	 * @param int $exclude_post_id Optional post ID to exclude (e.g. when replacing an existing site).
	 * @return array{sites:int,bytes:int}
	 */
	public static function user_usage( $user_id, $exclude_post_id = 0 ) {
		$user_id         = (int) $user_id;
		$exclude_post_id = (int) $exclude_post_id;

		$q = new WP_Query(
			array(
				'post_type'              => AISS_POST_TYPE,
				'post_status'            => array( 'publish', 'private', 'draft' ),
				'author'                 => $user_id,
				'posts_per_page'         => -1,
				'no_found_rows'          => true,
				'suppress_filters'       => true,
				'update_post_term_cache' => false,
			)
		);

		$sites = 0;
		$bytes = 0;
		foreach ( $q->posts as $p ) {
			if ( (int) $p->ID === $exclude_post_id ) {
				continue;
			}
			++$sites;
			$bytes += (int) get_post_meta( $p->ID, AISS_Post_Type::META_BYTES, true );
		}

		return array(
			'sites' => $sites,
			'bytes' => $bytes,
		);
	}

	/**
	 * Enforce per-user total site count and total storage quota. Admins (manage_options) are exempt.
	 *
	 * @param int  $user_id
	 * @param int  $incoming_bytes    Optional incoming uncompressed/package bytes to check.
	 * @param int  $replacing_post_id Existing post ID being updated (excluded from byte sum).
	 * @param bool $is_new_site       True when creating a brand-new site.
	 * @return true|WP_Error
	 */
	public static function check_user_quota( $user_id, $incoming_bytes = 0, $replacing_post_id = 0, $is_new_site = false ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		$max_sites = (int) AISS_Settings::get( 'max_sites_per_user' );
		$max_mb    = (int) AISS_Settings::get( 'max_user_storage_mb' );
		$usage     = self::user_usage( $user_id, $replacing_post_id );

		if ( $is_new_site && $max_sites > 0 && $usage['sites'] >= $max_sites ) {
			return new WP_Error(
				'aiss_user_site_quota',
				'你的静态站点数量已达上限（' . $max_sites . ' 个），请先删除不需要的站点或联系客服扩容。',
				array( 'status' => 403 )
			);
		}

		if ( $max_mb > 0 && ( $usage['bytes'] + max( 0, (int) $incoming_bytes ) ) > ( $max_mb * MB_IN_BYTES ) ) {
			return new WP_Error(
				'aiss_user_storage_quota',
				'你的账号总存储空间已超过上限（' . $max_mb . ' MB），请清理旧站点或精简静态资源后重试。',
				array( 'status' => 413 )
			);
		}

		return true;
	}

	/* ==================================================================
	 * 5. Invite Codes & Self-Registration (/register)
	 * ================================================================== */

	/** @return array<string, array<string, mixed>> */
	public static function all_invites() {
		$raw = get_option( self::OPTION_INVITES, array() );
		return is_array( $raw ) ? $raw : array();
	}

	public static function normalize_invite_code( $code ) {
		return strtoupper( preg_replace( '/[^A-Za-z0-9\-]/', '', trim( (string) $code ) ) );
	}

	/**
	 * Generate $count new invite codes and persist them.
	 *
	 * @param int    $count
	 * @param int    $max_uses
	 * @param string $note
	 * @return string[]
	 */
	public static function generate_invites( $count = 1, $max_uses = 1, $note = '' ) {
		$count    = max( 1, min( 50, (int) $count ) );
		$max_uses = 1; // Strictly one invite code per single creator registration.
		$note     = sanitize_text_field( (string) $note );
		$invites  = self::all_invites();
		$created  = array();
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

		for ( $i = 0; $i < $count; $i++ ) {
			do {
				$part1 = '';
				$part2 = '';
				for ( $j = 0; $j < 4; $j++ ) {
					$part1 .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
					$part2 .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
				}
				$code = 'AI-' . $part1 . '-' . $part2;
			} while ( isset( $invites[ $code ] ) );

			$invites[ $code ] = array(
				'code'       => $code,
				'max_uses'   => $max_uses,
				'used'       => 0,
				'note'       => $note,
				'created_at' => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
				'revoked'    => false,
			);
			$created[] = $code;
		}

		update_option( self::OPTION_INVITES, $invites, false );
		return $created;
	}

	public static function revoke_invite( $code ) {
		$code    = self::normalize_invite_code( $code );
		$invites = self::all_invites();
		if ( ! isset( $invites[ $code ] ) ) {
			return false;
		}
		$invites[ $code ]['revoked'] = true;
		update_option( self::OPTION_INVITES, $invites, false );
		return true;
	}

	public static function validate_invite( $code ) {
		$code    = self::normalize_invite_code( $code );
		$invites = self::all_invites();
		if ( '' === $code || ! isset( $invites[ $code ] ) ) {
			return new WP_Error( 'aiss_invalid_invite', '邀请码无效，请核对后重试。' );
		}
		$inv = $invites[ $code ];
		if ( ! empty( $inv['revoked'] ) ) {
			return new WP_Error( 'aiss_invite_revoked', '该邀请码已被管理员作废。' );
		}
		$used = isset( $inv['used'] ) ? (int) $inv['used'] : 0;
		if ( $used >= 1 ) {
			return new WP_Error( 'aiss_invite_exhausted', '该邀请码已被使用，每个邀请码仅限一人注册一次。' );
		}
		return $inv;
	}

	public static function consume_invite( $code, $username = '' ) {
		$code    = self::normalize_invite_code( $code );
		$invites = self::all_invites();
		if ( ! isset( $invites[ $code ] ) ) {
			return false;
		}
		$invites[ $code ]['used']    = 1;
		$invites[ $code ]['used_by'] = sanitize_text_field( (string) $username );
		$invites[ $code ]['used_at'] = gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		update_option( self::OPTION_INVITES, $invites, false );
		return true;
	}

	/**
	 * Process a creator self-registration request with invite code + terms acceptance.
	 *
	 * @param array<string, mixed> $input Keys: invite_code, username, email, password, accept_terms, ip.
	 * @return array{user_id:int,username:string,email:string}|WP_Error
	 */
	public static function register_creator( array $input ) {
		$ip = isset( $input['ip'] ) ? (string) $input['ip'] : self::client_ip();

		if ( self::is_rate_limited( 'register', self::REGISTER_LIMIT, $ip ) ) {
			return new WP_Error( 'aiss_rate_limited', '注册尝试过于频繁，请 15 分钟后再试。' );
		}

		$accepted = ! empty( $input['accept_terms'] ) && '1' === (string) $input['accept_terms'];
		if ( ! $accepted ) {
			return new WP_Error( 'aiss_terms_required', '请先阅读并勾选同意《创作者协议》。' );
		}

		$code = self::normalize_invite_code( isset( $input['invite_code'] ) ? $input['invite_code'] : '' );
		$inv  = self::validate_invite( $code );
		if ( is_wp_error( $inv ) ) {
			self::hit_rate_limit( 'register', self::REGISTER_WINDOW_SEC, $ip );
			return $inv;
		}

		$username = strtolower( trim( (string) ( isset( $input['username'] ) ? $input['username'] : '' ) ) );
		if ( ! preg_match( '/^[a-z][a-z0-9_-]{2,31}$/', $username ) ) {
			return new WP_Error( 'aiss_invalid_username', '用户名须以小写字母开头，3～32 位，仅支持小写字母、数字、下划线和连字符。' );
		}
		if ( in_array( $username, array( 'admin', 'root', 'support', 'terms', 'register', 'login', 'wp-admin', 'wp-login', '_aiss' ), true ) ) {
			return new WP_Error( 'aiss_reserved_username', '该用户名为系统保留名称，请换一个。' );
		}
		if ( function_exists( 'username_exists' ) && username_exists( $username ) ) {
			return new WP_Error( 'aiss_username_taken', '该用户名已被占用，请更换。' );
		}

		$email = trim( (string) ( isset( $input['email'] ) ? $input['email'] : '' ) );
		if ( '' === $email || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return new WP_Error( 'aiss_invalid_email', '请填写有效的电子邮箱地址。' );
		}
		if ( function_exists( 'email_exists' ) && email_exists( $email ) ) {
			return new WP_Error( 'aiss_email_taken', '该邮箱已注册账号，请直接登录或使用找回密码。' );
		}

		$password = (string) ( isset( $input['password'] ) ? $input['password'] : '' );
		if ( strlen( $password ) < 8 ) {
			return new WP_Error( 'aiss_weak_password', '密码长度至少为 8 位。' );
		}

		$display = sanitize_text_field( (string) ( isset( $input['display_name'] ) ? $input['display_name'] : '' ) );
		if ( '' === $display ) {
			$display = $username;
		}

		$user_id = wp_insert_user(
			array(
				'user_login'    => $username,
				'user_nicename' => $username,
				'display_name'  => $display,
				'user_email'    => $email,
				'user_pass'     => $password,
				'role'          => 'author',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		self::consume_invite( $code, $username );
		self::record_terms_acceptance( (int) $user_id, $ip );
		update_user_meta( (int) $user_id, self::USER_META_INVITE_USED, $code );
		self::hit_rate_limit( 'register', self::REGISTER_WINDOW_SEC, $ip );

		return array(
			'user_id'  => (int) $user_id,
			'username' => $username,
			'email'    => $email,
		);
	}

	/**
	 * Build the admin notification email for an invite-code application.
	 *
	 * @return array{to:string,subject:string,message:string}
	 */
	public static function build_invite_request_email( $email, $note = '', $ip = '' ) {
		$email   = trim( (string) $email );
		$note    = trim( (string) $note );
		$ip      = trim( (string) $ip );
		$now     = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s' ) : gmdate( 'Y-m-d H:i:s' ) . ' UTC';
		$inv_url = admin_url( 'edit.php?post_type=' . AISS_POST_TYPE . '&page=aiss-invites' );

		$site_name = trim( (string) get_bloginfo( 'name' ) );
		$lines = array(
			'收到一条新的「' . ( '' !== $site_name ? $site_name : 'AI Static Sites' ) . '」创作者邀请码申请：',
			'',
			'申请邮箱：' . $email,
			'提交时间：' . $now,
		);
		if ( '' !== $note ) {
			$lines[] = '补充说明：' . $note;
		}
		if ( '' !== $ip ) {
			$lines[] = '来源 IP：' . $ip;
		}
		$lines[] = '';
		$lines[] = '后台生成邀请码：' . $inv_url;

		return array(
			'to'      => AISS_Settings::invite_request_email(),
			'subject' => self::INVITE_REQUEST_SUBJECT,
			'message' => implode( "\n", $lines ) . "\n",
		);
	}

	/**
	 * Handle a visitor's invite-code application: validate email, rate-limit, persist record, and notify admin.
	 *
	 * @param array<string, mixed> $input Keys: email, note (optional), ip (optional).
	 * @return array{email:string,sent:bool,mail:array{to:string,subject:string,message:string}}|WP_Error
	 */
	public static function submit_invite_request( array $input ) {
		$ip = isset( $input['ip'] ) ? (string) $input['ip'] : self::client_ip();

		if ( self::is_rate_limited( 'invite_req', self::INVITE_REQUEST_LIMIT, $ip ) ) {
			return new WP_Error( 'aiss_rate_limited', '申请提交过于频繁，请 15 分钟后再试。' );
		}

		$email = trim( (string) ( isset( $input['email'] ) ? $input['email'] : '' ) );
		if ( '' === $email || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return new WP_Error( 'aiss_invalid_email', '请填写有效的电子邮箱地址。' );
		}

		$note = isset( $input['note'] ) ? trim( sanitize_text_field( (string) $input['note'] ) ) : '';
		if ( strlen( $note ) > 500 ) {
			$note = substr( $note, 0, 500 );
		}

		$records = get_option( self::OPTION_INVITE_REQUESTS, array() );
		if ( ! is_array( $records ) ) {
			$records = array();
		}
		$records[] = array(
			'email'        => $email,
			'note'         => $note,
			'ip'           => $ip,
			'requested_at' => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
		);
		if ( count( $records ) > 200 ) {
			$records = array_slice( $records, -200 );
		}
		update_option( self::OPTION_INVITE_REQUESTS, $records, false );

		self::hit_rate_limit( 'invite_req', self::REGISTER_WINDOW_SEC, $ip );

		$mail = self::build_invite_request_email( $email, $note, $ip );
		$sent = function_exists( 'wp_mail' )
			? (bool) @wp_mail( $mail['to'], $mail['subject'], $mail['message'] ) // phpcs:ignore
			: false;

		return array(
			'email' => $email,
			'sent'  => $sent,
			'mail'  => $mail,
		);
	}

	/* ==================================================================
	 * 6. Built-in Lightweight SMTP Mailer
	 * ================================================================== */

	public static function configure_phpmailer( $phpmailer ) {
		if ( ! (bool) AISS_Settings::get( 'smtp_enabled' ) ) {
			return;
		}
		$host = trim( (string) AISS_Settings::get( 'smtp_host' ) );
		if ( '' === $host ) {
			return;
		}
		$port = (int) AISS_Settings::get( 'smtp_port' );
		$enc  = (string) AISS_Settings::get( 'smtp_encryption' );
		$user = trim( (string) AISS_Settings::get( 'smtp_user' ) );
		$pass = (string) AISS_Settings::get( 'smtp_pass' );
		$from = trim( (string) AISS_Settings::get( 'smtp_from_name' ) );

		$phpmailer->isSMTP();
		$phpmailer->Host     = $host;
		$phpmailer->Port     = $port > 0 ? $port : 465;
		$phpmailer->SMTPAuth = '' !== $user;
		if ( '' !== $user ) {
			$phpmailer->Username = $user;
			$phpmailer->Password = $pass;
		}
		if ( in_array( $enc, array( 'ssl', 'tls' ), true ) ) {
			$phpmailer->SMTPSecure = $enc;
		} else {
			$phpmailer->SMTPSecure  = '';
			$phpmailer->SMTPAutoTLS = false;
		}
		$from_email = '' !== $user && false !== filter_var( $user, FILTER_VALIDATE_EMAIL )
			? $user
			: AISS_Settings::support_email();
		if ( '' !== $from_email ) {
			$phpmailer->setFrom( $from_email, '' !== $from ? $from : (string) get_bloginfo( 'name' ), false );
		}
	}

	public static function handle_test_smtp() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '无权执行该操作。', 403 );
		}
		check_admin_referer( 'aiss_test_smtp' );

		$to = isset( $_POST['test_email'] ) ? trim( (string) wp_unslash( $_POST['test_email'] ) ) : ''; // phpcs:ignore
		if ( '' === $to || false === filter_var( $to, FILTER_VALIDATE_EMAIL ) ) {
			$to = AISS_Settings::support_email();
		}
		$ok   = false;
		$err  = '';
		$hook = function ( $wp_error ) use ( &$err ) {
			if ( is_wp_error( $wp_error ) ) {
				$err = $wp_error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $hook );
		if ( '' !== $to ) {
			$ok = wp_mail(
				$to,
				'[' . get_bloginfo( 'name' ) . '] SMTP 发信测试成功',
				"这是一封来自「" . get_bloginfo( 'name' ) . "」的测试邮件，说明你的 SMTP 配置已正常工作。\n发送时间：" . gmdate( 'Y-m-d H:i:s' ) . ' UTC'
			);
		}
		remove_action( 'wp_mail_failed', $hook );

		$url = add_query_arg(
			array(
				'page'          => 'ai-static-sites',
				'aiss_smtp_res' => $ok ? 'ok' : 'fail',
				'aiss_smtp_err' => $ok ? '' : rawurlencode( '' !== $err ? $err : '发信失败，请检查主机、端口、加密方式与密码。' ),
			),
			admin_url( 'options-general.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}

	/* ==================================================================
	 * 7. Admin Submenu: Invite Code Management
	 * ================================================================== */

	public static function register_admin_menus() {
		add_submenu_page(
			'edit.php?post_type=' . AISS_POST_TYPE,
			'邀请码管理',
			'邀请码管理',
			'manage_options',
			'aiss-invites',
			array( __CLASS__, 'render_invites_page' )
		);
	}

	public static function handle_invites_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '无权执行该操作。', 403 );
		}
		check_admin_referer( 'aiss_invites_action' );

		$act = isset( $_POST['aiss_act'] ) ? sanitize_key( (string) $_POST['aiss_act'] ) : ''; // phpcs:ignore
		if ( 'generate' === $act ) {
			$count = isset( $_POST['count'] ) ? absint( $_POST['count'] ) : 1; // phpcs:ignore
			$note  = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['note'] ) ) : ''; // phpcs:ignore
			self::generate_invites( $count, 1, $note );
		} elseif ( 'revoke' === $act && ! empty( $_POST['code'] ) ) { // phpcs:ignore
			self::revoke_invite( sanitize_text_field( wp_unslash( (string) $_POST['code'] ) ) ); // phpcs:ignore
		}

		wp_safe_redirect( admin_url( 'edit.php?post_type=' . AISS_POST_TYPE . '&page=aiss-invites' ) );
		exit;
	}

	public static function render_invites_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$invites      = array_reverse( self::all_invites(), true );
		$register_url = home_url( '/register' );
		?>
		<div class="wrap">
			<h1>创作者邀请码管理</h1>
			<p>创作者可凭有效邀请码在 <a href="<?php echo esc_url( $register_url ); ?>" target="_blank" rel="noopener"><code><?php echo esc_html( $register_url ); ?></code></a> 自行注册开通「作者」账号（注册时须勾选同意《创作者协议》）。<strong>每个邀请码仅限一人注册一次，用完即自动失效。</strong></p>

			<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 20px;margin:16px 0 24px;max-width:760px;">
				<h2 style="margin-top:0">生成新邀请码</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;">
					<input type="hidden" name="action" value="aiss_invites_action">
					<input type="hidden" name="aiss_act" value="generate">
					<?php wp_nonce_field( 'aiss_invites_action' ); ?>
					<label>数量<br><input type="number" name="count" value="5" min="1" max="50" class="small-text"></label>
					<label>备注（可选）<br><input type="text" name="note" placeholder="如：第一批内测群" class="regular-text"></label>
					<button type="submit" class="button button-primary">生成邀请码</button>
				</form>
			</div>

			<table class="widefat striped" style="max-width:980px;">
				<thead>
					<tr>
						<th>邀请码</th>
						<th>注册链接</th>
						<th>状态 / 使用者</th>
						<th>备注</th>
						<th>创建时间</th>
						<th>操作</th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $invites ) ) : ?>
					<tr><td colspan="6">暂无邀请码，点击上方按钮生成。</td></tr>
				<?php else : ?>
					<?php foreach ( $invites as $code => $inv ) : ?>
						<?php
						$used    = (int) ( $inv['used'] ?? 0 );
						$revoked = ! empty( $inv['revoked'] );
						$active  = ! $revoked && $used < 1;
						$link    = add_query_arg( 'code', $code, $register_url );
						$used_by = (string) ( $inv['used_by'] ?? '' );
						$used_at = (string) ( $inv['used_at'] ?? '' );
						?>
						<tr>
							<td><code><?php echo esc_html( $code ); ?></code></td>
							<td>
								<?php if ( $active ) : ?>
									<code style="font-size:12px"><?php echo esc_html( $link ); ?></code>
								<?php else : ?>
									<span style="color:#8c8f94"><?php echo $revoked ? '已作废' : '已使用'; ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $revoked ) : ?>
									<span style="color:#8c8f94">已作废</span>
								<?php elseif ( $used >= 1 ) : ?>
									已使用<?php echo '' !== $used_by ? '（<strong>' . esc_html( $used_by ) . '</strong>' . ( '' !== $used_at ? ' · ' . esc_html( $used_at ) : '' ) . '）' : ''; ?>
								<?php else : ?>
									<span style="color:#15803d">未使用</span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) ( $inv['note'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $inv['created_at'] ?? '' ) ); ?></td>
							<td>
								<?php if ( $active ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
										<input type="hidden" name="action" value="aiss_invites_action">
										<input type="hidden" name="aiss_act" value="revoke">
										<input type="hidden" name="code" value="<?php echo esc_attr( $code ); ?>">
										<?php wp_nonce_field( 'aiss_invites_action' ); ?>
										<button type="submit" class="button button-small" onclick="return confirm('确定作废该邀请码？')">作废</button>
									</form>
								<?php else : ?>
									—
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
