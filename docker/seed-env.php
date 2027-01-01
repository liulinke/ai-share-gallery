<?php
/**
 * Reset the local Docker WordPress environment to a deterministic preset:
 *
 *   - seeded (default):
 *       * admin / admin (administrator)
 *       * tester_0..tester_9 (password = username, role = author)
 *         each with (i + 1) published blog posts (post) AND (i + 1) static sites (ai_static_site,
 *         mix of publish/private, real HTML pages deployed via AISS_Publisher::create()).
 *       * new_tester_0..new_tester_2 (password = username, role = author, 0 posts & 0 static sites)
 *
 *   - empty:
 *       * admin / admin (administrator) only, 0 other users, 0 posts, 0 static sites.
 *
 * Usage (via WP-CLI inside the wpcli container):
 *   AISS_ENV_MODE=seeded wp eval-file /usr/local/bin/seed-env.php
 *   AISS_ENV_MODE=empty  wp eval-file /usr/local/bin/seed-env.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "This script must be run through WP-CLI (wp eval-file).\n" );
	exit( 1 );
}

$mode = getenv( 'AISS_ENV_MODE' );
if ( ( false === $mode || '' === $mode ) && isset( $args ) && is_array( $args ) && ! empty( $args[0] ) ) {
	$mode = (string) $args[0];
}
if ( false === $mode || '' === $mode ) {
	$mode = 'seeded';
}
$mode = strtolower( trim( $mode ) );

if ( ! in_array( $mode, array( 'seeded', 'empty' ), true ) ) {
	fwrite( STDERR, "[seed-env] Invalid mode '{$mode}'. Expected 'seeded' or 'empty'.\n" );
	exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/user.php';

echo "[seed-env] Resetting environment to mode: {$mode}\n";

// 1. Ensure admin account exists with admin / admin credentials.
$admin = get_user_by( 'login', 'admin' );
if ( ! $admin ) {
	$admin_id = wp_insert_user(
		array(
			'user_login'   => 'admin',
			'user_pass'    => 'admin',
			'user_email'   => 'admin@example.com',
			'display_name' => 'Admin',
			'role'         => 'administrator',
		)
	);
	if ( is_wp_error( $admin_id ) ) {
		fwrite( STDERR, '[seed-env] Failed to create admin: ' . $admin_id->get_error_message() . "\n" );
		exit( 1 );
	}
	$admin = get_user_by( 'id', $admin_id );
} else {
	wp_update_user(
		array(
			'ID'         => $admin->ID,
			'user_pass'  => 'admin',
			'user_email' => $admin->user_email ? $admin->user_email : 'admin@example.com',
		)
	);
	$admin->set_role( 'administrator' );
}
wp_set_current_user( $admin->ID );

// Ensure plugin CPT & role capabilities are synced.
if ( class_exists( 'AISS_Post_Type' ) ) {
	AISS_Post_Type::sync_role_caps();
}

// 2. Delete all static sites and blog posts (any status, including trash).
foreach ( array( 'ai_static_site', 'post' ) as $post_type ) {
	$ids = get_posts(
		array(
			'post_type'      => $post_type,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $ids as $post_id ) {
		wp_delete_post( (int) $post_id, true );
	}
}

// 3. Clean up any stray static site directories on disk.
if ( class_exists( 'AISS_Storage' ) ) {
	AISS_Storage::ensure_base_dir();
	$base = AISS_Storage::base_dir();
	if ( is_dir( $base ) ) {
		$entries = scandir( $base );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( in_array( $entry, array( '.', '..', '.htaccess', 'index.php', '.tmp' ), true ) ) {
					continue;
				}
				AISS_Storage::rrmdir( $base . '/' . $entry );
			}
		}
	}
}

// 4. Delete all non-admin users.
$users = get_users( array( 'fields' => array( 'ID', 'user_login' ) ) );
foreach ( $users as $u ) {
	if ( 'admin' === $u->user_login ) {
		continue;
	}
	wp_delete_user( (int) $u->ID );
}

if ( 'empty' === $mode ) {
	echo "[seed-env] Done! Mode: empty (users=1 [admin/admin], posts=0, static_sites=0)\n";
	return;
}

// 5. Seeded mode: 10 testers (1..10 posts + 1..10 static sites each) + 3 empty new testers.
if ( ! class_exists( 'AISS_Publisher' ) ) {
	fwrite( STDERR, "[seed-env] AISS_Publisher is not loaded. Is ai-static-sites plugin active?\n" );
	exit( 1 );
}

$tmp_dir = sys_get_temp_dir() . '/aiss-seed-' . getmypid();
wp_mkdir_p( $tmp_dir );

$created_posts = 0;
$created_sites = 0;

for ( $i = 0; $i < 10; $i++ ) {
	$login   = "tester_{$i}";
	$user_id = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_pass'    => $login,
			'user_email'   => "{$login}@example.com",
			'display_name' => "Tester {$i}",
			'role'         => 'author',
		)
	);
	if ( is_wp_error( $user_id ) ) {
		fwrite( STDERR, "[seed-env] Failed to create {$login}: " . $user_id->get_error_message() . "\n" );
		exit( 1 );
	}

	wp_set_current_user( $user_id );
	$count = $i + 1; // 1..10 items per tester.

	for ( $n = 1; $n <= $count; $n++ ) {
		// Normal WordPress blog post.
		$post_id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_author'  => $user_id,
				'post_status'  => 'publish',
				'post_title'   => "Tester {$i} 文章 #{$n}",
				'post_content' => "<p>这是测试用户 <strong>{$login}</strong> 发布的第 {$n} 篇普通文章（共 {$count} 篇）。</p>",
				'post_excerpt' => "{$login} 的第 {$n} 篇测试文章。",
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			fwrite( STDERR, "[seed-env] Failed to create post for {$login}: " . $post_id->get_error_message() . "\n" );
			exit( 1 );
		}
		++$created_posts;

		// Static site (mix of publish & private; odd numbers are publish so every tester has >= 1 public site).
		$visibility       = ( 1 === $n % 2 ) ? 'publish' : 'private';
		$visibility_label = ( 'publish' === $visibility ) ? '公开' : '私有';
		$slug             = "site-{$n}";
		$title            = "Tester {$i} 静态站点 #{$n}";
		$excerpt          = "{$login} 的第 {$n} 个测试静态站点（{$visibility_label}，共 {$count} 个）。";
		$html_path        = $tmp_dir . "/{$login}-{$slug}.html";

		$html = sprintf(
			'<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>%s</title><style>body{font-family:system-ui,-apple-system,sans-serif;max-width:680px;margin:4rem auto;padding:0 1.5rem;line-height:1.6;color:#1e293b}h1{margin-bottom:.5rem}.badge{display:inline-block;padding:.15rem .5rem;border-radius:4px;font-size:.85rem;background:%s;color:%s}</style></head><body><h1>%s</h1><p><span class="badge">%s</span> 创作者：<code>%s</code></p><p>这是本地测试环境的第 <strong>%d / %d</strong> 个预置静态站点（slug: <code>%s</code>）。</p><p><a href="../">返回个人公开页</a></p></body></html>',
			esc_html( $title ),
			( 'publish' === $visibility ) ? '#dcfce7' : '#fef3c7',
			( 'publish' === $visibility ) ? '#166534' : '#92400e',
			esc_html( $title ),
			esc_html( $visibility_label ),
			esc_html( $login ),
			$n,
			$count,
			esc_html( $slug )
		);
		file_put_contents( $html_path, $html );

		$result = AISS_Publisher::create(
			$user_id,
			array(
				'title'      => $title,
				'excerpt'    => $excerpt,
				'slug'       => $slug,
				'visibility' => $visibility,
				'package'    => array(
					'name'     => 'index.html',
					'tmp_name' => $html_path,
					'error'    => UPLOAD_ERR_OK,
					'size'     => filesize( $html_path ),
				),
			),
			array(
				'on_conflict'           => 'error',
				'require_package'       => true,
				'require_uploaded_file' => false,
			)
		);
		@unlink( $html_path );

		if ( is_wp_error( $result ) ) {
			fwrite( STDERR, "[seed-env] Failed to create static site for {$login} ({$slug}): " . $result->get_error_message() . "\n" );
			exit( 1 );
		}
		++$created_sites;
	}
}

@rmdir( $tmp_dir );

// Create 3 new empty testers (0 posts, 0 static sites).
for ( $i = 0; $i < 3; $i++ ) {
	$login   = "new_tester_{$i}";
	$user_id = wp_insert_user(
		array(
			'user_login'   => $login,
			'user_pass'    => $login,
			'user_email'   => "{$login}@example.com",
			'display_name' => "New Tester {$i}",
			'role'         => 'author',
		)
	);
	if ( is_wp_error( $user_id ) ) {
		fwrite( STDERR, "[seed-env] Failed to create {$login}: " . $user_id->get_error_message() . "\n" );
		exit( 1 );
	}
}

wp_set_current_user( $admin->ID );

echo "[seed-env] Done! Mode: seeded (users=14 [admin + 10 testers + 3 new_testers], posts={$created_posts}, static_sites={$created_sites})\n";
