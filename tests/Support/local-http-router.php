<?php
declare(strict_types=1);

/**
 * Lightweight local HTTP integration router for PHP's built-in server (`php -S`).
 *
 * Bridges real HTTP requests to the real AISS_REST, AISS_Uploader, AISS_Router,
 * and AISS_Token classes while persisting WpTestEnv state in a per-test JSON file.
 */

require_once dirname( __DIR__ ) . '/bootstrap.php';

$state_file = getenv( 'AISS_E2E_STATE_FILE' );
$upload_dir = getenv( 'AISS_E2E_UPLOAD_DIR' );

if ( ! is_string( $state_file ) || '' === $state_file || ! is_string( $upload_dir ) || '' === $upload_dir ) {
	http_response_code( 500 );
	header( 'Content-Type: application/json; charset=utf-8' );
	echo json_encode( array( 'code' => 'aiss_e2e_misconfigured', 'message' => 'AISS_E2E_STATE_FILE and AISS_E2E_UPLOAD_DIR are required.' ) );
	return true;
}

// Replace the ephemeral temp dir created by bootstrap's WpTestEnv::reset() with our persistent E2E upload dir.
WpTestEnv::cleanup();
if ( ! is_dir( $upload_dir ) ) {
	mkdir( $upload_dir, 0777, true );
}
WpTestEnv::$upload_basedir = $upload_dir;

$raw_state = is_file( $state_file ) ? (string) file_get_contents( $state_file ) : '';
$state     = '' !== $raw_state ? json_decode( $raw_state, true ) : array();
if ( ! is_array( $state ) ) {
	$state = array();
}
$app_passwords = isset( $state['app_passwords'] ) && is_array( $state['app_passwords'] ) ? $state['app_passwords'] : array();

WpTestEnv::import_state( $state );

AISS_Post_Type::register();
AISS_Post_Type::sync_role_caps();
do_action( 'rest_api_init' );

$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
$path        = (string) parse_url( $request_uri, PHP_URL_PATH );
if ( '' === $path ) {
	$path = '/';
}

/* ============================ REST API ============================ */

if ( 0 === strpos( $path, '/wp-json/' ) ) {
	$route  = '/' . ltrim( substr( $path, strlen( '/wp-json' ) ), '/' );
	$method = strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET' );

	// Authenticate HTTP Basic Auth against configured Application Passwords.
	$auth_user = isset( $_SERVER['PHP_AUTH_USER'] ) ? (string) $_SERVER['PHP_AUTH_USER'] : '';
	$auth_pw   = isset( $_SERVER['PHP_AUTH_PW'] ) ? (string) $_SERVER['PHP_AUTH_PW'] : '';
	if ( '' === $auth_user && ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
		$hdr = (string) $_SERVER['HTTP_AUTHORIZATION'];
		if ( 0 === stripos( $hdr, 'Basic ' ) ) {
			$decoded = base64_decode( substr( $hdr, 6 ), true );
			if ( is_string( $decoded ) && str_contains( $decoded, ':' ) ) {
				list( $auth_user, $auth_pw ) = explode( ':', $decoded, 2 );
			}
		}
	}

	wp_set_current_user( 0 );
	if ( '' !== $auth_user && isset( $app_passwords[ $auth_user ] ) ) {
		$expected = str_replace( ' ', '', (string) $app_passwords[ $auth_user ] );
		$provided = str_replace( ' ', '', $auth_pw );
		if ( hash_equals( $expected, $provided ) ) {
			$user = get_user_by( 'login', $auth_user );
			if ( $user instanceof WP_User ) {
				wp_set_current_user( $user->ID );
			}
		}
	}

	$request = new WP_REST_Request( $method, $route );

	foreach ( $_GET as $k => $v ) {
		$request->set_param( (string) $k, $v );
	}
	foreach ( $_POST as $k => $v ) {
		$request->set_param( (string) $k, $v );
	}

	$content_type = isset( $_SERVER['CONTENT_TYPE'] ) ? strtolower( (string) $_SERVER['CONTENT_TYPE'] ) : '';
	if ( str_contains( $content_type, 'application/json' ) ) {
		$raw_body = (string) file_get_contents( 'php://input' );
		$json     = '' !== $raw_body ? json_decode( $raw_body, true ) : null;
		if ( is_array( $json ) ) {
			foreach ( $json as $k => $v ) {
				$request->set_param( (string) $k, $v );
			}
		}
	}

	if ( ! empty( $_FILES ) ) {
		$request->set_file_params( $_FILES );
	}

	$response = WpTestEnv::dispatch_rest( $request );

	// Persist mutated WpTestEnv state atomically before responding.
	$next_state                  = WpTestEnv::export_state();
	$next_state['app_passwords'] = $app_passwords;
	$tmp_state                   = $state_file . '.tmp.' . getmypid();
	file_put_contents( $tmp_state, json_encode( $next_state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	rename( $tmp_state, $state_file );

	if ( $response instanceof WP_Error ) {
		$data    = $response->get_error_data();
		$status  = ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 500;
		$payload = array(
			'code'    => $response->get_error_code(),
			'message' => $response->get_error_message(),
			'data'    => $data,
		);
		http_response_code( $status );
		header( 'Content-Type: application/json; charset=utf-8' );
		echo json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return true;
	}

	http_response_code( $response->get_status() );
	header( 'Content-Type: application/json; charset=utf-8' );
	foreach ( $response->get_headers() as $h_name => $h_val ) {
		header( $h_name . ': ' . $h_val );
	}
	echo json_encode( $response->get_data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	return true;
}

/* ========================= Preview Router ========================= */

wp_set_current_user( 0 );

$req_headers = array();
if ( isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) {
	$req_headers['If-None-Match'] = (string) $_SERVER['HTTP_IF_NONE_MATCH'];
}
if ( isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
	$req_headers['If-Modified-Since'] = (string) $_SERVER['HTTP_IF_MODIFIED_SINCE'];
}

$cookies = array();
foreach ( $_COOKIE as $k => $v ) {
	if ( is_string( $v ) ) {
		$cookies[ (string) $k ] = $v;
	}
}

$preview_resp = AISS_Router::dispatch(
	array(
		'method'  => isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET',
		'uri'     => $request_uri,
		'headers' => $req_headers,
		'cookies' => $cookies,
	)
);

http_response_code( (int) $preview_resp['status'] );
foreach ( $preview_resp['headers'] as $name => $value ) {
	header( $name . ': ' . $value );
}
foreach ( $preview_resp['cookies'] as $cookie ) {
	setcookie( $cookie['name'], $cookie['value'], $cookie['options'] );
}
if ( empty( $preview_resp['head_only'] ) ) {
	if ( null !== $preview_resp['file'] ) {
		readfile( $preview_resp['file'] );
	} elseif ( null !== $preview_resp['body'] ) {
		echo $preview_resp['body'];
	}
}
return true;
