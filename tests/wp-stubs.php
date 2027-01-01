<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'KB_IN_BYTES' ) ) {
	define( 'KB_IN_BYTES', 1024 );
}
if ( ! defined( 'MB_IN_BYTES' ) ) {
	define( 'MB_IN_BYTES', 1024 * KB_IN_BYTES );
}
if ( ! defined( 'GB_IN_BYTES' ) ) {
	define( 'GB_IN_BYTES', 1024 * MB_IN_BYTES );
}

/* ============================= WP Classes ============================= */

class WP_Error {
	/** @var array<string, array<int, string>> */
	public array $errors = array();

	/** @var array<string, mixed> */
	public array $error_data = array();

	public function __construct( string $code = '', string $message = '', mixed $data = '' ) {
		if ( '' === $code ) {
			return;
		}
		$this->add( $code, $message, $data );
	}

	public function add( string $code, string $message, mixed $data = '' ): void {
		$this->errors[ $code ][] = $message;
		if ( '' !== $data ) {
			$this->error_data[ $code ] = $data;
		}
	}

	/** @return array<int, string> */
	public function get_error_codes(): array {
		return array_keys( $this->errors );
	}

	public function get_error_code(): string {
		$codes = $this->get_error_codes();
		return $codes ? $codes[0] : '';
	}

	/** @return array<int, string> */
	public function get_error_messages( string $code = '' ): array {
		if ( '' === $code ) {
			$all = array();
			foreach ( $this->errors as $messages ) {
				foreach ( $messages as $m ) {
					$all[] = $m;
				}
			}
			return $all;
		}
		return $this->errors[ $code ] ?? array();
	}

	public function get_error_message( string $code = '' ): string {
		if ( '' === $code ) {
			$code = $this->get_error_code();
		}
		$messages = $this->get_error_messages( $code );
		return $messages ? $messages[0] : '';
	}

	public function get_error_data( string $code = '' ): mixed {
		if ( '' === $code ) {
			$code = $this->get_error_code();
		}
		return $this->error_data[ $code ] ?? null;
	}

	public function has_errors(): bool {
		return ! empty( $this->errors );
	}
}

class WP_Role {
	public string $name;

	/** @var array<string, bool> */
	public array $capabilities = array();

	/** @param array<string, bool> $capabilities */
	public function __construct( string $role, array $capabilities = array() ) {
		$this->name         = $role;
		$this->capabilities = $capabilities;
	}

	public function add_cap( string $cap, bool $grant = true ): void {
		$this->capabilities[ $cap ] = $grant;
	}

	public function remove_cap( string $cap ): void {
		unset( $this->capabilities[ $cap ] );
	}

	public function has_cap( string $cap ): bool {
		return ! empty( $this->capabilities[ $cap ] );
	}
}

class WP_Roles {
	/** @var array<string, WP_Role> */
	public array $role_objects = array();

	/** @var array<string, string> */
	public array $role_names = array();

	/** @param array<string, bool> $capabilities */
	public function add_role( string $role, string $display_name, array $capabilities = array() ): WP_Role {
		$obj                        = new WP_Role( $role, $capabilities );
		$this->role_objects[ $role ] = $obj;
		$this->role_names[ $role ]   = $display_name;
		return $obj;
	}

	public function get_role( string $role ): ?WP_Role {
		return $this->role_objects[ $role ] ?? null;
	}

	public function is_role( string $role ): bool {
		return isset( $this->role_objects[ $role ] );
	}
}

class WP_User {
	public int $ID = 0;
	public string $user_login = '';
	public string $user_nicename = '';
	public string $display_name = '';
	public string $user_email = '';

	/** @var array<int, string> */
	public array $roles = array();

	/** @var array<string, bool> */
	public array $caps = array();

	public function set_role( string $role ): void {
		$this->roles = '' === $role ? array() : array( $role );
	}

	public function add_role( string $role ): void {
		if ( '' !== $role && ! in_array( $role, $this->roles, true ) ) {
			$this->roles[] = $role;
		}
	}

	public function add_cap( string $cap, bool $grant = true ): void {
		$this->caps[ $cap ] = $grant;
	}

	public function remove_cap( string $cap ): void {
		unset( $this->caps[ $cap ] );
	}

