<?php

/**
 * The admin-specific functionality of the plugin.
 *
 * @link       http://www.mailmunch.com
 * @since      2.0.0
 *
 * @package    Mailmunch
 * @subpackage Mailmunch/admin
 */

/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    Mailmunch
 * @subpackage Mailmunch/admin
 * @author     MailMunch <info@mailmunch.com>
 */
class Mailmunch_Admin {

	/**
	 * The ID of this plugin.
	 *
	 * @since    2.0.0
	 * @access   private
	 * @var      string    $plugin_name    The ID of this plugin.
	 */
	private $plugin_name;

	/**
	 * The ID of this plugin's 3rd party integration.
	 *
	 * @since    2.0.0
	 * @access   private
	 * @var      string    $integration_name    The ID of this plugin's 3rd party integration.
	 */
	private $integration_name;	

	/**
	 * The version of this plugin.
	 *
	 * @since    2.0.0
	 * @access   private
	 * @var      string    $version    The current version of this plugin.
	 */
	private $version;

	/**
	 * The MailMunch Api object.
	 *
	 * @since    2.0.0
	 * @access   private
	 * @var      string    $mailmunch_api    The MailMunch Api object.
	 */
	private $mailmunch_api;


	public function __construct( $plugin_name, $integration_name, $version ) {

		$this->plugin_name = $plugin_name;
		$this->integration_name = $integration_name;		
		$this->version = $version;
	}

	/**
	 * Register the stylesheets for the admin area.
	 *
	 * @since    2.0.0
	 */
	public function enqueue_styles() {

		/**
		 * This function is provided for demonstration purposes only.
		 *
		 * An instance of this class should be passed to the run() function
		 * defined in Mailmunch_Loader as all of the hooks are defined
		 * in that particular class.
		 *
		 * The Mailmunch_Loader will then create the relationship
		 * between the defined hooks and the functions defined in this
		 * class.
		 */

		wp_enqueue_style( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'css/mailmunch-admin.css', array(), $this->version, 'all' );

	}

	/**
	 * Register the JavaScript for the admin area.
	 *
	 * @since    2.0.0
	 */
	public function enqueue_scripts() {

		/**
		 * This function is provided for demonstration purposes only.
		 *
		 * An instance of this class should be passed to the run() function
		 * defined in Mailmunch_Loader as all of the hooks are defined
		 * in that particular class.
		 *
		 * The Mailmunch_Loader will then create the relationship
		 * between the defined hooks and the functions defined in this
		 * class.
		 */

		wp_enqueue_script( $this->plugin_name, plugin_dir_url( __FILE__ ) . 'js/mailmunch-admin.js', array( 'jquery' ), $this->version, false );

		// Register the new script
		wp_register_script( 'mailchimp_mailmunch_script', plugin_dir_url( __FILE__ ) . 'js/mailmunch-admin.js', array( 'jquery' ), $this->version, false );
		// enqueue it
    wp_enqueue_script( 'mailchimp_mailmunch_script' );
		// localize it for ajax calls
		wp_localize_script( 'mailchimp_mailmunch_script', 'mailmunch_nonces', array(
			'delete_widget' => wp_create_nonce('mailmunch_delete_widget'),
			'change_email_status' => wp_create_nonce('mailmunch_change_email_status'),
			'delete_email' => wp_create_nonce('mailmunch_delete_email'),
			'sign_in' => wp_create_nonce('mailmunch_sign_in'),
			'sign_up' => wp_create_nonce('mailmunch_sign_up'),
		));

	}

