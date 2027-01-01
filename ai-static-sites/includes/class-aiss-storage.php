<?php
defined( 'ABSPATH' ) || exit;

/**
 * Filesystem layout: {uploads}/ai-sites/{post_id}/
 */
class AISS_Storage {

	public static function base_dir() {
		$up = wp_upload_dir( null, false );
		return wp_normalize_path( trailingslashit( $up['basedir'] ) . 'ai-sites' );
	}

	public static function site_dir( $post_id ) {
		return self::base_dir() . '/' . absint( $post_id );
	}

	public static function tmp_dir() {
		return self::base_dir() . '/.tmp';
	}

	public static function ensure_base_dir() {
		$base = self::base_dir();
		foreach ( array( $base, self::tmp_dir() ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
		}
		// Defence in depth for Apache / misconfigured servers. Nginx must deny this path itself.
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			@file_put_contents( $base . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
		}
		if ( ! file_exists( $base . '/index.php' ) ) {
			@file_put_contents( $base . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore
		}
		return is_dir( $base ) && wp_is_writable( $base );
	}

	public static function has_site( $post_id ) {
		return is_file( self::site_dir( $post_id ) . '/index.html' );
	}

	/** Recursively delete a directory. Refuses to touch anything outside base_dir. */
	public static function rrmdir( $dir ) {
		$dir  = wp_normalize_path( (string) $dir );
		$base = self::base_dir() . '/';
		if ( '' === $dir || 0 !== strpos( $dir . '/', $base ) || $dir . '/' === $base ) {
			return false;
		}
		if ( preg_match( '#(^|/)\.\.(/|$)#', $dir ) ) {
			return false;
		}
		if ( is_link( $dir ) || is_file( $dir ) ) {
			return @unlink( $dir ); // phpcs:ignore
		}
		if ( ! is_dir( $dir ) ) {
			return true;
		}
		$real_base = realpath( self::base_dir() );
		$real_dir  = realpath( $dir );
		if ( false === $real_base || false === $real_dir || 0 !== strpos( wp_normalize_path( $real_dir ) . '/', wp_normalize_path( $real_base ) . '/' ) || wp_normalize_path( $real_dir ) === wp_normalize_path( $real_base ) ) {
			return false;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			if ( $f->isDir() && ! $f->isLink() ) {
				@rmdir( $f->getPathname() ); // phpcs:ignore
			} else {
				@unlink( $f->getPathname() ); // phpcs:ignore
			}
		}
		return @rmdir( $dir ); // phpcs:ignore
	}

	public static function delete_site( $post_id ) {
		return self::rrmdir( self::site_dir( $post_id ) );
	}

	/** @return array{files:int,bytes:int} */
	public static function stats( $dir ) {
		$files = 0;
		$bytes = 0;
		if ( is_dir( $dir ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() ) {
					++$files;
					$bytes += $f->getSize();
				}
			}
		}
		return array(
			'files' => $files,
			'bytes' => $bytes,
		);
	}
}