	public function has_cap( string $cap, mixed ...$args ): bool {
		if ( 'edit_user' === $cap && isset( $args[0] ) ) {
			return (int) $args[0] === $this->ID || $this->has_primitive_cap( 'edit_users' ) || $this->has_primitive_cap( 'manage_options' );
		}
		// Meta-cap resolution for ai_static_site posts.
		if ( in_array( $cap, array( 'edit_post', 'delete_post', 'read_post' ), true ) && isset( $args[0] ) ) {
			$post = get_post( $args[0] );
			if ( ! $post ) {
				return false;
			}
			$is_own = (int) $post->post_author === $this->ID;
			if ( defined( 'AISS_POST_TYPE' ) && AISS_POST_TYPE === $post->post_type ) {
				if ( 'edit_post' === $cap ) {
					if ( ! $this->has_primitive_cap( 'edit_ai_static_sites' ) ) {
						return false;
					}
					if ( ! $is_own && ! $this->has_primitive_cap( 'edit_others_ai_static_sites' ) ) {
						return false;
					}
					if ( 'publish' === $post->post_status && ! $this->has_primitive_cap( 'edit_published_ai_static_sites' ) ) {
						return false;
					}
					if ( 'private' === $post->post_status && ! $this->has_primitive_cap( 'edit_private_ai_static_sites' ) ) {
						return false;
					}
					return true;
				}
				if ( 'delete_post' === $cap ) {
					if ( ! $this->has_primitive_cap( 'delete_ai_static_sites' ) ) {
						return false;
					}
					if ( ! $is_own && ! $this->has_primitive_cap( 'delete_others_ai_static_sites' ) ) {
						return false;
					}
					return true;
				}
				if ( 'read_post' === $cap ) {
					if ( 'private' === $post->post_status && ! $is_own ) {
						return $this->has_primitive_cap( 'read_private_ai_static_sites' );
					}
					return true;
				}
			}
		}

		return $this->has_primitive_cap( $cap );
	}

	private function has_primitive_cap( string $cap ): bool {
		if ( array_key_exists( $cap, $this->caps ) ) {
			return (bool) $this->caps[ $cap ];
		}
		$roles = wp_roles();
		foreach ( $this->roles as $role_name ) {
			$role = $roles->get_role( $role_name );
			if ( $role && $role->has_cap( $cap ) ) {
				return true;
			}
		}
		return false;
	}
}

class WP_Post {
	public int $ID = 0;
	public string $post_author = '0';
	public string $post_title = '';
	public string $post_excerpt = '';
	public string $post_content = '';
	public string $post_status = 'publish';
	public string $post_type = 'post';
	public string $post_name = '';
	public string $post_password = '';
	public string $post_date = '';
	public string $post_modified = '';
}

class WP_Query {
	/** @var array<int, WP_Post> */
	public array $posts = array();

	public int $found_posts = 0;

	/** @var array<string, mixed> */
	public array $query_vars = array();

	public bool $is_main = false;

	/** @param array<string, mixed>|string $query */
	public function __construct( array|string $query = '' ) {
		if ( is_array( $query ) && $query ) {
			$this->query( $query );
		}
	}

	/**
	 * @param array<string, mixed> $query
	 * @return array<int, WP_Post>
	 */
	public function query( array $query ): array {
		$this->query_vars = $query;
		$results          = array();

		$post_types = isset( $query['post_type'] ) ? (array) $query['post_type'] : array( 'post' );
		$statuses   = isset( $query['post_status'] ) ? (array) $query['post_status'] : array( 'publish' );
		$author     = isset( $query['author'] ) && '' !== $query['author'] ? (int) $query['author'] : null;
		$not_in     = isset( $query['post__not_in'] ) ? array_map( 'intval', (array) $query['post__not_in'] ) : array();
		$meta_key   = isset( $query['meta_key'] ) ? (string) $query['meta_key'] : '';
		$has_mval   = array_key_exists( 'meta_value', $query );
		$meta_val   = $has_mval ? (string) $query['meta_value'] : '';

		foreach ( WpTestEnv::$posts as $post ) {
			if ( ! in_array( 'any', $post_types, true ) && ! in_array( $post->post_type, $post_types, true ) ) {
				continue;
			}
			if ( in_array( 'any', $statuses, true ) ) {
				if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
					continue;
				}
			} elseif ( ! in_array( $post->post_status, $statuses, true ) ) {
				continue;
			}
			if ( null !== $author && (int) $post->post_author !== $author ) {
				continue;
			}
			if ( $not_in && in_array( $post->ID, $not_in, true ) ) {
				continue;
			}
			if ( '' !== $meta_key ) {
				$values = WpTestEnv::$post_meta[ $post->ID ][ $meta_key ] ?? array();
				if ( ! $values ) {
					continue;
				}
				if ( $has_mval ) {
					$matched = false;
					foreach ( $values as $v ) {
						if ( (string) $v === $meta_val ) {
							$matched = true;
							break;
						}
					}
					if ( ! $matched ) {
						continue;
					}
				}
			}
			$results[] = $post;
		}

		$orderby = isset( $query['orderby'] ) ? (string) $query['orderby'] : 'date';
		$order   = isset( $query['order'] ) && 'ASC' === strtoupper( (string) $query['order'] ) ? 1 : -1;

		usort(
			$results,
			static function ( WP_Post $a, WP_Post $b ) use ( $orderby, $order ): int {
				$cmp = match ( $orderby ) {
					'ID'       => $a->ID <=> $b->ID,
					'modified' => strcmp( $a->post_modified, $b->post_modified ),
					default    => strcmp( $a->post_date, $b->post_date ),
				};
				if ( 0 === $cmp ) {
					$cmp = $a->ID <=> $b->ID;
				}
				return $cmp * $order;
			}
		);

		$this->found_posts = count( $results );

		$limit = isset( $query['posts_per_page'] ) ? (int) $query['posts_per_page'] : 10;
		if ( $limit > 0 ) {
			$results = array_slice( $results, 0, $limit );
		}

