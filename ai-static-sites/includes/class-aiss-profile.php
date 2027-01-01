<?php
defined( 'ABSPATH' ) || exit;

/**
 * Creator Profile (/{user}/) module:
 *  - Builds structured JSON payload for a creator's public Static Sites with pagination.
 *  - Resolves two-tier template precedence:
 *      1) If admin allows creator themes AND creator chose a built-in skin -> use that skin.
 *      2) Otherwise use admin's global profile template (custom HTML or preset / follow_home).
 *  - Renders user profile skin selector in WordPress admin.
 */
class AISS_Profile {

	const DEFAULT_PER_PAGE = 24;
	const MAX_PER_PAGE     = 100;

	const USER_META_THEME = '_aiss_profile_theme';
	const THEME_NONCE     = 'aiss_profile_theme';

	public static function init_admin() {
		add_action( 'show_user_profile', array( __CLASS__, 'render_profile_theme_field' ), 12 );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_profile_theme_field' ), 12 );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile_theme_field' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile_theme_field' ) );
	}

	/**
	 * Built-in Creator Profile template presets (paired with AISS_Home presets).
	 *
	 * @return array<string, array{label:string,description:string,file:string}>
	 */
	public static function presets() {
		return array(
			'editorial-dark' => array(
				'label'       => '暗色编辑风（与首页配套）',
				'description' => '深黑哑光画布、横幅封面、实时搜索筛选与卡片列表。',
				'file'        => AISS_DIR . 'templates/profile-editorial-dark.html',
			),
			'paper-magazine' => array(
				'label'       => '暖纸杂志风（与首页配套）',
				'description' => '暖白纸张质感、朱红序号目录卡片、实时搜索筛选与分页。',
				'file'        => AISS_DIR . 'templates/profile-paper-magazine.html',
			),
		);
	}

	/**
	 * Read raw HTML source for a built-in profile preset.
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
		return '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>Creator Profile</title></head><body><!-- AISS_PROFILE_DATA --></body></html>';
	}

	/**
	 * Resolve the active HTML template source for a creator's profile page.
	 *
	 * @param WP_User $user
	 * @return string
	 */
	public static function resolve_template_html( WP_User $user ) {
		$presets       = self::presets();
		$allow_creator = (bool) AISS_Settings::get( 'profile_allow_creator_theme' );

		if ( $allow_creator ) {
			$creator_theme = sanitize_key( (string) get_user_meta( $user->ID, self::USER_META_THEME, true ) );
			if ( '' !== $creator_theme && isset( $presets[ $creator_theme ] ) ) {
				return self::preset_html( $creator_theme );
			}
		}

		$mode   = (string) AISS_Settings::get( 'profile_template_mode' );
		$custom = (string) AISS_Settings::get( 'profile_template_custom' );
		if ( 'custom' === $mode && '' !== trim( $custom ) ) {
			return $custom;
		}

		$preset = (string) AISS_Settings::get( 'profile_template_preset' );
		if ( '' === $preset || 'follow_home' === $preset ) {
			$preset = (string) AISS_Settings::get( 'home_template_preset' );
		}

		return self::preset_html( $preset );
	}

	/**
	 * Build the structured JSON payload for a creator's public profile page.
	 *
	 * @param WP_User $user
	 * @param int     $page
	 * @param int     $per_page
	 * @return array<string, mixed>
	 */
	public static function build_payload( WP_User $user, $page = 1, $per_page = self::DEFAULT_PER_PAGE ) {
		$page     = max( 1, (int) $page );
		$per_page = max( 1, min( self::MAX_PER_PAGE, (int) $per_page ) );

		$q = new WP_Query(
			array(
				'post_type'              => AISS_POST_TYPE,
				'post_status'            => 'publish',
				'author'                 => $user->ID,
				'posts_per_page'         => -1,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'suppress_filters'       => true,
				'update_post_term_cache' => false,
			)
		);

		$posts = is_array( $q->posts ) ? $q->posts : array();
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

		$all_sites = array();
		foreach ( $posts as $p ) {
			if ( ! AISS_Storage::has_site( $p->ID ) ) {
				continue;
			}
			$slug        = AISS_Post_Type::get_slug( $p->ID );
			$site_title  = AISS_Post_Type::plain_text( $p->post_title );
			$all_sites[] = array(
				'title'       => '' !== $site_title ? $site_title : $slug,
				'slug'        => $slug,
				'description' => AISS_Post_Type::plain_text( $p->post_excerpt ),
				'cover_url'   => AISS_Post_Type::get_cover_url( $p->ID ),
				'views'       => AISS_Post_Type::get_views( $p->ID ),
				'url'         => '/' . $user->user_nicename . '/' . $slug . '/',
				'modified'    => mysql2date( 'Y-m-d H:i', $p->post_modified ),
			);
		}

		$total    = count( $all_sites );
		$offset   = ( $page - 1 ) * $per_page;
		$slice    = array_slice( $all_sites, $offset, $per_page );
		$has_more = ( $offset + count( $slice ) ) < $total;

		$payload = array(
			'site_name'     => (string) get_bloginfo( 'name' ),
			'main_url'      => (string) home_url( '/' ),
			'support_url'   => (string) home_url( '/support' ),
			'support_email' => AISS_Settings::support_email(),
			'icp_number'    => AISS_Settings::icp_number(),
			'home_url'      => '/',
			'api_url'     => '/_aiss/profile/' . $user->user_nicename . '.json',
			'page'        => $page,
			'per_page'    => $per_page,
			'total_sites' => $total,
			'has_more'    => $has_more,
			'creator'     => array(
				'nicename'    => (string) $user->user_nicename,
				'name'        => '' !== trim( AISS_Post_Type::plain_text( $user->display_name ) ) ? AISS_Post_Type::plain_text( $user->display_name ) : (string) $user->user_login,
				'bio'         => AISS_Post_Type::plain_text( get_user_meta( $user->ID, 'description', true ) ),
				'avatar'      => '' !== AISS_Home::avatar_url( $user->ID ) ? AISS_Home::avatar_url( $user->ID ) : (string) get_avatar_url( $user->ID, array( 'size' => 160 ) ),
				'cover_url'   => AISS_Home::cover_url( $user->ID ),
				'profile_url' => '/' . $user->user_nicename . '/',
			),
			'sites'       => $slice,
		);

		return apply_filters( 'aiss_profile_data', $payload, $user );
	}

