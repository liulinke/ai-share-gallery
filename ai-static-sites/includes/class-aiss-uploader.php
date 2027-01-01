<?php
defined( 'ABSPATH' ) || exit;

/**
 * Validates and deploys uploaded .html/.htm/.zip packages.
 */
class AISS_Uploader {

	const DANGEROUS_EXTS = array(
		'php', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'pgif', 'inc',
		'cgi', 'pl', 'py', 'pyc', 'rb', 'sh', 'bash', 'zsh', 'ksh', 'csh',
		'asp', 'aspx', 'ascx', 'ashx', 'asmx', 'cer', 'jsp', 'jspx', 'shtml', 'shtm', 'stm',
		'exe', 'dll', 'bat', 'cmd', 'com', 'so', 'msi', 'vbs', 'ps1', 'jar', 'war',
	);

	const DANGEROUS_NAMES = array( '.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'web.config' );

	const JUNK_NAMES = array( '.ds_store', 'thumbs.db', 'desktop.ini' );

	public static function is_dangerous_ext( $ext ) {
		return in_array( strtolower( (string) $ext ), self::DANGEROUS_EXTS, true );
	}

	/**
	 * Validate and normalize an uploaded Static Package entry (from $_FILES or WP_REST_Request::get_file_params()).
	 *
	 * @param mixed                $file    Raw upload descriptor.
	 * @param array<string, mixed> $options {
	 *     @type bool $required              Whether a missing/empty upload is an error. Default true.
	 *     @type bool $require_uploaded_file Whether to enforce is_uploaded_file(). Default true.
	 * }
	 * @return array{name:string,tmp_name:string}|null|WP_Error
	 */
	public static function normalize_upload( $file, array $options = array() ) {
		$required              = array_key_exists( 'required', $options ) ? (bool) $options['required'] : true;
		$require_uploaded_file = array_key_exists( 'require_uploaded_file', $options ) ? (bool) $options['require_uploaded_file'] : true;

		if ( ! is_array( $file ) || ! isset( $file['error'] ) ) {
			return $required
				? new WP_Error( 'aiss_missing_package', '没有收到上传文件。', array( 'status' => 400 ) )
				: null;
		}

		$code = (int) $file['error'];
		if ( ! $required && UPLOAD_ERR_NO_FILE === $code ) {
			return null;
		}

		if ( UPLOAD_ERR_OK !== $code ) {
			$map = array(
				UPLOAD_ERR_INI_SIZE   => '文件超过服务器 PHP upload_max_filesize 限制。',
				UPLOAD_ERR_FORM_SIZE  => '文件超过表单大小限制。',
				UPLOAD_ERR_PARTIAL    => '文件只上传了一部分，请重试。',
				UPLOAD_ERR_NO_FILE    => '没有选择文件。',
				UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录。',
				UPLOAD_ERR_CANT_WRITE => '服务器写入失败。',
				UPLOAD_ERR_EXTENSION  => '上传被 PHP 扩展阻止。',
			);
			return new WP_Error(
				'aiss_upload_error',
				isset( $map[ $code ] ) ? $map[ $code ] : '上传失败（错误码 ' . $code . '）。',
				array( 'status' => 400 )
			);
		}

		$tmp  = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		$name = isset( $file['name'] ) ? (string) $file['name'] : '';

		if ( $require_uploaded_file && ( '' === $tmp || ! is_uploaded_file( $tmp ) ) ) {
			return new WP_Error( 'aiss_not_uploaded', '非法的上传文件。', array( 'status' => 400 ) );
		}

		if ( '' === $tmp || ! is_file( $tmp ) || ! is_readable( $tmp ) || '' === $name ) {
			return new WP_Error( 'aiss_invalid_package', '上传文件不可读取或缺少文件名。', array( 'status' => 400 ) );
		}

		return array(
			'name'     => $name,
			'tmp_name' => $tmp,
		);
	}

	/**
	 * Deploy an uploaded file (an entry of $_FILES) to the given site.
	 *
	 * @param int                  $post_id
	 * @param mixed                $file
	 * @param array<string, mixed> $options
	 * @return array|WP_Error  array( files, bytes, skipped[] )
	 */
	public static function deploy_upload( $post_id, $file, array $options = array() ) {
		$package = self::normalize_upload( $file, array_merge( array( 'required' => true ), $options ) );
		if ( is_wp_error( $package ) ) {
			return $package;
		}
		if ( null === $package ) {
			return new WP_Error( 'aiss_no_file', '没有收到上传文件。', array( 'status' => 400 ) );
		}
		return self::deploy_file( $post_id, $package['tmp_name'], $package['name'] );
	}

	/**
	 * Deploy a local file (already on disk) to the given site.
	 *
	 * @return array|WP_Error
	 */
	public static function deploy_file( $post_id, $path, $original_name ) {
		$post_id = absint( $post_id );
		$ext     = strtolower( pathinfo( $original_name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'zip', 'html', 'htm' ), true ) ) {
			return new WP_Error( 'aiss_bad_type', '只支持上传 .zip、.html 或 .htm 文件。' );
		}
		$size      = (int) @filesize( $path ); // phpcs:ignore
		$max_zip   = (int) AISS_Settings::get( 'max_zip_mb' ) * MB_IN_BYTES;
		$max_unzip = (int) AISS_Settings::get( 'max_unzip_mb' ) * MB_IN_BYTES;
		$max_size  = ( 'zip' === $ext ) ? $max_zip : min( $max_zip, $max_unzip );
		if ( $size <= 0 ) {
			return new WP_Error( 'aiss_empty', '上传的文件为空。' );
		}
		if ( $size > $max_size ) {
			return new WP_Error( 'aiss_too_big', sprintf( '文件大小 %s 超过上限 %s。', size_format( $size ), size_format( $max_size ) ) );
		}
		if ( ! AISS_Storage::ensure_base_dir() ) {
			return new WP_Error( 'aiss_storage', '存储目录不可写：' . AISS_Storage::base_dir() );
		}

		$staging = AISS_Storage::tmp_dir() . '/stage-' . $post_id . '-' . wp_generate_password( 12, false );
		if ( ! wp_mkdir_p( $staging ) ) {
			return new WP_Error( 'aiss_storage', '无法创建临时目录。' );
		}

		$skipped = array();
		if ( 'zip' === $ext ) {
			$res = self::extract_zip( $path, $staging, $skipped );
		} else {
			$res = self::copy_html( $path, $staging );
		}
		if ( is_wp_error( $res ) ) {
			AISS_Storage::rrmdir( $staging );
			return $res;
		}

		$root = self::normalize_root( $staging );
		if ( is_wp_error( $root ) ) {
			AISS_Storage::rrmdir( $staging );
			return $root;
		}
		$staging = $root;

		$swap = self::swap_into_place( $post_id, $staging );
		if ( is_wp_error( $swap ) ) {
			AISS_Storage::rrmdir( $staging );
			return $swap;
		}

		$stats = AISS_Storage::stats( AISS_Storage::site_dir( $post_id ) );
		AISS_Post_Type::record_deploy( $post_id, $stats['files'], $stats['bytes'], $original_name );

		return array(
			'files'   => $stats['files'],
			'bytes'   => $stats['bytes'],
			'skipped' => $skipped,
		);
	}

