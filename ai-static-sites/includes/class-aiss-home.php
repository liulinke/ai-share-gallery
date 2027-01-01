<?php
defined( 'ABSPATH' ) || exit;

/**
 * Preview-subdomain homepage directory module:
 *  - Builds structured JSON payload (creators with >= 1 public Static Site + recent N sites).
 *  - Renders admin-selected preset or custom single-file HTML template with injected JSON data.
 *  - Provides WordPress user profile fields for optional creator cover image (Media Library or URL).
 */
class AISS_Home {

	const DEFAULT_PER_PAGE = 24;
	const MAX_PER_PAGE     = 100;

	const USER_META_COVER_ID   = '_aiss_cover_id';
	const USER_META_COVER_URL  = '_aiss_cover_url';
	const USER_META_AVATAR_ID  = '_aiss_avatar_id';
	const USER_META_AVATAR_URL = '_aiss_avatar_url';

	const PROFILE_NONCE = 'aiss_profile_cover';

	public static function init() {
		add_filter( 'pre_get_avatar_data', array( __CLASS__, 'filter_avatar_data' ), 10, 2 );
	}

	public static function init_admin() {
		add_action( 'admin_notices', array( __CLASS__, 'render_profile_top_banner' ) );
		add_action( 'admin_head-profile.php', array( __CLASS__, 'hide_gravatar_profile_row' ) );
		add_action( 'admin_head-user-edit.php', array( __CLASS__, 'hide_gravatar_profile_row' ) );
		add_action( 'show_user_profile', array( __CLASS__, 'render_profile_cover_field' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_profile_cover_field' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile_cover_field' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile_cover_field' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_profile_media' ) );
	}

	/**
	 * Hide WordPress's native Gravatar "资料图片" row on profile screens since we provide local avatar upload.
	 */
	public static function hide_gravatar_profile_row() {
		echo '<style>tr.user-profile-picture{display:none!important}</style>' . "\n";
	}