		$this->posts = $results;
		return $this->posts;
	}

	public function get( string $key, mixed $default = '' ): mixed {
		return $this->query_vars[ $key ] ?? $default;
	}

	public function set( string $key, mixed $value ): void {
		$this->query_vars[ $key ] = $value;
	}

	public function is_main_query(): bool {
		return $this->is_main;
	}
}

class WP_REST_Request {
	private string $method;
	private string $route;

	/** @var array<string, mixed> */
	private array $params = array();

	/** @var array<string, mixed> */
	private array $url_params = array();

	/** @var array<string, array<string, mixed>> */
	private array $file_params = array();

	public function __construct( string $method = 'GET', string $route = '' ) {
		$this->method = strtoupper( $method );
		$this->route  = $route;
	}

	public function get_method(): string {
		return $this->method;
	}

	public function get_route(): string {
		return $this->route;
	}

	public function set_param( string $key, mixed $value ): void {
		$this->params[ $key ] = $value;
	}

	/** @param array<string, mixed> $params */
	public function set_url_params( array $params ): void {
		$this->url_params = $params;
	}

	public function has_param( string $key ): bool {
		return array_key_exists( $key, $this->params ) || array_key_exists( $key, $this->url_params );
	}

	public function get_param( string $key ): mixed {
		if ( array_key_exists( $key, $this->params ) ) {
			return $this->params[ $key ];
		}
		if ( array_key_exists( $key, $this->url_params ) ) {
			return $this->url_params[ $key ];
		}
		return null;
	}

	/** @return array<string, mixed> */
	public function get_params(): array {
		return array_merge( $this->url_params, $this->params );
	}

	/** @param array<string, array<string, mixed>> $files */
	public function set_file_params( array $files ): void {
		$this->file_params = $files;
	}

	/** @return array<string, array<string, mixed>> */
	public function get_file_params(): array {
		return $this->file_params;
	}
}

class WP_REST_Response {
	public mixed $data;
	public int $status;

	/** @var array<string, string> */
	public array $headers = array();

	/** @param array<string, string> $headers */
	public function __construct( mixed $data = null, int $status = 200, array $headers = array() ) {
		$this->data    = $data;
		$this->status  = $status;
		$this->headers = $headers;
	}

	public function get_data(): mixed {
		return $this->data;
	}

	public function set_data( mixed $data ): void {
		$this->data = $data;
	}

	public function get_status(): int {
		return $this->status;
	}

	public function set_status( int $code ): void {
		$this->status = $code;
	}

	public function header( string $key, string $value ): void {
		$this->headers[ $key ] = $value;
	}

	/** @return array<string, string> */
	public function get_headers(): array {
		return $this->headers;
	}
}

/* ============================ Plugin Hooks ============================ */

function plugin_dir_path( string $file ): string {
	return trailingslashit( dirname( $file ) );
}

function plugin_dir_url( string $file ): string {
	return 'https://main.example.com/wp-content/plugins/' . basename( dirname( $file ) ) . '/';
}

function register_activation_hook( string $file, callable $callback ): void {
	add_action( 'activate_' . basename( $file ), $callback );
}

function register_deactivation_hook( string $file, callable $callback ): void {
	add_action( 'deactivate_' . basename( $file ), $callback );
}

function flush_rewrite_rules( bool $hard = true ): void {
	// No-op in unit test environment.
}

function add_filter( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	WpTestEnv::$hooks[ $hook_name ][ $priority ][] = array(
		'callback'      => $callback,
		'accepted_args' => $accepted_args,
	);
	return true;
}

function add_action( string $hook_name, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $hook_name, $callback, $priority, $accepted_args );
}

function remove_filter( string $hook_name, callable $callback, int $priority = 10 ): bool {
	if ( empty( WpTestEnv::$hooks[ $hook_name ][ $priority ] ) ) {
		return false;
	}
	foreach ( WpTestEnv::$hooks[ $hook_name ][ $priority ] as $idx => $entry ) {
		if ( $entry['callback'] === $callback ) {
			unset( WpTestEnv::$hooks[ $hook_name ][ $priority ][ $idx ] );
			return true;
		}
	}
	return false;
}

function remove_action( string $hook_name, callable $callback, int $priority = 10 ): bool {
	return remove_filter( $hook_name, $callback, $priority );
}

function has_filter( string $hook_name, callable|false $callback = false ): bool|int {
	if ( empty( WpTestEnv::$hooks[ $hook_name ] ) ) {
		return false;
	}
	if ( false === $callback ) {
		return true;
	}
	foreach ( WpTestEnv::$hooks[ $hook_name ] as $priority => $entries ) {
		foreach ( $entries as $entry ) {
			if ( $entry['callback'] === $callback ) {
				return (int) $priority;
			}
		}
	}
	return false;
}

function has_action( string $hook_name, callable|false $callback = false ): bool|int {
	return has_filter( $hook_name, $callback );
}

