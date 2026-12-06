<?php
/**
 * Removes the plugin's settings when it is deleted.
 *
 * The record of tag changes kept on each post (_tdkmt_tag_fix), the text
 * kept to undo the paragraph changes (_tdkmt_body_before) and open previews
 * are removed too, on every site of a network. The tags and the post content
 * are left as they are.
 *
 * @package Tedasuke_Import_Fixes_For_Movable_Type
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes this plugin's data from the current site.
 */
function tdkmt_uninstall_site() {
	global $wpdb;
	delete_option( 'tdkmt_settings' );
	delete_option( 'tdkmt_redirect_stats' );
	delete_metadata( 'post', 0, '_tdkmt_tag_fix', '', true );
	delete_metadata( 'post', 0, '_tdkmt_body_before', '', true );
	delete_metadata( 'post', 0, '_tdkmt_body_after', '', true );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing this plugin's open previews (one meta key per user) when it is deleted.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_tdkmt_body_pending_' ) . '%' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removing this plugin's previews (one transient per user) when it is deleted.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_tdkmt\\_plan\\_%' OR option_name LIKE '\\_transient\\_timeout\\_tdkmt\\_plan\\_%'" );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $tdkmt_site_id ) {
		switch_to_blog( $tdkmt_site_id );
		tdkmt_uninstall_site();
		restore_current_blog();
	}
} else {
	tdkmt_uninstall_site();
}
