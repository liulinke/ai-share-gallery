<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin options and the Settings → AI Static Sites page.
 */
class AISS_Settings {

	const OPTION = 'aiss_settings';

	const DEFAULT_EXTENSIONS = 'html htm css js mjs map json txt md xml csv svg png jpg jpeg gif webp avif ico bmp woff woff2 ttf otf eot mp3 wav ogg m4a mp4 webm wasm pdf glb gltf bin webmanifest';

	public static function defaults() {
		return array(
			'preview_host'                => '',
			'preview_scheme'              => 'https',
			'support_email'               => '',
			'invite_request_email'        => '',
			'icp_number'                  => '',
			'simplify_creator_admin'      => 1,
			'enable_beta_feedback'        => 1,
			'show_site_back_badge'        => 0,
			'extra_roles'                 => array(),
			'max_zip_mb'                  => 20,
			'max_unzip_mb'                => 100,
			'max_files'                   => 500,
			'max_sites_per_user'          => 20,
			'max_user_storage_mb'         => 500,
			'smtp_enabled'                => 0,
			'smtp_host'                   => 'smtp.feishu.cn',
			'smtp_port'                   => 465,
			'smtp_encryption'             => 'ssl',
			'smtp_user'                   => '',
			'smtp_pass'                   => '',
			'smtp_from_name'              => '',
			'extra_extensions' => '',
			'use_x_accel'            => 0,
			'x_accel_prefix'         => '/_ai_sites_internal/',
			'home_sites_per_creator'      => 3,
			'home_template_mode'          => 'preset',
			'home_template_preset'        => 'editorial-dark',
			'home_template_custom'        => '',
			'profile_allow_creator_theme' => 1,
			'profile_template_mode'       => 'preset',
			'profile_template_preset'     => 'follow_home',
			'profile_template_custom'     => '',
		);
	}

	public static function all() {
		$opts = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $opts ) ? $opts : array(), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/** Lower-cased preview host without port, or '' if not configured. */
	public static function preview_host() {
		return strtolower( trim( (string) self::get( 'preview_host' ) ) );
	}

	/** Configured support email address, or '' if cleared. */
	public static function support_email() {
		$email = trim( (string) self::get( 'support_email' ) );
		return ( '' !== $email && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) ? $email : '';
	}

	/** Configured invite-request notification email (falls back to support_email, then WordPress admin_email). */
	public static function invite_request_email() {
		$email = trim( (string) self::get( 'invite_request_email' ) );
		if ( '' !== $email && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return $email;
		}
		$support = self::support_email();
		if ( '' !== $support ) {
			return $support;
		}
		$admin = trim( (string) get_option( 'admin_email', '' ) );
		return ( '' !== $admin && false !== filter_var( $admin, FILTER_VALIDATE_EMAIL ) ) ? $admin : '';
	}

	/** Configured ICP filing number, or '' if not set. */
	public static function icp_number() {
		return trim( (string) self::get( 'icp_number' ) );
	}

	/** Base URL of the preview host, with trailing slash. */
	public static function preview_base_url() {
		$host = self::preview_host();
		if ( '' === $host ) {
			return '';
		}
		$scheme = 'http' === self::get( 'preview_scheme' ) ? 'http' : 'https';
		return $scheme . '://' . $host . '/';
	}

	/** @return string[] allowed lower-case extensions */
	public static function allowed_extensions() {
		$list = self::DEFAULT_EXTENSIONS . ' ' . self::get( 'extra_extensions' );
		$exts = preg_split( '/[\s,;]+/', strtolower( $list ), -1, PREG_SPLIT_NO_EMPTY );
		$exts = array_map(
			function ( $e ) {
				return ltrim( $e, '.' );
			},
			$exts
		);
		$exts = array_filter(
			$exts,
			function ( $e ) {
				return (bool) preg_match( '/^[a-z0-9]{1,10}$/', $e ) && ! AISS_Uploader::is_dangerous_ext( $e );
			}
		);
		return array_values( array_unique( $exts ) );
	}