function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
	if ( empty( WpTestEnv::$hooks[ $hook_name ] ) ) {
		return $value;
	}
	$priorities = WpTestEnv::$hooks[ $hook_name ];
	ksort( $priorities );
	foreach ( $priorities as $entries ) {
		foreach ( $entries as $entry ) {
			$all_args = array_merge( array( $value ), $args );
			$pass     = array_slice( $all_args, 0, max( 0, $entry['accepted_args'] ) );
			$value    = ( $entry['callback'] )( ...$pass );
		}
	}
	return $value;
}

function do_action( string $hook_name, mixed ...$args ): void {
	if ( empty( WpTestEnv::$hooks[ $hook_name ] ) ) {
		return;
	}
	$priorities = WpTestEnv::$hooks[ $hook_name ];
	ksort( $priorities );
	foreach ( $priorities as $entries ) {
		foreach ( $entries as $entry ) {
			$pass = array_slice( $args, 0, max( 0, $entry['accepted_args'] ) );
			( $entry['callback'] )( ...$pass );
		}
	}
}

/* ======================= Options & Transients ========================= */

function get_option( string $option, mixed $default = false ): mixed {
	return array_key_exists( $option, WpTestEnv::$options ) ? WpTestEnv::$options[ $option ] : $default;
}

function add_option( string $option, mixed $value = '', string $deprecated = '', string|bool $autoload = 'yes' ): bool {
	if ( array_key_exists( $option, WpTestEnv::$options ) ) {
		return false;
	}
	WpTestEnv::$options[ $option ] = $value;
	do_action( 'add_option_' . $option, $option, $value );
	return true;
}

function update_option( string $option, mixed $value, mixed $autoload = null ): bool {
	$existed                       = array_key_exists( $option, WpTestEnv::$options );
	$old                           = $existed ? WpTestEnv::$options[ $option ] : false;
	WpTestEnv::$options[ $option ] = $value;
	if ( $existed ) {
		do_action( 'update_option_' . $option, $old, $value, $option );
	} else {
		do_action( 'add_option_' . $option, $option, $value );
	}
	return true;
}

function delete_option( string $option ): bool {
	if ( ! array_key_exists( $option, WpTestEnv::$options ) ) {
		return false;
	}
	unset( WpTestEnv::$options[ $option ] );
	return true;
}

function get_transient( string $transient ): mixed {
	return array_key_exists( $transient, WpTestEnv::$transients ) ? WpTestEnv::$transients[ $transient ] : false;
}

function set_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
	WpTestEnv::$transients[ $transient ] = $value;
	return true;
}

function delete_transient( string $transient ): bool {
	unset( WpTestEnv::$transients[ $transient ] );
	return true;
}

function add_settings_error( string $setting, string $code, string $message, string $type = 'error' ): void {
	WpTestEnv::$settings_errors[] = array(
		'setting' => $setting,
		'code'    => $code,
		'message' => $message,
		'type'    => $type,
	);
}

/** @return array<int, array{setting:string,code:string,message:string,type:string}> */
function get_settings_errors( string $setting = '' ): array {
	if ( '' === $setting ) {
		return WpTestEnv::$settings_errors;
	}
	return array_values(
		array_filter(
			WpTestEnv::$settings_errors,
			static fn( array $e ): bool => $e['setting'] === $setting
		)
	);
}

function register_setting( string $option_group, string $option_name, array $args = array() ): void {}
function settings_fields( string $option_group ): void {}
function submit_button( ?string $text = null ): void {}
function add_options_page( string $page_title, string $menu_title, string $capability, string $menu_slug, callable $callback ): string {
	return $menu_slug;
}
function add_submenu_page( string $parent_slug, string $page_title, string $menu_title, string $capability, string $menu_slug, callable $callback ): string {
	return $menu_slug;
}
function add_meta_box( string $id, string $title, callable $callback, mixed $screen = null, string $context = 'advanced', string $priority = 'default' ): void {}
function remove_meta_box( string $id, mixed $screen, string $context ): void {}
function wp_dequeue_script( string $handle ): void {}
function get_current_screen(): ?object {
	return WpTestEnv::$current_screen;
}

/* =========================== Users & Roles ============================ */

function wp_roles(): WP_Roles {
	if ( null === WpTestEnv::$roles ) {
		WpTestEnv::$roles = new WP_Roles();
	}
	return WpTestEnv::$roles;
}

function get_role( string $role ): ?WP_Role {
	return wp_roles()->get_role( $role );
}

function get_userdata( int $user_id ): WP_User|false {
	return WpTestEnv::$users[ $user_id ] ?? false;
}

function get_user_by( string $field, int|string $value ): WP_User|false {
	$field = strtolower( $field );
	foreach ( WpTestEnv::$users as $user ) {
		if ( 'id' === $field && $user->ID === (int) $value ) {
			return $user;
		}
		if ( 'slug' === $field && strtolower( $user->user_nicename ) === strtolower( (string) $value ) ) {
			return $user;
		}
		if ( 'login' === $field && strtolower( $user->user_login ) === strtolower( (string) $value ) ) {
			return $user;
		}
		if ( 'email' === $field && strtolower( $user->user_email ) === strtolower( (string) $value ) ) {
			return $user;
		}
	}
	return false;
}

function get_current_user_id(): int {
	return WpTestEnv::$current_user_id;
}

