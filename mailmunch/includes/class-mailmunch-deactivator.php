<?php

/**
 * Fired during plugin deactivation
 *
 * @link       http://www.mailmunch.com
 * @since      2.0.0
 *
 * @package    Mailmunch
 * @subpackage Mailmunch/includes
 */

/**
 * Fired during plugin deactivation.
 *
 * This class defines all code necessary to run during the plugin's deactivation.
 *
 * @since      2.0.0
 * @package    Mailmunch
 * @subpackage Mailmunch/includes
 * @author     MailMunch <info@mailmunch.com>
 */
class Mailmunch_Deactivator {

	/**
	 * Short Description. (use period)
	 *
	 * Long Description.
	 *
	 * @since    2.0.0
	 */
	public static function deactivate() {
    update_option( MAILMUNCH_PREFIX . '_activation_redirect', 'true' );
    require_once plugin_dir_path( __FILE__ ) . 'class-mailmunch-activator.php';
    Mailmunch_Activator::set_webhook_status( 'active', 'paused' );
	}

}
