<?php
/**
 * Plugin Name:       AI Static Sites
 * Description:       Upload, manage and share AI-generated static web pages (single HTML or ZIP). Sites are served from an isolated preview subdomain.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            liulinke
 * License:           GPL-2.0-or-later
 * Text Domain:       ai-static-sites
 */

defined( 'ABSPATH' ) || exit;

define( 'AISS_VERSION', '1.0.0' );
define( 'AISS_FILE', __FILE__ );
define( 'AISS_DIR', plugin_dir_path( __FILE__ ) );
define( 'AISS_URL', plugin_dir_url( __FILE__ ) );
define( 'AISS_POST_TYPE', 'ai_static_site' );

require_once AISS_DIR . 'includes/class-aiss-settings.php';
require_once AISS_DIR . 'includes/class-aiss-storage.php';
require_once AISS_DIR . 'includes/class-aiss-post-type.php';
require_once AISS_DIR . 'includes/class-aiss-uploader.php';
require_once AISS_DIR . 'includes/class-aiss-publisher.php';
require_once AISS_DIR . 'includes/class-aiss-token.php';
require_once AISS_DIR . 'includes/class-aiss-home.php';
require_once AISS_DIR . 'includes/class-aiss-profile.php';
require_once AISS_DIR . 'includes/class-aiss-branding.php';
require_once AISS_DIR . 'includes/class-aiss-governance.php';
require_once AISS_DIR . 'includes/class-aiss-feedback.php';
require_once AISS_DIR . 'includes/class-aiss-router.php';
require_once AISS_DIR . 'includes/class-aiss-admin.php';
require_once AISS_DIR . 'includes/class-aiss-rest.php';

AISS_Post_Type::init();
AISS_Router::init();
AISS_Home::init();
AISS_Branding::init();
AISS_Governance::init();
AISS_Feedback::init();
AISS_REST::init();
if ( is_admin() ) {
	AISS_Settings::init();
	AISS_Admin::init();
	AISS_Home::init_admin();
	AISS_Profile::init_admin();
	AISS_Governance::init_admin();
	AISS_Feedback::init_admin();
}

register_activation_hook( __FILE__, 'aiss_activate' );
register_deactivation_hook( __FILE__, 'aiss_deactivate' );

function aiss_activate() {
	AISS_Post_Type::register();
	AISS_Post_Type::sync_role_caps();
	AISS_Storage::ensure_base_dir();
	flush_rewrite_rules();
}

function aiss_deactivate() {
	flush_rewrite_rules();
}
