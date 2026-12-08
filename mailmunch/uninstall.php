<?php

/**
 * Fired when the plugin is uninstalled.
 *
 * When populating this file, consider the following flow
 * of control:
 *
 * - This method should be static
 * - Check if the $_REQUEST content actually is the plugin name
 * - Run an admin referrer check to make sure it goes through authentication
 * - Verify the output of $_GET makes sense
 * - Repeat with other user roles. Best directly by using the links/query string parameters.
 * - Repeat things for multisite. Once for a single site in the network, once sitewide.
 *
 * This file may be updated more in future version of the Boilerplate; however, this is the
 * general skeleton and outline for how the file should work.
 *
 * For more information, see the following discussion:
 * https://github.com/tommcfarlin/WordPress-Plugin-Boilerplate/pull/123#issuecomment-28541913
 *
 * @link       http://www.mailmunch.com
 * @since      2.0.0
 *
 * @package    Mailmunch
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Filled in at build time. Not read from brand-config.php: if another brand is active its
// constants are already loaded, and uninstalling this one would wipe the other's data.
$prefix = 'mailmunch_';

// Webhooks outlive the plugin and would keep sending customer data, so remove them first.
global $wpdb;
foreach ( (array) get_option( $prefix . 'woo_webhook_ids', array() ) as $webhook_id ) {
    $webhook_id = absint( $webhook_id );
    $webhook = function_exists( 'wc_get_webhook' ) ? wc_get_webhook( $webhook_id ) : null;
    if ( $webhook ) {
        $webhook->delete( true );
    } elseif ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'wc_webhooks' ) ) ) {
        // WooCommerce is inactive, or it already lost track of this webhook.
        $wpdb->delete( $wpdb->prefix . 'wc_webhooks', array( 'webhook_id' => $webhook_id ) );
    }
}

delete_option( $prefix . 'user_token' );
delete_option( $prefix . 'site_id' );
delete_option( $prefix . 'activation_redirect' );
delete_option( $prefix . 'activation_date' );
delete_option( $prefix . 'dismiss_review_notice' );
delete_option( $prefix . 'woo_consent_placement' );
delete_option( $prefix . 'woo_consent_show_on_registration' );
delete_option( $prefix . 'woo_consent_default_checked' );
delete_option( $prefix . 'woo_consent_label' );
delete_option( $prefix . 'woo_sync_token' );
delete_option( $prefix . 'woo_webhook_ids' );
delete_site_option( $prefix . 'auto_updates_seeded' );

delete_metadata( 'user', 0, '_' . $prefix . 'marketing_consent', '', true );
// The block checkout's copy of the same answer, saved by WooCommerce under the checkout field's ID.
delete_metadata( 'user', 0, '_wc_other/mailmunch/marketing-consent', '', true );
