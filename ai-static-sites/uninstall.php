<?php
/**
 * Uninstall: remove options and capabilities. Site posts and files are kept on purpose
 * (delete the sites in wp-admin first if you want their files removed).
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'aiss_settings' );

$aiss_caps = array(
	'edit_ai_static_sites', 'edit_published_ai_static_sites', 'edit_private_ai_static_sites',
	'publish_ai_static_sites', 'delete_ai_static_sites', 'delete_published_ai_static_sites',
	'delete_private_ai_static_sites', 'edit_others_ai_static_sites', 'delete_others_ai_static_sites',
	'read_private_ai_static_sites',
);
foreach ( wp_roles()->role_objects as $aiss_role ) {
	foreach ( $aiss_caps as $aiss_cap ) {
		$aiss_role->remove_cap( $aiss_cap );
	}
}
