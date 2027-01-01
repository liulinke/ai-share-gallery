<?php
defined( 'ABSPATH' ) || exit;

/**
 * wp-admin UI: edit form, saving, uploads, list table, preview redirect.
 */
class AISS_Admin {

	const NONCE = 'aiss_save';

	/** @var bool Suppress WP's redundant green "站点已保存。" banner when we already showed a deploy or upload-error notice. */
	private static $suppress_saved_message = false;

	public static function init() {
		add_action( 'post_edit_form_tag', array( __CLASS__, 'form_enctype' ) );
		add_action( 'add_meta_boxes_' . AISS_POST_TYPE, array( __CLASS__, 'meta_boxes' ) );
		add_filter( 'wp_insert_post_empty_content', array( __CLASS__, 'allow_empty' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'filter_post_data' ), 10, 2 );
		add_filter( 'wp_untrash_post_status', array( __CLASS__, 'untrash_status' ), 10, 3 );
		add_action( 'save_post_' . AISS_POST_TYPE, array( __CLASS__, 'save' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'post_updated_messages', array( __CLASS__, 'messages' ) );
		add_filter( 'bulk_post_updated_messages', array( __CLASS__, 'bulk_messages' ), 10, 2 );
		add_action( 'admin_post_aiss_preview', array( __CLASS__, 'preview_redirect' ) );
		add_action( 'admin_post_aiss_toggle_visibility', array( __CLASS__, 'toggle_visibility' ) );
		add_action( 'admin_menu', array( __CLASS__, 'guide_menu' ) );
		add_action( 'admin_menu', array( __CLASS__, 'simplify_creator_menus' ), 999 );
		add_action( 'wp_before_admin_bar_render', array( __CLASS__, 'simplify_creator_admin_bar' ), 999 );
		add_action( 'load-index.php', array( __CLASS__, 'redirect_creator_dashboard' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'disable_autosave' ), 99 );
		add_action( 'admin_footer', array( __CLASS__, 'footer_script' ) );
		add_action( 'admin_head', array( __CLASS__, 'admin_css' ) );

		add_filter( 'manage_' . AISS_POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . AISS_POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_actions' ), 10, 2 );
		add_filter( 'bulk_actions-edit-' . AISS_POST_TYPE, array( __CLASS__, 'bulk_actions' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'restrict_list' ) );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'restrict_media_ajax' ) );
		add_filter( 'display_post_states', array( __CLASS__, 'filter_post_states' ), 10, 2 );
		add_filter( 'admin_footer_text', array( __CLASS__, 'filter_admin_footer_text' ) );
		add_filter( 'views_edit-' . AISS_POST_TYPE, array( __CLASS__, 'views' ) );
	}

