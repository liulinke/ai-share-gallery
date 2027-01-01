<?php
defined( 'ABSPATH' ) || exit;

/**
 * HMAC-signed preview tokens for private sites.
 *
 * Flow: wp-admin issues a short-lived link token → preview host verifies it and
 * sets a path-scoped HttpOnly cookie → subsequent requests are authorised by the cookie.
 */
class AISS_Token {

	const QUERY_ARG     = 'aiss_preview';
	const COOKIE_PREFIX = 'aiss_pv_';
	const LINK_TTL      = 300;          // 5 minutes.
	const COOKIE_TTL    = 7200;         // 2 hours.

	private static function sign( $purpose, $post_id, $author_id, $exp ) {
		$key = hash_hmac( 'sha256', 'ai-static-sites-preview-v1', wp_salt( 'auth' ) );
		return hash_hmac( 'sha256', $purpose . '|' . (int) $post_id . '|' . (int) $author_id . '|' . (int) $exp, $key );
	}

	public static function link_token( WP_Post $post ) {
		$exp = time() + self::LINK_TTL;
		return $exp . '.' . self::sign( 'link', $post->ID, $post->post_author, $exp );
	}

	public static function verify_link_token( WP_Post $post, $token ) {
		return self::verify( 'link', $post, $token );
	}

	/** @return array{0:string,1:int} cookie value and expiry */
	public static function cookie_value( WP_Post $post ) {
		$exp = time() + self::COOKIE_TTL;
		return array( $exp . '.' . self::sign( 'cookie', $post->ID, $post->post_author, $exp ), $exp );
	}

	public static function verify_cookie( WP_Post $post, ?array $cookies = null ) {
		$name = self::cookie_name( $post );
		if ( null === $cookies ) {
			if ( empty( $_COOKIE[ $name ] ) ) {
				return false;
			}
			$raw = wp_unslash( $_COOKIE[ $name ] ); // phpcs:ignore
		} else {
			if ( empty( $cookies[ $name ] ) ) {
				return false;
			}
			$raw = $cookies[ $name ];
		}
		return self::verify( 'cookie', $post, $raw );
	}

	public static function cookie_name( WP_Post $post ) {
		return self::COOKIE_PREFIX . (int) $post->ID;
	}

	private static function verify( $purpose, WP_Post $post, $token ) {
		if ( ! is_string( $token ) || ! preg_match( '/^(\d{9,12})\.([a-f0-9]{64})$/', $token, $m ) ) {
			return false;
		}
		$exp = (int) $m[1];
		if ( $exp < time() ) {
			return false;
		}
		return hash_equals( self::sign( $purpose, $post->ID, $post->post_author, $exp ), $m[2] );
	}

	/** URL that opens a private (or public) site on the preview host with a signed token. */
	public static function preview_url( WP_Post $post ) {
		$url = AISS_Post_Type::site_url( $post );
		if ( '' === $url ) {
			return '';
		}
		return add_query_arg( self::QUERY_ARG, rawurlencode( self::link_token( $post ) ), $url );
	}
}