	public function sign_up() {
		if ( ! isset( $_POST['nonce'] )
			|| ! wp_verify_nonce( $_POST['nonce'], 'mailmunch_sign_up' )
			|| ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'error' => 'Permission denied.' ), 403 );
		}

		$this->initiate_api();

		$email     = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$password  = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		$site_name = isset( $_POST['site_name'] ) ? sanitize_text_field( wp_unslash( $_POST['site_name'] ) ) : '';
		$site_url  = isset( $_POST['site_url'] ) ? esc_url_raw( wp_unslash( $_POST['site_url'] ) ) : '';

		echo wp_json_encode( $this->mailmunch_api->signUpUser( $email, $password, $site_name, $site_url ) );
		exit;
	}

	public function sign_in() {
		if ( ! isset( $_POST['nonce'] )
			|| ! wp_verify_nonce( $_POST['nonce'], 'mailmunch_sign_in' )
			|| ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'error' => 'Permission denied.' ), 403 );
		}

		$this->initiate_api();

		$email    = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';

		echo wp_json_encode( $this->mailmunch_api->signInUser( $email, $password ) );
		exit;
	}

	public function delete_widget() {
		if ( ! isset( $_POST['nonce'] )
			|| ! wp_verify_nonce( $_POST['nonce'], 'mailmunch_delete_widget' )
			|| ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'error' => 'Permission denied.' ), 403 );
		}

		$this->initiate_api();
		$widget_id = isset( $_POST['widget_id'] ) ? sanitize_text_field( wp_unslash( $_POST['widget_id'] ) ) : '';
		echo wp_json_encode( $this->mailmunch_api->deleteWidget( $widget_id ) );
		exit;
	}

	public function change_email_status() {
		if ( ! isset( $_POST['nonce'] )
			|| ! wp_verify_nonce( $_POST['nonce'], 'mailmunch_change_email_status' )
			|| ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'error' => 'Permission denied.' ), 403 );
		}

		$this->initiate_api();
		$email_id     = isset( $_POST['email_id'] ) ? absint( $_POST['email_id'] ) : 0;
		$email_status = isset( $_POST['email_status'] ) ? sanitize_text_field( wp_unslash( $_POST['email_status'] ) ) : '';
		echo wp_json_encode( $this->mailmunch_api->changeEmailStatus( $email_id, $email_status ) );
		exit;
	}

	public function delete_email() {
		if ( ! isset( $_POST['nonce'] )
			|| ! wp_verify_nonce( $_POST['nonce'], 'mailmunch_delete_email' )
			|| ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'error' => 'Permission denied.' ), 403 );
		}

		$this->initiate_api();
		$email_id = isset( $_POST['email_id'] ) ? absint( $_POST['email_id'] ) : 0;
		echo wp_json_encode( $this->mailmunch_api->deleteEmail( $email_id ) );
		exit;
	}

	/**
	 * Register menu for the admin area
	 *
	 * @since    2.0.0
	 */
	public function menu() {
		add_options_page( $this->integration_name, $this->integration_name, 'manage_options', MAILMUNCH_SLUG, array($this, 'get_dashboard_html'));
		add_menu_page( $this->integration_name, $this->integration_name, 'manage_options', MAILMUNCH_SLUG, array($this, 'get_dashboard_html'), plugins_url( 'img/icon.png', __FILE__ ), MAILMUNCH_MENU_POSITION);

		add_submenu_page( MAILMUNCH_SLUG, $this->integration_name, 'Forms', 'manage_options', MAILMUNCH_SLUG, array($this, 'get_dashboard_html') );
		
		$landingPagesEnabled = get_option(MAILMUNCH_PREFIX. '_landing_pages_enabled');
		if (empty($landingPagesEnabled) || $landingPagesEnabled == 'yes') {
			add_submenu_page( MAILMUNCH_SLUG, $this->integration_name. ' Landing Pages', 'Landing Pages', 'manage_options', 'edit.php?post_type='. MAILMUNCH_POST_TYPE );
		}
		
		add_submenu_page( MAILMUNCH_SLUG, $this->integration_name. ' Autoresponders', 'Autoresponders', 'manage_options', MAILMUNCH_SLUG. '-autoresponders', array($this, 'autoresponders_page') );
		add_submenu_page( MAILMUNCH_SLUG, $this->integration_name. ' Settings', 'Settings', 'manage_options', MAILMUNCH_SLUG. '-settings', array($this, 'settings_page') );
	}

	/**
	 * Activation redirect for admin area
	 *
	 * @since    2.0.2
	 */
	public function activation_redirect() {
		if (get_option(MAILMUNCH_PREFIX. '_activation_redirect', 'true') == 'true') {
			update_option(MAILMUNCH_PREFIX. '_activation_redirect', 'false');
			wp_redirect(esc_url(admin_url('admin.php?page='. MAILMUNCH_SLUG)));
			exit();
		}
	}

	/**
	 * Check and store installation/activation date
	 *
	 * @since    2.0.2
	 */
	public function check_installation_date() {
		$activation_date = get_option( MAILMUNCH_PREFIX. '_activation_date' );
		if (!$activation_date) {
			add_option( MAILMUNCH_PREFIX. '_activation_date', strtotime( "now" ) );
		}
	}

	/**
	 * Review notice after two weeks of usage
	 *
	 * @since    2.0.2
	 */
	public function review_us_notice() {
		$show_notice = true;
		$past_date = strtotime( '-14 days' );
		$activation_date = get_option( MAILMUNCH_PREFIX. '_activation_date' );
		$notice_dismissed = get_option( MAILMUNCH_PREFIX. '_dismiss_review_notice' );
		if ( ! MAILMUNCH_ON_WORDPRESS_ORG ) {
			$show_notice = false;
		} elseif ($notice_dismissed == 'true') {
			$show_notice = false;
		} elseif (!in_array(get_current_screen()->base , array( 'dashboard' , 'post' , 'edit' )) && strpos(get_current_screen()->base , MAILMUNCH_SLUG) == false) {
			$show_notice = false;
		} elseif (!current_user_can( 'install_plugins' )) {
			$show_notice = false;
		} elseif ( !$activation_date || $past_date < $activation_date ) {
			$show_notice = false;
		}
		if ($show_notice) {
			$review_url = 'https://wordpress.org/support/plugin/'. MAILMUNCH_PLUGIN_DIRECTORY. '/reviews/#new-post';
			$dismiss_url = esc_url_raw( add_query_arg(
				array(
					MAILMUNCH_PREFIX . '_dismiss_review_notice' => '1',
					'_wpnonce' => wp_create_nonce( 'mailmunch_dismiss_review_notice' ),
				),
				admin_url()
			) );
			$review_message = '<div class="mailmunch-review-logo"><img src="'.plugins_url( 'admin/img/logo.png', dirname(__FILE__) ) .'" /></div>';
			$review_message .= sprintf( __( "You have been using <strong>%s</strong> for a few weeks now. We hope you are enjoying the features. Please consider leaving us a nice review. Reviews help people find our plugin and lets you provide us with useful feedback which helps us improve." , MAILMUNCH_SLUG ), $this->plugin_name );
			$review_message .= "<div class='mailmunch-buttons'>";
			$review_message .= sprintf( "<a href='%s' target='_blank' class='button-secondary'><span class='dashicons dashicons-star-filled'></span>" . __( "Leave a Review" , MAILMUNCH_SLUG ) . "</a>", $review_url );
			$review_message .= sprintf( "<a href='%s' class='button-secondary'><span class='dashicons dashicons-no-alt'></span>" . __( "Dismiss" , MAILMUNCH_SLUG ) . "</a>", $dismiss_url );
			$review_message .= "</div>";
?>
			<div class="mailmunch-review-notice">
				<?php echo $review_message; ?>
			</div>
<?php
		}
	}

	/**
	 * Dismiss review notice
	 *
	 * @since    2.0.2
	 */
	public function dismiss_review_notice() {
		if ( isset( $_GET[MAILMUNCH_PREFIX . '_dismiss_review_notice'] )
			&& isset( $_GET['_wpnonce'] )
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'mailmunch_dismiss_review_notice' )
			&& current_user_can( 'install_plugins' ) ) {
			add_option( MAILMUNCH_PREFIX . '_dismiss_review_notice', 'true' );
		}
	}

	/**
	 * Adds settings link for plugin
	 *
	 * @since    2.0.0
	 */
	public function settings_link($links) {
	  $settings_link = '<a href="admin.php?page='.MAILMUNCH_SLUG.'">Settings</a>';
	  array_unshift($links, $settings_link);
	  return $links;
	}

	/**
	 * MM-3766: opens MailMunch for an admin without the MailMunch token ever being in a page.
	 * Hooked to admin_post_<prefix>_sso; links come from Mailmunch_Api::ssoAdminUrl() and the
	 * dashboard forms rewritten by Mailmunch_Api::withoutToken().
	 */
	public function sso_redirect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.' ), 403 );
		}
		check_admin_referer( MAILMUNCH_PREFIX . '_sso' );

		$next_url = isset( $_REQUEST['next_url'] ) ? (string) wp_unslash( $_REQUEST['next_url'] ) : '';
		$is_path  = '' !== $next_url && '/' === $next_url[0] && 0 !== strpos( $next_url, '//' ) && false === strpos( $next_url, '\\' );
		$is_https = 0 === strpos( $next_url, 'https://' );
		if ( ! $is_path && ! $is_https ) {
			wp_die( esc_html__( 'That link is not valid.' ), 400 );
		}
		$source = isset( $_REQUEST['source'] ) ? sanitize_key( wp_unslash( $_REQUEST['source'] ) ) : MAILMUNCH_SLUG;

		$this->initiate_api();
		$url = $this->mailmunch_api->getSsoLink( $next_url, $source ? $source : MAILMUNCH_SLUG );
		if ( is_wp_error( $url ) ) {
			wp_die( esc_html( $url->get_error_message() ), 502 );
		}

		nocache_headers();
		wp_redirect( $url ); // MailMunch's own host, checked in getSsoLink().
		exit;
	}

	public function initiate_api() {
		if (empty($this->mailmunch_api)) {
			$this->mailmunch_api = new Mailmunch_Api();
		}
		return $this->mailmunch_api;
	}

	/**
	 * Settings Page
	 *
	 * @since    2.0.8
	 */
	public function settings_page() {
    $this->initiate_api();

    if ( isset( $_POST['mailmunch_settings_nonce'] )
			&& wp_verify_nonce( $_POST['mailmunch_settings_nonce'], 'mailmunch_settings_action' )
			&& current_user_can( 'manage_options' ) ) {
			if ( isset( $_POST['auto_embed'] ) ) {
				$this->mailmunch_api->setSetting( 'auto_embed', sanitize_text_field( wp_unslash( $_POST['auto_embed'] ) ) );
			}
			if ( isset( $_POST['landing_pages_enabled'] ) ) {
				$this->mailmunch_api->setSetting( 'landing_pages_enabled', sanitize_text_field( wp_unslash( $_POST['landing_pages_enabled'] ) ) );
			}
    }

    require_once(plugin_dir_path(__FILE__) . 'partials/mailmunch-settings.php');
	}

	public function init() {
		$step = isset( $_REQUEST['step'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['step'] ) ) : '';
		if ( 'sign_out' !== $step ) {
			return;
		}

		if ( ! isset( $_REQUEST['_wpnonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ), MAILMUNCH_PREFIX . '_sign_out' )
			|| ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', MAILMUNCH_TEXT_DOMAIN ), 403 );
		}

		$this->initiate_api();
		$this->mailmunch_api->signOutUser();
		wp_safe_redirect( admin_url( 'admin.php?page=' . MAILMUNCH_SLUG ) );
		exit;
	}
	
	/**
	 * Autoresponders Page
	 *
	 * @since    3.0.7
	 */
	public function autoresponders_page() {
		$this->initiate_api();
		$currentStep = 'autoresponders';
		require_once(plugin_dir_path( __FILE__ ) . 'partials/mailmunch-tabs.php');
		require_once(plugin_dir_path(__FILE__) . 'partials/mailmunch-autoresponders.php');
	}
	
	/**
	 * Dashboard Widget
	 *
	 * @since    3.0.0
	 */
	public function dashboard_setup() {
		add_meta_box( MAILMUNCH_PREFIX . '_dashboard_widget', MAILMUNCH_PLUGIN_SHORT_NAME, array($this , 'dashboard_widget'), 'dashboard', 'normal', 'high');
	}
	
	/**
	 * Dashboard Widget
	 *
	 * @since    3.0.0
	 */
	public function dashboard_widget() {
		$landingPagesEnabled = get_option(MAILMUNCH_PREFIX. '_landing_pages_enabled');
		$html = '<div class="mailmunch-dash-widget">';
		$html .= '<div class="mailmunch-dash-widget-inner">';
		$html .= '<p>Welcome to ' . esc_html( MAILMUNCH_PLUGIN_SHORT_NAME ) . '! The #1 plugin to grow your email list.</p>';
		$html .= '<div>';
		$html .= '<a class="mailmunch-dash-option" href="'. admin_url('admin.php?page='.MAILMUNCH_SLUG) .'"><span class="dashicons dashicons-editor-table"></span><span class="mailmunch-dash-text">Forms & Popups</span></a>';
		if (empty($landingPagesEnabled) || $landingPagesEnabled == 'yes') {
			$html .= '<a class="mailmunch-dash-option" href="'. admin_url('edit.php?post_type='.MAILMUNCH_POST_TYPE) .'"><span class="dashicons dashicons-admin-page"></span><span class="mailmunch-dash-text">Landing Pages</span></a>';
		}
		$html .= '<a class="mailmunch-dash-option" href="'. admin_url('admin.php?page='.MAILMUNCH_SLUG.'-autoresponders') .'"><span class="dashicons dashicons-email-alt"></span><span class="mailmunch-dash-text">Autoresponders</span></a>';
		$html .= '</div>';
		$html .= '</div>';
		$html .= '</div>';
		echo $html;
	}

	/**
	 * Get Dashboard HTML
	 *
	 * @since    2.0.0
	 */
	public function get_dashboard_html() {
		$this->initiate_api();
		$currentStep = 'forms';
		require_once(plugin_dir_path( __FILE__ ) . 'partials/mailmunch-tabs.php');
		require_once(plugin_dir_path( __FILE__ ) . 'partials/mailmunch-admin-display.php');
		require_once(plugin_dir_path( __FILE__ ) . 'partials/mailmunch-modals.php');
	}

}