function is_user_logged_in(): bool {
	return get_current_user_id() > 0;
}

function wp_get_current_user(): WP_User {
	if ( isset( WpTestEnv::$users[ WpTestEnv::$current_user_id ] ) ) {
		return WpTestEnv::$users[ WpTestEnv::$current_user_id ];
	}
	return new WP_User();
}

function wp_set_current_user( int $id ): WP_User {
	WpTestEnv::$current_user_id = $id;
	return wp_get_current_user();
}

function user_can( WP_User|int $user, string $capability, mixed ...$args ): bool {
	$u = $user instanceof WP_User ? $user : get_userdata( (int) $user );
	return $u instanceof WP_User && $u->has_cap( $capability, ...$args );
}

function current_user_can( string $capability, mixed ...$args ): bool {
	$u = wp_get_current_user();
	return $u->ID > 0 && $u->has_cap( $capability, ...$args );
}

function get_avatar_url( mixed $id_or_email, ?array $args = null ): string {
	$size = is_array( $args ) && isset( $args['size'] ) ? (int) $args['size'] : 96;
	$data = array(
		'size'         => $size,
		'url'          => 'https://secure.gravatar.com/avatar/' . md5( (string) ( $id_or_email instanceof WP_User ? $id_or_email->ID : ( is_scalar( $id_or_email ) ? $id_or_email : '' ) ) ) . '?s=' . $size,
		'found_avatar' => false,
	);
	$data = apply_filters( 'pre_get_avatar_data', $data, $id_or_email );
	return isset( $data['url'] ) && is_string( $data['url'] ) ? $data['url'] : '';
}

function get_user_meta( int $user_id, string $key = '', bool $single = false ): mixed {
	$meta = WpTestEnv::$user_meta[ $user_id ] ?? array();
	if ( '' === $key ) {
		return $meta;
	}
	if ( ! array_key_exists( $key, $meta ) ) {
		return $single ? '' : array();
	}
	return $single ? $meta[ $key ] : array( $meta[ $key ] );
}

function update_user_meta( int $user_id, string $key, mixed $value ): bool {
	if ( ! isset( WpTestEnv::$user_meta[ $user_id ] ) ) {
		WpTestEnv::$user_meta[ $user_id ] = array();
	}
	WpTestEnv::$user_meta[ $user_id ][ $key ] = $value;
	return true;
}

function delete_user_meta( int $user_id, string $key ): bool {
	unset( WpTestEnv::$user_meta[ $user_id ][ $key ] );
	return true;
}

function wp_get_attachment_image_url( int $attachment_id, string|array $size = 'thumbnail' ): string|false {
	return WpTestEnv::$attachments[ $attachment_id ] ?? false;
}

function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

function esc_url_raw( string $url ): string {
	return trim( $url );
}

/* ========================= Posts & Post Meta ========================== */

function register_post_type( string $post_type, array $args = array() ): array {
	WpTestEnv::$registered_post_types[ $post_type ] = $args;
	return $args;
}

function get_post( WP_Post|int|string|null $post = null ): ?WP_Post {
	if ( $post instanceof WP_Post ) {
		return $post;
	}
	$id = (int) $post;
	return WpTestEnv::$posts[ $id ] ?? null;
}

function get_post_type( WP_Post|int|null $post = null ): string|false {
	$p = get_post( $post );
	return $p ? $p->post_type : false;
}

function wp_insert_post( array $postarr, bool $wp_error = false ): int|WP_Error {
	$post = WpTestEnv::create_post( $postarr );
	return $post->ID;
}

function wp_update_post( array|object $postarr = array(), bool $wp_error = false ): int|WP_Error {
	$arr = is_object( $postarr ) ? get_object_vars( $postarr ) : $postarr;
	$id  = isset( $arr['ID'] ) ? (int) $arr['ID'] : 0;
	if ( $id <= 0 || ! isset( WpTestEnv::$posts[ $id ] ) ) {
		return $wp_error ? new WP_Error( 'invalid_post', 'Invalid post ID.' ) : 0;
	}
	$post = WpTestEnv::$posts[ $id ];
	foreach ( array( 'post_title', 'post_excerpt', 'post_content', 'post_status', 'post_name', 'post_password' ) as $field ) {
		if ( array_key_exists( $field, $arr ) ) {
			$post->$field = (string) $arr[ $field ];
		}
	}
	if ( array_key_exists( 'post_author', $arr ) ) {
		$post->post_author = (string) $arr['post_author'];
	}
	$post->post_modified = gmdate( 'Y-m-d H:i:s' );
	return $post->ID;
}

function wp_delete_post( int $post_id, bool $force_delete = false ): WP_Post|false|null {
	if ( ! isset( WpTestEnv::$posts[ $post_id ] ) ) {
		return false;
	}
	$post = WpTestEnv::$posts[ $post_id ];
	do_action( 'before_delete_post', $post_id, $post );
	unset( WpTestEnv::$posts[ $post_id ], WpTestEnv::$post_meta[ $post_id ] );
	return $post;
}