	/**
	 * Send non-admin creators straight to their Static Sites list on login instead of the noisy WP Dashboard.
	 */
	public static function creator_login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if ( $user instanceof WP_User && ! user_can( $user, 'manage_options' ) && user_can( $user, 'edit_ai_static_sites' ) ) {
			if ( '' === trim( (string) $requested_redirect_to ) || admin_url() === (string) $requested_redirect_to ) {
				return admin_url( 'edit.php?post_type=' . AISS_POST_TYPE );
			}
		}
		return $redirect_to;
	}

	private static function is_our_screen() {
		$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $s && AISS_POST_TYPE === $s->post_type;
	}

	/* --------------------------- edit form ---------------------------- */

	public static function form_enctype( $post ) {
		if ( AISS_POST_TYPE === $post->post_type ) {
			echo ' enctype="multipart/form-data"';
		}
	}

	public static function meta_boxes( $post ) {
		remove_meta_box( 'submitdiv', AISS_POST_TYPE, 'side' );
		remove_meta_box( 'slugdiv', AISS_POST_TYPE, 'normal' );
		add_meta_box( 'aiss_publish', '保存与可见性', array( __CLASS__, 'box_publish' ), AISS_POST_TYPE, 'side', 'high' );
		add_meta_box( 'aiss_links', '访问链接', array( __CLASS__, 'box_links' ), AISS_POST_TYPE, 'side', 'default' );
		add_meta_box( 'aiss_main', '站点设置与文件', array( __CLASS__, 'box_main' ), AISS_POST_TYPE, 'normal', 'high' );
	}

	public static function box_publish( $post ) {
		wp_nonce_field( self::NONCE, 'aiss_nonce' );
		$is_public   = 'publish' === $post->post_status;
		$is_locked   = AISS_Governance::is_locked( $post->ID );
		$can_publish = current_user_can( 'publish_ai_static_sites' ) && ( ! $is_locked || current_user_can( 'manage_options' ) );
		?>
		<div class="submitbox" id="submitpost">
			<?php if ( $is_locked ) : ?>
				<div style="background:#fef2f2;border-left:3px solid #dc2626;padding:8px 10px;margin-bottom:10px;font-size:12px;color:#991b1b;">
					<strong>已被管理员违规下架并锁定</strong>
					<?php if ( '' !== AISS_Governance::lock_reason( $post->ID ) ) : ?>
						<br><?php echo esc_html( AISS_Governance::lock_reason( $post->ID ) ); ?>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<div class="aiss-vis">
				<label><input type="radio" name="aiss_visibility" value="private" <?php checked( ! $is_public ); ?>> <strong>私有</strong><br><span class="description">仅自己（及管理员）可通过「预览」查看，不出现在个人公开页。</span></label>
				<label><input type="radio" name="aiss_visibility" value="publish" <?php checked( $is_public ); ?> <?php disabled( ! $can_publish ); ?>> <strong>公开</strong><br><span class="description">任何人可通过链接访问，并展示在个人公开页。</span></label>
			</div>
			<div class="aiss-actions" id="major-publishing-actions">
				<div>
					<?php if ( 'auto-draft' !== $post->post_status && current_user_can( 'delete_post', $post->ID ) ) : ?>
						<a class="submitdelete deletion" href="<?php echo esc_url( get_delete_post_link( $post->ID ) ); ?>">移至回收站</a>
					<?php endif; ?>
				</div>
				<div style="display:flex;align-items:center;gap:6px">
					<span class="spinner" style="float:none;margin:0"></span>
					<input type="submit" name="save" id="publish" class="button button-primary button-large" value="保存">
				</div>
			</div>
		</div>
		<?php
	}

	public static function box_links( $post ) {
		$base = AISS_Settings::preview_base_url();
		if ( '' === $base ) {
			echo '<p>尚未配置预览子域名。';
			if ( current_user_can( 'manage_options' ) ) {
				echo ' <a href="' . esc_url( admin_url( 'options-general.php?page=ai-static-sites' ) ) . '">去设置</a>';
			}
			echo '</p>';
			return;
		}
		$profile = AISS_Post_Type::profile_url( (int) ( $post->post_author ? $post->post_author : get_current_user_id() ) );
		$site    = AISS_Post_Type::site_url( $post );
		$has     = AISS_Storage::has_site( $post->ID );
		?>
		<p><strong>个人公开页</strong><br><code class="aiss-url" title="<?php echo esc_attr( $profile ); ?>"><?php echo esc_html( $profile ); ?></code><br>
			<button type="button" class="button button-small" data-aiss-copy="<?php echo esc_attr( $profile ); ?>">复制</button>
			<a class="button button-small" href="<?php echo esc_url( $profile ); ?>" target="_blank" rel="noopener">打开</a></p>
		<?php if ( $site ) : ?>
			<p><strong>站点链接</strong><br><code class="aiss-url" title="<?php echo esc_attr( $site ); ?>"><?php echo esc_html( $site ); ?></code><br>
				<button type="button" class="button button-small" data-aiss-copy="<?php echo esc_attr( $site ); ?>">复制</button>
				<?php if ( 'publish' === $post->post_status && $has ) : ?>
					<a class="button button-small" href="<?php echo esc_url( $site ); ?>" target="_blank" rel="noopener">打开</a>
				<?php endif; ?>
			</p>
			<?php if ( $has ) : ?>
				<?php if ( 'publish' !== $post->post_status ) : ?>
					<p><a class="button" href="<?php echo esc_url( self::preview_link( $post ) ); ?>" target="_blank" rel="noopener">预览站点</a></p>
					<p class="description">私有站点：链接仅对通过「预览」打开的浏览器有效（2 小时）。</p>
				<?php endif; ?>
			<?php else : ?>
				<p class="description">上传文件后即可预览。</p>
			<?php endif; ?>
		<?php else : ?>
			<p class="description">保存后生成站点链接。</p>
		<?php endif; ?>
		<?php
	}

	public static function box_main( $post ) {
		$slug     = AISS_Post_Type::get_slug( $post->ID );
		$author   = get_userdata( (int) ( $post->post_author ? $post->post_author : get_current_user_id() ) );
		$base     = AISS_Settings::preview_base_url();
		$prefix   = ( '' !== $base ? $base : '/' ) . ( $author ? $author->user_nicename : '' ) . '/';
		$deploy   = AISS_Post_Type::get_deploy_meta( $post->ID );
		$files    = $deploy['files'];
		$bytes    = $deploy['bytes'];
		$deployed = $deploy['deployed_at'];
		$source   = $deploy['source'];
		$max_zip  = (int) AISS_Settings::get( 'max_zip_mb' );
		$php_max  = wp_max_upload_size();
		?>
		<table class="form-table aiss-form" role="presentation">
			<tr>
				<th scope="row"><label for="aiss_slug">访问标识</label></th>
				<td>
					<div class="aiss-slug-row"><span class="aiss-prefix"><?php echo esc_html( $prefix ); ?></span><input id="aiss_slug" type="text" name="aiss_slug" value="<?php echo esc_attr( $slug ); ?>" maxlength="63" pattern="[a-z0-9][a-z0-9-]{0,62}" title="仅支持小写字母、数字和短横线，且需以字母或数字开头" placeholder="my-site" autocomplete="off"><span class="aiss-prefix">/</span></div>
					<p id="aiss_slug_hint" class="description" style="color:#b32d2e;display:none;margin-top:4px"></p>
					<p class="description">小写字母、数字和连字符，在你名下唯一。留空则根据标题自动生成。</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="aiss_excerpt">简介 / 备注</label></th>
				<td><textarea id="aiss_excerpt" name="aiss_excerpt" rows="3" class="large-text" maxlength="500"><?php echo esc_textarea( AISS_Post_Type::plain_text( $post->post_excerpt ) ); ?></textarea>
				<p class="description">公开后会显示在个人公开页的卡片上。</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="aiss_cover_url">作品封面图（可选）</label></th>
				<td>
					<?php $cover_url = AISS_Post_Type::get_cover_url( $post->ID ); ?>
					<div id="aiss-site-cover-preview" style="margin-bottom:10px;<?php echo '' === $cover_url ? 'display:none;' : ''; ?>">
						<img src="<?php echo esc_url( $cover_url ); ?>" alt="" style="max-width:320px;max-height:180px;border-radius:6px;border:1px solid #dcdcde;display:block;object-fit:cover;">
					</div>
					<p style="margin:0 0 8px;">
						<?php if ( current_user_can( 'upload_files' ) ) : ?>
							<button type="button" class="button" id="aiss-site-cover-pick">从媒体库选择 / 上传</button>
						<?php endif; ?>
						<button type="button" class="button" id="aiss-site-cover-clear" style="<?php echo '' === $cover_url ? 'display:none;' : ''; ?>">清除封面</button>
					</p>
					<input id="aiss_cover_url" type="url" name="aiss_cover_url" class="large-text" value="<?php echo esc_attr( $cover_url ); ?>" placeholder="或直接填写外部图片 URL（https://...）">
					<p class="description">建议 16:9 横图；设置后会在你的个人公开页卡片顶部展示缩略图，留空则显示极简文字卡片。</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="aiss_package"><?php echo AISS_Storage::has_site( $post->ID ) ? '重新上传' : '上传文件'; ?></label></th>
				<td>
					<?php $eff_max = min( $max_zip * MB_IN_BYTES, $php_max ); ?>
					<div id="aiss_dropzone" class="aiss-dropzone" data-max-bytes="<?php echo (int) $eff_max; ?>">
						<input id="aiss_package" type="file" name="aiss_package" accept=".zip,.html,.htm" class="aiss-hidden-input">
						<input id="aiss_dir_picker" type="file" webkitdirectory directory multiple class="aiss-hidden-input">
						<div class="aiss-drop-actions">
							<button type="button" class="button" id="aiss_pick_file">选择 .html / .zip 文件</button>
							<button type="button" class="button" id="aiss_pick_dir">选择整个文件夹</button>
							<span class="aiss-drop-hint">或直接将文件 / 文件夹拖拽到此区域</span>
						</div>
						<div id="aiss_upload_status" class="aiss-upload-status"></div>
					</div>
					<p class="description">支持单个 <code>.html</code>/<code>.htm</code>、<code>.zip</code> 压缩包，或<strong>直接选择整个项目文件夹</strong>（自动打包上传，根目录需含 index.html）。上限 <?php echo esc_html( size_format( $eff_max ) ); ?>。重新上传会整体替换旧版本。</p>
					<p class="description">提示：页面内请使用相对路径（如 <code>./assets/app.js</code>），不要以 <code>/</code> 开头。<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . AISS_POST_TYPE . '&page=aiss-guide' ) ); ?>" target="_blank" rel="noopener">查看上传与打包说明 →</a></p>
				</td>
			</tr>
			<tr>
				<th scope="row">当前部署</th>
				<td>
					<?php if ( AISS_Storage::has_site( $post->ID ) ) : ?>
						<?php echo esc_html( sprintf( '%d 个文件，%s', $files, size_format( $bytes ) ) ); ?>
						<?php if ( $deployed ) : ?>
							· 更新于 <?php echo esc_html( wp_date( 'Y-m-d H:i', $deployed ) ); ?>
						<?php endif; ?>
						<?php if ( $source ) : ?>
							· 来源 <code><?php echo esc_html( $source ); ?></code>
						<?php endif; ?>
					<?php else : ?>
						<span class="aiss-warn">尚未上传文件</span>
					<?php endif; ?>
				</td>
			</tr>
		</table>
		<?php
	}

	/* ------------------------------ save ------------------------------ */

	private static function nonce_ok() {
		return isset( $_POST['aiss_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aiss_nonce'] ) ), self::NONCE );
	}

	public static function allow_empty( $maybe_empty, $postarr ) {
		if ( isset( $postarr['post_type'] ) && AISS_POST_TYPE === $postarr['post_type'] && self::nonce_ok() ) {
			return false;
		}
		return $maybe_empty;
	}

	public static function filter_post_data( $data, $postarr ) {
		if ( AISS_POST_TYPE !== $data['post_type'] || ! self::nonce_ok() ) {
			return $data;
		}
		if ( empty( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) ( isset( $postarr['ID'] ) ? $postarr['ID'] : 0 ) ) {
			return $data;
		}
		if ( in_array( $data['post_status'], array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
			return $data;
		}

		$fields = array(
			'visibility' => isset( $_POST['aiss_visibility'] ) ? wp_unslash( $_POST['aiss_visibility'] ) : 'private', // phpcs:ignore
			'title'      => $data['post_title'],
		);
		if ( isset( $_POST['aiss_excerpt'] ) ) {
			$fields['excerpt'] = wp_unslash( $_POST['aiss_excerpt'] ); // phpcs:ignore
		}

		$normalized = AISS_Publisher::normalize_post_fields(
			$fields,
			array(
				'on_invalid'      => 'default',
				'on_unauthorized' => 'downgrade',
			)
		);
		if ( ! is_wp_error( $normalized ) ) {
			$data = array_merge( $data, $normalized );
		}
		$post_id_check = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( $post_id_check > 0 && 'publish' === $data['post_status']
			&& AISS_Governance::is_locked( $post_id_check ) && ! current_user_can( 'manage_options' ) ) {
			$data['post_status'] = 'private';
			self::add_notice( 'error', '该站点已被管理员违规下架并锁定，无法自行公开。' );
		}
		$data['post_password'] = '';

		return $data;
	}

	public static function untrash_status( $new_status, $post_id, $previous_status = '' ) {
		if ( AISS_POST_TYPE === get_post_type( $post_id ) ) {
			return 'private';
		}
		return $new_status;
	}

	public static function save( $post_id, $post ) {
		if ( ! self::nonce_ok() || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( empty( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || 'trash' === $post->post_status ) {
			return;
		}

		$raw_slug    = isset( $_POST['aiss_slug'] ) ? wp_unslash( $_POST['aiss_slug'] ) : ''; // phpcs:ignore
		$raw_package = isset( $_FILES['aiss_package'] ) ? $_FILES['aiss_package'] : null; // phpcs:ignore
		if ( isset( $_POST['aiss_cover_url'] ) ) { // phpcs:ignore
			$cover_url = trim( (string) wp_unslash( $_POST['aiss_cover_url'] ) ); // phpcs:ignore
			if ( '' !== $cover_url && preg_match( '#^https?://#i', $cover_url ) ) {
				update_post_meta( $post_id, AISS_Post_Type::META_COVER_URL, esc_url_raw( $cover_url ) );
			} else {
				delete_post_meta( $post_id, AISS_Post_Type::META_COVER_URL );
			}
		}

		$result = AISS_Publisher::finalize_admin_save( $post, $raw_slug, $raw_package );
		foreach ( $result['notices'] as $notice ) {
			self::add_notice( $notice['type'], $notice['message'] );
		}
	}

	/* ---------------------------- notices ----------------------------- */

	private static function add_notice( $type, $msg ) {
		$key   = 'aiss_notices_' . get_current_user_id();
		$list  = get_transient( $key );
		$list  = is_array( $list ) ? $list : array();
		$list[] = array( $type, $msg );
		set_transient( $key, $list, 120 );
	}

	public static function notices() {
		if ( ! self::is_our_screen() ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'edit-' . AISS_POST_TYPE === $screen->id ) {
			$me          = wp_get_current_user();
			$profile_url = $me instanceof WP_User && $me->ID > 0 ? AISS_Post_Type::profile_url( $me ) : '';
			$appear_url  = admin_url( 'profile.php#aiss-creator-appearance' );
			if ( '' !== $profile_url ) {
				echo '<div class="notice notice-info" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;padding:10px 14px;border-left-color:#c2410c;">'
					. '<span><strong>我的个人公开页：</strong><a href="' . esc_url( $profile_url ) . '" target="_blank" rel="noopener">' . esc_html( $profile_url ) . '</a></span>'
					. '<span style="display:flex;gap:8px;align-items:center">'
					. '<a class="button button-small" href="' . esc_url( $appear_url ) . '">设置主页封面与皮肤</a>'
					. '<a class="button button-small button-primary" href="' . esc_url( $profile_url ) . '" target="_blank" rel="noopener">打开公开主页 ↗</a>'
					. '</span></div>';
			}
		}
		if ( '' === AISS_Settings::preview_host() ) {
			echo '<div class="notice notice-warning"><p>AI Static Sites：尚未配置预览子域名，站点暂时无法访问。';
			if ( current_user_can( 'manage_options' ) ) {
				echo ' <a href="' . esc_url( admin_url( 'options-general.php?page=ai-static-sites' ) ) . '">前往设置</a>';
			}
			echo '</p></div>';
		}
		self::$suppress_saved_message = false;
		$key                          = 'aiss_notices_' . get_current_user_id();
		$list                         = get_transient( $key );
		if ( ! is_array( $list ) || ! $list ) {
			return;
		}
		delete_transient( $key );
		$has_upload_err = false;
		$has_deploy_ok  = false;
		foreach ( $list as $n ) {
			if ( 'error' === $n[0] && false !== strpos( (string) $n[1], '上传失败' ) ) {
				$has_upload_err = true;
			} elseif ( 'success' === $n[0] && false !== strpos( (string) $n[1], '部署成功' ) ) {
				$has_deploy_ok = true;
			}
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $n[0] ), esc_html( $n[1] ) );
		}
		if ( $has_upload_err || $has_deploy_ok ) {
			self::$suppress_saved_message = true;
		}
		if ( $has_upload_err && ! empty( $_GET['message'] ) ) { // phpcs:ignore
			echo '<div class="notice notice-info is-dismissible"><p>基本信息已保存，但文件部署未变更。</p></div>';
		}
	}

	public static function messages( $messages ) {
		if ( self::$suppress_saved_message ) {
			$messages[ AISS_POST_TYPE ] = array_fill( 0, 11, '' );
			return $messages;
		}
		$messages[ AISS_POST_TYPE ]    = array_fill( 0, 11, '站点已保存。' );
		$messages[ AISS_POST_TYPE ][0] = '';
		return $messages;
	}

	public static function bulk_messages( $bulk_messages, $bulk_counts ) {
		$bulk_messages[ AISS_POST_TYPE ] = array(
			'updated'   => sprintf( '已更新 %d 个站点。', (int) $bulk_counts['updated'] ),
			'locked'    => sprintf( '%d 个站点正在被他人编辑，未更新。', (int) $bulk_counts['locked'] ),
			'deleted'   => sprintf( '已永久删除 %d 个站点。', (int) $bulk_counts['deleted'] ),
			'trashed'   => sprintf( '已将 %d 个站点移至回收站。', (int) $bulk_counts['trashed'] ),
			'untrashed' => sprintf( '已从回收站恢复 %d 个站点。', (int) $bulk_counts['untrashed'] ),
		);
		return $bulk_messages;
	}

	/* ---------------------------- preview ----------------------------- */

	public static function preview_link( $post ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=aiss_preview&post=' . (int) $post->ID ), 'aiss_preview_' . (int) $post->ID );
	}

	public static function preview_redirect() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		check_admin_referer( 'aiss_preview_' . $post_id );
		$post = get_post( $post_id );
		if ( ! $post || AISS_POST_TYPE !== $post->post_type || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( '无权预览此站点。', 403 );
		}
		if ( ! in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
			wp_die( '站点尚未保存。', 400 );
		}
		$url = 'publish' === $post->post_status ? AISS_Post_Type::site_url( $post ) : AISS_Token::preview_url( $post );
		if ( '' === $url ) {
			wp_die( '尚未配置预览子域名或站点访问标识。', 400 );
		}
		nocache_headers();
		wp_redirect( $url ); // phpcs:ignore -- external preview host is intentional.
		exit;
	}

	/** One-click list-table action to switch a site between public and private. */
	public static function toggle_visibility() {
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0; // phpcs:ignore
		$to      = isset( $_GET['to'] ) ? sanitize_key( (string) $_GET['to'] ) : ''; // phpcs:ignore
		check_admin_referer( 'aiss_vis_' . $post_id );

		$post = get_post( $post_id );
		if ( ! $post || AISS_POST_TYPE !== $post->post_type || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( '无权修改此站点的可见性。', 403 );
		}
		if ( ! in_array( $to, array( 'publish', 'private' ), true ) ) {
			wp_die( '无效的可见性参数。', 400 );
		}
		if ( 'publish' === $to ) {
			if ( ! current_user_can( 'publish_ai_static_sites' ) ) {
				self::add_notice( 'error', '当前账号无权公开站点。' );
			} elseif ( AISS_Governance::is_locked( $post_id ) && ! current_user_can( 'manage_options' ) ) {
				self::add_notice( 'error', '该站点已被管理员违规下架并锁定，无法自行公开。' );
			} else {
				wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ) );
				self::add_notice( 'success', '已将「' . AISS_Post_Type::plain_text( $post->post_title ) . '」设为公开。' );
			}
		} else {
			wp_update_post( array( 'ID' => $post_id, 'post_status' => 'private' ) );
			self::add_notice( 'success', '已将「' . AISS_Post_Type::plain_text( $post->post_title ) . '」设为私有。' );
		}
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . AISS_POST_TYPE ) );
		exit;
	}

	/* --------------------------- list table --------------------------- */

	public static function columns( $cols ) {
		$new = array(
			'cb'              => $cols['cb'],
			'title'           => '标题',
			'aiss_slug'       => '访问标识',
			'aiss_visibility' => '可见性',
			'aiss_files'      => '文件',
			'aiss_views'      => '浏览量',
			'aiss_links'      => '链接',
		);
		if ( current_user_can( 'edit_others_ai_static_sites' ) ) {
			$new['author'] = '作者';
		}
		$new['aiss_modified'] = '更新时间';
		return $new;
	}

	public static function column( $col, $post_id ) {
		$post = get_post( $post_id );
		switch ( $col ) {
			case 'aiss_slug':
				$slug_val = AISS_Post_Type::get_slug( $post_id );
				echo '<code class="aiss-slug-pill" title="' . esc_attr( $slug_val ) . '">' . esc_html( $slug_val ) . '</code>';
				break;
			case 'aiss_visibility':
				if ( AISS_Governance::is_locked( $post_id ) ) {
					echo '<span class="aiss-badge" style="background:#fee2e2;color:#991b1b">违规锁定</span>';
				} elseif ( 'publish' === $post->post_status ) {
					echo '<span class="aiss-badge aiss-public">公开</span>';
				} elseif ( 'private' === $post->post_status ) {
					echo '<span class="aiss-badge aiss-private">私有</span>';
				} else {
					echo esc_html( $post->post_status );
				}
				break;
			case 'aiss_files':
				if ( AISS_Storage::has_site( $post_id ) ) {
					$deploy = AISS_Post_Type::get_deploy_meta( $post_id );
					echo esc_html( sprintf( '%d 个 / %s', $deploy['files'], size_format( $deploy['bytes'] ) ) );
				} else {
					echo '<span class="aiss-warn">未上传</span>';
				}
				break;
			case 'aiss_views':
				echo esc_html( (string) AISS_Post_Type::get_views( $post_id ) );
				break;
			case 'aiss_links':
				$site = AISS_Post_Type::site_url( $post );
				if ( $site && 'trash' !== $post->post_status ) {
					echo '<button type="button" class="button button-small" data-aiss-copy="' . esc_attr( $site ) . '">复制链接</button> ';
					if ( AISS_Storage::has_site( $post_id ) && current_user_can( 'edit_post', $post_id ) ) {
						echo '<a class="button button-small" target="_blank" rel="noopener" href="' . esc_url( self::preview_link( $post ) ) . '">' . ( 'publish' === $post->post_status ? '打开' : '预览' ) . '</a>';
					}
				}
				break;
			case 'aiss_modified':
				echo esc_html( mysql2date( 'Y-m-d H:i', $post->post_modified ) );
				break;
		}
	}

	public static function row_actions( $actions, $post ) {
		if ( AISS_POST_TYPE === $post->post_type ) {
			unset( $actions['inline hide-if-no-js'], $actions['view'] );
			if ( 'trash' !== $post->post_status && current_user_can( 'edit_post', $post->ID ) ) {
				$locked = AISS_Governance::is_locked( $post->ID );
				if ( 'publish' === $post->post_status ) {
					$v_url = wp_nonce_url(
						admin_url( 'admin-post.php?action=aiss_toggle_visibility&post_id=' . (int) $post->ID . '&to=private' ),
						'aiss_vis_' . (int) $post->ID
					);
					$actions['aiss_vis'] = '<a href="' . esc_url( $v_url ) . '">设为私有</a>';
				} elseif ( current_user_can( 'publish_ai_static_sites' ) && ( ! $locked || current_user_can( 'manage_options' ) ) ) {
					$v_url = wp_nonce_url(
						admin_url( 'admin-post.php?action=aiss_toggle_visibility&post_id=' . (int) $post->ID . '&to=publish' ),
						'aiss_vis_' . (int) $post->ID
					);
					$actions['aiss_vis'] = '<a href="' . esc_url( $v_url ) . '" style="color:#0a5c1f">设为公开</a>';
				}
			}
			if ( current_user_can( 'manage_options' ) && 'trash' !== $post->post_status ) {
				$locked = AISS_Governance::is_locked( $post->ID );
				$mode   = $locked ? 'unlock' : 'lock';
				$label  = $locked ? '解除锁定' : '违规下架';
				$url    = wp_nonce_url(
					admin_url( 'admin-post.php?action=aiss_mod_toggle&post_id=' . (int) $post->ID . '&mode=' . $mode ),
					'aiss_mod_' . (int) $post->ID
				);
				$style  = $locked ? 'color:#15803d;' : 'color:#b91c1c;';
				$actions['aiss_mod'] = '<a href="' . esc_url( $url ) . '" style="' . $style . '">' . esc_html( $label ) . '</a>';
			}
		}
		return $actions;
	}

	public static function bulk_actions( $actions ) {
		unset( $actions['edit'] );
		return $actions;
	}

	public static function restrict_list( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		$pt = $query->get( 'post_type' );
		if ( AISS_POST_TYPE === $pt && ! current_user_can( 'edit_others_ai_static_sites' ) ) {
			$query->set( 'author', get_current_user_id() );
		} elseif ( 'attachment' === $pt && ! current_user_can( 'manage_options' ) && ! current_user_can( 'edit_others_posts' ) ) {
			$query->set( 'author', get_current_user_id() );
		}
	}

	/** Isolate Media Library modal queries so creators only see their own uploads. */
	public static function restrict_media_ajax( $query ) {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'edit_others_posts' ) ) {
			$query['author'] = get_current_user_id();
		}
		return $query;
	}

	/** Hide WordPress native "— Private" suffix on our list table since we already render a dedicated visibility badge column. */
	public static function filter_post_states( $states, $post ) {
		if ( $post instanceof WP_Post && AISS_POST_TYPE === $post->post_type ) {
			unset( $states['private'] );
		}
		return $states;
	}

	public static function filter_admin_footer_text( $text ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return esc_html( (string) get_bloginfo( 'name' ) ) . ' · 创作者后台';
		}
		return $text;
	}

	public static function views( $views ) {
		if ( current_user_can( 'edit_others_ai_static_sites' ) ) {
			return $views;
		}
		// Non-admins only ever see their own sites; hide global counts.
		$out = array();
		foreach ( array( 'mine', 'publish', 'private', 'trash' ) as $k ) {
			if ( isset( $views[ $k ] ) ) {
				$out[ $k ] = preg_replace( '#\s*<span class="count">.*?</span>#', '', $views[ $k ] );
			}
		}
		return $out;
	}

	/* ----------------------------- assets ----------------------------- */

	public static function disable_autosave( $hook = '' ) {
		if ( self::is_our_screen() ) {
			wp_dequeue_script( 'autosave' );
			if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && current_user_can( 'upload_files' ) ) {
				wp_enqueue_media();
			}
		}
	}

	private static function should_simplify_creator_ui() {
		return ! current_user_can( 'manage_options' ) && (bool) AISS_Settings::get( 'simplify_creator_admin' );
	}

	public static function simplify_creator_menus() {
		if ( ! self::should_simplify_creator_ui() ) {
			return;
		}
		remove_menu_page( 'index.php' );
		remove_menu_page( 'edit.php' );
		remove_menu_page( 'edit-comments.php' );
		remove_menu_page( 'tools.php' );
	}

	public static function simplify_creator_admin_bar() {
		if ( ! self::should_simplify_creator_ui() ) {
			return;
		}
		global $wp_admin_bar;
		if ( ! is_object( $wp_admin_bar ) ) {
			return;
		}
		foreach ( array( 'wp-logo', 'site-name', 'comments', 'new-content', 'search', 'commands' ) as $node ) {
			$wp_admin_bar->remove_node( $node );
		}
	}

	public static function redirect_creator_dashboard() {
		if ( ! self::should_simplify_creator_ui() || ! current_user_can( 'edit_ai_static_sites' ) ) {
			return;
		}
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . AISS_POST_TYPE ) );
		exit;
	}

	public static function admin_css() {
		if ( self::should_simplify_creator_ui() ) {
			?>
			<style>
				#collapse-menu,
				#screen-options-link-wrap,
				#wp-admin-bar-root-default > li:not(#wp-admin-bar-menu-toggle) {
					display: none !important;
				}
			</style>
			<?php
		}
		if ( ! self::is_our_screen() ) {
			return;
		}
		?>
		<style>
			.aiss-vis label{display:block;margin:0 0 12px}
			.aiss-vis .description{margin-left:24px;display:inline-block}
			.aiss-actions{display:flex;justify-content:space-between;align-items:center;border-top:1px solid #dcdcde;padding-top:10px;margin:0 -12px -12px;padding:10px 12px;background:#f6f7f7}
			.aiss-actions .submitdelete{color:#b32d2e}
			.aiss-url{display:block;white-space:nowrap;overflow-x:auto;margin:4px 0 6px;padding:4px 6px;background:#f6f7f7;border-radius:4px;font-size:12px;line-height:1.45}
			.aiss-slug-row{display:flex;flex-wrap:wrap;align-items:center;gap:4px}
			.aiss-prefix{color:#646970;font-family:monospace;white-space:nowrap}
			.aiss-form #aiss_slug{width:200px;font-family:monospace}
			.aiss-badge{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;line-height:20px}
			.aiss-slug-pill{display:inline-block;max-width:210px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;vertical-align:middle}
			.aiss-public{background:#d1f0d8;color:#0a5c1f}
			.aiss-private{background:#f0f0f1;color:#50575e}
			.aiss-warn{color:#b26200}
			.aiss-dropzone{border:2px dashed #c3c4c7;border-radius:8px;padding:16px;background:#fbfbfc;transition:border-color .15s,background .15s}
			.aiss-dropzone.is-dragover{border-color:#2271b1;background:#f0f6fc}
			.aiss-hidden-input{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}
			.aiss-drop-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
			.aiss-drop-hint{color:#646970;font-size:13px}
			.aiss-upload-status{margin-top:10px;font-size:13px;line-height:1.5}
			.aiss-upload-status:empty{display:none}
			.aiss-upload-status.is-ok{color:#0a5c1f}
			.aiss-upload-status.is-err{color:#b32d2e}
			.aiss-upload-status.is-busy{color:#2271b1}
			@media (max-width:850px){
				.post-type-ai_static_site #poststuff #post-body.columns-2{display:flex;flex-direction:column;margin-right:0}
				.post-type-ai_static_site #poststuff #post-body.columns-2 #post-body-content{order:1;width:100%}
				.post-type-ai_static_site #poststuff #post-body.columns-2 #postbox-container-2{order:2;width:100%}
				.post-type-ai_static_site #poststuff #post-body.columns-2 #postbox-container-1{order:3;width:100%;float:none;margin-right:0}
			}
			@media (max-width:782px){.aiss-form #aiss_slug{width:100%}.aiss-prefix{display:block}}
		</style>
		<?php
	}

	public static function footer_script() {
		if ( ! self::is_our_screen() ) {
			return;
		}
		?>
		<script>
		document.addEventListener('click', function (e) {
			var b = e.target.closest && e.target.closest('[data-aiss-copy]');
			if (!b) return;
			e.preventDefault();
			var text = b.getAttribute('data-aiss-copy'), label = b.textContent;
			var done = function () { b.textContent = '已复制'; setTimeout(function () { b.textContent = label; }, 1500); };
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(done);
			} else {
				var t = document.createElement('textarea');
				t.value = text; t.style.position = 'fixed'; t.style.opacity = '0';
				document.body.appendChild(t); t.select();
				try { document.execCommand('copy'); done(); } catch (err) {}
				document.body.removeChild(t);
			}
		});

		(function () {
			var slugInput = document.getElementById('aiss_slug');
			var slugHint = document.getElementById('aiss_slug_hint');
			if (slugInput && slugHint) {
				var slugRe = /^[a-z0-9][a-z0-9-]{0,62}$/;
				function checkSlug() {
					var v = slugInput.value.trim();
					if (v !== '' && !slugRe.test(v)) {
						slugHint.textContent = '仅支持小写字母、数字和短横线，且需以字母或数字开头。';
						slugHint.style.display = '';
					} else {
						slugHint.textContent = '';
						slugHint.style.display = 'none';
					}
				}
				slugInput.addEventListener('input', checkSlug);
				slugInput.addEventListener('invalid', checkSlug);
			}

			var pickBtn = document.getElementById('aiss-site-cover-pick');
			var clearBtn = document.getElementById('aiss-site-cover-clear');
			var urlInput = document.getElementById('aiss_cover_url');
			var preview = document.getElementById('aiss-site-cover-preview');
			if (urlInput && preview) {
				var img = preview.querySelector('img');
				var frame = null;
				function syncPreview(src) {
					var val = (src || '').trim();
					if (/^https?:\/\//i.test(val)) {
						if (img) img.src = val;
						preview.style.display = '';
						if (clearBtn) clearBtn.style.display = '';
					} else {
						if (img) img.src = '';
						preview.style.display = 'none';
						if (clearBtn) clearBtn.style.display = 'none';
					}
				}
				if (pickBtn) {
					pickBtn.addEventListener('click', function (e) {
						e.preventDefault();
						if (!window.wp || !wp.media) return;
						if (!frame) {
							frame = wp.media({
								title: '选择作品封面图',
								button: { text: '设为封面' },
								library: { type: 'image' },
								multiple: false
							});
							frame.on('select', function () {
								var att = frame.state().get('selection').first().toJSON();
								var src = (att.sizes && att.sizes.large && att.sizes.large.url) ? att.sizes.large.url : (att.url || '');
								urlInput.value = src;
								syncPreview(src);
							});
						}
						frame.open();
					});
				}
				if (clearBtn) {
					clearBtn.addEventListener('click', function () {
						urlInput.value = '';
						syncPreview('');
					});
				}
				urlInput.addEventListener('input', function () {
					syncPreview(urlInput.value);
				});
			}
		})();

		(function () {
			var postForm = document.getElementById('post');
			if (postForm) {
				postForm.addEventListener('submit', function () {
					if (window.jQuery) window.jQuery(window).off('beforeunload.edit-post');
					if (window.wp && window.wp.autosave && window.wp.autosave.server) {
						window.wp.autosave.server.suspend();
					}
				});
			}
			var zone = document.getElementById('aiss_dropzone');
			if (!zone) return;
			var fileInput = document.getElementById('aiss_package');
			var dirInput = document.getElementById('aiss_dir_picker');
			var pickFile = document.getElementById('aiss_pick_file');
			var pickDir = document.getElementById('aiss_pick_dir');
			var statusEl = document.getElementById('aiss_upload_status');
			var saveBtn = document.getElementById('publish');
			var maxBytes = parseInt(zone.getAttribute('data-max-bytes') || '0', 10);

			function setStatus(cls, text) {
				statusEl.className = 'aiss-upload-status' + (cls ? ' ' + cls : '');
				statusEl.textContent = text;
			}
			function fmtBytes(b) {
				if (b >= 1048576) return (b / 1048576).toFixed(2) + ' MB';
				if (b >= 1024) return (b / 1024).toFixed(1) + ' KB';
				return b + ' B';
			}

			var crcTable = (function () {
				var t = new Uint32Array(256);
				for (var i = 0; i < 256; i++) {
					var c = i;
					for (var k = 0; k < 8; k++) c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
					t[i] = c >>> 0;
				}
				return t;
			})();
			function crc32(bytes) {
				var c = 0xffffffff;
				for (var i = 0; i < bytes.length; i++) c = crcTable[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
				return (c ^ 0xffffffff) >>> 0;
			}

			function buildZip(items) {
				var enc = new TextEncoder();
				var localParts = [];
				var cdParts = [];
				var offset = 0;
				for (var i = 0; i < items.length; i++) {
					var nameBytes = enc.encode(items[i].path);
					var data = items[i].data;
					var crc = crc32(data);
					var len = data.length;

					var lh = new ArrayBuffer(30);
					var lv = new DataView(lh);
					lv.setUint32(0, 0x04034b50, true);
					lv.setUint16(4, 20, true);
					lv.setUint16(6, 0x0800, true);
					lv.setUint16(8, 0, true);
					lv.setUint32(14, crc, true);
					lv.setUint32(18, len, true);
					lv.setUint32(22, len, true);
					lv.setUint16(26, nameBytes.length, true);
					localParts.push(new Uint8Array(lh), nameBytes, data);

					var ch = new ArrayBuffer(46);
					var cv = new DataView(ch);
					cv.setUint32(0, 0x02014b50, true);
					cv.setUint16(4, 20, true);
					cv.setUint16(6, 20, true);
					cv.setUint16(8, 0x0800, true);
					cv.setUint16(10, 0, true);
					cv.setUint32(16, crc, true);
					cv.setUint32(20, len, true);
					cv.setUint32(24, len, true);
					cv.setUint16(28, nameBytes.length, true);
					cv.setUint32(42, offset, true);
					cdParts.push(new Uint8Array(ch), nameBytes);

					offset += 30 + nameBytes.length + len;
				}
				var cdSize = 0;
				for (var j = 0; j < cdParts.length; j++) cdSize += cdParts[j].length;

				var eocd = new ArrayBuffer(22);
				var ev = new DataView(eocd);
				ev.setUint32(0, 0x06054b50, true);
				ev.setUint16(8, items.length, true);
				ev.setUint16(10, items.length, true);
				ev.setUint32(12, cdSize, true);
				ev.setUint32(16, offset, true);

				return new Blob(localParts.concat(cdParts, [new Uint8Array(eocd)]), { type: 'application/zip' });
			}

			function isJunkPath(rel) {
				var parts = rel.split('/');
				var base = (parts[parts.length - 1] || '').toLowerCase();
				if (parts.indexOf('__MACOSX') !== -1) return true;
				return base === '.ds_store' || base === 'thumbs.db' || base === 'desktop.ini' || base.indexOf('._') === 0;
			}

			async function packEntries(entries, folderLabel) {
				var clean = entries.filter(function (it) { return it.path && !isJunkPath(it.path); });
				if (!clean.length) {
					setStatus('is-err', '所选文件夹中没有可用文件。');
					return;
				}
				if (saveBtn) saveBtn.disabled = true;
				setStatus('is-busy', '正在打包文件夹 “' + folderLabel + '”（共 ' + clean.length + ' 个文件）…');
				try {
					var items = [];
					var hasIndex = false;
					for (var i = 0; i < clean.length; i++) {
						var buf = await clean[i].file.arrayBuffer();
						var rel = clean[i].path.replace(/^\/+/, '');
						var segs = rel.split('/');
						var lowerLast = segs[segs.length - 1].toLowerCase();
						if ((segs.length === 1 || segs.length === 2) && (lowerLast === 'index.html' || lowerLast === 'index.htm')) {
							hasIndex = true;
						}
						items.push({ path: rel, data: new Uint8Array(buf) });
					}
					var blob = buildZip(items);
					if (maxBytes > 0 && blob.size > maxBytes) {
						fileInput.value = '';
						setStatus('is-err', '文件夹打包后大小 ' + fmtBytes(blob.size) + ' 超过单次上传上限 ' + fmtBytes(maxBytes) + '，请精简文件或本地压缩后再上传。');
						return;
					}
					var zipName = (folderLabel || 'site').replace(/[^\w\-.]+/g, '-') + '.zip';
					var dt = new DataTransfer();
					dt.items.add(new File([blob], zipName, { type: 'application/zip' }));
					fileInput.files = dt.files;
					if (!hasIndex) {
						setStatus('is-err', '已打包文件夹 “' + folderLabel + '”（' + items.length + ' 个文件，' + fmtBytes(blob.size) + '），但未在根目录检测到 index.html，保存时可能会被拒绝。');
					} else {
						setStatus('is-ok', '已就绪：文件夹 “' + folderLabel + '”（' + items.length + ' 个文件，' + fmtBytes(blob.size) + '），点击右侧「保存」即可部署。');
					}
				} catch (err) {
					setStatus('is-err', '打包文件夹失败：' + (err && err.message ? err.message : String(err)));
				} finally {
					if (saveBtn) saveBtn.disabled = false;
				}
			}

			pickFile.addEventListener('click', function () { fileInput.click(); });
			pickDir.addEventListener('click', function () { dirInput.value = ''; dirInput.click(); });

			fileInput.addEventListener('change', function () {
				dirInput.value = '';
				var f = fileInput.files && fileInput.files[0];
				if (!f) { setStatus('', ''); return; }
				if (maxBytes > 0 && f.size > maxBytes) {
					setStatus('is-err', '所选文件 “' + f.name + '”（' + fmtBytes(f.size) + '）超过上限 ' + fmtBytes(maxBytes) + '。');
				} else {
					setStatus('is-ok', '已选择文件：' + f.name + '（' + fmtBytes(f.size) + '），点击右侧「保存」即可部署。');
				}
			});

			dirInput.addEventListener('change', function () {
				var list = Array.prototype.slice.call(dirInput.files || []);
				if (!list.length) return;
				var firstRel = (list[0].webkitRelativePath || list[0].name).replace(/\\/g, '/');
				var label = firstRel.indexOf('/') !== -1 ? firstRel.split('/')[0] : 'folder';
				var entries = list.map(function (f) {
					return { path: (f.webkitRelativePath || f.name).replace(/\\/g, '/'), file: f };
				});
				packEntries(entries, label);
			});

			function readAllDirEntries(reader) {
				return new Promise(function (resolve, reject) {
					var all = [];
					function next() {
						reader.readEntries(function (batch) {
							if (!batch.length) { resolve(all); return; }
							all = all.concat(Array.prototype.slice.call(batch));
							next();
						}, reject);
					}
					next();
				});
			}

			async function walkEntry(entry, prefix, out) {
				if (entry.isFile) {
					var f = await new Promise(function (res, rej) { entry.file(res, rej); });
					out.push({ path: prefix + entry.name, file: f });
				} else if (entry.isDirectory) {
					var children = await readAllDirEntries(entry.createReader());
					for (var i = 0; i < children.length; i++) {
						await walkEntry(children[i], prefix + entry.name + '/', out);
					}
				}
			}

			['dragenter', 'dragover'].forEach(function (ev) {
				zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.add('is-dragover'); });
			});
			['dragleave', 'drop'].forEach(function (ev) {
				zone.addEventListener(ev, function (e) { e.preventDefault(); zone.classList.remove('is-dragover'); });
			});
			zone.addEventListener('drop', async function (e) {
				var items = e.dataTransfer && e.dataTransfer.items ? Array.prototype.slice.call(e.dataTransfer.items) : [];
				var entries = items.map(function (it) { return it.webkitGetAsEntry ? it.webkitGetAsEntry() : null; }).filter(Boolean);
				if (entries.length === 1 && entries[0].isFile) {
					var f = await new Promise(function (res, rej) { entries[0].file(res, rej); });
					if (!/\.(zip|html|htm)$/i.test(f.name)) {
						setStatus('is-err', '单文件仅支持 .zip、.html 或 .htm；如需上传多个文件请拖入整个文件夹。');
						return;
					}
					var dt = new DataTransfer();
					dt.items.add(f);
					fileInput.files = dt.files;
					fileInput.dispatchEvent(new Event('change'));
					return;
				}
				if (entries.length) {
					var collected = [];
					for (var i = 0; i < entries.length; i++) {
						await walkEntry(entries[i], '', collected);
					}
					var label = entries.length === 1 ? entries[0].name : 'site-files';
					packEntries(collected, label);
				}
			});
		})();
		</script>
		<?php
	}

	/* ----------------------------- guide ------------------------------ */

	public static function guide_menu() {
		add_submenu_page(
			'edit.php?post_type=' . AISS_POST_TYPE,
			'上传与使用说明',
			'使用说明',
			'edit_ai_static_sites',
			'aiss-guide',
			array( __CLASS__, 'render_guide' )
		);
	}

	public static function render_guide() {
		if ( ! current_user_can( 'edit_ai_static_sites' ) ) {
			return;
		}
		$base      = AISS_Settings::preview_base_url();
		$user      = wp_get_current_user();
		$profile   = AISS_Post_Type::profile_url( $user );
		$max_zip   = (int) AISS_Settings::get( 'max_zip_mb' );
		$max_unzip = (int) AISS_Settings::get( 'max_unzip_mb' );
		$max_files = (int) AISS_Settings::get( 'max_files' );
		$eff_zip   = size_format( min( $max_zip * MB_IN_BYTES, wp_max_upload_size() ) );
		$sample    = ( '' !== $profile ? $profile : 'https://sites.example.com/' . $user->user_nicename . '/' ) . 'my-site/';
		?>
		<div class="wrap" style="max-width:860px">
			<h1>AI 静态站点：上传与使用说明</h1>

			<div class="card" style="max-width:100%;margin-top:16px">
				<h2>一、4 步发布一个静态网页</h2>
				<ol>
					<li>点击左侧菜单 <strong>「AI 静态站点 → 新建站点」</strong>。</li>
					<li>填写<strong>标题</strong>、可选的<strong>访问标识</strong>（小写字母/数字/连字符，例如 <code>my-site</code>）和<strong>简介</strong>。</li>
					<li>在<strong>「上传文件」</strong>处点击<strong>「选择整个文件夹」</strong>直接上传本地项目目录（或选择单个 <code>.html</code>/<code>.htm</code>、<code>.zip</code> 文件，也支持直接拖拽文件夹到上传框）。</li>
					<li>右侧默认选中<strong>「私有」</strong>，点击<strong>「保存」</strong>即可部署并通过「预览站点」查看；确认无误后切为<strong>「公开」</strong>再点<strong>「保存」</strong>即可分享。</li>
				</ol>
				<?php if ( $profile ) : ?>
					<p>你的个人公开页地址：<code><?php echo esc_html( $profile ); ?></code> <a class="button button-small" href="<?php echo esc_url( $profile ); ?>" target="_blank" rel="noopener">打开</a></p>
				<?php endif; ?>
			</div>

			<div class="card" style="max-width:100%">
				<h2>二、如何正确打包 <code>.zip</code> 文件</h2>
				<p><strong>1. 必须包含入口文件 <code>index.html</code></strong>（<code>index.htm</code> 会自动重命名）。以下两种压缩结构都支持：</p>
				<pre style="background:#f6f7f7;padding:12px;border-radius:6px;overflow:auto">✅ 方式 A：选中文件夹内所有文件直接压缩
my-site.zip
├── index.html
├── style.css
└── assets/
    ├── app.js
    └── logo.png

✅ 方式 B：直接右键压缩整个项目文件夹（顶层只有 1 个文件夹，系统会自动扁平化）
my-site.zip
└── my-site/
    ├── index.html
    └── assets/
        └── app.js</pre>
				<p class="description">系统会自动忽略 macOS / Windows 打包产生的 <code>__MACOSX/</code>、<code>.DS_Store</code>、<code>Thumbs.db</code>。</p>

				<p><strong>2. 页面内的静态资源必须使用相对路径</strong></p>
				<p>你的站点运行在子路径（如 <code><?php echo esc_html( $sample ); ?></code>）下：</p>
				<ul>
					<li>✅ 正确：<code>./assets/style.css</code>、<code>assets/app.js</code>、<code>images/logo.png</code></li>
					<li>❌ 错误：<code>/assets/style.css</code>（以 <code>/</code> 开头会去子域名根目录查找，导致 404）</li>
				</ul>
				<p><strong>可直接发给 AI 的提示词：</strong></p>
				<blockquote style="background:#f6f7f7;border-left:4px solid #2271b1;margin:8px 0;padding:10px 14px">
					请生成一个纯静态网页项目，入口文件命名为 <code>index.html</code>，所有 CSS、JS、图片、JSON 等本地资源均使用相对路径（例如 <code>./assets/...</code>），不要以 <code>/</code> 开头。
				</blockquote>

				<p><strong>3. Vite / React / Vue 构建项目打包方法</strong></p>
				<p>在 <code>vite.config.js</code> 中设置 <code>base: './'</code>，运行 <code>npm run build</code> 后将 <code>dist</code> 文件夹压缩为 <code>dist.zip</code> 上传即可。</p>
			</div>

			<div class="card" style="max-width:100%">
				<h2>三、安全规则与大小限制</h2>
				<ul>
					<li><strong>单次上传上限</strong>：<?php echo esc_html( $eff_zip ); ?></li>
					<li><strong>解压后总大小上限</strong>：<?php echo (int) $max_unzip; ?> MB</li>
					<li><strong>单站文件数上限</strong>：<?php echo (int) $max_files; ?> 个</li>
					<li><strong>允许的文件</strong>：HTML、CSS、JS、JSON、图片（PNG/JPG/GIF/WebP/SVG/ICO 等）、字体、音视频、PDF、WASM、GLB/GLTF 等常见静态资源。</li>
					<li><strong>自动忽略的高危文件</strong>：<code>.php</code>、<code>.sh</code>、<code>.exe</code>、<code>.htaccess</code>、<code>.user.ini</code> 等；上传时会自动忽略这些文件并提示，其余静态文件正常部署。</li>
				</ul>
			</div>

			<div class="card" style="max-width:100%">
				<h2>四、预览、更新与常见问题</h2>
				<ul>
					<li><strong>私有站点怎么看？</strong>不要直接打开站点链接（无权限会返回 404），请点击编辑页或列表页的<strong>「预览站点」</strong>按钮，当前浏览器将获得 2 小时免登预览权限。</li>
					<li><strong>如何更新内容？</strong>重新上传新文件并点击「保存」即可整体覆盖；若上传失败，旧版本保持不变。</li>
					<li><strong>样式或图片 404？</strong>按 F12 查看 Network，确认 HTML 里没有写 <code>/assets/...</code> 这类斜杠开头的绝对路径。</li>
				</ul>
			</div>
		</div>
		<?php
	}
}