	/* ------------------------------------------------------------------ */

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'update_option_' . self::OPTION, array( 'AISS_Post_Type', 'sync_role_caps' ) );
		add_action( 'add_option_' . self::OPTION, array( 'AISS_Post_Type', 'sync_role_caps' ) );
	}

	public static function menu() {
		add_options_page( 'AI Static Sites', 'AI Static Sites', 'manage_options', 'ai-static-sites', array( __CLASS__, 'render' ) );
	}

	public static function register() {
		register_setting(
			'aiss_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			)
		);
	}

	public static function sanitize( $in ) {
		$d   = self::defaults();
		$out = array();
		$in  = is_array( $in ) ? $in : array();

		$host = strtolower( trim( isset( $in['preview_host'] ) ? (string) $in['preview_host'] : '' ) );
		$host = preg_replace( '#^https?://#', '', $host );
		$host = rtrim( $host, '/' );
		if ( '' !== $host && ! preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host ) ) {
			add_settings_error( self::OPTION, 'host', '预览子域名格式无效，已清空。' );
			$host = '';
		}
		$main_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' !== $host && $host === $main_host ) {
			add_settings_error( self::OPTION, 'host_same', '预览子域名不能与主站域名相同（否则失去隔离意义），已清空。' );
			$host = '';
		}
		$out['preview_host']   = $host;

		$raw_email = array_key_exists( 'support_email', $in ) ? trim( (string) $in['support_email'] ) : (string) self::get( 'support_email' );
		if ( '' !== $raw_email && false === filter_var( $raw_email, FILTER_VALIDATE_EMAIL ) ) {
			add_settings_error( self::OPTION, 'support_email', '客服邮箱格式无效，已清空。' );
			$raw_email = '';
		}
		$out['support_email'] = $raw_email;

		$raw_inv_email = array_key_exists( 'invite_request_email', $in ) ? trim( (string) $in['invite_request_email'] ) : (string) self::get( 'invite_request_email' );
		if ( '' !== $raw_inv_email && false === filter_var( $raw_inv_email, FILTER_VALIDATE_EMAIL ) ) {
			add_settings_error( self::OPTION, 'invite_request_email', '邀请码申请接收邮箱格式无效，已清空。' );
			$raw_inv_email = '';
		}
		$out['invite_request_email'] = $raw_inv_email;
		$out['icp_number']    = array_key_exists( 'icp_number', $in )
			? sanitize_text_field( trim( (string) $in['icp_number'] ) )
			: (string) self::get( 'icp_number' );
		$out['simplify_creator_admin'] = array_key_exists( 'simplify_creator_admin', $in )
			? ( empty( $in['simplify_creator_admin'] ) ? 0 : 1 )
			: (int) self::get( 'simplify_creator_admin' );
		$out['enable_beta_feedback']   = array_key_exists( 'enable_beta_feedback', $in )
			? ( empty( $in['enable_beta_feedback'] ) ? 0 : 1 )
			: (int) self::get( 'enable_beta_feedback' );
		$out['show_site_back_badge']   = array_key_exists( 'show_site_back_badge', $in )
			? ( empty( $in['show_site_back_badge'] ) ? 0 : 1 )
			: (int) self::get( 'show_site_back_badge' );
		$out['preview_scheme'] = ( isset( $in['preview_scheme'] ) && 'http' === $in['preview_scheme'] ) ? 'http' : 'https';

		$roles              = isset( $in['extra_roles'] ) ? (array) $in['extra_roles'] : array();
		$out['extra_roles'] = array_values( array_intersect( $roles, array( 'contributor', 'subscriber' ) ) );

		$out['max_zip_mb']   = max( 1, min( 2048, (int) ( isset( $in['max_zip_mb'] ) ? $in['max_zip_mb'] : $d['max_zip_mb'] ) ) );
		$out['max_unzip_mb'] = max( 1, min( 8192, (int) ( isset( $in['max_unzip_mb'] ) ? $in['max_unzip_mb'] : $d['max_unzip_mb'] ) ) );
		$out['max_files']    = max( 1, min( 100000, (int) ( isset( $in['max_files'] ) ? $in['max_files'] : $d['max_files'] ) ) );

		$extra = isset( $in['extra_extensions'] ) ? strtolower( (string) $in['extra_extensions'] ) : '';
		$extra = preg_split( '/[\s,;]+/', $extra, -1, PREG_SPLIT_NO_EMPTY );
		$keep  = array();
		foreach ( $extra as $e ) {
			$e = ltrim( $e, '.' );
			if ( ! preg_match( '/^[a-z0-9]{1,10}$/', $e ) ) {
				continue;
			}
			if ( AISS_Uploader::is_dangerous_ext( $e ) ) {
				add_settings_error( self::OPTION, 'ext_' . $e, sprintf( '扩展名 .%s 属于高危类型，不能加入白名单。', $e ) );
				continue;
			}
			$keep[] = $e;
		}
		$out['extra_extensions'] = implode( ' ', array_unique( $keep ) );

		$out['use_x_accel'] = empty( $in['use_x_accel'] ) ? 0 : 1;
		$prefix             = isset( $in['x_accel_prefix'] ) ? trim( (string) $in['x_accel_prefix'] ) : $d['x_accel_prefix'];
		if ( ! preg_match( '#^/[A-Za-z0-9_\-/]+/$#', $prefix ) ) {
			$prefix = $d['x_accel_prefix'];
		}
		$out['x_accel_prefix'] = $prefix;

		$out['home_sites_per_creator'] = max( 1, min( 10, (int) ( isset( $in['home_sites_per_creator'] ) ? $in['home_sites_per_creator'] : $d['home_sites_per_creator'] ) ) );

		$presets = class_exists( 'AISS_Home' ) ? array_keys( AISS_Home::presets() ) : array( 'editorial-dark', 'paper-magazine' );
		$preset  = isset( $in['home_template_preset'] ) ? sanitize_key( (string) $in['home_template_preset'] ) : $d['home_template_preset'];
		if ( ! in_array( $preset, $presets, true ) ) {
			$preset = $d['home_template_preset'];
		}
		$out['home_template_preset'] = $preset;

		$mode = isset( $in['home_template_mode'] ) ? sanitize_key( (string) $in['home_template_mode'] ) : $d['home_template_mode'];
		if ( ! in_array( $mode, array( 'preset', 'custom' ), true ) ) {
			$mode = 'preset';
		}

		$custom = isset( $in['home_template_custom'] ) ? (string) $in['home_template_custom'] : '';
		if ( ! empty( $in['home_template_reset'] ) ) {
			$mode   = 'preset';
			$custom = '';
		} elseif ( isset( $_FILES['aiss_home_template_file'] ) && is_array( $_FILES['aiss_home_template_file'] ) // phpcs:ignore
			&& isset( $_FILES['aiss_home_template_file']['error'] ) && UPLOAD_ERR_OK === (int) $_FILES['aiss_home_template_file']['error'] ) { // phpcs:ignore
			$up_tmp  = isset( $_FILES['aiss_home_template_file']['tmp_name'] ) ? (string) $_FILES['aiss_home_template_file']['tmp_name'] : ''; // phpcs:ignore
			$up_name = isset( $_FILES['aiss_home_template_file']['name'] ) ? (string) $_FILES['aiss_home_template_file']['name'] : ''; // phpcs:ignore
			$up_ext  = strtolower( pathinfo( $up_name, PATHINFO_EXTENSION ) );
			if ( in_array( $up_ext, array( 'html', 'htm' ), true ) && '' !== $up_tmp && is_uploaded_file( $up_tmp ) && filesize( $up_tmp ) <= 512 * 1024 ) {
				$raw = file_get_contents( $up_tmp ); // phpcs:ignore
				if ( false !== $raw && '' !== trim( $raw ) ) {
					$custom = $raw;
					$mode   = 'custom';
				}
			} else {
				add_settings_error( self::OPTION, 'home_tpl_file', '自定义首页模板仅支持 512KB 以内的 .html / .htm 单文件。' );
			}
		}
		if ( strlen( $custom ) > 512 * 1024 ) {
			add_settings_error( self::OPTION, 'home_tpl_size', '自定义首页模板超过 512KB 上限，已截断。' );
			$custom = substr( $custom, 0, 512 * 1024 );
		}
		$out['home_template_mode']   = $mode;
		$out['home_template_custom'] = $custom;

		// ---- Creator Profile template settings ----
		$out['profile_allow_creator_theme'] = array_key_exists( 'profile_allow_creator_theme', $in )
			? ( empty( $in['profile_allow_creator_theme'] ) ? 0 : 1 )
			: ( isset( $in['home_template_mode'] ) ? 0 : $d['profile_allow_creator_theme'] );

		$prof_presets = array_merge(
			array( 'follow_home' ),
			class_exists( 'AISS_Profile' ) ? array_keys( AISS_Profile::presets() ) : array( 'editorial-dark', 'paper-magazine' )
		);
		$prof_preset  = isset( $in['profile_template_preset'] ) ? sanitize_key( (string) $in['profile_template_preset'] ) : $d['profile_template_preset'];
		if ( ! in_array( $prof_preset, $prof_presets, true ) ) {
			$prof_preset = $d['profile_template_preset'];
		}
		$out['profile_template_preset'] = $prof_preset;

		$prof_mode = isset( $in['profile_template_mode'] ) ? sanitize_key( (string) $in['profile_template_mode'] ) : $d['profile_template_mode'];
		if ( ! in_array( $prof_mode, array( 'preset', 'custom' ), true ) ) {
			$prof_mode = 'preset';
		}

		$prof_custom = isset( $in['profile_template_custom'] ) ? (string) $in['profile_template_custom'] : '';
		if ( ! empty( $in['profile_template_reset'] ) ) {
			$prof_mode   = 'preset';
			$prof_custom = '';
		} elseif ( isset( $_FILES['aiss_profile_template_file'] ) && is_array( $_FILES['aiss_profile_template_file'] ) // phpcs:ignore
			&& isset( $_FILES['aiss_profile_template_file']['error'] ) && UPLOAD_ERR_OK === (int) $_FILES['aiss_profile_template_file']['error'] ) { // phpcs:ignore
			$up_tmp  = isset( $_FILES['aiss_profile_template_file']['tmp_name'] ) ? (string) $_FILES['aiss_profile_template_file']['tmp_name'] : ''; // phpcs:ignore
			$up_name = isset( $_FILES['aiss_profile_template_file']['name'] ) ? (string) $_FILES['aiss_profile_template_file']['name'] : ''; // phpcs:ignore
			$up_ext  = strtolower( pathinfo( $up_name, PATHINFO_EXTENSION ) );
			if ( in_array( $up_ext, array( 'html', 'htm' ), true ) && '' !== $up_tmp && is_uploaded_file( $up_tmp ) && filesize( $up_tmp ) <= 512 * 1024 ) {
				$raw = file_get_contents( $up_tmp ); // phpcs:ignore
				if ( false !== $raw && '' !== trim( $raw ) ) {
					$prof_custom = $raw;
					$prof_mode   = 'custom';
				}
			} else {
				add_settings_error( self::OPTION, 'profile_tpl_file', '自定义个人公开页模板仅支持 512KB 以内的 .html / .htm 单文件。' );
			}
		}
		if ( strlen( $prof_custom ) > 512 * 1024 ) {
			add_settings_error( self::OPTION, 'profile_tpl_size', '自定义个人公开页模板超过 512KB 上限，已截断。' );
			$prof_custom = substr( $prof_custom, 0, 512 * 1024 );
		}
		$out['profile_template_mode']   = $prof_mode;
		$out['profile_template_custom'] = $prof_custom;

		// ---- Per-user total quotas ----
		$out['max_sites_per_user']  = array_key_exists( 'max_sites_per_user', $in )
			? max( 0, min( 1000, (int) $in['max_sites_per_user'] ) )
			: (int) self::get( 'max_sites_per_user' );
		$out['max_user_storage_mb'] = array_key_exists( 'max_user_storage_mb', $in )
			? max( 0, min( 102400, (int) $in['max_user_storage_mb'] ) )
			: (int) self::get( 'max_user_storage_mb' );

		// ---- Built-in SMTP settings ----
		$prev_smtp_pass       = (string) self::get( 'smtp_pass' );
		$out['smtp_enabled']  = array_key_exists( 'smtp_enabled', $in )
			? ( empty( $in['smtp_enabled'] ) ? 0 : 1 )
			: (int) self::get( 'smtp_enabled' );
		$out['smtp_host']     = array_key_exists( 'smtp_host', $in )
			? sanitize_text_field( trim( (string) $in['smtp_host'] ) )
			: (string) self::get( 'smtp_host' );
		$out['smtp_port']     = array_key_exists( 'smtp_port', $in )
			? max( 1, min( 65535, (int) $in['smtp_port'] ) )
			: (int) self::get( 'smtp_port' );
		$enc = array_key_exists( 'smtp_encryption', $in )
			? sanitize_key( (string) $in['smtp_encryption'] )
			: (string) self::get( 'smtp_encryption' );
		$out['smtp_encryption'] = in_array( $enc, array( 'ssl', 'tls', 'none' ), true ) ? $enc : 'ssl';
		$out['smtp_user']       = array_key_exists( 'smtp_user', $in )
			? sanitize_text_field( trim( (string) $in['smtp_user'] ) )
			: (string) self::get( 'smtp_user' );
		if ( ! empty( $in['smtp_pass_clear'] ) ) {
			$out['smtp_pass'] = '';
		} elseif ( array_key_exists( 'smtp_pass', $in ) && '' !== (string) $in['smtp_pass'] ) {
			$out['smtp_pass'] = (string) $in['smtp_pass'];
		} else {
			$out['smtp_pass'] = $prev_smtp_pass;
		}
		$out['smtp_from_name'] = array_key_exists( 'smtp_from_name', $in )
			? sanitize_text_field( trim( (string) $in['smtp_from_name'] ) )
			: (string) self::get( 'smtp_from_name' );

		return $out;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$o    = self::all();
		$name = self::OPTION;
		?>
		<div class="wrap">
			<h1>AI Static Sites 设置 <a href="<?php echo esc_url( home_url( '/admin_guide' ) ); ?>" target="_blank" rel="noopener" class="page-title-action">管理员运维手册 ↗</a></h1>
			<form method="post" action="options.php" enctype="multipart/form-data">
				<?php settings_fields( 'aiss_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="aiss_host">预览子域名</label></th>
						<td>
							<select name="<?php echo esc_attr( $name ); ?>[preview_scheme]">
								<option value="https" <?php selected( $o['preview_scheme'], 'https' ); ?>>https://</option>
								<option value="http" <?php selected( $o['preview_scheme'], 'http' ); ?>>http://</option>
							</select>
							<input id="aiss_host" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[preview_host]" value="<?php echo esc_attr( $o['preview_host'] ); ?>" placeholder="sites.example.com">
							<p class="description">所有静态站点与个人公开页都只在此子域名上渲染，必须与主站域名不同。需在 DNS 与 Nginx 中配置该子域名（见插件 docs/nginx.md）。</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aiss_support_email">客服邮箱</label></th>
						<td>
							<input id="aiss_support_email" type="email" class="regular-text" name="<?php echo esc_attr( $name ); ?>[support_email]" value="<?php echo esc_attr( $o['support_email'] ); ?>" placeholder="support@example.com">
							<p class="description">展示在帮助页面（/support）、登录页底部及作品目录页脚，同时接收内测反馈通知；留空则隐藏。</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aiss_invite_request_email">邀请码申请接收邮箱</label></th>
						<td>
							<input id="aiss_invite_request_email" type="email" class="regular-text" name="<?php echo esc_attr( $name ); ?>[invite_request_email]" value="<?php echo esc_attr( $o['invite_request_email'] ); ?>" placeholder="admin@example.com">
							<p class="description">访客在 <code>/register</code> 提交「申请邀请码」时发送通知邮件的目标地址；留空则依次回退至上方客服邮箱或 WordPress 管理员邮箱。</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aiss_icp">ICP 备案号（可选）</label></th>
						<td>
							<input id="aiss_icp" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[icp_number]" value="<?php echo esc_attr( $o['icp_number'] ); ?>" placeholder="例如：京ICP备2026000001号">
							<p class="description">填写后会自动展示在主站、帮助页、创作者协议与作品目录页脚并链接至工信部；留空不显示。</p>
						</td>
					</tr>
					<tr>
						<th scope="row">创作者后台精简模式</th>
						<td>
							<label>
								<input type="hidden" name="<?php echo esc_attr( $name ); ?>[simplify_creator_admin]" value="0">
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[simplify_creator_admin]" value="1" <?php checked( $o['simplify_creator_admin'], 1 ); ?>>
								<strong>为普通创作者隐藏多余的 WordPress 菜单与顶栏入口</strong>
							</label>
							<p class="description">开启后，非管理员创作者后台隐藏顶部工具栏左侧（WP 图标、站名、搜索、评论、+新建）及左侧「仪表盘 / 文章 / 评论 / 工具 / 收起菜单」，仅保留「媒体 / AI 静态站点 / 内测反馈 / 个人资料」。管理员不受影响，随时可取消勾选恢复。</p>
						</td>
					</tr>
					<tr>
						<th scope="row">内部测试反馈通道</th>
						<td>
							<label>
								<input type="hidden" name="<?php echo esc_attr( $name ); ?>[enable_beta_feedback]" value="0">
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[enable_beta_feedback]" value="1" <?php checked( $o['enable_beta_feedback'], 1 ); ?>>
								<strong>允许普通创作者在后台提交内测反馈意见</strong>
							</label>
							<p class="description">开启后，普通创作者在后台左侧菜单「内测反馈」中可提交问题与建议（支持上传最多 3 张截图），并查看处理状态与管理员回复。关闭后仅隐藏创作者入口，历史记录仍保留在管理员后台。</p>
						</td>
					</tr>
					<tr>
						<th scope="row">独立作品页返回入口</th>
						<td>
							<label>
								<input type="hidden" name="<?php echo esc_attr( $name ); ?>[show_site_back_badge]" value="0">
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[show_site_back_badge]" value="1" <?php checked( $o['show_site_back_badge'], 1 ); ?>>
								<strong>在独立作品页左下角展示轻量「返回创作者主页」悬浮胶囊</strong>
							</label>
							<p class="description">采用 Shadow DOM 样式隔离，不干扰作品页面样式；访客可点击一键返回创作者主页或收起。关闭后所有入口 HTML 完全原样直出。</p>
						</td>
					</tr>
					<tr>
						<th scope="row">额外开放角色</th>
						<td>
							<p class="description">作者、编辑、管理员默认可用。</p>
							<?php foreach ( array( 'contributor' => '投稿者（Contributor）', 'subscriber' => '订阅者（Subscriber）' ) as $role => $label ) : ?>
								<label style="display:block"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[extra_roles][]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, $o['extra_roles'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
							<?php endforeach; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">配额</th>
						<td>
							<label>压缩包/单文件上限 <input type="number" min="1" class="small-text" name="<?php echo esc_attr( $name ); ?>[max_zip_mb]" value="<?php echo esc_attr( $o['max_zip_mb'] ); ?>"> MB</label><br>
							<label>解压后总大小上限 <input type="number" min="1" class="small-text" name="<?php echo esc_attr( $name ); ?>[max_unzip_mb]" value="<?php echo esc_attr( $o['max_unzip_mb'] ); ?>"> MB</label><br>
							<label>单站文件数上限 <input type="number" min="1" class="small-text" name="<?php echo esc_attr( $name ); ?>[max_files]" value="<?php echo esc_attr( $o['max_files'] ); ?>"></label><br>
							<label>单用户最多站点数 <input type="number" min="0" class="small-text" name="<?php echo esc_attr( $name ); ?>[max_sites_per_user]" value="<?php echo esc_attr( $o['max_sites_per_user'] ); ?>"> 个（0 为不限，管理员豁免）</label><br>
							<label>单用户总存储上限 <input type="number" min="0" class="small-text" name="<?php echo esc_attr( $name ); ?>[max_user_storage_mb]" value="<?php echo esc_attr( $o['max_user_storage_mb'] ); ?>"> MB（0 为不限，管理员豁免）</label>
							<p class="description">当前 PHP 限制：upload_max_filesize = <code><?php echo esc_html( ini_get( 'upload_max_filesize' ) ); ?></code>，post_max_size = <code><?php echo esc_html( ini_get( 'post_max_size' ) ); ?></code>（以及 Nginx client_max_body_size），实际上限取较小者。</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="aiss_ext">追加白名单扩展名</label></th>
						<td>
							<input id="aiss_ext" type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[extra_extensions]" value="<?php echo esc_attr( $o['extra_extensions'] ); ?>" placeholder="例如：obj mtl ktx2">
							<p class="description">内置：<code><?php echo esc_html( self::DEFAULT_EXTENSIONS ); ?></code></p>
						</td>
					</tr>
					<tr>
						<th scope="row">SMTP 邮件发信（找回密码）</th>
						<td>
							<label style="display:block;margin-bottom:8px">
								<input type="hidden" name="<?php echo esc_attr( $name ); ?>[smtp_enabled]" value="0">
								<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_enabled]" value="1" <?php checked( $o['smtp_enabled'], 1 ); ?>>
								<strong>启用内置 SMTP 发信</strong>（飞书企业邮默认 <code>smtp.feishu.cn</code> / 端口 <code>465</code> / <code>SSL</code>）
							</label>
							<p style="margin:6px 0">
								<label>主机 <input type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[smtp_host]" value="<?php echo esc_attr( $o['smtp_host'] ); ?>" placeholder="smtp.feishu.cn"></label>
								<label style="margin-left:8px">端口 <input type="number" class="small-text" name="<?php echo esc_attr( $name ); ?>[smtp_port]" value="<?php echo esc_attr( $o['smtp_port'] ); ?>"></label>
								<label style="margin-left:8px">加密
									<select name="<?php echo esc_attr( $name ); ?>[smtp_encryption]">
										<option value="ssl" <?php selected( $o['smtp_encryption'], 'ssl' ); ?>>SSL (465)</option>
										<option value="tls" <?php selected( $o['smtp_encryption'], 'tls' ); ?>>STARTTLS (587)</option>
										<option value="none" <?php selected( $o['smtp_encryption'], 'none' ); ?>>无加密</option>
									</select>
								</label>
							</p>
							<p style="margin:6px 0">
								<label>发信账号 <input type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[smtp_user]" value="<?php echo esc_attr( $o['smtp_user'] ); ?>" placeholder="support@example.com" autocomplete="off"></label>
							</p>
							<p style="margin:6px 0">
								<label>专用密码 / 授权码 <input type="password" class="regular-text" name="<?php echo esc_attr( $name ); ?>[smtp_pass]" value="" placeholder="<?php echo '' !== (string) $o['smtp_pass'] ? '已保存（留空则保持不变）' : '请输入 SMTP 专用密码'; ?>" autocomplete="new-password"></label>
								<?php if ( '' !== (string) $o['smtp_pass'] ) : ?>
									<label style="margin-left:8px"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[smtp_pass_clear]" value="1"> 清空密码</label>
								<?php endif; ?>
							</p>
							<p style="margin:6px 0">
								<label>发件人名称 <input type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[smtp_from_name]" value="<?php echo esc_attr( $o['smtp_from_name'] ); ?>" placeholder="<?php echo esc_attr( (string) get_bloginfo( 'name' ) ); ?>"></label>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Nginx X-Accel-Redirect</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[use_x_accel]" value="1" <?php checked( $o['use_x_accel'], 1 ); ?>> 启用（需在 Nginx 子域名配置中添加 internal location）</label><br>
							<label>内部路径前缀 <input type="text" class="regular-text code" name="<?php echo esc_attr( $name ); ?>[x_accel_prefix]" value="<?php echo esc_attr( $o['x_accel_prefix'] ); ?>"></label>
							<p class="description">存储目录：<code><?php echo esc_html( AISS_Storage::base_dir() ); ?></code></p>
						</td>
					</tr>
					<tr>
						<th scope="row">预览域首页模板</th>
						<td>
							<?php $presets = AISS_Home::presets(); ?>
							<p style="margin-top:0">
								<label>每位创作者展示最近作品数
									<input type="number" min="1" max="10" class="small-text" name="<?php echo esc_attr( $name ); ?>[home_sites_per_creator]" value="<?php echo esc_attr( $o['home_sites_per_creator'] ); ?>">
								</label>
							</p>
							<fieldset style="margin:12px 0">
								<label style="display:block;margin-bottom:6px">
									<input type="radio" name="<?php echo esc_attr( $name ); ?>[home_template_mode]" value="preset" <?php checked( $o['home_template_mode'], 'preset' ); ?>>
									<strong>使用内置模板</strong>
								</label>
								<div style="margin:6px 0 12px 24px">
									<?php foreach ( $presets as $pid => $meta ) : ?>
										<label style="display:block;margin-bottom:6px">
											<input type="radio" name="<?php echo esc_attr( $name ); ?>[home_template_preset]" value="<?php echo esc_attr( $pid ); ?>" <?php checked( $o['home_template_preset'], $pid ); ?>>
											<strong><?php echo esc_html( $meta['label'] ); ?></strong>
											<span class="description"> — <?php echo esc_html( $meta['description'] ); ?></span>
										</label>
									<?php endforeach; ?>
								</div>
								<label style="display:block;margin-bottom:6px">
									<input type="radio" name="<?php echo esc_attr( $name ); ?>[home_template_mode]" value="custom" <?php checked( $o['home_template_mode'], 'custom' ); ?>>
									<strong>使用自定义单文件 HTML 模板</strong>
								</label>
							</fieldset>
							<p>
								<label>上传 .html 模板文件（可选，上传后自动启用自定义模板）：<input type="file" name="aiss_home_template_file" accept=".html,.htm"></label>
							</p>
							<p>
								<textarea name="<?php echo esc_attr( $name ); ?>[home_template_custom]" rows="12" class="large-text code" placeholder="粘贴完整的单文件 HTML（内联 CSS/JS），通过 document.getElementById('aiss-home-data') 读取首屏 JSON，或请求 /_aiss/home.json 分页。"><?php echo esc_textarea( $o['home_template_custom'] ); ?></textarea>
							</p>
							<p>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[home_template_reset]" value="1"> 保存时清空自定义模板并恢复默认内置模板</label>
							</p>
							<details style="margin-top:8px">
								<summary style="cursor:pointer;color:#2271b1">查看首页 JSON 数据契约（<code>#aiss-home-data</code> 与 <code>/_aiss/home.json</code>）</summary>
								<pre style="background:#f6f7f7;border:1px solid #dcdcde;padding:10px;overflow:auto;font-size:12px">{
  "site_name": "站点名称",
  "main_url": "https://main.example.com/",
  "api_url": "/_aiss/home.json",
  "page": 1,
  "per_page": 24,
  "sites_per_creator": 3,
  "total_creators": 10,
  "has_more": false,
  "creators": [
    {
      "nicename": "tester_0",
      "name": "Tester 0",
      "profile_url": "/tester_0/",
      "avatar": "https://...",
      "cover_url": "https://... 或空字符串",
      "site_count": 3,
      "latest_modified": "2026-12-27",
      "sites": [
        { "title": "作品标题", "slug": "site-1", "excerpt": "...", "url": "/tester_0/site-1/", "modified": "2026-12-27" }
      ]
    }
  ]
}</pre>
							</details>
						</td>
					</tr>
					<tr>
						<th scope="row">创作者个人公开页模板</th>
						<td>
							<?php $prof_presets = AISS_Profile::presets(); ?>
							<p style="margin-top:0">
								<label>
									<input type="hidden" name="<?php echo esc_attr( $name ); ?>[profile_allow_creator_theme]" value="0">
									<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[profile_allow_creator_theme]" value="1" <?php checked( $o['profile_allow_creator_theme'], 1 ); ?>>
									<strong>允许创作者在个人资料页自选内置皮肤</strong>
								</label>
								<span class="description" style="display:block;margin-top:4px">开启时，创作者默认跟随全站模板，也可在「用户 → 个人资料」中选择一套内置皮肤覆盖；关闭时全站强制统一。</span>
							</p>
							<fieldset style="margin:12px 0">
								<label style="display:block;margin-bottom:6px">
									<input type="radio" name="<?php echo esc_attr( $name ); ?>[profile_template_mode]" value="preset" <?php checked( $o['profile_template_mode'], 'preset' ); ?>>
									<strong>使用内置模板</strong>
								</label>
								<div style="margin:6px 0 12px 24px">
									<label style="display:block;margin-bottom:6px">
										<input type="radio" name="<?php echo esc_attr( $name ); ?>[profile_template_preset]" value="follow_home" <?php checked( $o['profile_template_preset'], 'follow_home' ); ?>>
										<strong>跟随首页内置模板</strong>
										<span class="description"> — 自动与上方所选首页风格保持一致</span>
									</label>
									<?php foreach ( $prof_presets as $pid => $meta ) : ?>
										<label style="display:block;margin-bottom:6px">
											<input type="radio" name="<?php echo esc_attr( $name ); ?>[profile_template_preset]" value="<?php echo esc_attr( $pid ); ?>" <?php checked( $o['profile_template_preset'], $pid ); ?>>
											<strong><?php echo esc_html( $meta['label'] ); ?></strong>
											<span class="description"> — <?php echo esc_html( $meta['description'] ); ?></span>
										</label>
									<?php endforeach; ?>
								</div>
								<label style="display:block;margin-bottom:6px">
									<input type="radio" name="<?php echo esc_attr( $name ); ?>[profile_template_mode]" value="custom" <?php checked( $o['profile_template_mode'], 'custom' ); ?>>
									<strong>使用自定义单文件 HTML 模板</strong>
								</label>
							</fieldset>
							<p>
								<label>上传 .html 模板文件（可选，上传后自动启用自定义模板）：<input type="file" name="aiss_profile_template_file" accept=".html,.htm"></label>
							</p>
							<p>
								<textarea name="<?php echo esc_attr( $name ); ?>[profile_template_custom]" rows="10" class="large-text code" placeholder="粘贴完整的单文件 HTML（内联 CSS/JS），通过 document.getElementById('aiss-profile-data') 读取首屏 JSON，或请求 /_aiss/profile/{user}.json 分页。"><?php echo esc_textarea( $o['profile_template_custom'] ); ?></textarea>
							</p>
							<p>
								<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[profile_template_reset]" value="1"> 保存时清空自定义模板并恢复默认内置模板</label>
							</p>
							<details style="margin-top:8px">
								<summary style="cursor:pointer;color:#2271b1">查看个人公开页 JSON 数据契约（<code>#aiss-profile-data</code> 与 <code>/_aiss/profile/{user}.json</code>）</summary>
								<pre style="background:#f6f7f7;border:1px solid #dcdcde;padding:10px;overflow:auto;font-size:12px">{
  "site_name": "站点名称",
  "main_url": "https://main.example.com/",
  "home_url": "/",
  "api_url": "/_aiss/profile/tester_0.json",
  "page": 1,
  "per_page": 24,
  "total_sites": 5,
  "has_more": false,
  "creator": {
    "nicename": "tester_0",
    "name": "Tester 0",
    "bio": "创作者个人简介",
    "avatar": "https://...",
    "cover_url": "https://... 或空字符串",
    "profile_url": "/tester_0/"
  },
  "sites": [
    { "title": "作品标题", "slug": "site-1", "description": "简介", "url": "/tester_0/site-1/", "modified": "2026-12-27 20:00" }
  ]
}</pre>
							</details>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<hr>
			<h2>测试 SMTP 发信</h2>
			<?php if ( isset( $_GET['aiss_smtp_res'] ) ) : // phpcs:ignore ?>
				<?php if ( 'ok' === $_GET['aiss_smtp_res'] ) : // phpcs:ignore ?>
					<div class="notice notice-success"><p>测试邮件已发送，请检查收件箱。</p></div>
				<?php else : ?>
					<div class="notice notice-error"><p>测试发信失败：<?php echo esc_html( isset( $_GET['aiss_smtp_err'] ) ? rawurldecode( (string) wp_unslash( $_GET['aiss_smtp_err'] ) ) : '' ); // phpcs:ignore ?></p></div>
				<?php endif; ?>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;align-items:center;margin-top:8px;">
				<input type="hidden" name="action" value="aiss_test_smtp">
				<?php wp_nonce_field( 'aiss_test_smtp' ); ?>
				<input type="email" name="test_email" class="regular-text" value="<?php echo esc_attr( $o['support_email'] ); ?>" placeholder="收件测试邮箱">
				<button type="submit" class="button">发送测试邮件</button>
			</form>
		</div>
		<?php
	}
}
