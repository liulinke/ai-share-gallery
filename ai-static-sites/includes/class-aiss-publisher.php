<?php
defined( 'ABSPATH' ) || exit;

/**
 * Static Site publishing module: centralizes Site Slug, visibility, metadata,
 * conflict handling, and Static Package deployment for both Admin and REST adapters.
 */
class AISS_Publisher {

	const DEFAULT_TITLE = '未命名站点';

	/**
	 * Validate and resolve Static Site visibility ('private' or 'publish').
	 *
	 * @param mixed                $raw     Requested visibility value.
	 * @param array<string, mixed> $options {
	 *     @type string $on_invalid      'error' (default) or 'default' (fall back to 'private').
	 *     @type string $on_unauthorized 'error' (default) or 'downgrade' (fall back to 'private').
	 * }
	 * @return string|WP_Error
	 */
	public static function resolve_visibility( $raw, array $options = array() ) {
		$on_invalid      = isset( $options['on_invalid'] ) ? (string) $options['on_invalid'] : 'error';
		$on_unauthorized = isset( $options['on_unauthorized'] ) ? (string) $options['on_unauthorized'] : 'error';

		$visibility = sanitize_key( (string) $raw );
		if ( ! in_array( $visibility, array( 'private', 'publish' ), true ) ) {
			if ( 'default' === $on_invalid ) {
				$visibility = 'private';
			} else {
				return new WP_Error( 'aiss_invalid_visibility', 'visibility 只能为 private 或 publish。', array( 'status' => 400 ) );
			}
		}

		if ( 'publish' === $visibility && ! current_user_can( 'publish_ai_static_sites' ) ) {
			if ( 'downgrade' === $on_unauthorized ) {
				return 'private';
			}
			return new WP_Error( 'aiss_forbidden', '当前账号没有公开发布静态站点的权限。', array( 'status' => 403 ) );
		}

		return $visibility;
	}

	/**
	 * Normalize Static Site post fields (visibility, title, excerpt) for insert/update or filter_post_data.
	 *
	 * Only keys present in $fields are included in the returned array.
	 *
	 * @param array<string, mixed> $fields  Optional keys: 'visibility', 'title', 'excerpt'.
	 * @param array<string, mixed> $options Passed through to resolve_visibility().
	 * @return array<string, string>|WP_Error
	 */
	public static function normalize_post_fields( array $fields, array $options = array() ) {
		$normalized = array();

		if ( array_key_exists( 'visibility', $fields ) ) {
			$visibility = self::resolve_visibility( $fields['visibility'], $options );
			if ( is_wp_error( $visibility ) ) {
				return $visibility;
			}
			$normalized['post_status'] = $visibility;
		}

		if ( array_key_exists( 'title', $fields ) ) {
			$title                    = sanitize_text_field( (string) $fields['title'] );
			$normalized['post_title'] = '' !== $title ? $title : self::DEFAULT_TITLE;
		}

		if ( array_key_exists( 'excerpt', $fields ) ) {
			$normalized['post_excerpt'] = sanitize_textarea_field( (string) $fields['excerpt'] );
		}

		return $normalized;
	}