function wp_trash_post( int $post_id = 0 ): WP_Post|false|null {
	if ( ! isset( WpTestEnv::$posts[ $post_id ] ) ) {
		return false;
	}
	$post = WpTestEnv::$posts[ $post_id ];
	if ( 'trash' === $post->post_status ) {
		return false;
	}
	update_post_meta( $post_id, '_wp_trash_meta_status', $post->post_status );
	update_post_meta( $post_id, '_wp_trash_meta_time', time() );
	$post->post_status = 'trash';
	return $post;
}

function wp_untrash_post( int $post_id = 0 ): WP_Post|false|null {
	if ( ! isset( WpTestEnv::$posts[ $post_id ] ) ) {
		return false;
	}
	$post = WpTestEnv::$posts[ $post_id ];
	if ( 'trash' !== $post->post_status ) {
		return false;
	}
	$previous_status   = (string) get_post_meta( $post_id, '_wp_trash_meta_status', true );
	$new_status        = ( 'attachment' === $post->post_type ) ? 'inherit' : 'draft';
	$new_status        = (string) apply_filters( 'wp_untrash_post_status', $new_status, $post_id, $previous_status );
	$post->post_status = $new_status;
	delete_post_meta( $post_id, '_wp_trash_meta_status' );
	delete_post_meta( $post_id, '_wp_trash_meta_time' );
	return $post;
}

function get_post_meta( int $post_id, string $key = '', bool $single = false ): mixed {
	$all = WpTestEnv::$post_meta[ $post_id ] ?? array();
	if ( '' === $key ) {
		return $all;
	}
	$vals = $all[ $key ] ?? array();
	if ( $single ) {
		return $vals[0] ?? '';
	}
	return $vals;
}

function update_post_meta( int $post_id, string $meta_key, mixed $meta_value, mixed $prev_value = '' ): int|bool {
	WpTestEnv::$post_meta[ $post_id ][ $meta_key ] = array( $meta_value );
	return true;
}

function delete_post_meta( int $post_id, string $meta_key, mixed $meta_value = '' ): bool {
	unset( WpTestEnv::$post_meta[ $post_id ][ $meta_key ] );
	return true;
}

function wp_is_post_autosave( WP_Post|int $post ): int|false {
	return false;
}

function wp_is_post_revision( WP_Post|int $post ): int|false {
	return false;
}

function get_delete_post_link( int $id = 0 ): string {
	return admin_url( 'post.php?post=' . $id . '&action=trash' );
}

/* ======================= Filesystem & Uploads ========================= */

/** @return array{basedir:string,baseurl:string,path:string,url:string,subdir:string,error:bool} */
function wp_upload_dir( ?string $time = null, bool $create_dir = true, bool $refresh_cache = false ): array {
	$basedir = WpTestEnv::upload_basedir();
	return array(
		'path'    => $basedir,
		'url'     => rtrim( WpTestEnv::$home_url, '/' ) . '/wp-content/uploads',
		'subdir'  => '',
		'basedir' => $basedir,
		'baseurl' => rtrim( WpTestEnv::$home_url, '/' ) . '/wp-content/uploads',
		'error'   => false,
	);
}

function wp_normalize_path( string $path ): string {
	$path = str_replace( '\\', '/', $path );
	$path = (string) preg_replace( '|(?<=.)/+|', '/', $path );
	return $path;
}

function trailingslashit( string $value ): string {
	return untrailingslashit( $value ) . '/';
}

function untrailingslashit( string $value ): string {
	return rtrim( $value, '/\\' );
}

function wp_mkdir_p( string $target ): bool {
	if ( is_dir( $target ) ) {
		return true;
	}
	return @mkdir( $target, 0777, true );
}

function wp_is_writable( string $path ): bool {
	return is_writable( $path );
}

function wp_max_upload_size(): int {
	return WpTestEnv::$max_upload_size;
}

function size_format( int|float $bytes, int $decimals = 0 ): string {
	$bytes = (float) $bytes;
	if ( $bytes >= GB_IN_BYTES ) {
		return number_format( $bytes / GB_IN_BYTES, $decimals ) . ' GB';
	}
	if ( $bytes >= MB_IN_BYTES ) {
		return number_format( $bytes / MB_IN_BYTES, $decimals ) . ' MB';
	}
	if ( $bytes >= KB_IN_BYTES ) {
		return number_format( $bytes / KB_IN_BYTES, $decimals ) . ' KB';
	}
	return (int) $bytes . ' B';
}

/** @return array<string, string> */
function wp_get_mime_types(): array {
	return array(
		'jpg|jpeg|jpe' => 'image/jpeg',
		'gif'          => 'image/gif',
		'png'          => 'image/png',
		'webp'         => 'image/webp',
		'avif'         => 'image/avif',
		'svg'          => 'image/svg+xml',
		'ico'          => 'image/x-icon',
		'css'          => 'text/css',
		'htm|html'     => 'text/html',
		'js|mjs'       => 'application/javascript',
		'json'         => 'application/json',
		'txt'          => 'text/plain',
		'pdf'          => 'application/pdf',
		'zip'          => 'application/zip',
		'woff'         => 'font/woff',
		'woff2'        => 'font/woff2',
		'mp3'          => 'audio/mpeg',
		'mp4'          => 'video/mp4',
		'webm'         => 'video/webm',
		'wasm'         => 'application/wasm',
	);
}

