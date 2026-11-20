<?php

/**
 * Fired during plugin activation
 *
 * @link       http://www.mailmunch.com
 * @since      2.0.0
 *
 * @package    Mailmunch
 * @subpackage Mailmunch/includes
 */

/**
 * Fired during plugin activation.
 *
 * This class defines all code necessary to run during the plugin's activation.
 *
 * @since      2.0.0
 * @package    Mailmunch
 * @subpackage Mailmunch/includes
 * @author     MailMunch <info@mailmunch.com>
 */
class Mailmunch_Activator {

	/**
	 * Short Description. (use period)
	 *
	 * Long Description.
	 *
	 * @since    2.0.0
	 */
	public static function activate() {
    update_option( MAILMUNCH_PREFIX . '_activation_redirect', 'true' );
    self::set_webhook_status( 'paused', 'active' );
    if ( class_exists( 'Mailmunch_Updater' ) ) {
      Mailmunch_Updater::enable_auto_updates();
    }
	}

	/**
	 * Move this plugin's WooCommerce webhooks between statuses. Deactivating pauses them so
	 * store data stops flowing while the plugin is off; webhooks WooCommerce disabled are left alone.
	 *
	 * @param    string    $from    Only webhooks in this status change.
	 * @param    string    $to      The status to set.
	 */
	public static function set_webhook_status( $from, $to ) {
    if ( ! function_exists( 'wc_get_webhook' ) ) {
      return;
    }
    foreach ( (array) get_option( MAILMUNCH_PREFIX . '_woo_webhook_ids', array() ) as $id ) {
      $webhook = wc_get_webhook( absint( $id ) );
      if ( $webhook && $webhook->get_status() === $from ) {
        $webhook->set_status( $to );
        $webhook->save();
      }
    }
	}

}