	private static function copy_html( $path, $staging ) {
		$head = (string) @file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore
		if ( false !== strpos( $head, "\0" ) ) {
			return new WP_Error( 'aiss_bad_html', '文件内容不是有效的 HTML 文本。' );
		}
		if ( function_exists( 'finfo_open' ) ) {
			$fi   = finfo_open( FILEINFO_MIME_TYPE );
			$mime = $fi ? (string) finfo_file( $fi, $path ) : '';
			if ( $fi && is_resource( $fi ) ) {
				finfo_close( $fi );
			}
			if ( '' !== $mime && 0 !== strpos( $mime, 'text/' ) && ! in_array( $mime, array( 'application/xhtml+xml', 'image/svg+xml', 'application/xml' ), true ) ) {
				return new WP_Error( 'aiss_bad_html', '文件内容不是有效的 HTML（检测到 ' . $mime . '）。' );
			}
		}
		if ( ! @copy( $path, $staging . '/index.html' ) ) { // phpcs:ignore
			return new WP_Error( 'aiss_storage', '写入 index.html 失败。' );
		}
		return true;
	}

	/**
	 * Safely extract a zip into $dest. Rejects the whole package on structural attacks
	 * (Zip Slip, symlinks, control chars, quota overflow); skips dangerous/disallowed
	 * files cleanly into $skipped so valid static assets still deploy with a warning.
	 *
	 * @param string[] $skipped Entries skipped because they are dangerous or not allowed.
	 * @return true|WP_Error
	 */
	public static function extract_zip( $path, $dest, &$skipped ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'aiss_no_zip', '服务器 PHP 未安装 zip 扩展（ZipArchive），无法解压。' );
		}
		$magic = (string) @file_get_contents( $path, false, null, 0, 4 ); // phpcs:ignore
		if ( "PK\x03\x04" !== $magic && "PK\x05\x06" !== $magic ) {
			return new WP_Error( 'aiss_bad_zip', '文件不是有效的 ZIP 压缩包。' );
		}

		$zip   = new ZipArchive();
		$flags = defined( 'ZipArchive::RDONLY' ) ? ZipArchive::RDONLY : 0;
		if ( true !== $zip->open( $path, $flags ) ) {
			return new WP_Error( 'aiss_bad_zip', 'ZIP 压缩包无法打开或已损坏。' );
		}

		$allowed     = AISS_Settings::allowed_extensions();
		$max_files   = (int) AISS_Settings::get( 'max_files' );
		$max_bytes   = (int) AISS_Settings::get( 'max_unzip_mb' ) * MB_IN_BYTES;
		$total_bytes = 0;
		$file_count  = 0;
		$skipped     = array();

		$num = (int) $zip->numFiles;
		if ( $num > $max_files * 4 + 1000 ) {
			$zip->close();
			return new WP_Error( 'aiss_too_many', sprintf( '压缩包条目过多（%d 个）。', $num ) );
		}

		$fail = function ( $msg ) use ( $zip ) {
			$zip->close();
			return new WP_Error( 'aiss_rejected', '压缩包已被拒绝：' . $msg );
		};

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! $stat ) {
				return $fail( '无法读取第 ' . ( $i + 1 ) . ' 个条目。' );
			}
			$raw  = (string) $stat['name'];
			$name = str_replace( '\\', '/', $raw );
			$show = wp_check_invalid_utf8( $name, true );

			// Symlinks.
			$opsys = 0;
			$attr  = 0;
			if ( $zip->getExternalAttributesIndex( $i, $opsys, $attr ) && ZipArchive::OPSYS_UNIX === $opsys ) {
				if ( 0xA000 === ( ( $attr >> 16 ) & 0xF000 ) ) {
					return $fail( '包含符号链接 “' . $show . '”。' );
				}
			}

			if ( preg_match( '/[\x00-\x1f\x7f]/', $name ) ) {
				return $fail( '条目名包含非法字符。' );
			}
			if ( '/' === substr( $name, 0, 1 ) || preg_match( '#^[A-Za-z]:#', $name ) ) {
				return $fail( '包含绝对路径 “' . $show . '”。' );
			}
			if ( strlen( $name ) > 1024 ) {
				return $fail( '条目路径过长。' );
			}

			$is_dir = '/' === substr( $name, -1 );
			$segs   = array();
			foreach ( explode( '/', $name ) as $seg ) {
				if ( '' === $seg || '.' === $seg ) {
					continue;
				}
				if ( '..' === $seg ) {
					return $fail( '包含路径穿越 “' . $show . '”。' );
				}
				if ( strlen( $seg ) > 255 ) {
					return $fail( '文件名过长。' );
				}
				$segs[] = $seg;
			}
			if ( ! $segs ) {
				continue;
			}

			// Junk produced by macOS / Windows archivers.
			if ( in_array( '__MACOSX', $segs, true ) ) {
				continue;
			}
			$base       = end( $segs );
			$base_lower = strtolower( $base );
			if ( $is_dir ) {
				continue;
			}
			if ( in_array( $base_lower, self::JUNK_NAMES, true ) || 0 === strpos( $base, '._' ) ) {
				continue;
			}

			// Dangerous names / extensions anywhere in the file name (catches a.php.png too):
			// ignore cleanly (never extract to disk) and report in $skipped warning list.
			if ( in_array( $base_lower, self::DANGEROUS_NAMES, true ) ) {
				$skipped[] = $show;
				continue;
			}
			$parts        = explode( '.', $base_lower );
			array_shift( $parts );
			$is_dangerous = false;
			foreach ( $parts as $p ) {
				if ( self::is_dangerous_ext( $p ) ) {
					$is_dangerous = true;
					break;
				}
			}
			if ( $is_dangerous ) {
				$skipped[] = $show;
				continue;
			}

			$ext = $parts ? end( $parts ) : '';
			if ( '' === $ext || ! in_array( $ext, $allowed, true ) ) {
				$skipped[] = $show;
				continue;
			}

			++$file_count;
			if ( $file_count > $max_files ) {
				return $fail( sprintf( '文件数超过上限 %d。', $max_files ) );
			}
			if ( $total_bytes + (int) $stat['size'] > $max_bytes ) {
				return $fail( sprintf( '解压后总大小超过上限 %s。', size_format( $max_bytes ) ) );
			}

			$target = $dest . '/' . implode( '/', $segs );
			$dir    = dirname( $target );
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				return $fail( '无法创建目录。' );
			}
			if ( is_dir( $target ) ) {
				return $fail( '文件与目录同名冲突 “' . $show . '”。' );
			}

			$in = $zip->getStream( $raw );
			if ( ! $in ) {
				return $fail( '无法读取条目 “' . $show . '”。' );
			}
			$out = @fopen( $target, 'wb' ); // phpcs:ignore
			if ( ! $out ) {
				fclose( $in );
				return $fail( '写入文件失败。' );
			}
			while ( ! feof( $in ) ) {
				$chunk = fread( $in, 65536 );
				if ( false === $chunk ) {
					break;
				}
				$total_bytes += strlen( $chunk );
				if ( $total_bytes > $max_bytes ) {
					fclose( $in );
					fclose( $out );
					return $fail( sprintf( '解压后总大小超过上限 %s。', size_format( $max_bytes ) ) );
				}
				fwrite( $out, $chunk );
			}
			fclose( $in );
			fclose( $out );
		}
		$zip->close();

		if ( 0 === $file_count ) {
			return new WP_Error( 'aiss_empty_zip', '压缩包中没有可用的静态文件。' );
		}
		return true;
	}

	/**
	 * Make sure index.html sits at the root. Flattens a single wrapping folder.
	 *
	 * @return string|WP_Error The (possibly new) staging root.
	 */
	private static function normalize_root( $staging ) {
		if ( self::fix_index( $staging ) ) {
			return $staging;
		}
		$entries = array_values( array_diff( (array) scandir( $staging ), array( '.', '..' ) ) );
		if ( 1 === count( $entries ) && is_dir( $staging . '/' . $entries[0] ) ) {
			$inner = $staging . '/' . $entries[0];
			if ( self::fix_index( $inner ) ) {
				$flat = $staging . '-flat';
				if ( ! @rename( $inner, $flat ) ) { // phpcs:ignore
					return new WP_Error( 'aiss_storage', '整理目录结构失败。' );
				}
				AISS_Storage::rrmdir( $staging );
				return $flat;
			}
		}
		AISS_Storage::rrmdir( $staging . '-flat' );
		return new WP_Error( 'aiss_no_index', '缺少入口文件：请确保压缩包根目录（或唯一的顶层文件夹）中包含 index.html。' );
	}

	private static function fix_index( $dir ) {
		if ( is_file( $dir . '/index.html' ) ) {
			return true;
		}
		if ( is_file( $dir . '/index.htm' ) ) {
			return @rename( $dir . '/index.htm', $dir . '/index.html' ); // phpcs:ignore
		}
		return false;
	}

	/** Atomically replace the live site directory with $staging. */
	private static function swap_into_place( $post_id, $staging ) {
		$live = AISS_Storage::site_dir( $post_id );
		$old  = '';
		if ( file_exists( $live ) ) {
			$old = AISS_Storage::tmp_dir() . '/old-' . absint( $post_id ) . '-' . wp_generate_password( 12, false );
			if ( ! @rename( $live, $old ) ) { // phpcs:ignore
				return new WP_Error( 'aiss_storage', '无法替换旧版本文件。' );
			}
		}
		if ( ! @rename( $staging, $live ) ) { // phpcs:ignore
			if ( $old ) {
				@rename( $old, $live ); // phpcs:ignore
			}
			return new WP_Error( 'aiss_storage', '无法写入站点目录。' );
		}
		if ( $old ) {
			AISS_Storage::rrmdir( $old );
		}
		return true;
	}
}
