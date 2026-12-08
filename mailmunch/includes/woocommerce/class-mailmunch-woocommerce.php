<?php

class Mailmunch_Woocommerce {
  const CONSENT_PLACEMENT_DEFAULT = 'woocommerce_review_order_before_submit';

  /** @return string User/order meta key for marketing consent (brand-prefixed). */
  protected function consent_meta_key() {
    return '_' . MAILMUNCH_PREFIX . '_marketing_consent';
  }

  // When the shopper last gave that answer on a form or at checkout (ISO 8601, UTC). MailMunch only lets a
  // recent "yes" re-subscribe someone who unsubscribed (MM-3600).
  /** @return string User/order meta key for when marketing consent was given (brand-prefixed). */
  protected function consent_at_meta_key() {
    return '_' . MAILMUNCH_PREFIX . '_marketing_consent_at';
  }

  /** @return string ID of the consent checkbox shown on the block checkout, under the email field (brand-prefixed). */
  public function consent_field_id() {
    return MAILMUNCH_PREFIX . '/marketing-consent';
  }

  /** @return string Meta key where WooCommerce saves the block checkout checkbox answer ('1' or '0'). */
  public function consent_field_meta_key() {
    return '_wc_other/' . $this->consent_field_id();
  }

  protected $api;
  protected $plugin_name;
  protected $prefix;

  /** @var bool True while applying an inbound MailMunch → WP customer sync (prevents echo). */
  protected $syncing_from_mailmunch = false;

  /** @var array<int,array> Customer payloads cached before delete_user (WC deleted webhooks only send {id}). */
  protected $deleted_customer_snapshots = array();

  /** @var array<int,array> Order payloads cached before trash/delete (WC deleted webhooks only send {id}). */
  protected $deleted_order_snapshots = array();

  /** Snapshots must outlive an Action Scheduler backlog, so give them a generous TTL. */
  const SNAPSHOT_TTL = DAY_IN_SECONDS;

  public function __construct( $plugin_name, $api = null ) {
    $this->plugin_name = $plugin_name;
    $this->api = $api;
    $this->prefix = MAILMUNCH_PREFIX . '_';
  }

  /**
   * Lazily build the API client.
   *
   * Mailmunch_Api::__construct() calls ensureUser() + findOrCreateSite(), which issue
   * blocking wp_remote_* requests with a 120 second timeout. register_hooks() runs on
   * every single request, so the client must never be built there — only on the handful
   * of paths that genuinely talk to MailMunch.
   */
  protected function api() {
    if ( ! $this->api instanceof Mailmunch_Api ) {
      $this->api = new Mailmunch_Api();
    }
    return $this->api;
  }

  /**
   * Site id straight from options — no API client, so this is safe on hot paths
   * such as webhook delivery.
   */
  protected function get_site_id() {
    return get_option( $this->prefix . 'site_id' );
  }

  public function register_hooks( $loader ) {
    $loader->add_action( 'admin_menu', $this, 'add_menu' );
    $loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_scripts' );
    $loader->add_action( 'wp_ajax_' . MAILMUNCH_PREFIX . '_woo_connect', $this, 'ajax_connect' );
    $loader->add_action( 'wp_ajax_' . MAILMUNCH_PREFIX . '_woo_disconnect', $this, 'ajax_disconnect' );
    $loader->add_action( 'wp_ajax_' . MAILMUNCH_PREFIX . '_woo_repair_webhooks', $this, 'ajax_repair_webhooks' );
    $loader->add_action( 'woocommerce_created_customer', $this, 'save_user_consent', 5, 1 );
    $loader->add_action( 'set_user_role', $this, 'save_user_consent_on_role', 5, 3 );
    $loader->add_action( 'user_register', $this, 'save_user_consent', 5, 1 );
    $loader->add_action( 'edit_user_profile_update', $this, 'save_user_consent', 5, 1 );
    $loader->add_action( 'personal_options_update', $this, 'save_user_consent', 5, 1 );
    $loader->add_action( 'woocommerce_checkout_update_order_meta', $this, 'save_checkout_consent', 5, 2 );
    $loader->add_action( $this->get_consent_placement(), $this, 'render_consent_checkbox' );
    if ( $this->show_consent_on_registration() ) {
      $loader->add_action( 'woocommerce_register_form', $this, 'render_consent_checkbox' );
    }
    // Block checkout: the box is a WooCommerce "additional checkout field" under the email field.
    $loader->add_action( 'woocommerce_init', $this, 'register_block_checkout_field' );
    $loader->add_filter( 'woocommerce_get_default_value_for_' . $this->consent_field_id(), $this, 'block_consent_default', 10, 3 );
    $loader->add_action( 'woocommerce_set_additional_field_value', $this, 'save_block_checkout_consent', 10, 4 );
    // Remember what the box showed when the page loaded; the Store API overwrites the customer's copy before Place order.
    $loader->add_filter( 'render_block_woocommerce/checkout', $this, 'remember_block_box_on_render', 10, 1 );
    // Place order: only now does the order's answer count as the shopper's decision for their account.
    $loader->add_action( 'woocommerce_store_api_checkout_order_processed', $this, 'record_block_consent_on_account', 10, 1 );
    $loader->add_action( 'rest_api_init', $this, 'register_rest_routes' );
    $loader->add_action( 'user_new_form', $this, 'render_admin_user_consent', 10, 1 );
    $loader->add_action( 'edit_user_profile', $this, 'render_admin_user_consent_profile', 10, 1 );
    $loader->add_action( 'show_user_profile', $this, 'render_admin_user_consent_profile', 10, 1 );

    // WC *.deleted payloads are only {id} — snapshot while the resource still exists.
    add_action( 'delete_user', array( $this, 'cache_customer_before_delete' ), 1, 1 );
    add_action( 'woocommerce_before_trash_order', array( $this, 'cache_order_before_delete' ), 1, 1 );
    add_action( 'woocommerce_before_delete_order', array( $this, 'cache_order_before_delete' ), 1, 1 );
    add_action( 'wp_trash_post', array( $this, 'cache_order_before_trash_post' ), 1, 1 );

    // Shape WooCommerce-native webhooks (auto-created on Connect) for MailMunch Lambda.
    add_filter( 'woocommerce_webhook_should_deliver', array( $this, 'filter_webhook_should_deliver' ), 10, 3 );
    add_filter( 'woocommerce_webhook_payload', array( $this, 'filter_webhook_payload' ), 10, 4 );
    add_filter( 'woocommerce_webhook_http_args', array( $this, 'filter_webhook_http_args' ), 10, 3 );
    // Local/dev: deliver immediately to MAILMUNCH_WEBHOOKS_URL (Lambda). Async Action Scheduler
    // often never runs in Docker WP, so webhooks silently never leave WordPress.
    add_filter( 'woocommerce_webhook_deliver_async', array( $this, 'filter_webhook_deliver_async' ), 10, 3 );

    // MM → WP inbound sync: admin-ajax for local/dev (plain permalinks / Docker); REST for production.
    add_action( 'wp_ajax_nopriv_' . MAILMUNCH_PREFIX . '_woo_sync_customer', array( $this, 'ajax_sync_customer' ) );
    add_action( 'wp_ajax_' . MAILMUNCH_PREFIX . '_woo_sync_customer', array( $this, 'ajax_sync_customer' ) );
  }

  /**
   * True when MAILMUNCH_URL points at a local/dev API (inbound sync URL + sync webhook delivery).
   */
  protected function is_local_mailmunch() {
    $host = wp_parse_url( MAILMUNCH_URL, PHP_URL_HOST );
    return in_array( strtolower( (string) $host ), mailmunch_brand_local_hosts(), true );
  }

  /**
   * Deliver MailMunch webhooks synchronously in local/dev so they reach Lambda immediately.
   * Delivery URL stays MAILMUNCH_WEBHOOKS_URL; only the async queue is bypassed.
   */
  public function filter_webhook_deliver_async( $async, $webhook, $arg ) {
    if ( $webhook && $this->is_mailmunch_webhook( $webhook->get_id() ) && $this->is_local_mailmunch() ) {
      return false;
    }
    return $async;
  }

  public function get_sync_token() {
    return get_option( $this->prefix . 'woo_sync_token' );
  }

  public function is_connected() {
    return ! empty( $this->get_sync_token() );
  }

  public function enqueue_scripts( $hook ) {
    if ( $hook === sanitize_title( MAILMUNCH_PLUGIN_SHORT_NAME ) . '_page_' . MAILMUNCH_SLUG . '-woocommerce' ) {
      wp_enqueue_script( 'jquery' );
    }
  }

  public function add_menu() {
    if ( ! class_exists( 'WooCommerce' ) ) {
      return;
    }

    add_submenu_page(
      MAILMUNCH_SLUG,
      'WooCommerce Sync',
      'WooCommerce Sync',
      'manage_options',
      MAILMUNCH_SLUG . '-woocommerce',
      array( $this, 'render_page' )
    );
  }

  public function render_page() {
    $consent_saved = $this->save_consent_settings();
    $connected = $this->is_connected();
    $status = array();
    if ( $connected ) {
      // NOTE: deliberately no ensure_webhooks() here. Rendering a page is a GET and must not
      // delete/recreate webhooks as a side effect; use the Repair button below instead.
      $this->api()->setRequestType( 'get' );
      $response = $this->api()->ping( '/wordpress/woocommerce/status?site_id=' . $this->api()->getSiteId() );
      if ( ! is_wp_error( $response ) ) {
        $status = json_decode( $response['body'], true );
      }
    }
    $ajax_url = admin_url( 'admin-ajax.php' );
    $nonce = wp_create_nonce( MAILMUNCH_PREFIX . '_woo_sync' );
    ?>
    <div class="wrap">
      <h1><?php echo esc_html( MAILMUNCH_PLUGIN_SHORT_NAME ); ?> WooCommerce Sync</h1>
      <p id="mailmunch-woo-message" class="notice" style="display:none;"></p>
      <?php if ( $connected ) : ?>
        <p><strong>Status:</strong> Connected</p>
        <?php if ( ! empty( $status['store_url'] ) ) : ?>
          <p><strong>Store:</strong> <?php echo esc_html( $status['store_url'] ); ?></p>
        <?php endif; ?>
        <?php
        $webhook_ids = $this->get_webhook_ids();
        $expected_webhooks = count( $this->webhook_topics() );
        ?>
        <p>
          <strong>Webhooks:</strong>
          <?php echo esc_html( count( $webhook_ids ) . ' of ' . $expected_webhooks ); ?>
          registered (WooCommerce → Settings → Advanced → Webhooks)
        </p>
        <?php if ( count( $webhook_ids ) !== $expected_webhooks ) : ?>
          <p class="notice notice-warning" style="padding:8px 12px;">
            Some webhooks are missing, so store changes may not reach <?php echo esc_html( MAILMUNCH_PLUGIN_SHORT_NAME ); ?>.
            <button type="button" class="button button-secondary" id="mailmunch-woo-repair">Repair webhooks</button>
          </p>
        <?php endif; ?>
        <button type="button" class="button button-secondary" id="mailmunch-woo-disconnect">Disconnect</button>
      <?php else : ?>
        <p>Connect your WooCommerce store to sync customers with <?php echo esc_html( MAILMUNCH_PLUGIN_SHORT_NAME ); ?>.</p>
        <button type="button" class="button button-primary" id="mailmunch-woo-connect">Connect Store</button>
      <?php endif; ?>

      <?php $this->render_consent_settings( $consent_saved ); ?>
    </div>
    <script>
    jQuery(function($) {
      var ajaxUrl = <?php echo wp_json_encode( $ajax_url ); ?>;
      var nonce = <?php echo wp_json_encode( $nonce ); ?>;
      function post(action, $button, loadingText) {
        var originalText = $button.text();
        $button.prop('disabled', true).text(loadingText);
        $('#mailmunch-woo-message').hide();
        return $.ajax({
          url: ajaxUrl,
          type: 'POST',
          dataType: 'json',
          data: { action: action, nonce: nonce }
        }).done(function(response) {
          if (response && response.success) {
            window.location.reload();
            return;
          }
          $('#mailmunch-woo-message').removeClass('notice-success notice-error').addClass('notice-error')
            .text((response && response.data) ? response.data : 'Connection failed.').show();
          $button.prop('disabled', false).text(originalText);
        }).fail(function(xhr) {
          var errorMessage = 'Could not connect. Check that <?php echo esc_js( MAILMUNCH_PLUGIN_SHORT_NAME ); ?> API is running at <?php echo esc_js( MAILMUNCH_URL ); ?>.';
          if (xhr.responseJSON && xhr.responseJSON.data) {
            errorMessage = xhr.responseJSON.data;
          }
          $('#mailmunch-woo-message').removeClass('notice-success notice-error').addClass('notice-error')
            .text(errorMessage).show();
          $button.prop('disabled', false).text(originalText);
        });
      }
      $('#mailmunch-woo-connect').on('click', function() {
        post(<?php echo wp_json_encode( MAILMUNCH_PREFIX . '_woo_connect' ); ?>, $(this), 'Connecting...');
      });
      $('#mailmunch-woo-disconnect').on('click', function() {
        post(<?php echo wp_json_encode( MAILMUNCH_PREFIX . '_woo_disconnect' ); ?>, $(this), 'Disconnecting...');
      });
      $('#mailmunch-woo-repair').on('click', function() {
        post(<?php echo wp_json_encode( MAILMUNCH_PREFIX . '_woo_repair_webhooks' ); ?>, $(this), 'Repairing...');
      });
    });
    </script>
    <?php
  }