function sanitize_file_name( string $filename ): string {
	$filename = preg_replace( '/[^\w.\-]/u', '-', $filename );
	return trim( (string) $filename, '.-' );
}

/* ================ URLs, Security, Sanitization, HTML ================== */

function home_url( string $path = '', ?string $scheme = null ): string {
	$base = rtrim( WpTestEnv::$home_url, '/' );
	if ( null !== $scheme ) {
		$base = (string) preg_replace( '#^https?://#', $scheme . '://', $base );
	}
	if ( '' === $path ) {
		return $base;
	}
	return $base . '/' . ltrim( $path, '/' );
}

function admin_url( string $path = '', string $scheme = 'admin' ): string {
	return rtrim( WpTestEnv::$home_url, '/' ) . '/wp-admin/' . ltrim( $path, '/' );
}

function get_bloginfo( string $show = '' ): string {
	if ( 'name' === $show ) {
		return WpTestEnv::$blog_name;
	}
	if ( 'description' === $show ) {
		return WpTestEnv::$blog_description;
	}
	return '';
}

function wp_parse_url( string $url, int $component = -1 ): mixed {
	return parse_url( $url, $component );
}

/**
 * @param array<string, mixed>|string $args
 * @param array<string, mixed>        $defaults
 * @return array<string, mixed>
 */
function wp_parse_args( array|string $args, array $defaults = array() ): array {
	if ( is_string( $args ) ) {
		$parsed = array();
		parse_str( $args, $parsed );
		$args = $parsed;
	}
	return array_merge( $defaults, $args );
}

function add_query_arg( mixed ...$args ): string {
	if ( is_array( $args[0] ) ) {
		$params = $args[0];
		$url    = isset( $args[1] ) ? (string) $args[1] : '';
	} else {
		$params = array( (string) $args[0] => $args[1] ?? '' );
		$url    = isset( $args[2] ) ? (string) $args[2] : '';
	}
	$frag = '';
	if ( str_contains( $url, '#' ) ) {
		list( $url, $frag ) = explode( '#', $url, 2 );
		$frag               = '#' . $frag;
	}
	$base = $url;
	$qs   = array();
	if ( str_contains( $url, '?' ) ) {
		list( $base, $query ) = explode( '?', $url, 2 );
		parse_str( $query, $qs );
	}
	foreach ( $params as $k => $v ) {
		if ( false === $v ) {
			unset( $qs[ $k ] );
		} else {
			$qs[ $k ] = $v;
		}
	}
	$query_str = http_build_query( $qs );
	return $base . ( '' !== $query_str ? '?' . $query_str : '' ) . $frag;
}

function wp_salt( string $scheme = 'auth' ): string {
	return WpTestEnv::$salts[ $scheme ] ?? 'test-default-salt-0123456789abcdef';
}

function wp_generate_password( int $length = 12, bool $special_chars = true, bool $extra_special_chars = false ): string {
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	if ( $special_chars ) {
		$chars .= '!@#$%^&*()';
	}
	$out = '';
	$max = strlen( $chars ) - 1;
	for ( $i = 0; $i < $length; $i++ ) {
		$out .= $chars[ random_int( 0, $max ) ];
	}
	return $out;
}

function wp_create_nonce( int|string $action = -1 ): string {
	return substr( hash_hmac( 'sha256', (string) $action . '|' . get_current_user_id(), wp_salt( 'nonce' ) ), 0, 10 );
}

function wp_verify_nonce( string $nonce, int|string $action = -1 ): int|false {
	return hash_equals( wp_create_nonce( $action ), $nonce ) ? 1 : false;
}

function wp_nonce_field( int|string $action = -1, string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
	$html = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
	if ( $display ) {
		echo $html;
	}
	return $html;
}

function wp_nonce_url( string $actionurl, int|string $action = -1, string $name = '_wpnonce' ): string {
	return add_query_arg( $name, wp_create_nonce( $action ), $actionurl );
}

function check_admin_referer( int|string $action = -1, string $query_arg = '_wpnonce' ): int|false {
	$nonce = isset( $_REQUEST[ $query_arg ] ) ? (string) $_REQUEST[ $query_arg ] : '';
	if ( ! wp_verify_nonce( $nonce, $action ) ) {
		wp_die( 'Invalid nonce', 403 );
	}
	return 1;
}

function wp_unslash( mixed $value ): mixed {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function wp_check_invalid_utf8( string $text, bool $strip = false ): string {
	if ( '' === $text ) {
		return '';
	}
	if ( 1 === @preg_match( '/^./us', $text ) ) {
		return $text;
	}
	if ( $strip && function_exists( 'iconv' ) ) {
		$clean = @iconv( 'utf-8', 'utf-8//IGNORE', $text );
		return false !== $clean ? $clean : '';
	}
	return '';
}

function remove_accents( string $text ): string {
	if ( function_exists( 'iconv' ) ) {
		$converted = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $text );
		if ( false !== $converted ) {
			return $converted;
		}
	}
	return $text;
}