	/**
	 * Render the profile HTML template with safely embedded #aiss-profile-data JSON.
	 *
	 * @param WP_User              $user
	 * @param array<string, mixed> $payload
	 * @return string
	 */
	public static function render_html( WP_User $user, array $payload ) {
		$html = self::resolve_template_html( $user );

		$json_flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
		$json       = function_exists( 'wp_json_encode' )
			? wp_json_encode( $payload, $json_flags )
			: json_encode( $payload, $json_flags );
		if ( ! is_string( $json ) ) {
			$json = '{}';
		}

		$script_tag = '<script type="application/json" id="aiss-profile-data">' . $json . '</script>';

		if ( false !== strpos( $html, '<!-- AISS_PROFILE_DATA -->' ) ) {
			return str_replace( '<!-- AISS_PROFILE_DATA -->', $script_tag, $html );
		}

		if ( preg_match( '#<script\b[^>]*\bid=["\']aiss-profile-data["\'][^>]*>.*?</script>#is', $html ) ) {
			return (string) preg_replace( '#<script\b[^>]*\bid=["\']aiss-profile-data["\'][^>]*>.*?</script>#is', $script_tag, $html, 1 );
		}

		if ( false !== stripos( $html, '</body>' ) ) {
			return (string) preg_replace( '#</body>#i', $script_tag . "\n</body>", $html, 1 );
		}

		return $html . "\n" . $script_tag;
	}

	/**
	 * Encode payload as JSON string for GET /_aiss/profile/{user}.json.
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

	/* --------------------- user profile theme UI ---------------------- */

	public static function render_profile_theme_field( $user ) {
		if ( ! $user instanceof WP_User || ! AISS_Settings::get( 'profile_allow_creator_theme' ) ) {
			return;
		}
		$current = sanitize_key( (string) get_user_meta( $user->ID, self::USER_META_THEME, true ) );
		$presets = self::presets();
		?>
		<?php wp_nonce_field( self::THEME_NONCE, 'aiss_profile_theme_nonce' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="aiss_profile_theme">个人公开页皮肤</label></th>
				<td>
					<select id="aiss_profile_theme" name="aiss_profile_theme">
						<option value="" <?php selected( $current, '' ); ?>>跟随全站默认</option>
						<?php foreach ( $presets as $pid => $meta ) : ?>
							<option value="<?php echo esc_attr( $pid ); ?>" <?php selected( $current, $pid ); ?>>
								<?php echo esc_html( $meta['label'] ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description">选择你的个人公开页（<code>/<?php echo esc_html( $user->user_nicename ); ?>/</code>）展示风格；个人简介请直接填写上方「个人说明」。
					<?php $pub_url = AISS_Post_Type::profile_url( $user ); ?>
					<?php if ( '' !== $pub_url ) : ?>
						<a href="<?php echo esc_url( $pub_url ); ?>" target="_blank" rel="noopener" style="margin-left:6px;font-weight:600">查看我的个人公开页 ↗</a>
					<?php endif; ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	public static function save_profile_theme_field( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		if ( ! isset( $_POST['aiss_profile_theme_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['aiss_profile_theme_nonce'] ) ), self::THEME_NONCE ) ) {
			return;
		}
		$theme   = isset( $_POST['aiss_profile_theme'] ) ? sanitize_key( (string) wp_unslash( $_POST['aiss_profile_theme'] ) ) : '';
		$presets = self::presets();
		if ( '' !== $theme && isset( $presets[ $theme ] ) ) {
			update_user_meta( $user_id, self::USER_META_THEME, $theme );
		} else {
			delete_user_meta( $user_id, self::USER_META_THEME );
		}
	}
}