	/**
	 * Top-of-page shortcut banner on profile.php / user-edit.php so creators do not have to hunt
	 * at the bottom of the page for cover/theme settings and can jump straight to their public page after saving.
	 */
	public static function render_profile_top_banner() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'profile', 'user-edit' ), true ) ) {
			return;
		}
		$uid = ( 'user-edit' === $screen->id && ! empty( $_GET['user_id'] ) ) ? absint( $_GET['user_id'] ) : get_current_user_id(); // phpcs:ignore
		$user = get_userdata( $uid );
		if ( ! $user instanceof WP_User || ! AISS_Post_Type::user_can_create( $user ) ) {
			return;
		}
		$profile_url = AISS_Post_Type::profile_url( $user );
		$updated     = ! empty( $_GET['updated'] ); // phpcs:ignore
		?>
		<div class="notice notice-info" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;padding:12px 16px;border-left-color:#c2410c;">
			<div>
				<strong><?php echo $updated ? '个人资料已更新！' : '个人公开页与主页装扮'; ?></strong>
				<span style="color:#50575e;margin-left:6px">
					<?php echo $updated ? '你的头像、简介、封面或皮肤修改已即时生效。' : '可在下方上传个人头像、设置创作者封面图与个人公开页皮肤。'; ?>
				</span>
			</div>
			<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
				<a class="button" href="#aiss-creator-appearance">设置头像、封面与皮肤 ↓</a>
				<?php if ( '' !== $profile_url ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( $profile_url ); ?>" target="_blank" rel="noopener">查看我的个人公开页 ↗</a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Built-in homepage template presets.
	 *
	 * @return array<string, array{label:string,description:string,file:string}>
	 */
	public static function presets() {
		return array(
			'editorial-dark' => array(
				'label'       => '暗色编辑风（参考图风格）',
				'description' => '深黑哑光画布、统一卡片布局、顶部封面/渐变占位、方块项目符号列表、响应式 3/2/1 列。',
				'file'        => AISS_DIR . 'templates/home-editorial-dark.html',
			),
			'paper-magazine' => array(
				'label'       => '暖纸杂志风（原创目录风）',
				'description' => '暖白纸张质感、朱红点缀、序号目录卡片与创作者头像徽章、响应式 3/2/1 列。',
				'file'        => AISS_DIR . 'templates/home-paper-magazine.html',
			),
		);
	}

	/**
	 * Read the raw HTML source of a built-in preset template.
	 *
	 * @param string $preset_id
	 * @return string
	 */
	public static function preset_html( $preset_id ) {
		$presets = self::presets();
		if ( ! isset( $presets[ $preset_id ] ) ) {
			$preset_id = 'editorial-dark';
		}
		$file = $presets[ $preset_id ]['file'];
		if ( is_file( $file ) && is_readable( $file ) ) {
			$html = file_get_contents( $file ); // phpcs:ignore
			if ( false !== $html ) {
				return $html;
			}
		}
		return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>AI Static Sites</title></head><body><!-- AISS_HOME_DATA --></body></html>';
	}

	/**
	 * Resolve a creator's cover image URL (WordPress Media Library attachment first, then fallback URL).
	 *
	 * @param int $user_id
	 * @return string
	 */
	public static function cover_url( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return '';
		}
		$att_id = (int) get_user_meta( $user_id, self::USER_META_COVER_ID, true );
		if ( $att_id > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
			$url = wp_get_attachment_image_url( $att_id, 'large' );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		$raw_url = trim( (string) get_user_meta( $user_id, self::USER_META_COVER_URL, true ) );
		if ( '' !== $raw_url && preg_match( '#^https?://#i', $raw_url ) ) {
			return $raw_url;
		}
		return '';
	}

	/**
	 * Resolve a creator's custom local avatar URL (Media Library attachment first, then fallback URL).
	 *
	 * @param int $user_id
	 * @return string
	 */
	public static function avatar_url( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return '';
		}
		$att_id = (int) get_user_meta( $user_id, self::USER_META_AVATAR_ID, true );
		if ( $att_id > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
			$url = wp_get_attachment_image_url( $att_id, 'medium' );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		$raw_url = trim( (string) get_user_meta( $user_id, self::USER_META_AVATAR_URL, true ) );
		if ( '' !== $raw_url && preg_match( '#^https?://#i', $raw_url ) ) {
			return $raw_url;
		}
		return '';
	}

	/**
	 * Resolve a WordPress user ID from any $id_or_email argument passed to get_avatar*().
	 *
	 * @param mixed $id_or_email
	 * @return int
	 */
	private static function resolve_avatar_user_id( $id_or_email ) {
		if ( is_numeric( $id_or_email ) ) {
			return (int) $id_or_email;
		}
		if ( $id_or_email instanceof WP_User ) {
			return (int) $id_or_email->ID;
		}
		if ( $id_or_email instanceof WP_Post ) {
			return (int) $id_or_email->post_author;
		}
		if ( is_object( $id_or_email ) ) {
			if ( ! empty( $id_or_email->user_id ) ) {
				return (int) $id_or_email->user_id;
			}
			if ( ! empty( $id_or_email->comment_author_email ) && function_exists( 'get_user_by' ) ) {
				$user = get_user_by( 'email', (string) $id_or_email->comment_author_email );
				return $user instanceof WP_User ? (int) $user->ID : 0;
			}
		}
		if ( is_string( $id_or_email ) && false !== strpos( $id_or_email, '@' ) && function_exists( 'get_user_by' ) ) {
			$user = get_user_by( 'email', $id_or_email );
			return $user instanceof WP_User ? (int) $user->ID : 0;
		}
		return 0;
	}

	/**
	 * Override WordPress avatar URL globally when a user has set a local custom avatar.
	 *
	 * @param array<string, mixed> $args
	 * @param mixed                $id_or_email
	 * @return array<string, mixed>
	 */
	public static function filter_avatar_data( $args, $id_or_email ) {
		$user_id = self::resolve_avatar_user_id( $id_or_email );
		if ( $user_id <= 0 ) {
			return $args;
		}
		$custom = self::avatar_url( $user_id );
		if ( '' !== $custom ) {
			$args['url']          = $custom;
			$args['found_avatar'] = true;
		}
		return $args;
	}

	/**
	 * Build the canonical JSON payload for the preview-subdomain homepage directory.
	 *
	 * Only creators with >= 1 published Static Site are included, sorted by their latest
	 * published Static Site's modified timestamp descending.
	 *
	 * @param int $page
	 * @param int $per_page
	 * @return array<string, mixed>
	 */
	public static function build_payload( $page = 1, $per_page = self::DEFAULT_PER_PAGE ) {
		$page     = max( 1, (int) $page );
		$per_page = max( 1, min( self::MAX_PER_PAGE, (int) $per_page ) );

		$sites_per_creator = (int) AISS_Settings::get( 'home_sites_per_creator' );
		if ( $sites_per_creator < 1 ) {
			$sites_per_creator = 3;
		}

		$q = new WP_Query(
			array(
				'post_type'              => AISS_POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'suppress_filters'       => true,
				'update_post_term_cache' => false,
			)
		);

		$posts = is_array( $q->posts ) ? $q->posts : array();
		// Ensure deterministic ordering by post_modified DESC, ID DESC even under test stubs.
		usort(
			$posts,
			function ( $a, $b ) {
				$cmp = strcmp( (string) $b->post_modified, (string) $a->post_modified );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				return (int) $b->ID <=> (int) $a->ID;
			}
		);

		$by_author = array();
		foreach ( $posts as $post ) {
			$author_id = (int) $post->post_author;
			if ( $author_id <= 0 ) {
				continue;
			}
			$slug = AISS_Post_Type::get_slug( $post->ID );
			if ( '' === $slug ) {
				continue;
			}
			if ( ! isset( $by_author[ $author_id ] ) ) {
				$user = get_userdata( $author_id );
				if ( ! $user || ! AISS_Post_Type::user_can_create( $user ) ) {
					$by_author[ $author_id ] = null;
					continue;
				}
				$by_author[ $author_id ] = array(
					'user'            => $user,
					'site_count'      => 0,
					'latest_modified' => substr( (string) $post->post_modified, 0, 10 ),
					'sites'           => array(),
					'keywords'        => array(),
				);
			}
			if ( null === $by_author[ $author_id ] ) {
				continue;
			}

			++$by_author[ $author_id ]['site_count'];
			$site_title = AISS_Post_Type::plain_text( $post->post_title );
			if ( '' !== trim( $site_title ) ) {
				$by_author[ $author_id ]['keywords'][] = trim( $site_title );
			}
			if ( '' !== $slug ) {
				$by_author[ $author_id ]['keywords'][] = $slug;
			}
			if ( count( $by_author[ $author_id ]['sites'] ) < $sites_per_creator ) {
				$user                                = $by_author[ $author_id ]['user'];
				$by_author[ $author_id ]['sites'][] = array(
					'title'    => $site_title,
					'slug'     => $slug,
					'excerpt'  => AISS_Post_Type::plain_text( $post->post_excerpt ),
					'url'      => '/' . $user->user_nicename . '/' . $slug . '/',
					'modified' => substr( (string) $post->post_modified, 0, 10 ),
				);
			}
		}

		$all_creators = array();
		foreach ( $by_author as $entry ) {
			if ( null === $entry ) {
				continue;
			}
			$user           = $entry['user'];
			$custom_avatar  = self::avatar_url( $user->ID );
			$display_name   = AISS_Post_Type::plain_text( $user->display_name );
			$all_creators[] = array(
				'nicename'        => (string) $user->user_nicename,
				'name'            => '' !== trim( $display_name ) ? $display_name : (string) $user->user_login,
				'profile_url'     => '/' . $user->user_nicename . '/',
				'avatar'          => '' !== $custom_avatar ? $custom_avatar : (string) get_avatar_url( $user->ID, array( 'size' => 160 ) ),
				'cover_url'       => self::cover_url( $user->ID ),
				'site_count'      => (int) $entry['site_count'],
				'latest_modified' => (string) $entry['latest_modified'],
				'search_keywords' => implode( ' ', $entry['keywords'] ),
				'sites'           => $entry['sites'],
			);
		}

		$total    = count( $all_creators );
		$offset   = ( $page - 1 ) * $per_page;
		$slice    = array_slice( $all_creators, $offset, $per_page );
		$has_more = ( $offset + count( $slice ) ) < $total;

		return array(
			'site_name'         => (string) get_bloginfo( 'name' ),
			'site_subtitle'     => trim( (string) get_bloginfo( 'description' ) ),
			'main_url'          => (string) home_url( '/' ),
			'support_url'       => (string) home_url( '/support' ),
			'support_email'     => AISS_Settings::support_email(),
			'icp_number'        => AISS_Settings::icp_number(),
			'api_url'           => '/_aiss/home.json',
			'page'              => $page,
			'per_page'          => $per_page,
			'sites_per_creator' => $sites_per_creator,
			'total_creators'    => $total,
			'has_more'          => $has_more,
			'creators'          => $slice,
		);
	}

	/**
	 * Resolve the active homepage HTML template (custom or preset) and inject initial JSON data.
	 *
	 * @param array<string, mixed> $payload
	 * @return string
	 */
	public static function render_html( array $payload ) {
		$mode   = (string) AISS_Settings::get( 'home_template_mode' );
		$preset = (string) AISS_Settings::get( 'home_template_preset' );
		$custom = (string) AISS_Settings::get( 'home_template_custom' );

		if ( 'custom' === $mode && '' !== trim( $custom ) ) {
			$html = $custom;
		} else {
			$html = self::preset_html( $preset );
		}

		$json_flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		$json       = function_exists( 'wp_json_encode' )
			? wp_json_encode( $payload, $json_flags )
			: json_encode( $payload, $json_flags );
		if ( ! is_string( $json ) ) {
			$json = '{}';
		}

		$script_tag = '<script type="application/json" id="aiss-home-data">' . $json . '</script>';

		if ( false !== strpos( $html, '<!-- AISS_HOME_DATA -->' ) ) {
			return str_replace( '<!-- AISS_HOME_DATA -->', $script_tag, $html );
		}

		if ( preg_match( '#<script\b[^>]*\bid=["\']aiss-home-data["\'][^>]*>.*?</script>#is', $html ) ) {
			return (string) preg_replace( '#<script\b[^>]*\bid=["\']aiss-home-data["\'][^>]*>.*?</script>#is', $script_tag, $html, 1 );
		}

		if ( false !== stripos( $html, '</body>' ) ) {
			return (string) preg_replace( '#</body>#i', $script_tag . "\n</body>", $html, 1 );
		}

		return $html . "\n" . $script_tag;
	}

	/**
	 * Encode payload as JSON string for GET /_aiss/home.json.
	 *
	 * @param array<string, mixed> $payload
	 * @return string
	 */
	public static function encode_json( array $payload ) {
		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		$json  = function_exists( 'wp_json_encode' )
			? wp_json_encode( $payload, $flags )
			: json_encode( $payload, $flags );
		return is_string( $json ) ? $json : '{}';
	}

	/* --------------------- user profile cover UI ---------------------- */

	public static function enqueue_profile_media( $hook ) {
		if ( 'profile.php' === $hook || 'user-edit.php' === $hook ) {
			wp_enqueue_media();
		}
	}

	public static function render_profile_cover_field( $user ) {
		if ( ! $user instanceof WP_User ) {
			return;
		}
		$avatar_att_id  = (int) get_user_meta( $user->ID, self::USER_META_AVATAR_ID, true );
		$avatar_raw_url = (string) get_user_meta( $user->ID, self::USER_META_AVATAR_URL, true );
		$avatar_preview = self::avatar_url( $user->ID );

		$att_id      = (int) get_user_meta( $user->ID, self::USER_META_COVER_ID, true );
		$raw_url     = (string) get_user_meta( $user->ID, self::USER_META_COVER_URL, true );
		$preview     = self::cover_url( $user->ID );
		$profile_url = AISS_Post_Type::profile_url( $user );
		?>
		<h2 id="aiss-creator-appearance" style="scroll-margin-top:48px">
			个人头像、主页封面与风格
			<?php if ( '' !== $profile_url ) : ?>
				<a class="button button-small" href="<?php echo esc_url( $profile_url ); ?>" target="_blank" rel="noopener" style="margin-left:8px;vertical-align:middle">查看我的个人公开页 ↗</a>
			<?php endif; ?>
		</h2>
		<?php wp_nonce_field( self::PROFILE_NONCE, 'aiss_cover_nonce' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="aiss_avatar_url">个人头像</label></th>
				<td>
					<input type="hidden" id="aiss_avatar_id" name="aiss_avatar_id" value="<?php echo esc_attr( $avatar_att_id ); ?>">
					<div id="aiss-avatar-preview" style="margin-bottom:10px;<?php echo '' === $avatar_preview ? 'display:none;' : ''; ?>">
						<img src="<?php echo esc_url( $avatar_preview ); ?>" alt="" style="width:80px;height:80px;border-radius:50%;border:1px solid #dcdcde;display:block;object-fit:cover;">
					</div>
					<p style="margin-bottom:8px;">
						<button type="button" class="button" id="aiss-avatar-pick">从媒体库选择 / 上传头像</button>
						<button type="button" class="button" id="aiss-avatar-clear" style="<?php echo '' === $avatar_preview ? 'display:none;' : ''; ?>">清除头像</button>
					</p>
					<input type="url" class="regular-text" id="aiss_avatar_url" name="aiss_avatar_url" value="<?php echo esc_attr( $avatar_raw_url ); ?>" placeholder="或直接填写外部图片 URL（https://...）">
					<p class="description">直接上传本地图片作为你的个人头像（建议正方形图片），保存后将在后台、目录首页与个人公开页即时生效，无需注册 Gravatar。</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="aiss_cover_url">创作者封面图</label></th>
				<td>
					<input type="hidden" id="aiss_cover_id" name="aiss_cover_id" value="<?php echo esc_attr( $att_id ); ?>">
					<div id="aiss-cover-preview" style="margin-bottom:10px;<?php echo '' === $preview ? 'display:none;' : ''; ?>">
						<img src="<?php echo esc_url( $preview ); ?>" alt="" style="max-width:320px;max-height:180px;border-radius:6px;border:1px solid #dcdcde;display:block;object-fit:cover;">
					</div>
					<p style="margin-bottom:8px;">
						<button type="button" class="button" id="aiss-cover-pick">从媒体库选择 / 上传</button>
						<button type="button" class="button" id="aiss-cover-clear" style="<?php echo '' === $preview ? 'display:none;' : ''; ?>">清除封面</button>
					</p>
					<input type="url" class="regular-text" id="aiss_cover_url" name="aiss_cover_url" value="<?php echo esc_attr( $raw_url ); ?>" placeholder="或直接填写外部图片 URL（https://...）">
					<p class="description">用于预览子域名首页创作者卡片顶部展示（建议 16:10 横图）。留空时由首页模板自动渲染占位背景。</p>
				</td>
			</tr>
		</table>
		<script>
		(function () {
			function bindMediaField(opts) {
				var pickBtn = document.getElementById(opts.pickId);
				var clearBtn = document.getElementById(opts.clearId);
				var idInput = document.getElementById(opts.idInputId);
				var urlInput = document.getElementById(opts.urlInputId);
				var preview = document.getElementById(opts.previewId);
				if (!pickBtn || !idInput || !urlInput || !preview) return;
				var img = preview.querySelector('img');
				var frame = null;

				pickBtn.addEventListener('click', function (e) {
					e.preventDefault();
					if (!window.wp || !wp.media) return;
					if (!frame) {
						frame = wp.media({ title: opts.title, button: { text: opts.buttonText }, library: { type: 'image' }, multiple: false });
						frame.on('select', function () {
							var att = frame.state().get('selection').first().toJSON();
							var preferred = opts.preferredSize && att.sizes && att.sizes[opts.preferredSize] ? att.sizes[opts.preferredSize].url : '';
							var src = preferred || att.url;
							idInput.value = att.id || 0;
							urlInput.value = '';
							if (img) img.src = src;
							preview.style.display = '';
							if (clearBtn) clearBtn.style.display = '';
						});
					}
					frame.open();
				});

				if (clearBtn) {
					clearBtn.addEventListener('click', function () {
						idInput.value = '0';
						urlInput.value = '';
						if (img) img.src = '';
						preview.style.display = 'none';
						clearBtn.style.display = 'none';
					});
				}

				urlInput.addEventListener('input', function () {
					var val = urlInput.value.trim();
					if (val !== '') {
						idInput.value = '0';
						if (/^https?:\/\//i.test(val)) {
							if (img) img.src = val;
							preview.style.display = '';
							if (clearBtn) clearBtn.style.display = '';
						}
					}
				});
			}

			bindMediaField({
				pickId: 'aiss-avatar-pick',
				clearId: 'aiss-avatar-clear',
				idInputId: 'aiss_avatar_id',
				urlInputId: 'aiss_avatar_url',
				previewId: 'aiss-avatar-preview',
				title: '选择个人头像',
				buttonText: '设为头像',
				preferredSize: 'medium'
			});

			bindMediaField({
				pickId: 'aiss-cover-pick',
				clearId: 'aiss-cover-clear',
				idInputId: 'aiss_cover_id',
				urlInputId: 'aiss_cover_url',
				previewId: 'aiss-cover-preview',
				title: '选择创作者封面图',
				buttonText: '设为封面',
				preferredSize: 'large'
			});
		})();
		</script>
		<?php
	}

	public static function save_profile_cover_field( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		if ( ! isset( $_POST['aiss_cover_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aiss_cover_nonce'] ) ), self::PROFILE_NONCE ) ) {
			return;
		}

		// Save custom avatar.
		$avatar_att_id  = isset( $_POST['aiss_avatar_id'] ) ? absint( $_POST['aiss_avatar_id'] ) : 0;
		$avatar_raw_url = isset( $_POST['aiss_avatar_url'] ) ? trim( (string) wp_unslash( $_POST['aiss_avatar_url'] ) ) : ''; // phpcs:ignore
		$avatar_url     = ( '' !== $avatar_raw_url && preg_match( '#^https?://#i', $avatar_raw_url ) ) ? esc_url_raw( $avatar_raw_url ) : '';

		if ( $avatar_att_id > 0 ) {
			update_user_meta( $user_id, self::USER_META_AVATAR_ID, $avatar_att_id );
			delete_user_meta( $user_id, self::USER_META_AVATAR_URL );
		} elseif ( '' !== $avatar_url ) {
			delete_user_meta( $user_id, self::USER_META_AVATAR_ID );
			update_user_meta( $user_id, self::USER_META_AVATAR_URL, $avatar_url );
		} else {
			delete_user_meta( $user_id, self::USER_META_AVATAR_ID );
			delete_user_meta( $user_id, self::USER_META_AVATAR_URL );
		}

		// Save creator cover.
		$att_id  = isset( $_POST['aiss_cover_id'] ) ? absint( $_POST['aiss_cover_id'] ) : 0;
		$raw_url = isset( $_POST['aiss_cover_url'] ) ? trim( (string) wp_unslash( $_POST['aiss_cover_url'] ) ) : ''; // phpcs:ignore
		$url     = ( '' !== $raw_url && preg_match( '#^https?://#i', $raw_url ) ) ? esc_url_raw( $raw_url ) : '';

		if ( $att_id > 0 ) {
			update_user_meta( $user_id, self::USER_META_COVER_ID, $att_id );
			delete_user_meta( $user_id, self::USER_META_COVER_URL );
		} elseif ( '' !== $url ) {
			delete_user_meta( $user_id, self::USER_META_COVER_ID );
			update_user_meta( $user_id, self::USER_META_COVER_URL, $url );
		} else {
			delete_user_meta( $user_id, self::USER_META_COVER_ID );
			delete_user_meta( $user_id, self::USER_META_COVER_URL );
		}
	}
}