function sanitize_text_field( string $str ): string {
	$str = strip_tags( $str );
	$str = (string) preg_replace( '/[\r\n\t ]+/', ' ', $str );
	return trim( $str );
}

function sanitize_textarea_field( string $str ): string {
	return trim( strip_tags( $str ) );
}

function sanitize_key( string $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

function absint( mixed $maybeint ): int {
	return abs( (int) $maybeint );
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function esc_url( string $url ): string {
	return htmlspecialchars( $url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function esc_textarea( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function checked( mixed $checked, mixed $current = true, bool $display = true ): string {
	$res = (string) $checked === (string) $current ? ' checked="checked"' : '';
	if ( $display ) {
		echo $res;
	}
	return $res;
}

function selected( mixed $selected, mixed $current = true, bool $display = true ): string {
	$res = (string) $selected === (string) $current ? ' selected="selected"' : '';
	if ( $display ) {
		echo $res;
	}
	return $res;
}

function disabled( mixed $disabled, mixed $current = true, bool $display = true ): string {
	$res = (string) $disabled === (string) $current ? ' disabled="disabled"' : '';
	if ( $display ) {
		echo $res;
	}
	return $res;
}

/* ================== Conditionals, HTTP & Date/Time ==================== */

function is_admin(): bool {
	return WpTestEnv::$is_admin;
}

function is_404(): bool {
	return WpTestEnv::$is_404;
}

function wp_doing_cron(): bool {
	return WpTestEnv::$doing_cron;
}

function wp_doing_ajax(): bool {
	return WpTestEnv::$doing_ajax;
}

function is_wp_error( mixed $thing ): bool {
	return $thing instanceof WP_Error;
}

function status_header( int $code, string $description = '' ): void {
	if ( ! headers_sent() ) {
		http_response_code( $code );
	}
}

function nocache_headers(): void {}

function wp_redirect( string $location, int $status = 302 ): bool {
	if ( ! headers_sent() ) {
		http_response_code( $status );
		header( 'Location: ' . $location );
	}
	return true;
}

function wp_die( string $message = '', string|int $title = '', array|int $args = array() ): never {
	$code = is_int( $title ) ? $title : ( is_int( $args ) ? $args : 500 );
	throw new RuntimeException( $message, $code );
}

function mysql2date( string $format, string $date, bool $translate = true ): string|int|false {
	if ( '' === $date ) {
		return false;
	}
	$ts = strtotime( $date );
	return false === $ts ? false : gmdate( $format, $ts );
}

function wp_date( string $format, ?int $timestamp = null, ?DateTimeZone $timezone = null ): string {
	return gmdate( $format, $timestamp ?? time() );
}

/* ============================= REST API =============================== */

/**
 * @param array<string, mixed> $args
 */
function register_rest_route( string $route_namespace, string $route, array $args = array(), bool $override = false ): bool {
	$full = '/' . trim( $route_namespace, '/' ) . '/' . ltrim( $route, '/' );
	$defs = isset( $args['callback'] ) ? array( $args ) : array_values( $args );
	if ( $override || ! isset( WpTestEnv::$rest_routes[ $full ] ) ) {
		WpTestEnv::$rest_routes[ $full ] = $defs;
	} else {
		WpTestEnv::$rest_routes[ $full ] = array_merge( WpTestEnv::$rest_routes[ $full ], $defs );
	}
	return true;
}

function rest_ensure_response( mixed $response ): WP_REST_Response|WP_Error {
	if ( $response instanceof WP_Error || $response instanceof WP_REST_Response ) {
		return $response;
	}
	return new WP_REST_Response( $response );
}

function username_exists( string $username ): int|false {
	foreach ( WpTestEnv::$users as $u ) {
		if ( strtolower( $u->user_login ) === strtolower( $username ) ) {
			return $u->ID;
		}
	}
	return false;
}

function email_exists( string $email ): int|false {
	foreach ( WpTestEnv::$users as $u ) {
		if ( isset( $u->user_email ) && strtolower( (string) $u->user_email ) === strtolower( $email ) ) {
			return $u->ID;
		}
	}
	return false;
}

/**
 * @param array<string, mixed> $userdata
 */
function wp_insert_user( array $userdata ): int|WP_Error {
	$login = (string) ( $userdata['user_login'] ?? '' );
	if ( '' === $login ) {
		return new WP_Error( 'empty_user_login', 'Empty user login.' );
	}
	$id                    = empty( WpTestEnv::$users ) ? 1 : ( max( array_keys( WpTestEnv::$users ) ) + 1 );
	$role                  = (string) ( $userdata['role'] ?? 'subscriber' );
	$caps                  = 'author' === $role
		? array( 'edit_ai_static_sites' => true, 'publish_ai_static_sites' => true, 'delete_ai_static_sites' => true )
		: array();
	$u                     = new WP_User( $id, $login, (string) ( $userdata['user_nicename'] ?? $login ), $caps );
	$u->display_name       = (string) ( $userdata['display_name'] ?? $login );
	$u->user_email         = (string) ( $userdata['user_email'] ?? '' );
	$u->roles              = array( $role );
	WpTestEnv::$users[$id] = $u;
	return $id;
}