  /**
   * Shared nonce + capability gate for the settings-page ajax actions.
   */
  protected function authorize_admin_ajax_request() {
    if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), MAILMUNCH_PREFIX . '_woo_sync' ) ) {
      wp_send_json_error( 'Invalid security token. Refresh the page and try again.' );
    }
    if ( ! current_user_can( 'manage_options' ) ) {
      wp_send_json_error( 'Unauthorized' );
    }
  }

  public function ajax_connect() {
    $this->authorize_admin_ajax_request();

    $connect_params = array(
      'site_id' => $this->api()->getSiteId(),
      'store_url' => home_url(),
      'store_name' => get_bloginfo( 'name' ),
      'plugin_version' => MAILMUNCH_VERSION,
      'sync_customer_url' => $this->sync_customer_inbound_url(),
    );
    if ( $this->is_local_mailmunch() ) {
      // Rails/Sidekiq on mailmunch_default can reach the wordpress service directly.
      $connect_params['internal_sync_customer_url'] = $this->sync_customer_inbound_url( 'http://wordpress' );
    }

    $this->api()->setRequestType( 'post' );
    $response = $this->api()->ping( '/wordpress/woocommerce/connect', $connect_params );

    if ( is_wp_error( $response ) ) {
      wp_send_json_error( $response->get_error_message() );
    }

    $body = json_decode( $response['body'], true );
    if ( empty( $body['sync_token'] ) ) {
      wp_send_json_error( $body['error'] ?? 'Connection failed' );
    }

    update_option( $this->prefix . 'woo_sync_token', $body['sync_token'] );
    // Report a partial webhook set rather than storing it silently — the reloaded page
    // shows the shortfall and a Repair button.
    $body['webhooks_complete'] = $this->ensure_webhooks( $body['sync_token'] );
    wp_send_json_success( $body );
  }

  /**
   * Explicit, nonce-guarded webhook re-provisioning. Webhooks are never created as a
   * side effect of rendering the settings page.
   */
  public function ajax_repair_webhooks() {
    $this->authorize_admin_ajax_request();

    $token = $this->get_sync_token();
    if ( empty( $token ) ) {
      wp_send_json_error( 'Not connected. Connect the store first.' );
    }
    if ( ! $this->ensure_webhooks( $token ) ) {
      wp_send_json_error( 'Some WooCommerce webhooks could not be created. Check the WooCommerce logs and try again.' );
    }
    wp_send_json_success();
  }

  public function ajax_disconnect() {
    $this->authorize_admin_ajax_request();

    $this->api()->setRequestType( 'post' );
    $this->api()->ping( '/wordpress/woocommerce/disconnect', array(
      'site_id' => $this->api()->getSiteId(),
    ) );
    $this->delete_webhooks();
    delete_option( $this->prefix . 'woo_sync_token' );
    wp_send_json_success();
  }

  /**
   * Allowed classic-checkout hooks for the marketing consent checkbox.
   *
   * @return array<string,string> hook => label
   */
  protected function consent_placement_hooks() {
    return array(
      'woocommerce_review_order_before_submit' => __( 'Before Complete Order button', MAILMUNCH_TEXT_DOMAIN ),
      'woocommerce_review_order_after_submit' => __( 'After Complete Order button', MAILMUNCH_TEXT_DOMAIN ),
      'woocommerce_after_checkout_billing_form' => __( 'After billing details', MAILMUNCH_TEXT_DOMAIN ),
      'woocommerce_after_checkout_shipping_form' => __( 'After shipping details', MAILMUNCH_TEXT_DOMAIN ),
      'woocommerce_after_order_notes' => __( 'After order notes', MAILMUNCH_TEXT_DOMAIN ),
      'woocommerce_checkout_before_terms_and_conditions' => __( 'Before terms and conditions', MAILMUNCH_TEXT_DOMAIN ),
      'woocommerce_checkout_after_terms_and_conditions' => __( 'After terms and conditions', MAILMUNCH_TEXT_DOMAIN ),
    );
  }

  protected function get_consent_placement() {
    $placement = get_option( $this->prefix . 'woo_consent_placement', self::CONSENT_PLACEMENT_DEFAULT );
    if ( ! array_key_exists( $placement, $this->consent_placement_hooks() ) ) {
      return self::CONSENT_PLACEMENT_DEFAULT;
    }
    return $placement;
  }

  /**
   * Label for the consent checkbox on the classic checkout, block checkout and registration form.
   * Uses the merchant's Checkbox text setting, or the default when it is empty.
   */
  public function consent_label() {
    $label = trim( (string) get_option( $this->prefix . 'woo_consent_label', '' ) );
    return $label !== '' ? $label : $this->default_consent_label();
  }

  protected function default_consent_label() {
    return __( 'Email me news and offers', MAILMUNCH_TEXT_DOMAIN );
  }

  protected function show_consent_on_registration() {
    return get_option( $this->prefix . 'woo_consent_show_on_registration', 'yes' ) !== 'no';
  }

  protected function consent_default_checked() {
    return get_option( $this->prefix . 'woo_consent_default_checked', 'no' ) === 'yes';
  }

  /**
   * Checked state for the storefront checkbox: stored answer wins when present,
   * otherwise the default-checked setting (unchecked unless the merchant opted in).
   *
   * @param int|null $user_id Customer to check; null means the logged-in user (if any).
   */
  protected function consent_checkbox_should_be_checked( $user_id = null ) {
    if ( $user_id === null ) {
      $user_id = get_current_user_id();
    }
    if ( $user_id > 0 ) {
      $meta = get_user_meta( $user_id, $this->consent_meta_key(), true );
      if ( $meta === 'yes' || $meta === 'no' ) {
        return $meta === 'yes';
      }
    }
    return $this->consent_default_checked();
  }

  /**
   * Persist consent checkbox settings from the WooCommerce Sync page.
   *
   * @return bool True when a valid settings POST was saved.
   */
  protected function save_consent_settings() {
    if ( ! isset( $_POST[ MAILMUNCH_PREFIX . '_woo_consent_nonce' ] )
      || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ MAILMUNCH_PREFIX . '_woo_consent_nonce' ] ) ), MAILMUNCH_PREFIX . '_woo_consent_settings' )
      || ! current_user_can( 'manage_options' ) ) {
      return false;
    }

    $placement = isset( $_POST['woo_consent_placement'] ) ? sanitize_text_field( wp_unslash( $_POST['woo_consent_placement'] ) ) : '';
    if ( ! array_key_exists( $placement, $this->consent_placement_hooks() ) ) {
      $placement = self::CONSENT_PLACEMENT_DEFAULT;
    }
    update_option( $this->prefix . 'woo_consent_placement', $placement );

    // Blank means "use the default", which consent_label() supplies.
    $label = isset( $_POST['woo_consent_label'] ) ? sanitize_text_field( wp_unslash( $_POST['woo_consent_label'] ) ) : '';
    update_option( $this->prefix . 'woo_consent_label', $label );

    $show_on_registration = ( isset( $_POST['woo_consent_show_on_registration'] ) && sanitize_text_field( wp_unslash( $_POST['woo_consent_show_on_registration'] ) ) === 'yes' ) ? 'yes' : 'no';
    update_option( $this->prefix . 'woo_consent_show_on_registration', $show_on_registration );

    $default_checked = ( isset( $_POST['woo_consent_default_checked'] ) && sanitize_text_field( wp_unslash( $_POST['woo_consent_default_checked'] ) ) === 'yes' ) ? 'yes' : 'no';
    update_option( $this->prefix . 'woo_consent_default_checked', $default_checked );

    return true;
  }

  protected function render_consent_settings( $saved ) {
    $placement = $this->get_consent_placement();
    $show_on_registration = $this->show_consent_on_registration() ? 'yes' : 'no';
    $default_checked = $this->consent_default_checked() ? 'yes' : 'no';
    ?>
      <?php if ( $saved ) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Marketing consent settings saved.', MAILMUNCH_TEXT_DOMAIN ); ?></p></div>
      <?php endif; ?>
      <h2><?php esc_html_e( 'Marketing consent', MAILMUNCH_TEXT_DOMAIN ); ?></h2>
      <p><?php esc_html_e( 'On the block checkout, the box always appears under the email field.', MAILMUNCH_TEXT_DOMAIN ); ?></p>
      <form method="post">
        <?php wp_nonce_field( MAILMUNCH_PREFIX . '_woo_consent_settings', MAILMUNCH_PREFIX . '_woo_consent_nonce' ); ?>
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row">
              <label for="woo_consent_label"><?php esc_html_e( 'Checkbox text', MAILMUNCH_TEXT_DOMAIN ); ?></label>
            </th>
            <td>
              <input type="text" class="regular-text" name="woo_consent_label" id="woo_consent_label" value="<?php echo esc_attr( get_option( $this->prefix . 'woo_consent_label', '' ) ); ?>" placeholder="<?php echo esc_attr( $this->default_consent_label() ); ?>" />
              <p class="description"><?php esc_html_e( 'Applies to the classic checkout, the block checkout and the registration form.', MAILMUNCH_TEXT_DOMAIN ); ?></p>
            </td>
          </tr>
          <tr>
            <th scope="row">
              <label for="woo_consent_placement"><?php esc_html_e( 'Checkout placement (classic checkout only)', MAILMUNCH_TEXT_DOMAIN ); ?></label>
            </th>
            <td>
              <select name="woo_consent_placement" id="woo_consent_placement">
                <?php foreach ( $this->consent_placement_hooks() as $hook => $label ) : ?>
                  <option value="<?php echo esc_attr( $hook ); ?>" <?php selected( $placement, $hook ); ?>><?php echo esc_html( $label ); ?></option>
                <?php endforeach; ?>
              </select>
              <p class="description"><?php esc_html_e( 'Applies to the classic checkout only.', MAILMUNCH_TEXT_DOMAIN ); ?></p>
            </td>
          </tr>
          <tr>
            <th scope="row">
              <label for="woo_consent_show_on_registration"><?php esc_html_e( 'Show on registration form', MAILMUNCH_TEXT_DOMAIN ); ?></label>
            </th>
            <td>
              <select name="woo_consent_show_on_registration" id="woo_consent_show_on_registration">
                <option value="yes" <?php selected( $show_on_registration, 'yes' ); ?>><?php esc_html_e( 'Yes', MAILMUNCH_TEXT_DOMAIN ); ?></option>
                <option value="no" <?php selected( $show_on_registration, 'no' ); ?>><?php esc_html_e( 'No', MAILMUNCH_TEXT_DOMAIN ); ?></option>
              </select>
              <p class="description"><?php esc_html_e( 'Applies to the registration form.', MAILMUNCH_TEXT_DOMAIN ); ?></p>
            </td>
          </tr>
          <tr>
            <th scope="row">
              <label for="woo_consent_default_checked"><?php esc_html_e( 'Default checkbox state', MAILMUNCH_TEXT_DOMAIN ); ?></label>
            </th>
            <td>
              <select name="woo_consent_default_checked" id="woo_consent_default_checked">
                <option value="no" <?php selected( $default_checked, 'no' ); ?>><?php esc_html_e( 'Unchecked', MAILMUNCH_TEXT_DOMAIN ); ?></option>
                <option value="yes" <?php selected( $default_checked, 'yes' ); ?>><?php esc_html_e( 'Checked', MAILMUNCH_TEXT_DOMAIN ); ?></option>
              </select>
              <p class="description"><?php esc_html_e( 'Applies to the classic checkout, the block checkout and the registration form. A customer\'s saved answer always wins.', MAILMUNCH_TEXT_DOMAIN ); ?></p>
            </td>
          </tr>
        </table>
        <?php submit_button( __( 'Save consent settings', MAILMUNCH_TEXT_DOMAIN ) ); ?>
      </form>
    <?php
  }

  public function render_consent_checkbox() {
    // Stored consent wins so an existing subscriber is not silently opted out,
    // and someone who already declined is not re-opted by the default-checked setting.
    $checked = $this->consent_checkbox_should_be_checked();
    ?>
    <p class="form-row mailmunch-marketing-consent">
      <input type="hidden" name="<?php echo esc_attr( MAILMUNCH_PREFIX ); ?>_marketing_consent_present" value="1" />
      <input type="hidden" name="<?php echo esc_attr( MAILMUNCH_PREFIX ); ?>_marketing_consent_was" value="<?php echo $checked ? 'yes' : 'no'; ?>" />
      <label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
        <input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="<?php echo esc_attr( MAILMUNCH_PREFIX ); ?>_marketing_consent" value="1" <?php checked( $checked ); ?> />
        <span><?php echo esc_html( $this->consent_label() ); ?></span>
      </label>
    </p>
    <?php
  }

  public function render_admin_user_consent( $type ) {
    if ( $type !== 'add-new-user' ) {
      return;
    }
    $this->output_admin_user_consent_fields( false );
  }

  public function render_admin_user_consent_profile( $user ) {
    if ( ! $user || empty( $user->ID ) ) {
      return;
    }
    $checked = get_user_meta( $user->ID, $this->consent_meta_key(), true ) === 'yes';
    $this->output_admin_user_consent_fields( $checked );
  }

  protected function output_admin_user_consent_fields( $checked ) {
    ?>
    <h2><?php echo esc_html( MAILMUNCH_PLUGIN_SHORT_NAME ); ?></h2>
    <table class="form-table" role="presentation">
      <tr>
        <th scope="row"><?php esc_html_e( 'Marketing', MAILMUNCH_TEXT_DOMAIN ); ?></th>
        <td>
          <input type="hidden" name="<?php echo esc_attr( MAILMUNCH_PREFIX ); ?>_marketing_consent_present" value="1" />
          <input type="hidden" name="<?php echo esc_attr( MAILMUNCH_PREFIX ); ?>_marketing_consent_was" value="<?php echo $checked ? 'yes' : 'no'; ?>" />
          <input type="checkbox" name="<?php echo esc_attr( MAILMUNCH_PREFIX ); ?>_marketing_consent" id="<?php echo esc_attr( MAILMUNCH_PREFIX ); ?>_marketing_consent" value="1" <?php checked( $checked ); ?> />
          <label for="<?php echo esc_attr( MAILMUNCH_PREFIX ); ?>_marketing_consent"><?php esc_html_e( 'Subscribe to marketing emails', MAILMUNCH_TEXT_DOMAIN ); ?></label>
        </td>
      </tr>
    </table>
    <?php
  }

  public function save_user_consent_on_role( $user_id, $role, $old_roles ) {
    if ( $role === 'customer' ) {
      $this->save_user_consent( $user_id );
    }
  }

  public function save_user_consent( $user_id ) {
    $decision = $this->posted_consent_decision();
    if ( null === $decision ) {
      return;
    }
    $this->set_user_consent( $user_id, $decision === 'yes' );
    update_user_meta( $user_id, $this->consent_at_meta_key(), gmdate( 'c' ) );
  }
  /**
   * The account-level answer a form submission gives, or null when it gives none.
   *
   * 'yes' when the box was ticked. 'no' only when the box was shown ticked and the shopper
   * unticked it (an explicit opt-out). Leaving an unticked box unticked is not a decision,
   * so it never overwrites the stored answer: someone who subscribed through a MailMunch
   * form and checks out without ticking stays subscribed (MM-3600).
   */
  protected function posted_consent_decision() {
    if ( ! $this->consent_field_was_posted() ) {
      return null;
    }
    if ( $this->posted_marketing_consent() ) {
      return 'yes';
    }
    return $this->posted_consent_was_ticked() ? 'no' : null;
  }

  protected function posted_consent_was_ticked() {
    return isset( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent_was' ] )
      && sanitize_text_field( wp_unslash( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent_was' ] ) ) === 'yes';
  }

  /**
   * Save a customer's consent answer in both places: our own meta and WooCommerce's block checkout
   * meta. Keeping both in sync means the block checkout always pre-fills the customer's latest answer.
   */
  protected function set_user_consent( $user_id, $consent ) {
    $user_id = absint( $user_id );
    if ( $user_id <= 0 ) {
      return;
    }
    update_user_meta( $user_id, $this->consent_meta_key(), $consent ? 'yes' : 'no' );
    update_user_meta( $user_id, $this->consent_field_meta_key(), $consent ? '1' : '0' );
  }

  /**
   * True when this WooCommerce can add fields to the block checkout (Additional Checkout Fields API, WC 8.6+).
   * Older versions get no box on the block checkout; the classic checkout box is unaffected.
   */
  protected function block_checkout_fields_supported() {
    return function_exists( 'woocommerce_register_additional_checkout_field' );
  }

  /**
   * Block checkout: a checkbox in the contact section, under the email field.
   */
  public function register_block_checkout_field() {
    if ( ! $this->block_checkout_fields_supported() ) {
      return;
    }
    woocommerce_register_additional_checkout_field( array(
      'id' => $this->consent_field_id(),
      'label' => $this->consent_label(),
      'location' => 'contact',
      'type' => 'checkbox',
      'required' => false,
      // A marketing preference, not order information: keep it off the thank-you page and emails.
      'show_in_order_confirmation' => false,
    ) );
  }

  /**
   * Starting state of the block checkout box: the saved answer if there is one, else the default setting.
   * Returns '1' (ticked) or '0' (unticked), the format WooCommerce expects.
   */
  public function block_consent_default( $value, $group, $wc_object ) {
    if ( $value !== null ) {
      return $value;
    }
    $user_id = 0;
    if ( $wc_object instanceof WC_Customer ) {
      $user_id = $wc_object->get_id();
    } elseif ( $wc_object instanceof WC_Order ) {
      // If the order already has the buyer's answer, show that (not the default) on the admin order screen.
      $order_consent = $wc_object->get_meta( $this->consent_meta_key() );
      if ( $order_consent === 'yes' || $order_consent === 'no' ) {
        return $order_consent === 'yes' ? '1' : '0';
      }
      $user_id = $wc_object->get_customer_id();
    }
    return $this->consent_checkbox_should_be_checked( absint( $user_id ) ) ? '1' : '0';
  }

  /**
   * Save the block checkout answer as yes/no on the order, the same way the classic checkout does,
   * so it is sent to MailMunch with the order. The account is updated later, by
   * record_block_consent_on_account(), once the shopper places the order.
   */
  public function save_block_checkout_consent( $key, $value, $group, $wc_object ) {
    if ( $key !== $this->consent_field_id() ) {
      return;
    }
    // The admin order screen posts every checkout field back on each Update. That is the merchant saving
    // the order, not the shopper deciding, so leave the recorded answer and its time alone.
    if ( doing_action( 'woocommerce_process_shop_order_meta' ) ) {
      return;
    }
    $consent = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
    if ( $wc_object instanceof WC_Order ) {
      // This also runs for a draft order while the shopper is still on the form (the Store API saves the draft
      // as the form changes, e.g. after a failed payment), so only the order is written here.
      $wc_object->update_meta_data( $this->consent_meta_key(), $consent ? 'yes' : 'no' );
      $wc_object->update_meta_data( $this->consent_at_meta_key(), gmdate( 'c' ) );
    } elseif ( $wc_object instanceof WC_Customer && ! $this->is_rest_request() ) {
      // Customer changed it in My Account. Skipped during checkout, so the answer only saves on Place order.
      // This action runs before WooCommerce stores the new value, so the customer's copy is still what the box showed.
      $this->save_block_decision_for_user( $wc_object->get_id(), $consent, $this->block_box_shown( $wc_object->get_id() ) );
    }
  }

  /**
   * Same rule as the classic checkout (MM-3600): ticked = yes; unticked = no only if the box was
   * shown ticked; leaving an unticked box unticked changes nothing.
   *
   * @param bool $was_ticked Whether the box was ticked when the shopper saw it.
   */
  protected function save_block_decision_for_user( $user_id, $consent, $was_ticked ) {
    $user_id = absint( $user_id );
    if ( $user_id <= 0 ) {
      return;
    }
    if ( ! $consent && ! $was_ticked ) {
      return;
    }
    $this->set_user_consent( $user_id, $consent );
    update_user_meta( $user_id, $this->consent_at_meta_key(), gmdate( 'c' ) );
  }

  /**
   * Whether the block checkout box shows ticked for this customer right now, worked out the way WooCommerce
   * does: its own saved copy of the field wins (a saved '0' included), else our default (block_consent_default).
   */
  protected function block_box_shown( $user_id ) {
    $stored = get_user_meta( absint( $user_id ), $this->consent_field_meta_key(), true );
    if ( $stored || '0' === $stored ) {
      return '1' === $stored;
    }
    return $this->consent_checkbox_should_be_checked( absint( $user_id ) );
  }

  /**
   * Whether the box was ticked when the shopper saw it at checkout. The block checkout saves the box on the
   * customer while the form is being filled in, before Place order, so by now the customer's copy can already
   * hold the new answer. Use what the page showed when it loaded; without that, what the box would show now.
   */
  protected function block_box_was_ticked_at_checkout( $user_id ) {
    $shown = $this->shown_block_box( $user_id );
    return null !== $shown ? $shown : $this->block_box_shown( $user_id );
  }

  /**
   * render_block filter for the Checkout block: note what our box shows a signed-in shopper on this page load.
   */
  public function remember_block_box_on_render( $block_content ) {
    $user_id = get_current_user_id();
    if ( $user_id > 0 && $this->block_checkout_fields_supported() ) {
      $this->remember_shown_block_box( $user_id, $this->block_box_shown( $user_id ) );
    }
    return $block_content;
  }

  protected function shown_block_box_session_key() {
    return MAILMUNCH_PREFIX . '_consent_box_shown';
  }

  protected function remember_shown_block_box( $user_id, $ticked ) {
    if ( function_exists( 'WC' ) && WC()->session ) {
      WC()->session->set( $this->shown_block_box_session_key(), array( 'user_id' => absint( $user_id ), 'ticked' => (bool) $ticked ) );
    }
  }

  /** @return bool|null What the box showed this customer when the checkout page loaded, or null when not known. */
  protected function shown_block_box( $user_id ) {
    if ( ! function_exists( 'WC' ) || ! WC()->session ) {
      return null;
    }
    $shown = WC()->session->get( $this->shown_block_box_session_key() );
    if ( ! is_array( $shown ) || ! isset( $shown['user_id'], $shown['ticked'] ) || absint( $shown['user_id'] ) !== absint( $user_id ) ) {
      return null;
    }
    return (bool) $shown['ticked'];
  }

  /**
   * Place order on the block checkout: apply the order's answer to a signed-in buyer's account (MM-3600 rule).
   *
   * This runs before payment. If the payment fails, the shopper stays on the form and the box still shows the
   * answer just placed, so that answer replaces the page-load note: unticking it on the retry is then an opt-out.
   *
   * @param WC_Order $order The order just placed through the Store API.
   */
  public function record_block_consent_on_account( $order ) {
    if ( $order instanceof WC_Order ) {
      $answer = $order->get_meta( $this->consent_meta_key() );
      $user_id = absint( $order->get_customer_id() );
      if ( $user_id > 0 && ( $answer === 'yes' || $answer === 'no' ) ) {
        $this->save_block_decision_for_user( $user_id, $answer === 'yes', $this->block_box_was_ticked_at_checkout( $user_id ) );
        $this->remember_shown_block_box( $user_id, $answer === 'yes' );
        return;
      }
    }
    $this->forget_shown_block_box();
  }

  /** Drop the page-load note when an order is placed with no answer to carry forward (a guest, or no box). */
  public function forget_shown_block_box() {
    if ( function_exists( 'WC' ) && WC()->session ) {
      WC()->session->set( $this->shown_block_box_session_key(), null );
    }
  }

  protected function is_rest_request() {
    return defined( 'REST_REQUEST' ) && REST_REQUEST;
  }

  public function save_checkout_consent( $order_id, $data ) {
    $order = wc_get_order( $order_id );
    if ( ! $order ) {
      return;
    }

    $user_id = $order->get_customer_id();

    // Classic checkout only: the block checkout does not fire this hook; its box is
    // saved by save_block_checkout_consent(). An unticked checkbox is simply absent
    // from $_POST, and the box may be missing altogether (e.g. a theme that drops the
    // placement hook), so writing the posted value unconditionally could revoke consent.
    // Only record a decision when the customer was actually shown the field.
    if ( ! $this->consent_field_was_posted() ) {
      // Carry the account-level answer onto the order for reporting, but change nothing.
      if ( $user_id > 0 && ! $order->meta_exists( $this->consent_meta_key() ) ) {
        $order->update_meta_data( $this->consent_meta_key(), $this->stored_marketing_consent( $user_id ) ? 'yes' : 'no' );
        $order->save();
      }
      return;
    }

    $consent = $this->posted_marketing_consent() ? 'yes' : 'no';
    $order->update_meta_data( $this->consent_meta_key(), $consent );
    // Only a box actually shown and answered at this checkout gets a time; an answer copied from the account doesn't.
    $order->update_meta_data( $this->consent_at_meta_key(), gmdate( 'c' ) );
    $order->save();
    $decision = $this->posted_consent_decision();
    if ( $user_id > 0 && null !== $decision ) {
      $this->set_user_consent( $user_id, $decision === 'yes' );
      update_user_meta( $user_id, $this->consent_at_meta_key(), gmdate( 'c' ) );
    }
  }

  /**
   * When the "yes" in a payload was given: now for a box posted in this request, else the time saved with the
   * account answer, else the checkout time saved on the order. Null when unknown (an old or copied answer).
   */
  protected function consent_given_at( $customer_id, $order = null ) {
    if ( $this->consent_field_was_posted() && $this->posted_marketing_consent() ) {
      return gmdate( 'c' );
    }
    if ( $customer_id && get_user_meta( $customer_id, $this->consent_meta_key(), true ) === 'yes' ) {
      $at = get_user_meta( $customer_id, $this->consent_at_meta_key(), true );
      if ( $at ) {
        return $at;
      }
    }
    if ( $order && $order->get_meta( $this->consent_meta_key() ) === 'yes' ) {
      $at = $order->get_meta( $this->consent_at_meta_key() );
      if ( $at ) {
        return $at;
      }
    }
    return null;
  }

  /**
   * Tells MailMunch what a customer payload's marketing_consent=false means (MM-3600):
   * 'opted_out' = the shopper explicitly unticked consent, so unsubscribe;
   * 'not_ticked' / 'none' = no decision, so leave their MailMunch status alone.
   */
  protected function customer_consent_source( $customer_id, $marketing_consent ) {
    if ( $marketing_consent ) {
      if ( $this->consent_field_was_posted()
        || get_user_meta( $customer_id, $this->consent_meta_key(), true ) === 'yes'
        || get_user_meta( $customer_id, 'email_marketing_consent', true ) === 'yes' ) {
        return 'ticked';
      }
      // Only an order remembers a tick: MailMunch does not treat it as a new decision.
      return 'order_meta';
    }
    if ( $this->consent_field_was_posted() ) {
      return $this->posted_consent_was_ticked() ? 'opted_out' : 'not_ticked';
    }
    return get_user_meta( $customer_id, $this->consent_meta_key(), true ) === 'no' ? 'opted_out' : 'none';
  }

  /**
   * True when the request actually carried a MailMunch consent field, i.e. the customer
   * was shown the checkbox and their answer is meaningful. An unticked checkbox posts
   * nothing, so the hidden "_present" marker is what distinguishes "said no" from
   * "was never asked".
   */
  protected function consent_field_was_posted() {
    return isset( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent_present' ] )
      || isset( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent' ] )
      || isset( $_POST['woocommerce_marketing'] );
  }

  /**
   * REST namespaces to register. Callers (GraphQL, forms-service, Rails) always
   * hit mailmunch/v1. White-label builds also keep {prefix}/v1 so any store that
   * already saved a branded sync_customer_url keeps working.
   *
   * @return string[]
   */
  protected function rest_namespaces() {
    $namespaces = array( MAILMUNCH_REST_NAMESPACE );
    $branded = MAILMUNCH_PREFIX . '/v1';
    if ( $branded !== MAILMUNCH_REST_NAMESPACE ) {
      $namespaces[] = $branded;
    }
    return array_values( array_unique( $namespaces ) );
  }

  public function register_rest_routes() {
    foreach ( $this->rest_namespaces() as $namespace ) {
      $this->register_rest_routes_for_namespace( $namespace );
    }
  }

  /**
   * @param string $namespace REST namespace (e.g. mailmunch/v1 or blankpage/v1).
   */
  protected function register_rest_routes_for_namespace( $namespace ) {
    register_rest_route( $namespace, '/sync/customer', array(
      'methods' => 'POST',
      'callback' => array( $this, 'sync_customer' ),
      'permission_callback' => array( $this, 'authorize_rest_request' ),
    ) );

    register_rest_route( $namespace, '/coupons', array(
      'methods' => 'POST',
      'callback' => array( $this, 'create_coupon' ),
      'permission_callback' => array( $this, 'authorize_rest_request' ),
    ) );

    register_rest_route( $namespace, '/coupons/(?P<id>\d+)', array(
      'methods' => 'PUT',
      'callback' => array( $this, 'update_coupon' ),
      'permission_callback' => array( $this, 'authorize_rest_request' ),
      'args' => array(
        'id' => array(
          'type' => 'integer',
          'required' => true,
          'sanitize_callback' => 'absint',
        ),
      ),
    ) );

    register_rest_route( $namespace, '/coupons/(?P<id>\d+)', array(
      'methods' => 'DELETE',
      'callback' => array( $this, 'delete_coupon' ),
      'permission_callback' => array( $this, 'authorize_rest_request' ),
      'args' => array(
        'id' => array(
          'type' => 'integer',
          'required' => true,
          'sanitize_callback' => 'absint',
        ),
      ),
    ) );

    register_rest_route( $namespace, '/products', array(
      'methods' => 'GET',
      'callback' => array( $this, 'get_products' ),
      'permission_callback' => array( $this, 'authorize_rest_request' ),
      'args' => array(
        'search' => array(
          'type' => 'string',
          'required' => false,
          'sanitize_callback' => 'sanitize_text_field',
        ),
        'page' => array(
          'type' => 'integer',
          'default' => 1,
          'minimum' => 1,
          'sanitize_callback' => 'absint',
        ),
        'per_page' => array(
          'type' => 'integer',
          'default' => 30,
          'minimum' => 1,
          'maximum' => 100,
          'sanitize_callback' => 'absint',
        ),
      ),
    ) );

    // Order Placed journey split: how many orders a buyer has placed in a time window.
    // POST so the buyer's email travels in the body, not in URLs, access logs or page caches.
    register_rest_route( $namespace, '/orders/count', array(
      'methods' => 'POST',
      'callback' => array( $this, 'count_orders' ),
      'permission_callback' => array( $this, 'authorize_rest_request' ),
      'args' => array(
        'email' => array(
          'type' => 'string',
          'required' => true,
          'sanitize_callback' => 'sanitize_email',
        ),
        'customer_id' => array(
          'type' => 'integer',
          'required' => false,
          'sanitize_callback' => 'absint',
        ),
        'after' => array(
          'type' => 'string',
          'required' => false,
          'sanitize_callback' => 'sanitize_text_field',
        ),
        'before' => array(
          'type' => 'string',
          'required' => false,
          'sanitize_callback' => 'sanitize_text_field',
        ),
        'days' => array(
          'type' => 'string',
          'required' => false,
          'sanitize_callback' => 'sanitize_text_field',
        ),
      ),
    ) );

    register_rest_route( $namespace, '/products/(?P<id>\d+)', array(
      'methods' => 'GET',
      'callback' => array( $this, 'get_product' ),
      'permission_callback' => array( $this, 'authorize_rest_request' ),
      'args' => array(
        'id' => array(
          'type' => 'integer',
          'required' => true,
          'sanitize_callback' => 'absint',
        ),
      ),
    ) );
  }

  const ORDER_COUNT_CAP = 1000;

  /**
   * What counts as a placed order (MM-3600): every order that got past payment, in any status,
   * including refunded ones and custom statuses from other plugins. Not counted: orders
   * awaiting payment (pending), failed payments, block-checkout drafts, and cancelled orders
   * that were never paid (WooCommerce cancels unpaid orders automatically).
   */
  protected function order_count_statuses() {
    $statuses = array_keys( wc_get_order_statuses() );
    return array_values( array_diff( $statuses, array( 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-checkout-draft' ) ) );
  }

  /**
   * POST mailmunch/v1/orders/count (JSON body)
   *
   * Counts orders placed by a buyer: orders whose billing email matches, plus orders on the
   * matching store account (the given customer_id, or the customer account with that email).
   * Includes guest orders and orders from before the store connected to MailMunch.
   *
   * after / before: ISO 8601 times; the window is after <= created < before.
   * days: optional comma list of weekdays (0 = Sunday .. 6 = Saturday) in the store's timezone.
   * Returns { count, capped }. Each lookup stops at ORDER_COUNT_CAP orders; capped=true means the
   * real count may be higher, and MailMunch then treats count as a lower bound.
   */
  public function count_orders( WP_REST_Request $request ) {
    if ( ! function_exists( 'wc_get_orders' ) ) {
      return new WP_Error( 'mailmunch_woocommerce_unavailable', 'WooCommerce is not available', array( 'status' => 503 ) );
    }

    $email = strtolower( (string) $request->get_param( 'email' ) );
    if ( empty( $email ) || ! is_email( $email ) ) {
      return new WP_Error( 'invalid_email', 'A valid email is required', array( 'status' => 400 ) );
    }

    $after = $this->parse_order_count_time( $request->get_param( 'after' ) );
    $before = $this->parse_order_count_time( $request->get_param( 'before' ) );
    if ( false === $after || false === $before ) {
      return new WP_Error( 'invalid_time', 'after and before must be ISO 8601 times', array( 'status' => 400 ) );
    }
    if ( null !== $after && null !== $before && $before <= $after ) {
      return rest_ensure_response( array( 'count' => 0, 'capped' => false ) );
    }

    $days = $this->parse_order_count_days( $request->get_param( 'days' ) );
    if ( false === $days ) {
      return new WP_Error( 'invalid_days', 'days must be weekday numbers 0-6', array( 'status' => 400 ) );
    }

    $base_args = array(
      'type' => 'shop_order',
      'limit' => self::ORDER_COUNT_CAP,
      'return' => 'ids',
      'orderby' => 'date',
      'order' => 'DESC',
    );
    $date_query = $this->order_count_date_arg( $after, $before );
    if ( null !== $date_query ) {
      $base_args['date_created'] = $date_query;
    }
    // Placed statuses, plus cancelled orders that had been paid.
    $status_sets = array(
      array( 'status' => $this->order_count_statuses() ),
      array( 'status' => array( 'wc-cancelled' ), 'date_paid' => '>=1' ),
    );

    // Billing email OR store account: separate lookups, merged and de-duplicated below.
    $owners = array( array( 'billing_email' => $email ) );
    foreach ( $this->order_count_customer_ids( $email, absint( $request->get_param( 'customer_id' ) ) ) as $customer_id ) {
      $owners[] = array( 'customer_id' => $customer_id );
    }

    $capped = false;
    $ids = array();
    foreach ( $owners as $owner ) {
      foreach ( $status_sets as $status_set ) {
        $found = wc_get_orders( array_merge( $base_args, $status_set, $owner ) );
        $capped = $capped || count( $found ) >= self::ORDER_COUNT_CAP;
        $ids = array_merge( $ids, $found );
      }
    }

    $ids = array_values( array_unique( array_map( 'absint', $ids ) ) );

    if ( ! empty( $days ) ) {
      $ids = array_values( array_filter( $ids, function ( $id ) use ( $days ) {
        $order = wc_get_order( $id );
        $created = $order ? $order->get_date_created() : null;
        // WC_DateTime::date() formats in the store's timezone.
        return $created && in_array( (int) $created->date( 'w' ), $days, true );
      } ) );
    }

    return rest_ensure_response( array(
      'count' => count( $ids ),
      'capped' => $capped,
    ) );
  }

  /**
   * Store accounts to count orders for: the customer_id MailMunch knows, and the customer
   * account registered with this email. Only WooCommerce customers count, never admins.
   */
  protected function order_count_customer_ids( $email, $customer_id ) {
    $ids = array();
    if ( $customer_id && $this->is_woocommerce_customer( $customer_id ) ) {
      $ids[] = $customer_id;
    }
    $user = get_user_by( 'email', $email );
    if ( $user && $this->is_woocommerce_customer( $user->ID ) ) {
      $ids[] = (int) $user->ID;
    }
    return array_values( array_unique( $ids ) );
  }

  /** @return int|null|false Unix time, null when absent, false when unparseable. */
  protected function parse_order_count_time( $value ) {
    if ( null === $value || '' === $value ) {
      return null;
    }
    try {
      $time = new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) );
    } catch ( Exception $e ) {
      return false;
    }
    return $time->getTimestamp();
  }

  /** @return int[]|false Weekday numbers, empty when absent, false when invalid. */
  protected function parse_order_count_days( $value ) {
    if ( null === $value || '' === trim( (string) $value ) ) {
      return array();
    }
    $days = array();
    foreach ( explode( ',', (string) $value ) as $part ) {
      $part = trim( $part );
      if ( ! preg_match( '/^[0-6]$/', $part ) ) {
        return false;
      }
      $days[] = (int) $part;
    }
    return array_values( array_unique( $days ) );
  }

  /** WooCommerce date_created argument for after <= created < before (Unix times, inclusive ranges). */
  protected function order_count_date_arg( $after, $before ) {
    if ( null !== $after && null !== $before ) {
      return $after . '...' . ( $before - 1 );
    }
    if ( null !== $after ) {
      return '>=' . $after;
    }
    if ( null !== $before ) {
      return '<' . $before;
    }
    return null;
  }

  public function create_coupon( WP_REST_Request $request ) {
    if ( ! class_exists( 'WC_Coupon' ) ) {
      return new WP_Error( 'mailmunch_woocommerce_unavailable', 'WooCommerce is not available', array( 'status' => 503 ) );
    }

    $params = $this->get_coupon_request_params( $request );
    if ( is_wp_error( $params ) ) {
      return $params;
    }

    $existing_id = wc_get_coupon_id_by_code( $params['code'] );
    if ( $existing_id ) {
      return new WP_Error(
        'mailmunch_coupon_exists',
        'A coupon with this code already exists',
        array( 'status' => 409 )
      );
    }

    $coupon = new WC_Coupon();
    $this->apply_coupon_params( $coupon, $params );
    $coupon->set_description( sprintf( 'Coupon made by %s', MAILMUNCH_PLUGIN_SHORT_NAME ) );

    $coupon_id = $coupon->save();
    if ( ! $coupon_id || is_wp_error( $coupon_id ) ) {
      $message = is_wp_error( $coupon_id ) ? $coupon_id->get_error_message() : 'Failed to create coupon';
      return new WP_Error( 'mailmunch_coupon_create_failed', $message, array( 'status' => 422 ) );
    }

    return rest_ensure_response( array(
      'id' => (int) $coupon_id,
      'code' => $coupon->get_code(),
    ) );
  }

  /**
   * Update an existing WooCommerce coupon created by MailMunch.
   */
  public function update_coupon( WP_REST_Request $request ) {
    if ( ! class_exists( 'WC_Coupon' ) ) {
      return new WP_Error( 'mailmunch_woocommerce_unavailable', 'WooCommerce is not available', array( 'status' => 503 ) );
    }

    $coupon_id = (int) $request->get_param( 'id' );
    $coupon = new WC_Coupon( $coupon_id );
    if ( ! $coupon->get_id() ) {
      return new WP_Error( 'mailmunch_coupon_not_found', 'Coupon not found', array( 'status' => 404 ) );
    }

    $params = $this->get_coupon_request_params( $request, false );
    if ( is_wp_error( $params ) ) {
      return $params;
    }

    if ( ! empty( $params['code'] ) ) {
      $existing_id = wc_get_coupon_id_by_code( $params['code'] );
      if ( $existing_id && (int) $existing_id !== $coupon_id ) {
        return new WP_Error(
          'mailmunch_coupon_exists',
          'A coupon with this code already exists',
          array( 'status' => 409 )
        );
      }
    }

    $this->apply_coupon_params( $coupon, $params );
    $coupon->set_description( sprintf( 'Coupon made by %s', MAILMUNCH_PLUGIN_SHORT_NAME ) );
    $saved_id = $coupon->save();
    if ( ! $saved_id || is_wp_error( $saved_id ) ) {
      $message = is_wp_error( $saved_id ) ? $saved_id->get_error_message() : 'Failed to update coupon';
      return new WP_Error( 'mailmunch_coupon_update_failed', $message, array( 'status' => 422 ) );
    }

    return rest_ensure_response( array(
      'id' => (int) $coupon->get_id(),
      'code' => $coupon->get_code(),
    ) );
  }

  /**
   * Delete a WooCommerce coupon created by MailMunch.
   */
  public function delete_coupon( WP_REST_Request $request ) {
    if ( ! class_exists( 'WC_Coupon' ) ) {
      return new WP_Error( 'mailmunch_woocommerce_unavailable', 'WooCommerce is not available', array( 'status' => 503 ) );
    }

    $coupon_id = (int) $request->get_param( 'id' );
    $coupon = new WC_Coupon( $coupon_id );
    if ( ! $coupon->get_id() ) {
      return new WP_Error( 'mailmunch_coupon_not_found', 'Coupon not found', array( 'status' => 404 ) );
    }

    $deleted = $coupon->delete( true );
    if ( ! $deleted ) {
      return new WP_Error( 'mailmunch_coupon_delete_failed', 'Failed to delete coupon', array( 'status' => 422 ) );
    }

    return rest_ensure_response( array(
      'id' => $coupon_id,
      'deleted' => true,
    ) );
  }

  /**
   * Normalize and validate coupon payload from MailMunch.
   *
   * @param WP_REST_Request $request
   * @param bool            $require_code Whether code is required (create).
   * @return array|WP_Error
   */
  protected function get_coupon_request_params( WP_REST_Request $request, $require_code = true ) {
    $body = $request->get_json_params();
    if ( ! is_array( $body ) ) {
      $body = array();
    }

    $code = isset( $body['code'] ) ? wc_format_coupon_code( sanitize_text_field( $body['code'] ) ) : '';
    if ( $require_code && $code === '' ) {
      return new WP_Error( 'mailmunch_coupon_code_required', 'Coupon code is required', array( 'status' => 422 ) );
    }

    $discount_type = isset( $body['discount_type'] ) ? sanitize_text_field( $body['discount_type'] ) : 'percent';
    if ( ! in_array( $discount_type, array( 'percent', 'fixed_cart', 'fixed_product' ), true ) ) {
      // Accept MailMunch aliases.
      if ( $discount_type === 'percentage' ) {
        $discount_type = 'percent';
      } elseif ( $discount_type === 'fixed' ) {
        $discount_type = 'fixed_cart';
      } else {
        return new WP_Error( 'mailmunch_coupon_invalid_type', 'Invalid discount type', array( 'status' => 422 ) );
      }
    }

    $amount = isset( $body['amount'] ) ? wc_format_decimal( $body['amount'] ) : null;
    if ( $amount === null && isset( $body['discount_value'] ) ) {
      $amount = wc_format_decimal( $body['discount_value'] );
    }
    if ( $amount === null || $amount === '' ) {
      return new WP_Error( 'mailmunch_coupon_amount_required', 'Discount amount is required', array( 'status' => 422 ) );
    }

    $params = array(
      'code' => $code,
      'discount_type' => $discount_type,
      'amount' => $amount,
      'individual_use' => ! empty( $body['individual_use'] ),
    );

    if ( array_key_exists( 'minimum_amount', $body ) || array_key_exists( 'minimum_order_value', $body ) ) {
      $minimum = array_key_exists( 'minimum_amount', $body ) ? $body['minimum_amount'] : $body['minimum_order_value'];
      $params['minimum_amount'] = ( $minimum === null || $minimum === '' ) ? '' : wc_format_decimal( $minimum );
    }

    if ( ! empty( $body['limit_usage'] ) && isset( $body['usage_limit'] ) ) {
      $params['usage_limit'] = absint( $body['usage_limit'] );
    } elseif ( array_key_exists( 'usage_limit', $body ) ) {
      $params['usage_limit'] = ( $body['usage_limit'] === null || $body['usage_limit'] === '' )
        ? null
        : absint( $body['usage_limit'] );
    } elseif ( ! empty( $body['limit_usage'] ) && isset( $body['max_usage_count'] ) ) {
      $params['usage_limit'] = absint( $body['max_usage_count'] );
    }

    if ( ! empty( $body['once_per_customer'] ) || ! empty( $body['usage_limit_per_user'] ) ) {
      $params['usage_limit_per_user'] = ! empty( $body['usage_limit_per_user'] )
        ? absint( $body['usage_limit_per_user'] )
        : 1;
    } elseif ( array_key_exists( 'once_per_customer', $body ) && empty( $body['once_per_customer'] ) ) {
      $params['usage_limit_per_user'] = 0;
    }

    if ( array_key_exists( 'email_restrictions', $body ) ) {
      $emails = $body['email_restrictions'];
      if ( ! is_array( $emails ) ) {
        $emails = array( $emails );
      }
      $params['email_restrictions'] = array_values( array_filter( array_map( function( $email ) {
        return sanitize_email( is_string( $email ) ? $email : '' );
      }, $emails ) ) );
    }

    return $params;
  }

  /**
   * Apply normalized params onto a WC_Coupon instance.
   *
   * @param WC_Coupon $coupon
   * @param array     $params
   */
  protected function apply_coupon_params( WC_Coupon $coupon, array $params ) {
    if ( ! empty( $params['code'] ) ) {
      $coupon->set_code( $params['code'] );
    }
    if ( isset( $params['discount_type'] ) ) {
      $coupon->set_discount_type( $params['discount_type'] );
    }
    if ( isset( $params['amount'] ) ) {
      $coupon->set_amount( $params['amount'] );
    }
    if ( array_key_exists( 'minimum_amount', $params ) ) {
      $coupon->set_minimum_amount( $params['minimum_amount'] );
    }
    if ( array_key_exists( 'usage_limit', $params ) ) {
      $coupon->set_usage_limit( $params['usage_limit'] );
    }
    if ( array_key_exists( 'usage_limit_per_user', $params ) ) {
      $coupon->set_usage_limit_per_user( $params['usage_limit_per_user'] );
    }
    if ( isset( $params['individual_use'] ) ) {
      $coupon->set_individual_use( (bool) $params['individual_use'] );
    }
    if ( array_key_exists( 'email_restrictions', $params ) ) {
      $coupon->set_email_restrictions( $params['email_restrictions'] );
    }
  }

  /**
   * List published WooCommerce products for MailMunch builders.
   */
  public function get_products( WP_REST_Request $request ) {
    if ( ! function_exists( 'wc_get_products' ) ) {
      return new WP_Error(
        'mailmunch_woocommerce_unavailable',
        __( 'WooCommerce is not available on this store.', MAILMUNCH_TEXT_DOMAIN ),
        array( 'status' => 503 )
      );
    }

    $page = max( 1, (int) $request->get_param( 'page' ) );
    $per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
    $search = trim( (string) $request->get_param( 'search' ) );

    if ( $search !== '' ) {
      return rest_ensure_response( $this->search_products_for_mailmunch( $search, $page, $per_page ) );
    }

    $results = wc_get_products( $this->get_mailmunch_products_query_args( $page, $per_page ) );
    $products = array();

    if ( ! empty( $results->products ) && is_array( $results->products ) ) {
      foreach ( $results->products as $product ) {
        $product = $this->resolve_mailmunch_product( $product );
        if ( ! $this->is_product_available_for_mailmunch( $product ) ) {
          continue;
        }
        $products[] = $this->format_product_for_mailmunch( $product );
      }
    }

    $max_pages = isset( $results->max_num_pages ) ? (int) $results->max_num_pages : 0;

    return rest_ensure_response( array(
      'pageInfo' => array(
        'hasNextPage' => $page < $max_pages,
        'currentPage' => $page,
      ),
      'products' => $products,
    ) );
  }

  /**
   * Search published parent products by title and SKU.
   */
  protected function search_products_for_mailmunch( $search, $page, $per_page ) {
    $data_store = WC_Data_Store::load( 'product' );
    $product_ids = $data_store->search_products( $search, '', true, false );

    $matched_products = array();
    foreach ( (array) $product_ids as $product_id ) {
      $product = $this->resolve_mailmunch_product( wc_get_product( (int) $product_id ) );
      if ( ! $this->is_product_available_for_mailmunch( $product ) ) {
        continue;
      }
      $matched_products[ $product->get_id() ] = $product;
    }

    $matched_products = array_values( $matched_products );
    $total = count( $matched_products );
    $offset = ( $page - 1 ) * $per_page;
    $page_products = array_slice( $matched_products, $offset, $per_page );

    $products = array();
    foreach ( $page_products as $product ) {
      $products[] = $this->format_product_for_mailmunch( $product );
    }

    $max_pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 0;

    return array(
      'pageInfo' => array(
        'hasNextPage' => $page < $max_pages,
        'currentPage' => $page,
      ),
      'products' => $products,
    );
  }

  /**
   * Fetch a single WooCommerce product by ID.
   */
  public function get_product( WP_REST_Request $request ) {
    if ( ! function_exists( 'wc_get_product' ) ) {
      return new WP_Error(
        'mailmunch_woocommerce_unavailable',
        __( 'WooCommerce is not available on this store.', MAILMUNCH_TEXT_DOMAIN ),
        array( 'status' => 503 )
      );
    }

    $product = $this->resolve_mailmunch_product( wc_get_product( (int) $request->get_param( 'id' ) ) );
    if ( ! $this->is_product_available_for_mailmunch( $product ) ) {
      return new WP_Error(
        'mailmunch_product_not_found',
        __( 'Product not found.', MAILMUNCH_TEXT_DOMAIN ),
        array( 'status' => 404 )
      );
    }

    return rest_ensure_response( $this->format_product_for_mailmunch( $product ) );
  }

  /**
   * Parent product types exposed in MailMunch builder pickers (excludes variations).
   */
  protected function get_mailmunch_product_types() {
    return array( 'simple', 'variable', 'grouped', 'external' );
  }

  /**
   * Resolve variation hits to their parent product for builder display.
   */
  protected function resolve_mailmunch_product( $product ) {
    if ( ! $product instanceof WC_Product ) {
      return null;
    }

    if ( $product->is_type( 'variation' ) ) {
      $product = wc_get_product( $product->get_parent_id() );
    }

    if ( ! $product instanceof WC_Product ) {
      return null;
    }

    return $product;
  }

  /**
   * Base wc_get_products args for MailMunch builder product lists.
   */
  protected function get_mailmunch_products_query_args( $page, $per_page ) {
    return array(
      'status' => 'publish',
      'type' => $this->get_mailmunch_product_types(),
      'visibility' => 'visible',
      'limit' => $per_page,
      'page' => $page,
      'paginate' => true,
      'return' => 'objects',
      'orderby' => 'title',
      'order' => 'ASC',
    );
  }

  /**
   * Whether a product should appear in MailMunch builder pickers and detail fetches.
   */
  protected function is_product_available_for_mailmunch( $product ) {
    if ( ! $product instanceof WC_Product ) {
      return false;
    }

    return in_array( $product->get_type(), $this->get_mailmunch_product_types(), true )
      && 'publish' === $product->get_status()
      && $product->is_visible();
  }

  /**
   * Build builder pricing for simple, variable, grouped, and external products.
   */
  protected function get_product_pricing_for_mailmunch( WC_Product $product ) {
    $pricing = array(
      'price' => '',
      'oldPrice' => '',
      'currencySymbol' => $this->get_product_currency_symbol(),
    );

    if ( $product->is_type( 'variable' ) ) {
      $regular_price = $product->get_variation_regular_price( 'min', true );
      $sale_price = $product->get_variation_sale_price( 'min', true );
      $min_price = $product->get_variation_price( 'min', true );
      $max_price = $product->get_variation_price( 'max', true );

      if ( $sale_price !== '' && $regular_price !== '' && (float) $sale_price < (float) $regular_price ) {
        $pricing['price'] = $this->format_product_price( $sale_price );
        $pricing['oldPrice'] = $this->format_product_price( $regular_price );
        return $pricing;
      }

      if ( $min_price !== '' && $max_price !== '' && (float) $min_price !== (float) $max_price ) {
        $pricing['price'] = $this->format_product_price( $min_price ) . ' - ' . $this->format_product_price( $max_price );
        return $pricing;
      }

      $pricing['price'] = $this->format_product_price( $min_price );
      return $pricing;
    }

    if ( $product->is_type( 'grouped' ) ) {
      $child_prices = array();

      foreach ( (array) $product->get_children() as $child_id ) {
        $child = wc_get_product( (int) $child_id );
        if ( ! $child instanceof WC_Product || ! $child->is_purchasable() ) {
          continue;
        }

        $child_price = $child->get_price();
        if ( $child_price !== '' && $child_price !== null ) {
          $child_prices[] = (float) $child_price;
        }
      }

      if ( ! empty( $child_prices ) ) {
        $pricing['price'] = $this->format_product_price( min( $child_prices ) );
      }

      return $pricing;
    }

    $regular_price = $product->get_regular_price();
    $sale_price = $product->get_sale_price();
    $current_price = $product->get_price();
    $pricing['price'] = $this->format_product_price( $current_price );

    if ( $product->is_on_sale() && $sale_price !== '' && $regular_price !== '' ) {
      $pricing['price'] = $this->format_product_price( $sale_price );
      $pricing['oldPrice'] = $this->format_product_price( $regular_price );
    }

    return $pricing;
  }

  /**
   * Featured + gallery image URLs for MailMunch product tool.
   * Featured image is first and marked isDefault; gallery IDs follow without duplicates.
   *
   * @param WC_Product $product Product instance.
   * @return array{image: string, images: array<int, array{id: string, url: string, isDefault: bool}>}
   */
  protected function get_product_images_for_mailmunch( WC_Product $product ) {
    $images = array();
    $seen_ids = array();

    $featured_id = $product->get_image_id();
    if ( $featured_id ) {
      $featured_url = wp_get_attachment_image_url( (int) $featured_id, 'full' );
      if ( $featured_url ) {
        $featured_id_str = (string) $featured_id;
        $images[] = array(
          'id' => $featured_id_str,
          'url' => $featured_url,
          'isDefault' => true,
        );
        $seen_ids[ $featured_id_str ] = true;
      }
    }

    $gallery_ids = $product->get_gallery_image_ids();
    if ( ! empty( $gallery_ids ) && is_array( $gallery_ids ) ) {
      foreach ( $gallery_ids as $gallery_id ) {
        $gallery_id = (int) $gallery_id;
        if ( ! $gallery_id ) {
          continue;
        }

        $gallery_id_str = (string) $gallery_id;
        if ( isset( $seen_ids[ $gallery_id_str ] ) ) {
          continue;
        }

        $gallery_url = wp_get_attachment_image_url( $gallery_id, 'full' );
        if ( ! $gallery_url ) {
          continue;
        }

        $images[] = array(
          'id' => $gallery_id_str,
          'url' => $gallery_url,
          'isDefault' => false,
        );
        $seen_ids[ $gallery_id_str ] = true;
      }
    }

    $default_image = '';
    if ( ! empty( $images ) ) {
      $default_image = $images[0]['url'];
    }

    return array(
      'image' => $default_image,
      'images' => $images,
    );
  }

  /**
   * Normalize a WooCommerce product for MailMunch builders.
   */
  protected function format_product_for_mailmunch( WC_Product $product ) {
    $description = $product->get_short_description();
    if ( $description === '' ) {
      $description = $product->get_description();
    }

    $description = $this->get_product_excerpt( $description, 200 );

    $image_data = $this->get_product_images_for_mailmunch( $product );
    $pricing = $this->get_product_pricing_for_mailmunch( $product );

    return array(
      'id' => (string) $product->get_id(),
      'title' => $product->get_name(),
      'description' => $description,
      'image' => $image_data['image'],
      'images' => $image_data['images'],
      'pricing' => $pricing,
      'link' => $product->get_permalink(),
    );
  }

  /**
   * Truncate product description for builder payloads (matches Shopify excerpt length).
   */
  protected function get_product_excerpt( $description, $limit = 200 ) {
    $description = wp_strip_all_tags( (string) $description );
    $description = trim( preg_replace( '/\s+/', ' ', $description ) );

    if ( function_exists( 'mb_strlen' ) && mb_strlen( $description ) > $limit ) {
      return mb_substr( $description, 0, $limit );
    }

    if ( strlen( $description ) > $limit ) {
      return substr( $description, 0, $limit );
    }

    return $description;
  }

  /**
   * Store currency symbol for builder pricing payloads.
   */
  protected function get_product_currency_symbol() {
    if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
      return '';
    }

    return html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
  }

  /**
   * Format WooCommerce prices consistently for builder display.
   */
  protected function format_product_price( $price ) {
    if ( $price === '' || $price === null ) {
      return '';
    }

    if ( function_exists( 'wc_format_decimal' ) ) {
      return wc_format_decimal( $price, wc_get_price_decimals() );
    }

    return (string) $price;
  }


  /**
   * URL Mailmunch should POST to for MM → WooCommerce customer sync.
   * Local/dev uses admin-ajax so plain permalinks and Docker routing still work.
   */
  protected function sync_customer_inbound_url( $base_url = null ) {
    if ( $this->is_local_mailmunch() ) {
      return $this->build_admin_ajax_sync_url( $base_url );
    }

    return rest_url( MAILMUNCH_REST_NAMESPACE . '/sync/customer' );
  }

  protected function build_admin_ajax_sync_url( $base_url = null ) {
    if ( $base_url ) {
      return rtrim( $base_url, '/' ) . '/wp-admin/admin-ajax.php?action=' . MAILMUNCH_PREFIX . '_woo_sync_customer';
    }

    return add_query_arg( 'action', MAILMUNCH_PREFIX . '_woo_sync_customer', admin_url( 'admin-ajax.php' ) );
  }

  protected function read_authorization_token() {
    $auth = isset( $_SERVER['HTTP_AUTHORIZATION'] ) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
    if ( empty( $auth ) && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
      $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if ( $auth && stripos( $auth, 'Bearer ' ) === 0 ) {
      return trim( substr( $auth, 7 ) );
    }

    // Rails always sends X-Mailmunch-Sync-Token, whatever the brand.
    foreach ( array( MAILMUNCH_SYNC_TOKEN_HEADER, 'HTTP_X_MAILMUNCH_SYNC_TOKEN' ) as $header ) {
      if ( ! empty( $_SERVER[ $header ] ) ) {
        return sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
      }
    }

    // Deliberately no $_GET fallback: this token authorises an unauthenticated endpoint
    // that creates WordPress users, and query strings leak into access logs, proxy logs
    // and Referer headers. Header-only.
    return '';
  }

  protected function read_sync_token_from_request( $request = null ) {
    $token = $this->read_authorization_token();
    if ( ! empty( $token ) ) {
      return $token;
    }

    if ( $request instanceof WP_REST_Request ) {
      foreach ( array( 'x-' . str_replace( '_', '-', MAILMUNCH_PREFIX ) . '-sync-token', 'x-mailmunch-sync-token' ) as $header ) {
        $header_token = $request->get_header( $header );
        if ( ! empty( $header_token ) ) {
          return trim( $header_token );
        }
      }

      $auth = $request->get_header( 'authorization' );
      if ( $auth && stripos( $auth, 'Bearer ' ) === 0 ) {
        return trim( substr( $auth, 7 ) );
      }
    }

    return '';
  }

  protected function authorize_inbound_sync_request( $request = null ) {
    $token = $this->read_sync_token_from_request( $request );
    $stored = $this->get_sync_token();
    return ! empty( $token ) && ! empty( $stored ) && hash_equals( $stored, $token );
  }

  protected function read_inbound_sync_payload() {
    if ( ! empty( $_POST ) && is_array( $_POST ) && ! empty( $_POST['email'] ) ) {
      return wp_unslash( $_POST );
    }

    $raw = file_get_contents( 'php://input' );
    if ( ! is_string( $raw ) || $raw === '' ) {
      return array();
    }

    $payload = json_decode( $raw, true );
    return is_array( $payload ) ? $payload : array();
  }

  protected function read_inbound_idempotency_key() {
    if ( ! empty( $_SERVER['HTTP_IDEMPOTENCY_KEY'] ) ) {
      return sanitize_text_field( wp_unslash( $_SERVER['HTTP_IDEMPOTENCY_KEY'] ) );
    }

    return '';
  }

  public function ajax_sync_customer() {
    if ( ! $this->authorize_inbound_sync_request() ) {
      status_header( 401 );
      wp_send_json( array( 'error' => 'Unauthorized' ) );
    }

    $this->syncing_from_mailmunch = true;

    try {
      $result = $this->process_inbound_customer_sync_payload(
        $this->read_inbound_sync_payload(),
        $this->read_inbound_idempotency_key()
      );
      if ( is_wp_error( $result ) ) {
        $status = (int) ( $result->get_error_data()['status'] ?? 422 );
        status_header( $status );
        wp_send_json( array( 'error' => $result->get_error_message() ) );
      }
      wp_send_json( $result );
    } finally {
      $this->syncing_from_mailmunch = false;
    }
  }

  public function authorize_rest_request( $request ) {
    return $this->authorize_inbound_sync_request( $request );
  }

  public function sync_customer( WP_REST_Request $request ) {
    $this->syncing_from_mailmunch = true;

    try {
      $result = $this->process_inbound_customer_sync_payload(
        $request->get_json_params(),
        $request->get_header( 'Idempotency-Key' )
      );
      if ( is_wp_error( $result ) ) {
        return $result;
      }
      return rest_ensure_response( $result );
    } finally {
      $this->syncing_from_mailmunch = false;
    }
  }

  /**
   * Idempotency wrapper. The key is only burned once the sync has actually succeeded —
   * marking it up front would turn a transient failure (invalid email, wc_create_new_customer
   * error, fatal) into a permanent one, because MailMunch's retry would be answered with
   * "duplicate, all good" and the customer would never be created.
   */
  protected function process_inbound_customer_sync_payload( $payload, $idempotency_key = null ) {
    $cache_key = $idempotency_key ? MAILMUNCH_PREFIX . '_wc_idem_' . md5( $idempotency_key ) : '';

    if ( $cache_key && get_transient( $cache_key ) ) {
      return array( 'success' => true, 'duplicate' => true );
    }

    $result = $this->run_inbound_customer_sync( $payload );

    if ( $cache_key && ! is_wp_error( $result ) ) {
      set_transient( $cache_key, 1, DAY_IN_SECONDS );
    }

    return $result;
  }

  protected function run_inbound_customer_sync( $payload ) {
    $payload = is_array( $payload ) ? $payload : array();

    $email = sanitize_email( $payload['email'] ?? '' );
    if ( empty( $email ) ) {
      return new WP_Error( 'invalid_email', 'Email is required', array( 'status' => 400 ) );
    }

    $customer_data = $payload['customer'] ?? array();
    $billing = $customer_data['billing'] ?? array();
    $marketing_consent = ! empty( $payload['marketing_consent'] );
    $user = get_user_by( 'email', $email );
    $customer_id = $user ? $user->ID : 0;

    // get_user_by() matches *any* WordPress user, not just shoppers. The store owner is
    // almost always on their own MailMunch list, and we must not rewrite an
    // administrator's name and billing address with list data.
    if ( $customer_id && ! $this->is_woocommerce_customer( $customer_id ) ) {
      return array(
        'success' => true,
        'noop' => true,
        'message' => 'Email belongs to a non-customer WordPress user — left untouched',
      );
    }

    if ( ! $customer_id ) {
      $guest_orders = wc_get_orders( array(
        'billing_email' => $email,
        'customer_id' => 0,
        'limit' => 1,
      ) );
      if ( ! empty( $guest_orders ) && empty( $payload['force_create'] ) ) {
        return array(
          'success' => true,
          'noop' => true,
          'message' => 'Guest order contact — no WooCommerce customer account',
        );
      }

      // wc_create_new_customer() fires woocommerce_created_customer, which WooCommerce
      // wires to the "Your account has been created" transactional email. Syncing a
      // MailMunch list must not mail every contact an account notice for a store they
      // never signed up to, so suppress that one email for the duration of the call.
      add_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false', 99 );
      try {
        $customer_id = wc_create_new_customer(
          $email,
          '',
          wp_generate_password( 12, true ),
          array(
            'first_name' => sanitize_text_field( $customer_data['first_name'] ?? '' ),
            'last_name' => sanitize_text_field( $customer_data['last_name'] ?? '' ),
          )
        );
      } finally {
        remove_filter( 'woocommerce_email_enabled_customer_new_account', '__return_false', 99 );
      }

      if ( is_wp_error( $customer_id ) ) {
        return new WP_Error( 'create_failed', $customer_id->get_error_message(), array( 'status' => 422 ) );
      }
    }

    $customer = new WC_Customer( $customer_id );
    if ( ! empty( $customer_data['first_name'] ) ) {
      $customer->set_first_name( sanitize_text_field( $customer_data['first_name'] ) );
    }
    if ( ! empty( $customer_data['last_name'] ) ) {
      $customer->set_last_name( sanitize_text_field( $customer_data['last_name'] ) );
    }
    foreach ( array(
      'company' => 'set_billing_company',
      'address_1' => 'set_billing_address_1',
      'city' => 'set_billing_city',
      'state' => 'set_billing_state',
      'country' => 'set_billing_country',
      'postcode' => 'set_billing_postcode',
      'phone' => 'set_billing_phone',
    ) as $field => $setter ) {
      if ( ! empty( $billing[ $field ] ) ) {
        $customer->$setter( sanitize_text_field( $billing[ $field ] ) );
      }
    }
    $customer->save();

    $this->set_user_consent( $customer_id, $marketing_consent );

    return array(
      'success' => true,
      'woocommerce_customer_id' => $customer_id,
      'message' => sprintf( 'Customer synced from %s', MAILMUNCH_PLUGIN_SHORT_NAME ),
    );
  }

  /**
   * True only when the WP user has the WooCommerce "customer" role.
   */
  protected function is_woocommerce_customer( $user_id ) {
    $user = get_userdata( $user_id );
    return $user && in_array( 'customer', (array) $user->roles, true );
  }

  /**
   * Snapshot customer payload before deletion — WC customer.deleted body is only {id}.
   */
  public function cache_customer_before_delete( $user_id ) {
    $user_id = absint( $user_id );
    if ( ! $user_id || ! $this->is_woocommerce_customer( $user_id ) || ! $this->is_connected() ) {
      return;
    }

    $payload = $this->build_customer_payload( $user_id );
    if ( empty( $payload['customer']['email'] ) ) {
      return;
    }

    $this->deleted_customer_snapshots[ $user_id ] = $payload;
    set_transient( $this->prefix . 'deleted_customer_' . $user_id, $payload, self::SNAPSHOT_TTL );
  }

  /**
   * @return array|null
   */
  protected function get_deleted_customer_snapshot( $user_id ) {
    $user_id = absint( $user_id );
    if ( isset( $this->deleted_customer_snapshots[ $user_id ] ) ) {
      return $this->deleted_customer_snapshots[ $user_id ];
    }
    $cached = get_transient( $this->prefix . 'deleted_customer_' . $user_id );
    return is_array( $cached ) ? $cached : null;
  }

  protected function clear_deleted_customer_snapshot( $user_id ) {
    $user_id = absint( $user_id );
    unset( $this->deleted_customer_snapshots[ $user_id ] );
    delete_transient( $this->prefix . 'deleted_customer_' . $user_id );
  }

  /**
   * Legacy CPT trash hook — only snapshot shop orders.
   */
  public function cache_order_before_trash_post( $post_id ) {
    $post_id = absint( $post_id );
    if ( ! $post_id || get_post_type( $post_id ) !== 'shop_order' ) {
      return;
    }
    $this->cache_order_before_delete( $post_id );
  }

  /**
   * Snapshot order ingest payload before trash/delete — WC order.deleted body is only {id}.
   *
   * @param int|WC_Order $order_id Order ID or order object.
   */
  public function cache_order_before_delete( $order_id ) {
    if ( ! $this->is_connected() ) {
      return;
    }

    $order = $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
    if ( ! $order || ! $order->get_billing_email() ) {
      return;
    }

    $id = (int) $order->get_id();
    $payload = $this->build_order_ingest_payload( $order );
    $this->deleted_order_snapshots[ $id ] = $payload;
    set_transient( $this->prefix . 'deleted_order_' . $id, $payload, self::SNAPSHOT_TTL );
  }

  /**
   * @return array|null
   */
  protected function get_deleted_order_snapshot( $order_id ) {
    $order_id = absint( $order_id );
    if ( isset( $this->deleted_order_snapshots[ $order_id ] ) ) {
      return $this->deleted_order_snapshots[ $order_id ];
    }
    $cached = get_transient( $this->prefix . 'deleted_order_' . $order_id );
    return is_array( $cached ) ? $cached : null;
  }

  protected function clear_deleted_order_snapshot( $order_id ) {
    $order_id = absint( $order_id );
    unset( $this->deleted_order_snapshots[ $order_id ] );
    delete_transient( $this->prefix . 'deleted_order_' . $order_id );
  }

  /**
   * Shape an order using WooCommerce's guest rule:
   * customer_id == 0 → guest; customer_id > 0 → registered (order belongs to that WP user).
   * Billing email alone never creates a WC customer when someone is already logged in.
   */
  protected function build_order_ingest_payload( $order ) {
    $customer_id = absint( $order->get_customer_id() );
    if ( $customer_id > 0 ) {
      return $this->build_customer_payload( $customer_id, $order );
    }
    return $this->build_guest_order_payload( $order );
  }

  /**
   * Shopify-like order + product details for automations / mappings.
   */
  protected function build_order_details( $order ) {
    $created = $order->get_date_created();
    $line_items = array();

    foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
      $product = $item->get_product();
      $quantity = (int) $item->get_quantity();
      $line_total = (float) $item->get_total();
      $unit_price = $quantity > 0 ? ( $line_total / $quantity ) : (float) $item->get_total();
      $image_url = '';

      if ( $product ) {
        $image_id = $product->get_image_id();
        if ( $image_id ) {
          $image_url = wp_get_attachment_image_url( $image_id, 'full' );
        }
      }

      $name = $item->get_name();
      $line_items[] = array(
        'id' => (int) $item_id,
        'product_id' => (int) $item->get_product_id(),
        'variation_id' => (int) $item->get_variation_id(),
        'sku' => $product ? (string) $product->get_sku() : '',
        'name' => $name,
        'title' => $name,
        'quantity' => $quantity,
        'price' => wc_format_decimal( $unit_price, wc_get_price_decimals() ),
        'line_price' => wc_format_decimal( $line_total, wc_get_price_decimals() ),
        'image_url' => $image_url ? $image_url : '',
      );
    }

    return array(
      'id' => $order->get_id(),
      'number' => $order->get_order_number(),
      'status' => $order->get_status(),
      'currency' => $order->get_currency(),
      'presentment_currency' => $order->get_currency(),
      'total' => $order->get_total(),
      'total_price' => $order->get_total(),
      'subtotal' => $order->get_subtotal(),
      'total_tax' => $order->get_total_tax(),
      'total_shipping' => $order->get_shipping_total(),
      'discount_total' => $order->get_discount_total(),
      'payment_method' => $order->get_payment_method(),
      'payment_method_title' => $order->get_payment_method_title(),
      'created_at' => $created ? $created->date( 'c' ) : gmdate( 'c' ),
      'line_items' => $line_items,
      'shipping' => array(
        'first_name' => $order->get_shipping_first_name(),
        'last_name' => $order->get_shipping_last_name(),
        'company' => $order->get_shipping_company(),
        'address_1' => $order->get_shipping_address_1(),
        'address_2' => $order->get_shipping_address_2(),
        'city' => $order->get_shipping_city(),
        'state' => $order->get_shipping_state(),
        'country' => $order->get_shipping_country(),
        'postcode' => $order->get_shipping_postcode(),
      ),
    );
  }

  protected function posted_marketing_consent() {
    // Admin Add/Edit User form always posts this hidden field.
    if ( isset( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent_present' ] ) ) {
      return ! empty( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent' ] );
    }
    if ( ! empty( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent' ] ) || ! empty( $_POST['woocommerce_marketing'] ) ) {
      return true;
    }
    if ( isset( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent' ] ) || isset( $_POST['woocommerce_marketing'] ) ) {
      $value = $_POST[ MAILMUNCH_PREFIX . '_marketing_consent' ] ?? $_POST['woocommerce_marketing'] ?? '';
      return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
    }
    return false;
  }

  protected function stored_marketing_consent( $user_id, $order = null ) {
    $answer = get_user_meta( $user_id, $this->consent_meta_key(), true );
    if ( $answer === 'yes' ) {
      return true;
    }
    // An explicit MailMunch opt-out wins over older consent fields and order history (MM-3600).
    if ( $answer === 'no' ) {
      return false;
    }
    if ( get_user_meta( $user_id, 'email_marketing_consent', true ) === 'yes' ) {
      return true;
    }
    if ( $order && $order->get_meta( $this->consent_meta_key() ) === 'yes' ) {
      return true;
    }
    return false;
  }

  protected function build_customer_payload( $customer_id, $order = null ) {
    $customer = new WC_Customer( $customer_id );
    $wp_user = get_userdata( $customer_id );

    // Always use "now" so MailMunch ingest does not drop the event as stale
    // when WooCommerce date_modified does not change (e.g. marketing checkbox only).
    $timestamp = gmdate( 'c' );

    if ( isset( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent_present' ] ) || isset( $_POST[ MAILMUNCH_PREFIX . '_marketing_consent' ] ) || isset( $_POST['woocommerce_marketing'] ) ) {
      $marketing_consent = $this->posted_marketing_consent();
    } else {
      $marketing_consent = $this->stored_marketing_consent( $customer->get_id(), $order );
    }

    // Prefer freshly posted admin fields, then WC customer, then WP user.
    $first_name = '';
    $last_name = '';
    $email = '';
    if ( isset( $_POST['email'] ) ) {
      $email = sanitize_email( wp_unslash( $_POST['email'] ) );
    }
    if ( isset( $_POST['first_name'] ) ) {
      $first_name = sanitize_text_field( wp_unslash( $_POST['first_name'] ) );
    }
    if ( isset( $_POST['last_name'] ) ) {
      $last_name = sanitize_text_field( wp_unslash( $_POST['last_name'] ) );
    }

    $email = strtolower( $email ?: ( $customer->get_email() ?: ( $wp_user ? $wp_user->user_email : '' ) ) );
    $first_name = $first_name !== '' ? $first_name : ( $customer->get_first_name() ?: ( $wp_user ? $wp_user->first_name : '' ) );
    $last_name = $last_name !== '' ? $last_name : ( $customer->get_last_name() ?: ( $wp_user ? $wp_user->last_name : '' ) );

    // Account email stays on customer.email; checkout/billing email is separate (can differ when logged in).
    $billing_email = '';
    if ( $order ) {
      $billing_email = strtolower( (string) $order->get_billing_email() );
    } elseif ( method_exists( $customer, 'get_billing_email' ) ) {
      $billing_email = strtolower( (string) $customer->get_billing_email() );
    }

    return array(
      'event_id' => '',
      'updated_at' => $timestamp,
      'customer' => array(
        'id' => $customer->get_id(),
        'email' => $email,
        'first_name' => $first_name,
        'last_name' => $last_name,
        'is_guest' => false,
        'marketing_consent' => $marketing_consent,
        'consent_source' => $this->customer_consent_source( $customer->get_id(), $marketing_consent ),
        'consent_at' => $marketing_consent ? $this->consent_given_at( $customer->get_id(), $order ) : null,
        'billing' => array(
          'email' => $billing_email,
          'company' => $customer->get_billing_company(),
          'address_1' => $customer->get_billing_address_1(),
          'city' => $customer->get_billing_city(),
          'state' => $customer->get_billing_state(),
          'country' => $customer->get_billing_country(),
          'postcode' => $customer->get_billing_postcode(),
          'phone' => $customer->get_billing_phone(),
        ),
      ),
      'order' => $order ? $this->build_order_details( $order ) : null,
    );
  }

  protected function build_guest_order_payload( $order ) {
    $billing_email = strtolower( (string) $order->get_billing_email() );
    $posted_consent = $this->posted_marketing_consent();
    $guest_consent = $posted_consent || $order->get_meta( $this->consent_meta_key() ) === 'yes';
    return array(
      'event_id' => '',
      'updated_at' => gmdate( 'c' ),
      'customer' => array(
        'id' => null,
        'email' => $billing_email,
        'first_name' => $order->get_billing_first_name(),
        'last_name' => $order->get_billing_last_name(),
        'is_guest' => true,
        'marketing_consent' => $guest_consent,
        // Async deliveries have no POST data: the order's saved answer is the checkout tick (order_meta).
        'consent_source' => $guest_consent ? ( $posted_consent ? 'ticked' : 'order_meta' ) : 'not_ticked',
        'consent_at' => $guest_consent ? $this->consent_given_at( 0, $order ) : null,
        'billing' => array(
          'email' => $billing_email,
          'company' => $order->get_billing_company(),
          'address_1' => $order->get_billing_address_1(),
          'city' => $order->get_billing_city(),
          'state' => $order->get_billing_state(),
          'country' => $order->get_billing_country(),
          'postcode' => $order->get_billing_postcode(),
          'phone' => $order->get_billing_phone(),
        ),
      ),
      'order' => $this->build_order_details( $order ),
    );
  }

  /**
   * The WooCommerce topics MailMunch subscribes to. order.deleted / order.restored are
   * required: cache_order_before_delete() and the order.deleted branches of
   * filter_webhook_should_deliver() / filter_webhook_payload() exist solely to serve them,
   * and without them a deleted order is never reported to MailMunch.
   */
  protected function webhook_topics() {
    $brand = MAILMUNCH_PLUGIN_SHORT_NAME;
    return array(
      'customer.created' => $brand . ' — Customer created',
      'customer.updated' => $brand . ' — Customer updated',
      'customer.deleted' => $brand . ' — Customer deleted',
      'order.created' => $brand . ' — Order created',
      'order.updated' => $brand . ' — Order updated',
      'order.deleted' => $brand . ' — Order deleted',
      'order.restored' => $brand . ' — Order restored',
    );
  }

  /**
   * Auto-create WooCommerce webhooks on Connect so admins don't add them manually.
   *
   * @return bool True when every topic was registered.
   */
  protected function ensure_webhooks( $sync_token ) {
    if ( ! class_exists( 'WC_Webhook' ) ) {
      return false;
    }

    $this->delete_webhooks();

    $delivery_url = MAILMUNCH_WEBHOOKS_URL;
    $topics = $this->webhook_topics();

    $ids = array();
    foreach ( $topics as $topic => $name ) {
      try {
        $webhook = new WC_Webhook();
        $webhook->set_name( $name );
        $webhook->set_user_id( get_current_user_id() );
        $webhook->set_topic( $topic );
        $webhook->set_delivery_url( $delivery_url );
        $webhook->set_secret( $sync_token );
        $webhook->set_status( 'active' );
        if ( method_exists( $webhook, 'set_api_version' ) ) {
          $webhook->set_api_version( 'wp_api_v2' );
        }
        $id = $webhook->save();
      } catch ( Exception $e ) {
        $id = 0;
      }

      if ( $id ) {
        $ids[] = (int) $id;
      }
    }

    // Persist whatever was created so a partial set can still be cleaned up on
    // disconnect, and report the shortfall so the caller can surface a Repair action
    // instead of silently leaving the store half-wired.
    update_option( $this->prefix . 'woo_webhook_ids', $ids );

    return count( $ids ) === count( $topics );
  }

  protected function delete_webhooks() {
    $ids = $this->get_webhook_ids();
    foreach ( $ids as $id ) {
      $webhook = wc_get_webhook( $id );
      if ( $webhook ) {
        $webhook->delete( true );
      }
    }
    delete_option( $this->prefix . 'woo_webhook_ids' );
  }

  protected function get_webhook_ids() {
    $ids = get_option( $this->prefix . 'woo_webhook_ids', array() );
    return is_array( $ids ) ? array_map( 'absint', $ids ) : array();
  }

  protected function is_mailmunch_webhook( $webhook_id ) {
    return in_array( absint( $webhook_id ), $this->get_webhook_ids(), true );
  }

  /**
   * Deliver MailMunch-managed WooCommerce webhooks (customer role / orders with email only).
   */
  public function filter_webhook_should_deliver( $deliver, $webhook, $arg ) {
    if ( ! $webhook || ! $this->is_mailmunch_webhook( $webhook->get_id() ) ) {
      return $deliver;
    }

    // Skip echo while applying an inbound MailMunch → WP customer sync.
    if ( $this->syncing_from_mailmunch ) {
      return false;
    }

    $topic = $webhook->get_topic();
    if ( $topic === 'customer.deleted' ) {
      return (bool) ( $this->is_woocommerce_customer( $arg ) || $this->get_deleted_customer_snapshot( $arg ) );
    }
    if ( strpos( $topic, 'customer.' ) === 0 ) {
      return $this->is_woocommerce_customer( $arg );
    }
    if ( $topic === 'order.deleted' ) {
      $order = wc_get_order( $arg );
      if ( $order && $order->get_billing_email() ) {
        return true;
      }
      return (bool) $this->get_deleted_order_snapshot( $arg );
    }
    if ( strpos( $topic, 'order.' ) === 0 ) {
      $order = wc_get_order( $arg );
      return (bool) ( $order && $order->get_billing_email() );
    }
    return $deliver;
  }

  /**
   * Replace native WC webhook payload with MailMunch ingest payload.
   */
  public function filter_webhook_payload( $payload, $resource, $resource_id, $webhook_id ) {
    if ( ! $this->is_mailmunch_webhook( $webhook_id ) ) {
      return $payload;
    }

    $webhook = wc_get_webhook( $webhook_id );
    if ( ! $webhook ) {
      return $payload;
    }

    $topic = $webhook->get_topic();
    $mailmunch_payload = null;

    if ( $topic === 'customer.deleted' ) {
      // WC deleted payloads are {id:N} only — use pre-delete snapshot.
      $snapshot = $this->get_deleted_customer_snapshot( $resource_id );
      if ( $snapshot ) {
        $mailmunch_payload = $snapshot;
        $this->clear_deleted_customer_snapshot( $resource_id );
      } elseif ( $this->is_woocommerce_customer( $resource_id ) ) {
        $mailmunch_payload = $this->build_customer_payload( $resource_id );
      }
    } elseif ( $resource === 'customer' || strpos( $topic, 'customer.' ) === 0 ) {
      if ( $this->is_woocommerce_customer( $resource_id ) ) {
        $mailmunch_payload = $this->build_customer_payload( $resource_id );
      }
    } elseif ( $topic === 'order.deleted' ) {
      $order = wc_get_order( $resource_id );
      if ( $order ) {
        $mailmunch_payload = $this->build_order_ingest_payload( $order );
      } else {
        $mailmunch_payload = $this->get_deleted_order_snapshot( $resource_id );
      }
      $this->clear_deleted_order_snapshot( $resource_id );
    } elseif ( $resource === 'order' || strpos( $topic, 'order.' ) === 0 ) {
      // created / updated / restored — WC sends full resource; we reshape.
      $order = wc_get_order( $resource_id );
      if ( $order ) {
        $mailmunch_payload = $this->build_order_ingest_payload( $order );
      }
    }

    if ( ! is_array( $mailmunch_payload ) ) {
      // Never fall through to WooCommerce's native body: it would still be delivered to
      // MAILMUNCH_WEBHOOKS_URL with our Authorization and event-type headers, but in a
      // shape the Lambda does not understand and with no Idempotency-Key. Send a
      // well-formed "resource unavailable" event instead so ingest can log and drop it.
      return array(
        'event_id' => $this->event_id_for( $topic, $resource_id, 'unavailable' ),
        'updated_at' => gmdate( 'c' ),
        'topic' => $topic,
        'resource' => $resource,
        'resource_id' => (int) $resource_id,
        'unavailable' => true,
      );
    }

    $mailmunch_payload['event_id'] = $this->event_id_for( $topic, $resource_id, $mailmunch_payload );

    return $mailmunch_payload;
  }

  /**
   * Deterministic, content-addressed event id.
   *
   * A random uuid per payload build deduplicates nothing: WooCommerce binds
   * customer.created to both user_register and woocommerce_created_customer, so a single
   * signup delivers the same event twice, and with a fresh uuid each time MailMunch
   * processes it twice. Hashing the payload content instead means identical states
   * collapse to one Idempotency-Key while genuine changes still produce a new one.
   *
   * updated_at is excluded because it is deliberately "now" on every build.
   *
   * @param string       $topic       WooCommerce webhook topic.
   * @param int          $resource_id Customer or order id.
   * @param array|string $content     Payload to fingerprint, or a marker string.
   */
  protected function event_id_for( $topic, $resource_id, $content ) {
    if ( is_array( $content ) ) {
      unset( $content['event_id'], $content['updated_at'] );
      $content = wp_json_encode( $content );
    }

    $hash = md5( $topic . '|' . (int) $resource_id . '|' . (string) $content );

    // Keep the UUID shape the ingest side already receives — only the derivation changes.
    return sprintf(
      '%s-%s-4%s-%s%s-%s',
      substr( $hash, 0, 8 ),
      substr( $hash, 8, 4 ),
      substr( $hash, 13, 3 ),
      dechex( hexdec( substr( $hash, 16, 1 ) ) & 0x3 | 0x8 ),
      substr( $hash, 17, 3 ),
      substr( $hash, 20, 12 )
    );
  }

  /**
   * Add MailMunch auth + event-type headers for auto-created webhooks.
   */
  public function filter_webhook_http_args( $http_args, $arg, $webhook_id ) {
    if ( ! $this->is_mailmunch_webhook( $webhook_id ) ) {
      return $http_args;
    }

    $token = $this->get_sync_token();
    $webhook = wc_get_webhook( $webhook_id );
    $topic = $webhook ? $webhook->get_topic() : '';

    if ( empty( $http_args['headers'] ) || ! is_array( $http_args['headers'] ) ) {
      $http_args['headers'] = array();
    }

    $http_args['headers']['Authorization'] = 'Bearer ' . $token;
    $http_args['headers']['Content-Type'] = 'application/json';
    $http_args['headers']['X-Mailmunch-Event-Type'] = $topic;
    // Read the option directly — this runs on every webhook delivery, and constructing
    // Mailmunch_Api here would add a blocking remote call to each one.
    $http_args['headers']['X-Mailmunch-Site-Id'] = (string) $this->get_site_id();
    $http_args['timeout'] = 15;

    $body = json_decode( $http_args['body'] ?? '', true );
    if ( ! empty( $body['event_id'] ) ) {
      $http_args['headers']['Idempotency-Key'] = $body['event_id'];
    }

    return $http_args;
  }
}