	/**
	 * Create a new Static Site (or overwrite an existing one when on_conflict='overwrite').
	 *
	 * @param int                  $author_id Creator user ID.
	 * @param array<string, mixed> $input     Optional keys: 'title', 'excerpt', 'visibility', 'slug', 'package'.
	 * @param array<string, mixed> $options {
	 *     @type string $on_conflict           'error' (default), 'rename', or 'overwrite'.
	 *     @type bool   $require_package       Whether 'package' is mandatory. Default true.
	 *     @type bool   $require_uploaded_file Passed to AISS_Uploader::normalize_upload(). Default false.
	 *     @type string $on_invalid            Passed to resolve_visibility(). Default 'error'.
	 *     @type string $on_unauthorized       Passed to resolve_visibility(). Default 'error'.
	 * }
	 * @return array{post:WP_Post,created:bool,skipped:string[],deploy:array|null}|WP_Error
	 */
	public static function create( $author_id, array $input, array $options = array() ) {
		$author_id             = (int) $author_id;
		$require_package       = array_key_exists( 'require_package', $options ) ? (bool) $options['require_package'] : true;
		$require_uploaded_file = array_key_exists( 'require_uploaded_file', $options ) ? (bool) $options['require_uploaded_file'] : false;

		$raw_package = array_key_exists( 'package', $input ) ? $input['package'] : null;
		$package     = AISS_Uploader::normalize_upload(
			$raw_package,
			array(
				'required'              => $require_package,
				'require_uploaded_file' => $require_uploaded_file,
			)
		);
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		$on_conflict = isset( $options['on_conflict'] ) ? sanitize_key( (string) $options['on_conflict'] ) : 'error';
		if ( ! in_array( $on_conflict, array( 'error', 'rename', 'overwrite' ), true ) ) {
			return new WP_Error( 'aiss_invalid_on_conflict', 'on_conflict 只能为 error、rename 或 overwrite。', array( 'status' => 400 ) );
		}

		$has_visibility = array_key_exists( 'visibility', $input );
		$visibility     = self::resolve_visibility( $has_visibility ? $input['visibility'] : 'private', $options );
		if ( is_wp_error( $visibility ) ) {
			return $visibility;
		}

		$has_title = array_key_exists( 'title', $input );
		$title     = $has_title ? sanitize_text_field( (string) $input['title'] ) : '';
		if ( '' === $title ) {
			$title = self::DEFAULT_TITLE;
		}

		$has_excerpt = array_key_exists( 'excerpt', $input );
		$excerpt     = $has_excerpt ? sanitize_textarea_field( (string) $input['excerpt'] ) : '';

		$raw_slug = array_key_exists( 'slug', $input ) ? trim( (string) $input['slug'] ) : '';
		$slug     = AISS_Post_Type::normalize_slug( $raw_slug );
		if ( '' === $slug && self::DEFAULT_TITLE !== $title ) {
			$slug = AISS_Post_Type::normalize_slug( $title );
		}

		if ( '' !== $slug ) {
			$existing = AISS_Post_Type::find( $author_id, $slug, array( 'publish', 'private' ) );
			if ( $existing ) {
				if ( 'error' === $on_conflict ) {
					return new WP_Error(
						'aiss_slug_conflict',
						'站点标识 “' . $slug . '” 已被你的其他站点使用。',
						array(
							'status'        => 409,
							'existing_post' => $existing,
						)
					);
				}

				if ( 'overwrite' === $on_conflict ) {
					if ( ! current_user_can( 'edit_post', $existing->ID ) ) {
						return new WP_Error( 'aiss_forbidden', '无权覆盖此站点。', array( 'status' => 403 ) );
					}

					$overwrite_input = array();
					if ( $has_title ) {
						$overwrite_input['title'] = $input['title'];
					}
					if ( $has_excerpt ) {
						$overwrite_input['excerpt'] = $input['excerpt'];
					}
					if ( $has_visibility ) {
						$overwrite_input['visibility'] = $input['visibility'];
					}
					if ( null !== $package ) {
						$overwrite_input['package'] = $raw_package;
					}

					return self::update( $existing, $overwrite_input, $options );
				}

				// 'rename' allocates a free slug suffix.
				$slug = AISS_Post_Type::unique_slug( $author_id, $slug, 0 );
			}
		}

		// Enforce per-user total site count & storage quota before creating a new site.
		$incoming_bytes = ( null !== $package && isset( $package['size'] ) ) ? (int) $package['size'] : 0;
		$quota_check    = AISS_Governance::check_user_quota( $author_id, $incoming_bytes, 0, true );
		if ( is_wp_error( $quota_check ) ) {
			return $quota_check;
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => AISS_POST_TYPE,
				'post_author'  => $author_id,
				'post_title'   => $title,
				'post_excerpt' => $excerpt,
				'post_status'  => $visibility,
			),
			true
		);
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return new WP_Error( 'aiss_create_failed', '创建站点记录失败。', array( 'status' => 500 ) );
		}

		if ( '' === $slug || ! AISS_Post_Type::is_valid_slug( $slug ) ) {
			$slug = 'site-' . $post_id;
		}
		$slug = AISS_Post_Type::unique_slug( $author_id, $slug, $post_id );
		update_post_meta( $post_id, AISS_Post_Type::META_SLUG, $slug );

		$deploy = null;
		if ( null !== $package ) {
			$deploy = self::deploy_normalized( $post_id, $package );
			if ( is_wp_error( $deploy ) ) {
				wp_delete_post( $post_id, true );
				return $deploy;
			}
		}

		return array(
			'post'    => get_post( $post_id ),
			'created' => true,
			'skipped' => $deploy ? $deploy['skipped'] : array(),
			'deploy'  => $deploy,
		);
	}

	/**
	 * Update an existing Static Site's metadata, Site Slug, and/or Static Package atomically.
	 *
	 * Package deployment runs before post metadata mutations so a rejected Static Package
	 * leaves the existing live site and its metadata untouched.
	 *
	 * @param WP_Post              $post
	 * @param array<string, mixed> $input   Optional keys: 'title', 'excerpt', 'visibility', 'slug', 'package'.
	 * @param array<string, mixed> $options {
	 *     @type bool   $require_uploaded_file Passed to AISS_Uploader::normalize_upload(). Default false.
	 *     @type string $on_invalid            Passed to resolve_visibility(). Default 'error'.
	 *     @type string $on_unauthorized       Passed to resolve_visibility(). Default 'error'.
	 * }
	 * @return array{post:WP_Post,created:bool,skipped:string[],deploy:array|null}|WP_Error
	 */
	public static function update( WP_Post $post, array $input, array $options = array() ) {
		$require_uploaded_file = array_key_exists( 'require_uploaded_file', $options ) ? (bool) $options['require_uploaded_file'] : false;

		$fields_input = array();
		foreach ( array( 'visibility', 'title', 'excerpt' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$fields_input[ $key ] = $input[ $key ];
			}
		}

		$normalized = self::normalize_post_fields( $fields_input, $options );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		// Moderation lock: non-admins cannot re-publish a locked site.
		if ( isset( $normalized['post_status'] ) && 'publish' === $normalized['post_status']
			&& AISS_Governance::is_locked( $post->ID ) && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aiss_mod_locked', '该站点已被管理员违规下架并锁定，无法自行公开。如有异议请联系客服。', array( 'status' => 403 ) );
		}

		$new_slug = null;
		if ( array_key_exists( 'slug', $input ) ) {
			$candidate = AISS_Post_Type::normalize_slug( (string) $input['slug'] );
			if ( '' === $candidate || ! AISS_Post_Type::is_valid_slug( $candidate ) ) {
				return new WP_Error( 'aiss_invalid_slug', '站点标识只能包含小写字母、数字和连字符。', array( 'status' => 400 ) );
			}
			$conflict = AISS_Post_Type::find( (int) $post->post_author, $candidate, array( 'publish', 'private' ), $post->ID );
			if ( $conflict ) {
				return new WP_Error(
					'aiss_slug_conflict',
					'站点标识 “' . $candidate . '” 已被其他站点使用。',
					array(
						'status'        => 409,
						'existing_post' => $conflict,
					)
				);
			}
			$new_slug = $candidate;
		}

		$package = null;
		if ( array_key_exists( 'package', $input ) ) {
			$package = AISS_Uploader::normalize_upload(
				$input['package'],
				array(
					'required'              => false,
					'require_uploaded_file' => $require_uploaded_file,
				)
			);
			if ( is_wp_error( $package ) ) {
				return $package;
			}
		}

		$deploy = null;
		if ( null !== $package ) {
			$incoming_bytes = isset( $package['size'] ) ? (int) $package['size'] : 0;
			$quota_check    = AISS_Governance::check_user_quota( (int) $post->post_author, $incoming_bytes, (int) $post->ID, false );
			if ( is_wp_error( $quota_check ) ) {
				return $quota_check;
			}
			$deploy = self::deploy_normalized( $post->ID, $package );
			if ( is_wp_error( $deploy ) ) {
				return $deploy;
			}
		}

		if ( ! empty( $normalized ) ) {
			$update  = array_merge( array( 'ID' => $post->ID ), $normalized );
			$updated = wp_update_post( $update, true );
			if ( is_wp_error( $updated ) ) {
				return new WP_Error( 'aiss_update_failed', '更新站点元数据失败。', array( 'status' => 500 ) );
			}
		}

		if ( null !== $new_slug ) {
			update_post_meta( $post->ID, AISS_Post_Type::META_SLUG, $new_slug );
		}

		return array(
			'post'    => get_post( $post->ID ),
			'created' => false,
			'skipped' => $deploy ? $deploy['skipped'] : array(),
			'deploy'  => $deploy,
		);
	}

	/**
	 * Finalize the post-save half of WordPress's native post.php editor:
	 * resolve and persist Site Slug, deploy any uploaded Static Package, and collect notices.
	 *
	 * @param WP_Post              $post
	 * @param string               $raw_slug
	 * @param mixed                $raw_package
	 * @param array<string, mixed> $options {
	 *     @type bool $require_uploaded_file Passed to AISS_Uploader::normalize_upload(). Default true.
	 * }
	 * @return array{slug:string,deploy:array|null,notices:array<int, array{type:string,message:string}>}
	 */
	public static function finalize_admin_save( WP_Post $post, $raw_slug, $raw_package = null, array $options = array() ) {
		$post_id               = (int) $post->ID;
		$notices               = array();
		$require_uploaded_file = array_key_exists( 'require_uploaded_file', $options ) ? (bool) $options['require_uploaded_file'] : true;

		// ---- slug ----
		$input = strtolower( trim( sanitize_text_field( (string) $raw_slug ) ) );
		$slug  = AISS_Post_Type::normalize_slug( $input );
		if ( '' !== $input && $slug !== $input ) {
			$notices[] = array(
				'type'    => 'warning',
				'message' => sprintf( '访问标识只能包含小写字母、数字和连字符，已调整为 “%s”。', $slug ),
			);
		}
		if ( '' === $slug && self::DEFAULT_TITLE !== $post->post_title ) {
			$slug = AISS_Post_Type::normalize_slug( $post->post_title );
		}
		if ( '' === $slug || ! AISS_Post_Type::is_valid_slug( $slug ) ) {
			$slug = 'site-' . $post_id;
		}
		$unique = AISS_Post_Type::unique_slug( (int) $post->post_author, $slug, $post_id );
		if ( $unique !== $slug ) {
			$notices[] = array(
				'type'    => 'warning',
				'message' => sprintf( '访问标识 “%s” 已被你的其他站点使用，已改为 “%s”。', $slug, $unique ),
			);
		}
		update_post_meta( $post_id, AISS_Post_Type::META_SLUG, $unique );

		// ---- upload ----
		$deploy  = null;
		$package = AISS_Uploader::normalize_upload(
			$raw_package,
			array(
				'required'              => false,
				'require_uploaded_file' => $require_uploaded_file,
			)
		);

		if ( is_wp_error( $package ) ) {
			$notices[] = array(
				'type'    => 'error',
				'message' => '上传失败：' . $package->get_error_message() . '（原有文件未改动）',
			);
		} elseif ( null !== $package ) {
			$result = AISS_Uploader::deploy_file( $post_id, $package['tmp_name'], $package['name'] );
			if ( is_wp_error( $result ) ) {
				$notices[] = array(
					'type'    => 'error',
					'message' => '上传失败：' . $result->get_error_message() . '（原有文件未改动）',
				);
			} else {
				$deploy    = $result;
				$notices[] = array(
					'type'    => 'success',
					'message' => sprintf( '部署成功：%d 个文件，共 %s。', $result['files'], size_format( $result['bytes'] ) ),
				);
				if ( $result['skipped'] ) {
					$list      = array_slice( $result['skipped'], 0, 10 );
					$notices[] = array(
						'type'    => 'warning',
						'message' => sprintf( '已自动忽略 %d 个高危或非白名单文件（未部署）：%s', count( $result['skipped'] ), implode( '、', $list ) ) . ( count( $result['skipped'] ) > 10 ? ' …' : '' ),
					);
				}
			}
		} elseif ( 'publish' === $post->post_status && ! AISS_Storage::has_site( $post_id ) ) {
			$notices[] = array(
				'type'    => 'warning',
				'message' => '站点已设为公开，但还没有上传文件，访问时会显示 404。',
			);
		}

		return array(
			'slug'    => $unique,
			'deploy'  => $deploy,
			'notices' => $notices,
		);
	}

	/**
	 * Deploy a normalized Static Package descriptor and ensure deploy errors carry HTTP status 422.
	 *
	 * @param int                                $post_id
	 * @param array{name:string,tmp_name:string} $package
	 * @return array|WP_Error
	 */
	private static function deploy_normalized( $post_id, array $package ) {
		$deploy = AISS_Uploader::deploy_file( $post_id, $package['tmp_name'], $package['name'] );
		if ( is_wp_error( $deploy ) ) {
			return new WP_Error( $deploy->get_error_code(), $deploy->get_error_message(), array( 'status' => 422 ) );
		}
		return $deploy;
	}
}
