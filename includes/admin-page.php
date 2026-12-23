<?php
/**
 * Halfborg Pixel Tracking Admin Page
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_Admin_Page' ) ) :

    /**
     * HALFBORG_PIXEL_Admin_Page Class.
     */
    class HALFBORG_PIXEL_Admin_Page {

        /**
         * Facebook's official instructions for setting up the Meta Pixel (and
         * locating its ID in Events Manager).
         */
        const PIXEL_ID_DOC_URL = 'https://www.facebook.com/business/help/952192354843755';

        /**
         * Facebook's official instructions for generating a Conversions API
         * access token.
         */
        const ACCESS_TOKEN_DOC_URL = 'https://developers.facebook.com/docs/marketing-api/conversions-api/get-started/';

        /**
         * Google's instructions for finding a GA4 measurement ID.
         */
        const GA4_ID_DOC_URL = 'https://support.google.com/analytics/answer/9539598';

        /**
         * Google's instructions for setting up Google Ads conversion tracking
         * (where the conversion ID and label come from).
         */
        const ADS_CONVERSION_DOC_URL = 'https://support.google.com/google-ads/answer/6095821';

        /**
         * Google's overview of enhanced conversions.
         */
        const ENHANCED_CONVERSIONS_DOC_URL = 'https://support.google.com/google-ads/answer/9888656';

        /**
         * Google's overview of conversions with cart data.
         */
        const CART_DATA_DOC_URL = 'https://support.google.com/google-ads/answer/9028254';

        /**
         * Google's instructions for setting up access to the Data Manager API
         * (Cloud project, service account, adding it to Google Ads).
         */
        const DATA_MANAGER_DOC_URL = 'https://developers.google.com/data-manager/api/devguides/quickstart/set-up-access';

        /**
         * The Data Manager API's page in the Google Cloud console, where it is enabled.
         */
        const CLOUD_API_URL = 'https://console.cloud.google.com/apis/library/datamanager.googleapis.com';

        /**
         * The Service accounts page in the Google Cloud console.
         */
        const CLOUD_SERVICE_ACCOUNTS_URL = 'https://console.cloud.google.com/iam-admin/serviceaccounts';

        /**
         * The Access and security page in Google Ads, where users are added.
         */
        const ADS_ACCESS_URL = 'https://ads.google.com/aw/accountaccess/users';

        /**
         * The Conversions page in Google Ads.
         */
        const ADS_CONVERSIONS_URL = 'https://ads.google.com/aw/conversions';

        /**
         * OpenAI's instructions for the ChatGPT Ads pixel (and where its ID is found).
         */
        const OPENAI_PIXEL_DOC_URL = 'https://developers.openai.com/ads/measurement-pixel';

        /**
         * OpenAI's instructions for the Conversions API (and creating its key).
         */
        const OPENAI_CAPI_DOC_URL = 'https://developers.openai.com/ads/conversions-api';

        /**
         * Constructor.
         */
        public function __construct() {
            // Add admin menu
            add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
            
            // Register settings
            add_action( 'admin_init', array( $this, 'register_settings' ) );

            add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_script' ) );
        }

        /**
         * Enqueues the script that shows and hides dependent fields, on the
         * plugin's settings screen only.
         *
         * The screen ID's prefix is the translated "WooCommerce" menu title, so the
         * check is on its fixed suffix.
         *
         * @param string $hook Current admin page hook suffix.
         */
        public function enqueue_admin_script( $hook ) {
            $suffix = '_page_halfborg-pixel-settings';
            if ( substr( (string) $hook, -strlen( $suffix ) ) !== $suffix ) {
                return;
            }
            wp_enqueue_script(
                'halfborg-pixel-admin',
                HALFBORG_PIXEL_PLUGIN_URL . 'assets/js/halfborg-admin.js',
                array(),
                HALFBORG_PIXEL_VERSION,
                true
            );
        }

        /**
         * Add admin menu item.
         */
        public function add_admin_menu() {
            add_submenu_page(
                'woocommerce',                              // Parent slug (WooCommerce)
                __( 'Halfborg Pixel Tracking', 'halfborg-pixel-tracking-for-woocommerce' ), // Page title
                __( 'Pixel Tracking', 'halfborg-pixel-tracking-for-woocommerce' ),          // Menu title
                'manage_woocommerce',                       // Capability
                'halfborg-pixel-settings',               // Menu slug
                array( $this, 'display_settings_page' )     // Callback function
            );
        }

        /**
         * Register settings.
         */
        public function register_settings() {
            // Register setting
            register_setting(
                'halfborg_pixel_settings',           // Option group
                'halfborg_pixel_access_token',        // Option name
                array(
                    'sanitize_callback' => 'sanitize_text_field',
                    'default'           => '',
                )
            );
            
            register_setting(
                'halfborg_pixel_settings',           // Option group
                'halfborg_pixel_id',           // Option name
                array(
                    'sanitize_callback' => 'sanitize_text_field',
                    'default'           => '',
                )
            );
            
            // Add settings section
            add_settings_section(
                'halfborg_pixel_section',            // ID
                __( 'Facebook Conversions API Settings', 'halfborg-pixel-tracking-for-woocommerce' ), // Title
                array( $this, 'settings_section_callback' ), // Callback
                'halfborg-pixel-settings'               // Page
            );
            
            // Add settings fields
            add_settings_field(
                'halfborg_pixel_access_token',       // ID
                __( 'Access Token', 'halfborg-pixel-tracking-for-woocommerce' ), // Title
                array( $this, 'access_token_field_callback' ), // Callback
                'halfborg-pixel-settings',              // Page
                'halfborg_pixel_section'             // Section
            );
            
            add_settings_field(
                'halfborg_pixel_id',           // ID
                __( 'Pixel ID', 'halfborg-pixel-tracking-for-woocommerce' ), // Title
                array( $this, 'pixel_id_field_callback' ),  // Callback
                'halfborg-pixel-settings',              // Page
                'halfborg_pixel_section'             // Section
            );

            $this->register_google_settings();
            $this->register_openai_settings();
        }

        /**
         * Registers the ChatGPT Ads settings and their fields.
         */
        private function register_openai_settings() {
            $settings = array(
                'halfborg_pixel_openai_pixel_id'       => array( $this, 'sanitize_openai_pixel_id' ),
                'halfborg_pixel_openai_api_key'        => array( $this, 'sanitize_openai_api_key' ),
                'halfborg_pixel_openai_user_data'      => array( $this, 'sanitize_checkbox' ),
                'halfborg_pixel_openai_exclude_admins' => array( $this, 'sanitize_checkbox' ),
            );
            foreach ( $settings as $option => $sanitize ) {
                register_setting(
                    'halfborg_pixel_settings',
                    $option,
                    array( 'sanitize_callback' => $sanitize )
                );
            }

            // The API key is a secret that only the send job needs, so it is created
            // up front as a non-autoloaded option; later saves keep that.
            if ( false === get_option( 'halfborg_pixel_openai_api_key', false ) ) {
                add_option( 'halfborg_pixel_openai_api_key', '', '', false );
            }

            add_settings_section(
                'halfborg_pixel_openai_section',
                __( 'ChatGPT Ads', 'halfborg-pixel-tracking-for-woocommerce' ),
                array( $this, 'openai_section_callback' ),
                'halfborg-pixel-settings'
            );

            // "server_check" is a row with nothing to save: not a registered setting.
            $fields = array(
                'halfborg_pixel_openai_pixel_id'       => __( 'Pixel ID', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_openai_api_key'        => __( 'Conversions API Key', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_openai_server_check'   => __( 'Connection check', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_openai_user_data'      => __( 'Customer Details in Pixel', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_openai_exclude_admins' => __( 'Exclude Shop Staff', 'halfborg-pixel-tracking-for-woocommerce' ),
            );
            foreach ( $fields as $option => $title ) {
                $args = array( 'option' => $option );
                if ( 'halfborg_pixel_openai_server_check' !== $option ) {
                    $args['label_for'] = $option;
                }
                add_settings_field(
                    $option,
                    $title,
                    array( $this, 'openai_field_callback' ),
                    'halfborg-pixel-settings',
                    'halfborg_pixel_openai_section',
                    $args
                );
            }
        }

        /**
         * ChatGPT Ads section callback.
         */
        public function openai_section_callback() {
            echo '<p>' . esc_html__( 'Loads the ChatGPT Ads pixel on every page and reports page views, product views, adds to cart, checkout starts and purchases. With a Conversions API key, each paid order is also sent from your server, so a sale still counts when the pixel is blocked or the customer never returns from the payment page. Leave the Pixel ID empty to switch ChatGPT Ads tracking off. Remove any pixel snippet you added by hand, or events will be counted twice.', 'halfborg-pixel-tracking-for-woocommerce' ) . '</p>';
        }

        /**
         * Renders one ChatGPT Ads settings field.
         *
         * @param array $args Field arguments; 'option' is the option name.
         */
        public function openai_field_callback( $args ) {
            $option = $args['option'];

            switch ( $option ) {
                case 'halfborg_pixel_openai_pixel_id':
                    $this->text_input( $option, '' );
                    $this->description(
                        /* translators: %s: link to OpenAI's pixel instructions. */
                        __( 'In ChatGPT Ads Manager, open Conversions and copy the ID of your Web Pixel. See %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::OPENAI_PIXEL_DOC_URL, __( "OpenAI's pixel instructions", 'halfborg-pixel-tracking-for-woocommerce' ) )
                    );
                    break;

                case 'halfborg_pixel_openai_api_key':
                    $this->openai_api_key_field( $option );
                    break;

                case 'halfborg_pixel_openai_server_check':
                    $this->openai_check_step();
                    break;

                case 'halfborg_pixel_openai_user_data':
                    $this->checkbox( $option, 'no', __( 'Send customer details with the pixel, to help OpenAI match purchases to ad clicks', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    $this->description( __( 'Sent with each purchase, and for logged-in customers on the cart, checkout and account pages. Email, phone, names and customer ID are SHA-256 hashed before they reach the page; country, state, city and postcode are not. Customers in the EEA, the UK and Switzerland are left out. Server-side purchases include these details whether or not this is on. Make sure your privacy policy covers this.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_openai_exclude_admins':
                    $this->checkbox( $option, 'yes', __( 'Don\'t track logged-in shop managers and administrators', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    $this->description( __( 'Their orders are not sent from the server either. Test in a private window, logged out.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;
            }
        }

        /**
         * The Conversions API key field.
         *
         * The saved key is never printed back: the box is always empty, an empty
         * box keeps the saved key, and a checkbox removes it.
         *
         * @param string $option Option name.
         */
        private function openai_api_key_field( $option ) {
            $saved = '' !== (string) get_option( $option );
            $this->step_done( $saved );

            printf(
                '<input type="password" id="%1$s" name="%1$s" value="" class="regular-text" autocomplete="new-password" spellcheck="false" placeholder="%2$s">',
                esc_attr( $option ),
                $saved ? esc_attr__( 'A key is saved. Enter a new one to replace it.', 'halfborg-pixel-tracking-for-woocommerce' ) : ''
            );
            $this->description(
                /* translators: %s: link to OpenAI's Conversions API instructions. */
                __( 'Optional, for server-side purchases. In ChatGPT Ads Manager, open Conversions and create a Conversions API key for the same pixel. The key is stored on your site and never shown again. See %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                $this->doc_link( self::OPENAI_CAPI_DOC_URL, __( "OpenAI's Conversions API instructions", 'halfborg-pixel-tracking-for-woocommerce' ) )
            );

            if ( $saved ) {
                printf(
                    '<p><label><input type="checkbox" name="%1$s_remove" value="yes"> %2$s</label></p>',
                    esc_attr( $option ),
                    esc_html__( 'Remove the saved key', 'halfborg-pixel-tracking-for-woocommerce' )
                );
            }
        }

        /**
         * The outcome of the ChatGPT Ads connection check, the button to run it
         * again, and the most recent failed order if there is one.
         *
         * The check runs by itself each time the settings are saved (see
         * display_settings_page()).
         */
        private function openai_check_step() {
            if ( ! class_exists( 'HALFBORG_PIXEL_OpenAI_Server' ) ) {
                return;
            }
            $server = HALFBORG_PIXEL_OpenAI_Server::instance();

            if ( ! $server->is_enabled() ) {
                $this->description( __( 'Server-side purchases are off. Enter a Pixel ID and a Conversions API key, then save, and the plugin checks the connection with OpenAI for you.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                return;
            }

            $status = $server->test_status();
            if ( ! $status ) {
                $this->description( __( 'Not checked yet for these settings.', 'halfborg-pixel-tracking-for-woocommerce' ) );
            } elseif ( ! empty( $status['ok'] ) ) {
                $this->step_done( true );
                echo '<p>' . esc_html__( 'OpenAI accepted a test purchase with these settings (nothing was recorded). Paid orders will now be sent about a minute after payment.', 'halfborg-pixel-tracking-for-woocommerce' ) . '</p>';
            } else {
                $this->openai_problem(
                    __( 'OpenAI did not accept the test:', 'halfborg-pixel-tracking-for-woocommerce' ),
                    (string) $status['message'],
                    $server->hint_for( isset( $status['code'] ) ? (int) $status['code'] : -1 )
                );
            }

            printf(
                '<p><a class="button" href="%1$s">%2$s</a> <span class="description">%3$s</span></p>',
                esc_url( $server->test_url() ),
                esc_html__( 'Check again', 'halfborg-pixel-tracking-for-woocommerce' ),
                esc_html__( 'Uses the saved settings, so save any changes first.', 'halfborg-pixel-tracking-for-woocommerce' )
            );

            $error = $server->last_error();
            if ( $error ) {
                $this->openai_problem(
                    sprintf(
                        /* translators: 1: order ID, 2: date and time. */
                        __( 'The last server-side purchase (order %1$s, %2$s) could not be sent:', 'halfborg-pixel-tracking-for-woocommerce' ),
                        (string) $error['order_id'],
                        wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $error['time'] )
                    ),
                    (string) $error['message'],
                    ''
                );
            }
        }

        /**
         * Prints a ChatGPT Ads failure: what to do about it first (when known),
         * then OpenAI's own message for reference.
         *
         * @param string $heading Already-translated lead-in.
         * @param string $message The error as OpenAI (or the plugin) reported it.
         * @param string $hint    Already-translated advice, or empty.
         */
        private function openai_problem( $heading, $message, $hint ) {
            echo '<div class="notice notice-error inline"><p><strong>' . esc_html( $heading ) . '</strong> ';
            if ( '' !== $hint ) {
                echo esc_html( $hint ) . '</p><p class="description">' . esc_html__( 'OpenAI\'s message:', 'halfborg-pixel-tracking-for-woocommerce' ) . ' ';
            }
            echo esc_html( $message ) . '</p></div>';
        }

        /**
         * Sanitizes a ChatGPT Ads pixel ID (letters, digits, dash and underscore).
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_openai_pixel_id( $value ) {
            return substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $value ), 0, 128 );
        }

        /**
         * Sanitizes the Conversions API key.
         *
         * The field is always shown empty, so an empty submission keeps the saved
         * key; the "remove" checkbox clears it. A key with spaces or control
         * characters in it is refused and the saved key kept.
         *
         * WordPress can run a sanitize callback twice on the first save of an
         * option, so this also accepts its own output as input.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_openai_api_key( $value ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php has already verified the settings nonce.
            if ( isset( $_POST['halfborg_pixel_openai_api_key_remove'] ) ) {
                return '';
            }

            $existing = (string) get_option( 'halfborg_pixel_openai_api_key' );
            $value    = trim( (string) $value );
            if ( '' === $value ) {
                return $existing;
            }
            if ( ! preg_match( '/^[\x21-\x7E]{8,512}$/', $value ) ) {
                add_settings_error(
                    'halfborg_pixel_openai_api_key',
                    'halfborg_pixel_bad_openai_api_key',
                    __( 'The ChatGPT Ads Conversions API key was not saved: paste the key exactly as Ads Manager shows it, with no spaces.', 'halfborg-pixel-tracking-for-woocommerce' )
                );
                return $existing;
            }
            return $value;
        }

        /**
         * Registers the Google Analytics 4 / Google Ads settings and their fields.
         */
        private function register_google_settings() {
            $settings = array(
                'halfborg_pixel_ga4_id'                    => array( $this, 'sanitize_ga4_id' ),
                'halfborg_pixel_gads_id'                   => array( $this, 'sanitize_ads_id' ),
                'halfborg_pixel_gads_purchase_label'       => array( $this, 'sanitize_ads_label' ),
                'halfborg_pixel_gads_item_id_format'       => array( $this, 'sanitize_item_id_format' ),
                'halfborg_pixel_gads_variation_ids'        => array( $this, 'sanitize_variation_ids' ),
                'halfborg_pixel_gads_merchant_id'          => array( $this, 'sanitize_merchant_id' ),
                'halfborg_pixel_gads_feed_country'         => array( $this, 'sanitize_feed_country' ),
                'halfborg_pixel_gads_feed_language'        => array( $this, 'sanitize_feed_language' ),
                'halfborg_pixel_gads_conversion_value'     => array( $this, 'sanitize_conversion_value' ),
                'halfborg_pixel_gads_enhanced_conversions' => array( $this, 'sanitize_checkbox' ),
                'halfborg_pixel_google_exclude_admins'     => array( $this, 'sanitize_checkbox' ),
                'halfborg_pixel_gads_purchase_source'      => array( $this, 'sanitize_purchase_source' ),
                'halfborg_pixel_gads_server_enabled'       => array( $this, 'sanitize_checkbox' ),
                'halfborg_pixel_gads_service_account'      => array( $this, 'sanitize_service_account' ),
                'halfborg_pixel_gads_customer_id'          => array( $this, 'sanitize_ads_account_id' ),
                'halfborg_pixel_gads_conversion_action_id' => array( $this, 'sanitize_conversion_action_id' ),
                'halfborg_pixel_gads_login_customer_id'    => array( $this, 'sanitize_ads_account_id' ),
            );
            foreach ( $settings as $option => $sanitize ) {
                register_setting(
                    'halfborg_pixel_settings',
                    $option,
                    array( 'sanitize_callback' => $sanitize )
                );
            }

            // The service account key is a secret that only the send job needs, so it
            // is created up front as a non-autoloaded option; later saves keep that.
            if ( false === get_option( 'halfborg_pixel_gads_service_account', false ) ) {
                add_option( 'halfborg_pixel_gads_service_account', '', '', false );
            }

            add_settings_section(
                'halfborg_pixel_google_section',
                __( 'Google Analytics 4 & Google Ads', 'halfborg-pixel-tracking-for-woocommerce' ),
                array( $this, 'google_section_callback' ),
                'halfborg-pixel-settings'
            );

            // Each field's row carries the conditions it depends on as CSS classes;
            // assets/js/halfborg-admin.js hides a row while any of them is unmet:
            // needs-ads-id (a Google Ads ID is entered), needs-ads-tag (purchases are
            // counted by the Google Ads tag), needs-merchant (a Merchant Center ID is
            // entered) and needs-server (server-side purchases are ticked).
            $ads_id   = 'halfborg-pixel-needs-ads-id';
            $ads_tag  = 'halfborg-pixel-needs-ads-tag';
            $merchant = 'halfborg-pixel-needs-ads-tag halfborg-pixel-needs-merchant';
            $server   = 'halfborg-pixel-needs-ads-tag halfborg-pixel-needs-server';

            $fields = array(
                'halfborg_pixel_ga4_id'                    => array( __( 'GA4 Measurement ID', 'halfborg-pixel-tracking-for-woocommerce' ), '' ),
                'halfborg_pixel_gads_id'                   => array( __( 'Google Ads Conversion ID', 'halfborg-pixel-tracking-for-woocommerce' ), '' ),
                'halfborg_pixel_gads_item_id_format'       => array( __( 'Remarketing Product ID', 'halfborg-pixel-tracking-for-woocommerce' ), $ads_id ),
                'halfborg_pixel_gads_variation_ids'        => array( __( 'Product Variations in Feed', 'halfborg-pixel-tracking-for-woocommerce' ), $ads_id ),
                'halfborg_pixel_gads_purchase_source'      => array( __( 'Google Ads Purchases', 'halfborg-pixel-tracking-for-woocommerce' ), $ads_id ),
                'halfborg_pixel_gads_purchase_label'       => array( __( 'Purchase Conversion Label', 'halfborg-pixel-tracking-for-woocommerce' ), $ads_tag ),
                'halfborg_pixel_gads_conversion_value'     => array( __( 'Conversion Value', 'halfborg-pixel-tracking-for-woocommerce' ), $ads_tag ),
                'halfborg_pixel_gads_enhanced_conversions' => array( __( 'Enhanced Conversions', 'halfborg-pixel-tracking-for-woocommerce' ), $ads_tag ),
                'halfborg_pixel_gads_merchant_id'          => array( __( 'Merchant Center ID', 'halfborg-pixel-tracking-for-woocommerce' ), $ads_tag ),
                'halfborg_pixel_gads_feed_country'         => array( __( 'Feed Country', 'halfborg-pixel-tracking-for-woocommerce' ), $merchant ),
                'halfborg_pixel_gads_feed_language'        => array( __( 'Feed Language', 'halfborg-pixel-tracking-for-woocommerce' ), $merchant ),
                'halfborg_pixel_gads_server_enabled'       => array( __( 'Server-Side Purchases', 'halfborg-pixel-tracking-for-woocommerce' ), $ads_tag ),
                // The server-side rows read as numbered steps, in the order to do them.
                // "server_access" and "server_check" are steps with nothing to save:
                // they are rows here but not registered settings.
                'halfborg_pixel_gads_service_account'      => array( __( 'Step 1: Service account key', 'halfborg-pixel-tracking-for-woocommerce' ), $server ),
                'halfborg_pixel_gads_server_access'        => array( __( 'Step 2: Give it access to Google Ads', 'halfborg-pixel-tracking-for-woocommerce' ), $server ),
                'halfborg_pixel_gads_customer_id'          => array( __( 'Step 3: Google Ads Account ID', 'halfborg-pixel-tracking-for-woocommerce' ), $server ),
                'halfborg_pixel_gads_conversion_action_id' => array( __( 'Step 4: Purchase conversion action', 'halfborg-pixel-tracking-for-woocommerce' ), $server ),
                'halfborg_pixel_gads_login_customer_id'    => array( __( 'Manager Account ID (optional)', 'halfborg-pixel-tracking-for-woocommerce' ), $server ),
                'halfborg_pixel_gads_server_check'         => array( __( 'Step 5: Connection check', 'halfborg-pixel-tracking-for-woocommerce' ), $server ),
                'halfborg_pixel_google_exclude_admins'     => array( __( 'Exclude Shop Staff', 'halfborg-pixel-tracking-for-woocommerce' ), '' ),
            );
            // Rows with no single input for the row's label to point at.
            $unlabelled = array( 'halfborg_pixel_gads_purchase_source', 'halfborg_pixel_gads_server_access', 'halfborg_pixel_gads_server_check' );
            foreach ( $fields as $option => $field ) {
                $args = array(
                    'option' => $option,
                    'class'  => trim( 'halfborg-pixel-row ' . $field[1] ),
                );
                if ( ! in_array( $option, $unlabelled, true ) ) {
                    $args['label_for'] = $option;
                }
                add_settings_field(
                    $option,
                    $field[0],
                    array( $this, 'google_field_callback' ),
                    'halfborg-pixel-settings',
                    'halfborg_pixel_google_section',
                    $args
                );
            }
        }

        /**
         * Google section callback.
         */
        public function google_section_callback() {
            echo '<p>' . esc_html__( 'Loads the Google tag at the top of every page and sends the WooCommerce funnel (product lists, product views, cart, checkout and purchases) to Google Analytics 4 and Google Ads. Leave both IDs empty to switch Google tracking off. Deactivate any other plugin that sends these events to Google, or they will be counted twice.', 'halfborg-pixel-tracking-for-woocommerce' ) . '</p>';

            $this->render_summary_table();
        }

        /**
         * Whether server-side sending is set up but known not to be working: the
         * connection check failed for the saved settings, or the last order failed.
         *
         * @return bool
         */
        private function server_failing() {
            if ( ! class_exists( 'HALFBORG_PIXEL_Google_Server' ) ) {
                return false;
            }
            $server = HALFBORG_PIXEL_Google_Server::instance();
            $status = $server->test_status();
            return ( $status && empty( $status['ok'] ) ) || null !== $server->last_error();
        }

        /**
         * Prints a read-only table of which events go where under the saved settings.
         */
        private function render_summary_table() {
            $ga4    = '' !== (string) get_option( 'halfborg_pixel_ga4_id' );
            $ads    = '' !== (string) get_option( 'halfborg_pixel_gads_id' );
            $label  = '' !== (string) get_option( 'halfborg_pixel_gads_purchase_label' );
            $import = 'ga4_import' === get_option( 'halfborg_pixel_gads_purchase_source', 'ads_tag' );
            $server = class_exists( 'HALFBORG_PIXEL_Google_Server' ) && HALFBORG_PIXEL_Google_Server::instance()->is_enabled();

            $yes = __( 'Sent', 'halfborg-pixel-tracking-for-woocommerce' );
            $no  = '—';

            if ( ! $ads ) {
                $conversion = $no;
            } elseif ( $import ) {
                $conversion = __( 'Not sent: imported from GA4', 'halfborg-pixel-tracking-for-woocommerce' );
            } elseif ( ! $label ) {
                $conversion = __( 'Not sent: no conversion label', 'halfborg-pixel-tracking-for-woocommerce' );
            } elseif ( $server && $this->server_failing() ) {
                $conversion = __( 'Sent from the browser. Server-side sending is failing: see Step 5 below', 'halfborg-pixel-tracking-for-woocommerce' );
            } elseif ( $server ) {
                $conversion = __( 'Sent from the browser and the server', 'halfborg-pixel-tracking-for-woocommerce' );
            } else {
                $conversion = __( 'Sent from the browser', 'halfborg-pixel-tracking-for-woocommerce' );
            }

            $rows = array(
                array( __( 'Product list and product views', 'halfborg-pixel-tracking-for-woocommerce' ), $ga4 ? $yes : $no, $ads ? $yes : $no, $no ),
                array( __( 'Add to cart', 'halfborg-pixel-tracking-for-woocommerce' ), $ga4 ? $yes : $no, $ads ? $yes : $no, $no ),
                array( __( 'Remove from cart, cart view, checkout start, shipping and payment choice', 'halfborg-pixel-tracking-for-woocommerce' ), $ga4 ? $yes : $no, $no, $no ),
                array( __( 'Purchase', 'halfborg-pixel-tracking-for-woocommerce' ), $ga4 ? $yes : $no, $ads ? $yes : $no, $conversion ),
            );

            echo '<h3>' . esc_html__( 'What is being sent', 'halfborg-pixel-tracking-for-woocommerce' ) . '</h3>';
            echo '<table class="widefat striped" style="max-width:900px"><thead><tr>';
            $headings = array(
                __( 'Event', 'halfborg-pixel-tracking-for-woocommerce' ),
                __( 'Google Analytics 4', 'halfborg-pixel-tracking-for-woocommerce' ),
                __( 'Google Ads remarketing', 'halfborg-pixel-tracking-for-woocommerce' ),
                __( 'Google Ads conversion', 'halfborg-pixel-tracking-for-woocommerce' ),
            );
            foreach ( $headings as $heading ) {
                echo '<th scope="col">' . esc_html( $heading ) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ( $rows as $row ) {
                echo '<tr>';
                foreach ( $row as $index => $cell ) {
                    echo 0 === $index ? '<th scope="row">' . esc_html( $cell ) . '</th>' : '<td>' . esc_html( $cell ) . '</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table>';
            echo '<p class="description">' . esc_html__( 'This table shows your saved settings. Save changes to update it.', 'halfborg-pixel-tracking-for-woocommerce' ) . '</p>';
        }

        /**
         * Renders one Google settings field.
         *
         * @param array $args Field arguments; 'option' is the option name.
         */
        public function google_field_callback( $args ) {
            $option = $args['option'];

            switch ( $option ) {
                case 'halfborg_pixel_ga4_id':
                    $this->text_input( $option, 'G-XXXXXXXXXX' );
                    $this->description(
                        /* translators: %s: link to Google's instructions for finding a GA4 measurement ID. */
                        __( 'Your GA4 web stream\'s measurement ID, which starts with G-. See %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::GA4_ID_DOC_URL, __( "Google's instructions", 'halfborg-pixel-tracking-for-woocommerce' ) )
                    );
                    break;

                case 'halfborg_pixel_gads_id':
                    $this->text_input( $option, 'AW-XXXXXXXXX' );
                    $this->description(
                        /* translators: %s: link to Google's conversion tracking setup instructions. */
                        __( 'Your Google Ads tag ID, which starts with AW-. It enables remarketing on its own; add a purchase label below to also record conversions. See %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::ADS_CONVERSION_DOC_URL, __( "Google's conversion tracking instructions", 'halfborg-pixel-tracking-for-woocommerce' ) )
                    );
                    // A helper, not a setting (no name attribute, so it is never
                    // submitted): halfborg-admin.js reads "AW-123/label" out of whatever is
                    // pasted and fills in the Conversion ID and the purchase label.
                    printf(
                        '<details style="margin-top:8px"><summary>%1$s</summary><p class="description">%2$s</p><textarea id="halfborg-pixel-snippet" rows="3" class="large-text code" spellcheck="false" placeholder="%3$s"></textarea><p class="description" id="halfborg-pixel-snippet-result" aria-live="polite"></p></details>',
                        esc_html__( 'Fill these in from the tag snippet', 'halfborg-pixel-tracking-for-woocommerce' ),
                        esc_html__( 'In Google Ads, under Goals > Conversions, open your Purchase conversion action (its Source must be "Website"), open Tag setup and choose to install the tag yourself. Paste the event snippet here and the Conversion ID and Purchase Conversion Label are filled in for you.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        esc_attr( "gtag('event', 'conversion', {'send_to': 'AW-XXXXXXXXX/AbCdEfGhIj'});" )
                    );
                    break;

                case 'halfborg_pixel_gads_purchase_label':
                    $this->text_input( $option, '' );
                    $this->description( __( 'The label of your Purchase conversion action: the part after the slash in send_to "AW-XXXXXXXXX/label".', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_conversion_value':
                    $this->select(
                        $option,
                        'total',
                        array(
                            'total'               => __( 'Order total', 'halfborg-pixel-tracking-for-woocommerce' ),
                            'total_excl_shipping' => __( 'Order total excluding shipping', 'halfborg-pixel-tracking-for-woocommerce' ),
                        )
                    );
                    $this->description( __( 'Which amount Google Ads records as the purchase conversion value. GA4 always receives the order total.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_item_id_format':
                    $this->select(
                        $option,
                        'id',
                        array(
                            'id'  => __( 'Product ID (123)', 'halfborg-pixel-tracking-for-woocommerce' ),
                            'sku' => __( 'SKU', 'halfborg-pixel-tracking-for-woocommerce' ),
                            'gpf' => __( 'WooCommerce Google Product Feed (woocommerce_gpf_123)', 'halfborg-pixel-tracking-for-woocommerce' ),
                            'gla' => __( 'Google for WooCommerce (gla_123)', 'halfborg-pixel-tracking-for-woocommerce' ),
                        )
                    );
                    $this->description( __( 'Must match the product IDs in your Merchant Center feed, or Google Ads cannot match sold and viewed products to it.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_variation_ids':
                    $this->select(
                        $option,
                        'variation',
                        array(
                            'variation' => __( 'Each variation is listed separately', 'halfborg-pixel-tracking-for-woocommerce' ),
                            'parent'    => __( 'Only the parent product is listed', 'halfborg-pixel-tracking-for-woocommerce' ),
                        )
                    );
                    $this->description( __( 'How your Merchant Center feed lists variable products. With separate variations, cart and purchase events send the variation\'s own ID, and a variable product page sends its default (or first in-stock) variation. Products excluded from your feed can never be matched.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_merchant_id':
                    $this->text_input( $option, '123456789' );
                    $this->description(
                        /* translators: %s: link to Google's overview of conversions with cart data. */
                        __( 'Your Google Merchant Center account ID. When set, the purchase conversion also carries the sold products, so Google Ads can report which products sold. Leave empty to switch this off. See %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::CART_DATA_DOC_URL, __( 'About conversions with cart data', 'halfborg-pixel-tracking-for-woocommerce' ) )
                    );
                    break;

                case 'halfborg_pixel_gads_feed_country':
                    $this->text_input( $option, WC()->countries->get_base_country() );
                    $this->description( __( 'The two-letter target country of your Merchant Center feed. Leave empty to use your store\'s country.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_feed_language':
                    $this->text_input( $option, strtolower( substr( get_locale(), 0, 2 ) ) );
                    $this->description( __( 'The two-letter language code of your Merchant Center feed. Leave empty to use your site\'s language.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_enhanced_conversions':
                    $this->checkbox( $option, 'no', __( 'Send hashed customer details (email, phone, name, address) with the purchase conversion', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    $this->description(
                        /* translators: %s: link to Google's enhanced conversions overview. */
                        __( 'Turn on enhanced conversions in your Google Ads conversion settings first. Details are SHA-256 hashed before they reach the page. See %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::ENHANCED_CONVERSIONS_DOC_URL, __( 'About enhanced conversions', 'halfborg-pixel-tracking-for-woocommerce' ) )
                    );
                    break;

                case 'halfborg_pixel_google_exclude_admins':
                    $this->checkbox( $option, 'yes', __( 'Don\'t track logged-in shop managers and administrators', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_purchase_source':
                    $this->radios(
                        $option,
                        'ads_tag',
                        array(
                            'ads_tag'    => array(
                                __( 'Counted by the Google Ads tag (recommended)', 'halfborg-pixel-tracking-for-woocommerce' ),
                                __( 'The plugin sends the purchase conversion to Google Ads itself, which is what enhanced conversions, cart data and server-side purchases need. In Google Ads, under Goals > Conversions, keep this purchase action as Primary. If you also import the purchase from GA4, set that one to Secondary, or every sale is counted twice.', 'halfborg-pixel-tracking-for-woocommerce' ),
                            ),
                            'ga4_import' => array(
                                __( 'Imported from Google Analytics 4', 'halfborg-pixel-tracking-for-woocommerce' ),
                                __( 'Google Ads counts the purchase it imports from your linked GA4 property, so the plugin sends it no purchase conversion of its own (remarketing events are still sent). The conversion label, enhanced conversions, cart data and server-side settings do not apply and are hidden. In Google Ads, keep the GA4 purchase as Primary.', 'halfborg-pixel-tracking-for-woocommerce' ),
                            ),
                        )
                    );
                    break;

                case 'halfborg_pixel_gads_server_enabled':
                    $this->checkbox( $option, 'no', __( 'Also send each paid order to Google Ads from the server', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    $this->description(
                        /* translators: %s: link to Google's Data Manager API access setup instructions. */
                        __( 'Records the purchase even when the browser tag is blocked or the customer never returns from the payment page. Google matches it to the browser conversion by order number, so a sale is counted once. Setting it up takes about ten minutes in Google Cloud and Google Ads; tick the box and follow the five steps that appear. Background: %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::DATA_MANAGER_DOC_URL, __( "Google's setup instructions", 'halfborg-pixel-tracking-for-woocommerce' ) )
                    );
                    break;

                case 'halfborg_pixel_gads_service_account':
                    $this->service_account_field( $option );
                    break;

                case 'halfborg_pixel_gads_server_access':
                    $this->server_access_step();
                    break;

                case 'halfborg_pixel_gads_customer_id':
                    $this->step_done( '' !== (string) get_option( $option ) );
                    $this->text_input( $option, '123-456-7890' );
                    $this->description( __( 'The 10-digit number at the top right of Google Ads, for the account that owns the purchase conversion. Dashes are fine.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_conversion_action_id':
                    $this->step_done( '' !== (string) get_option( $option ) );
                    $this->text_input( $option, 'https://ads.google.com/aw/conversions/detail?...&ctId=1234567890' );
                    $this->description(
                        /* translators: %s: link to the Conversions page in Google Ads. */
                        __( 'In Google Ads, open %s and click the same Purchase conversion action your label above comes from. Its Source must be "Website"; one imported from Google Analytics will not work. Then copy the page address from your browser and paste it here: the plugin keeps the number after ctId=. You can also type that number.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::ADS_CONVERSIONS_URL, __( 'Goals > Conversions', 'halfborg-pixel-tracking-for-woocommerce' ) )
                    );
                    break;

                case 'halfborg_pixel_gads_login_customer_id':
                    $this->text_input( $option, '' );
                    $this->description( __( 'Leave empty unless, in step 2, you added the service account to a manager account instead of the Google Ads account itself. Then enter that manager account\'s 10-digit number.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                    break;

                case 'halfborg_pixel_gads_server_check':
                    $this->server_check_step();
                    break;
            }
        }

        /**
         * Prints a "Done" marker at the top of a setup step that is complete.
         *
         * @param bool $done Whether the step is complete.
         */
        private function step_done( $done ) {
            if ( $done ) {
                echo '<p style="margin:0 0 6px;color:#008a20"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> ' . esc_html__( 'Done', 'halfborg-pixel-tracking-for-woocommerce' ) . '</p>';
            }
        }

        /**
         * Step 2: tells the admin which email address to add to Google Ads.
         *
         * Nothing to save here, and nothing the plugin can tick off by itself: only
         * the connection check in step 5 shows whether the access is in place.
         */
        private function server_access_step() {
            $email = class_exists( 'HALFBORG_PIXEL_Google_Server' ) ? HALFBORG_PIXEL_Google_Server::instance()->service_account_email() : '';
            if ( '' === $email ) {
                $this->description( __( 'Finish step 1 and save. The address to add to Google Ads will be shown here.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                return;
            }

            printf(
                '<p><code id="halfborg-pixel-sa-email">%1$s</code> <button type="button" class="button button-small" data-halfborg-pixel-copy="halfborg-pixel-sa-email" data-copied="%3$s">%2$s</button></p>',
                esc_html( $email ),
                esc_html__( 'Copy', 'halfborg-pixel-tracking-for-woocommerce' ),
                esc_attr__( 'Copied', 'halfborg-pixel-tracking-for-woocommerce' )
            );
            $this->description(
                /* translators: %s: link to the Access and security page in Google Ads. */
                __( 'In Google Ads, open %s, add a user, paste this address and choose Standard access.', 'halfborg-pixel-tracking-for-woocommerce' ),
                $this->doc_link( self::ADS_ACCESS_URL, __( 'Admin > Access and security', 'halfborg-pixel-tracking-for-woocommerce' ) )
            );
        }

        /**
         * Step 5: the outcome of the connection check, the button to run it again,
         * and the most recent failed order if there is one.
         *
         * The check runs by itself each time the settings are saved (see
         * display_settings_page()), so in the usual case there is nothing to click.
         */
        private function server_check_step() {
            if ( ! class_exists( 'HALFBORG_PIXEL_Google_Server' ) ) {
                return;
            }
            $server  = HALFBORG_PIXEL_Google_Server::instance();
            $missing = $server->missing_settings();

            if ( 'yes' !== get_option( 'halfborg_pixel_gads_server_enabled', 'no' ) ) {
                $this->description( __( 'Save your changes and the plugin checks the connection with Google for you.', 'halfborg-pixel-tracking-for-woocommerce' ) );
                return;
            }
            if ( ! empty( $missing ) ) {
                echo '<p><strong>';
                printf(
                    /* translators: %s: comma-separated list of missing settings. */
                    esc_html__( 'Not sending yet. Still needed: %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                    esc_html( implode( ', ', $missing ) )
                );
                echo '</strong></p>';
                return;
            }

            $status = $server->test_status();
            if ( ! $status ) {
                $this->description( __( 'Not checked yet for these settings.', 'halfborg-pixel-tracking-for-woocommerce' ) );
            } elseif ( ! empty( $status['ok'] ) ) {
                $this->step_done( true );
                echo '<p>' . esc_html__( 'Google accepted a test purchase with these settings (nothing was recorded). Paid orders will now be sent about 15 minutes after payment.', 'halfborg-pixel-tracking-for-woocommerce' ) . '</p>';
            } else {
                $this->problem(
                    __( 'Google did not accept the test:', 'halfborg-pixel-tracking-for-woocommerce' ),
                    (string) $status['message'],
                    $server->hint_for( (string) $status['message'] )
                );
            }

            printf(
                '<p><a class="button" href="%1$s">%2$s</a> <span class="description">%3$s</span></p>',
                esc_url( $server->test_url() ),
                esc_html__( 'Check again', 'halfborg-pixel-tracking-for-woocommerce' ),
                esc_html__( 'Uses the saved settings, so save any changes first.', 'halfborg-pixel-tracking-for-woocommerce' )
            );

            $error = $server->last_error();
            if ( $error ) {
                $this->problem(
                    sprintf(
                        /* translators: 1: order ID, 2: date and time. */
                        __( 'The last server-side purchase (order %1$s, %2$s) could not be sent:', 'halfborg-pixel-tracking-for-woocommerce' ),
                        (string) $error['order_id'],
                        wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $error['time'] )
                    ),
                    (string) $error['message'],
                    $server->hint_for( (string) $error['message'] )
                );
            }
        }

        /**
         * Prints a failure: what to do about it first (when known), then Google's
         * own message for reference.
         *
         * @param string $heading Already-translated lead-in.
         * @param string $message The error as Google (or the plugin) reported it.
         * @param string $hint    Already-translated advice, or empty.
         */
        private function problem( $heading, $message, $hint ) {
            echo '<div class="notice notice-error inline"><p><strong>' . esc_html( $heading ) . '</strong> ';
            if ( '' !== $hint ) {
                echo esc_html( $hint ) . '</p><p class="description">' . esc_html__( 'Google\'s message:', 'halfborg-pixel-tracking-for-woocommerce' ) . ' ';
            }
            echo esc_html( $message ) . '</p></div>';
        }

        /**
         * Prints a radio group for an option, each choice with its own explanation.
         *
         * @param string $option  Option name.
         * @param string $default Value when the option is unset.
         * @param array  $choices Value => array( label, explanation ), already translated.
         */
        private function radios( $option, $default, $choices ) {
            $current = (string) get_option( $option, $default );
            if ( ! isset( $choices[ $current ] ) ) {
                $current = $default;
            }
            echo '<fieldset>';
            foreach ( $choices as $value => $choice ) {
                printf(
                    '<p><label><input type="radio" name="%1$s" value="%2$s"%3$s> <strong>%4$s</strong></label></p><p class="description" style="margin:0 0 12px 24px">%5$s</p>',
                    esc_attr( $option ),
                    esc_attr( $value ),
                    checked( $current, $value, false ),
                    esc_html( $choice[0] ),
                    esc_html( $choice[1] )
                );
            }
            echo '</fieldset>';
        }

        /**
         * Step 1: the service account key.
         *
         * The saved key is never printed back: the box is always empty, and the step
         * says which account a key is saved for. halfborg-admin.js copies a chosen
         * key file's contents into the box, so nothing has to be opened and pasted.
         *
         * @param string $option Option name.
         */
        private function service_account_field( $option ) {
            $email = class_exists( 'HALFBORG_PIXEL_Google_Server' ) ? HALFBORG_PIXEL_Google_Server::instance()->service_account_email() : '';
            $this->step_done( '' !== $email );

            if ( '' === $email ) {
                echo '<ol style="margin-top:0">';
                $steps = array(
                    array(
                        /* translators: %s: link to the Data Manager API page in the Google Cloud console. */
                        __( 'In Google Cloud, open %s, pick or create a project, and click Enable.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::CLOUD_API_URL, __( 'the Data Manager API page', 'halfborg-pixel-tracking-for-woocommerce' ) ),
                    ),
                    array(
                        /* translators: %s: link to the Service accounts page in the Google Cloud console. */
                        __( 'In the same project, open %s and create a service account. Any name will do. When asked for a role, choose "Service Usage Consumer".', 'halfborg-pixel-tracking-for-woocommerce' ),
                        $this->doc_link( self::CLOUD_SERVICE_ACCOUNTS_URL, __( 'Service accounts', 'halfborg-pixel-tracking-for-woocommerce' ) ),
                    ),
                    array(
                        __( 'Open the new service account, go to its Keys tab, and choose Add key > Create new key > JSON. A file is downloaded.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        '',
                    ),
                    array(
                        __( 'Choose that file here, then save.', 'halfborg-pixel-tracking-for-woocommerce' ),
                        '',
                    ),
                );
                foreach ( $steps as $step ) {
                    echo '<li>';
                    if ( '' === $step[1] ) {
                        echo esc_html( $step[0] );
                    } else {
                        printf(
                            esc_html( $step[0] ),
                            $step[1] // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in doc_link().
                        );
                    }
                    echo '</li>';
                }
                echo '</ol>';
            } else {
                echo '<p>';
                printf(
                    /* translators: %s: service account email address. */
                    esc_html__( 'A key is saved for %s. It is not shown again. To replace it, choose a new key file.', 'halfborg-pixel-tracking-for-woocommerce' ),
                    '<code>' . esc_html( $email ) . '</code>'
                );
                echo '</p>';
            }

            // The file input has no name, so the file itself is never uploaded; the
            // script reads it in the browser and puts its text in the textarea below.
            printf(
                '<p><input type="file" id="halfborg-pixel-key-file" accept=".json,application/json" data-loaded="%1$s" data-invalid="%2$s"> <span class="description" id="halfborg-pixel-key-file-result" aria-live="polite"></span></p>',
                esc_attr__( 'Key file read. Save changes to store it.', 'halfborg-pixel-tracking-for-woocommerce' ),
                esc_attr__( 'That file is not a service account key. Choose the JSON file downloaded from Google Cloud.', 'halfborg-pixel-tracking-for-woocommerce' )
            );
            printf(
                '<details><summary>%1$s</summary><textarea id="%2$s" name="%2$s" rows="4" class="large-text code" autocomplete="off" spellcheck="false" placeholder="%3$s"></textarea></details>',
                esc_html__( 'Or paste the contents of the file', 'halfborg-pixel-tracking-for-woocommerce' ),
                esc_attr( $option ),
                esc_attr( '{ "type": "service_account", ... }' )
            );

            if ( '' !== $email ) {
                printf(
                    '<p><label><input type="checkbox" name="%1$s_remove" value="yes"> %2$s</label></p>',
                    esc_attr( $option ),
                    esc_html__( 'Remove the saved key', 'halfborg-pixel-tracking-for-woocommerce' )
                );
            }
        }

        /**
         * Prints a text input for an option.
         *
         * @param string $option      Option name.
         * @param string $placeholder Placeholder text.
         */
        private function text_input( $option, $placeholder ) {
            printf(
                '<input type="text" id="%1$s" name="%1$s" value="%2$s" placeholder="%3$s" class="regular-text">',
                esc_attr( $option ),
                esc_attr( (string) get_option( $option ) ),
                esc_attr( $placeholder )
            );
        }

        /**
         * Prints a select for an option.
         *
         * @param string $option  Option name.
         * @param string $default Value when the option is unset.
         * @param array  $choices Value => label.
         */
        private function select( $option, $default, $choices ) {
            $current = (string) get_option( $option, $default );
            printf( '<select id="%1$s" name="%1$s">', esc_attr( $option ) );
            foreach ( $choices as $value => $label ) {
                printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
            }
            echo '</select>';
        }

        /**
         * Prints a yes/no checkbox for an option.
         *
         * @param string $option  Option name.
         * @param string $default 'yes' or 'no' when the option is unset.
         * @param string $label   Already-translated label text.
         */
        private function checkbox( $option, $default, $label ) {
            printf(
                '<label><input type="checkbox" id="%1$s" name="%1$s" value="yes"%2$s> %3$s</label>',
                esc_attr( $option ),
                checked( get_option( $option, $default ), 'yes', false ),
                esc_html( $label )
            );
        }

        /**
         * Prints a field description, with an optional pre-escaped link.
         *
         * @param string $text Already-translated text, with %s where the link goes.
         * @param string $link Escaped anchor markup from doc_link(), or empty.
         */
        private function description( $text, $link = '' ) {
            echo '<p class="description">';
            if ( '' === $link ) {
                echo esc_html( $text );
            } else {
                printf(
                    esc_html( $text ),
                    $link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in doc_link().
                );
            }
            echo '</p>';
        }

        /**
         * Sanitizes a GA4 measurement ID: G- followed by letters and digits, else empty.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_ga4_id( $value ) {
            $value = strtoupper( preg_replace( '/\s+/', '', (string) $value ) );
            return preg_match( '/^G-[A-Z0-9]+$/', $value ) ? $value : '';
        }

        /**
         * Sanitizes a Google Ads tag ID to AW-digits; a bare number gets the AW- prefix.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_ads_id( $value ) {
            $value = strtoupper( preg_replace( '/\s+/', '', (string) $value ) );
            if ( preg_match( '/^\d+$/', $value ) ) {
                $value = 'AW-' . $value;
            }
            return preg_match( '/^AW-\d+$/', $value ) ? $value : '';
        }

        /**
         * Sanitizes a conversion label (letters, digits, dash and underscore).
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_ads_label( $value ) {
            return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $value );
        }

        /**
         * Sanitizes the remarketing product ID format.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_item_id_format( $value ) {
            return in_array( $value, array( 'id', 'sku', 'gpf', 'gla' ), true ) ? $value : 'id';
        }

        /**
         * Sanitizes how the feed lists variations.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_variation_ids( $value ) {
            return 'parent' === $value ? $value : 'variation';
        }

        /**
         * Sanitizes a Merchant Center ID to digits, else empty.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_merchant_id( $value ) {
            $value = preg_replace( '/\s+/', '', (string) $value );
            return preg_match( '/^\d+$/', $value ) ? $value : '';
        }

        /**
         * Sanitizes a feed country to a two-letter uppercase code, else empty.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_feed_country( $value ) {
            $value = strtoupper( trim( (string) $value ) );
            return preg_match( '/^[A-Z]{2}$/', $value ) ? $value : '';
        }

        /**
         * Sanitizes a feed language to a two-letter lowercase code, else empty.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_feed_language( $value ) {
            $value = strtolower( trim( (string) $value ) );
            return preg_match( '/^[a-z]{2}$/', $value ) ? $value : '';
        }

        /**
         * Sanitizes the conversion value choice.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_conversion_value( $value ) {
            return 'total_excl_shipping' === $value ? $value : 'total';
        }

        /**
         * Sanitizes where Google Ads counts purchases from.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_purchase_source( $value ) {
            return 'ga4_import' === $value ? $value : 'ads_tag';
        }

        /**
         * Sanitizes a Google Ads account ID to its 10 digits (dashes and spaces
         * allowed on input), else empty.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_ads_account_id( $value ) {
            $value = preg_replace( '/[\s-]+/', '', (string) $value );
            return preg_match( '/^\d{10}$/', $value ) ? $value : '';
        }

        /**
         * Sanitizes a conversion action ID to digits, else empty.
         *
         * Accepts the address of the conversion action's page in Google Ads, which
         * carries the ID as its ctId parameter, so it can be pasted whole.
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_conversion_action_id( $value ) {
            $value = trim( (string) $value );
            if ( preg_match( '/[?&#;]ctId=(\d+)/i', $value, $match ) ) {
                return $match[1];
            }
            $value = preg_replace( '/\s+/', '', $value );
            return preg_match( '/^\d+$/', $value ) ? $value : '';
        }

        /**
         * Sanitizes the service account key.
         *
         * The field is always shown empty, so an empty submission keeps the saved
         * key; the "remove" checkbox clears it. A pasted key file is reduced to the
         * three fields the plugin uses. Anything that isn't a service account key
         * is refused and the saved key kept.
         *
         * WordPress can run a sanitize callback twice on the first save of an
         * option, so this also accepts its own output as input.
         *
         * @param mixed $value Submitted value.
         * @return string JSON, or empty string.
         */
        public function sanitize_service_account( $value ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php has already verified the settings nonce.
            if ( isset( $_POST['halfborg_pixel_gads_service_account_remove'] ) ) {
                return '';
            }

            $existing = (string) get_option( 'halfborg_pixel_gads_service_account' );
            $value    = trim( (string) $value );
            if ( '' === $value ) {
                return $existing;
            }

            $key = json_decode( $value, true );
            if ( ! is_array( $key ) || empty( $key['client_email'] ) || empty( $key['private_key'] ) || ! is_string( $key['private_key'] ) || false === strpos( $key['private_key'], 'PRIVATE KEY' ) ) {
                add_settings_error(
                    'halfborg_pixel_gads_service_account',
                    'halfborg_pixel_bad_service_account',
                    __( 'The service account key was not saved: paste the whole JSON key file downloaded from Google Cloud.', 'halfborg-pixel-tracking-for-woocommerce' )
                );
                return $existing;
            }

            return (string) wp_json_encode(
                array(
                    'client_email'   => sanitize_email( (string) $key['client_email'] ),
                    'private_key'    => $key['private_key'],
                    'private_key_id' => isset( $key['private_key_id'] ) ? sanitize_text_field( (string) $key['private_key_id'] ) : '',
                )
            );
        }

        /**
         * Sanitizes a checkbox to 'yes' / 'no' (an unticked box submits nothing).
         *
         * @param mixed $value Submitted value.
         * @return string
         */
        public function sanitize_checkbox( $value ) {
            return 'yes' === $value ? 'yes' : 'no';
        }
        
        /**
         * Settings section callback.
         */
        public function settings_section_callback() {
            echo '<p>' . esc_html__( 'Configure the settings for sending data to the Facebook Conversions API.', 'halfborg-pixel-tracking-for-woocommerce' ) . '</p>';
        }
        
        /**
         * Builds an escaped anchor to an official Facebook instruction page.
         *
         * Opens in a new tab so admins don't lose unsaved settings.
         *
         * @param string $url  Documentation URL.
         * @param string $text Already-translated link text.
         * @return string Escaped anchor markup.
         */
        private function doc_link( $url, $text ) {
            return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">'
                . esc_html( $text ) . '</a>';
        }

        /**
         * Access token field callback.
         */
        public function access_token_field_callback() {
            $access_token = get_option( 'halfborg_pixel_access_token' );
            $link         = $this->doc_link(
                self::ACCESS_TOKEN_DOC_URL,
                __( "Facebook's instructions for generating an access token", 'halfborg-pixel-tracking-for-woocommerce' )
            );
            ?>
            <input type="text" id="halfborg_pixel_access_token" name="halfborg_pixel_access_token" value="<?php echo esc_attr( $access_token ); ?>" class="regular-text">
            <p class="description">
                <?php
                printf(
                    /* translators: %s: link to Facebook's official Conversions API access token instructions. */
                    esc_html__( 'Enter your Facebook Conversions API Access Token. In Events Manager, open your pixel, then Settings > Conversions API > Generate access token. See %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                    $link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in doc_link().
                );
                ?>
            </p>
            <?php
        }

        /**
         * Pixel ID field callback.
         */
        public function pixel_id_field_callback() {
            $pixel_id = get_option( 'halfborg_pixel_id' );
            $link     = $this->doc_link(
                self::PIXEL_ID_DOC_URL,
                __( "Facebook's instructions for setting up the Meta Pixel", 'halfborg-pixel-tracking-for-woocommerce' )
            );
            ?>
            <input type="text" id="halfborg_pixel_id" name="halfborg_pixel_id" value="<?php echo esc_attr( $pixel_id ); ?>" class="regular-text">
            <p class="description">
                <?php
                printf(
                    /* translators: %s: link to Facebook's official Meta Pixel setup instructions. */
                    esc_html__( 'Enter your Facebook Pixel ID. You can find it in Events Manager under Data Sources, next to your pixel name. See %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                    $link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in doc_link().
                );
                ?>
            </p>
            <?php
        }
        
        /**
         * Display settings page.
         */
        public function display_settings_page() {
            ?>
            <div class="wrap">
                <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
                <?php
                // WordPress only prints these by itself on screens under Settings.
                settings_errors();

                // Straight after a save, check the server-side settings with Google so
                // the page that comes back already says whether they work. Nothing is
                // read from the request but the flag WordPress adds after saving, and
                // the check only validates: it records nothing.
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                if ( isset( $_GET['settings-updated'] ) && class_exists( 'HALFBORG_PIXEL_Google_Server' ) ) {
                    $server = HALFBORG_PIXEL_Google_Server::instance();
                    $status = $server->test_status();
                    // Run it for settings not checked yet, and again after a failure:
                    // the fix is often made in Google Ads, with nothing changed here.
                    if ( 'yes' === get_option( 'halfborg_pixel_gads_server_enabled', 'no' ) && empty( $server->missing_settings() ) && ( ! $status || empty( $status['ok'] ) ) ) {
                        $server->run_test();
                    }
                }
                // The same for the ChatGPT Ads Conversions API key.
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                if ( isset( $_GET['settings-updated'] ) && class_exists( 'HALFBORG_PIXEL_OpenAI_Server' ) ) {
                    $openai_server = HALFBORG_PIXEL_OpenAI_Server::instance();
                    $openai_status = $openai_server->test_status();
                    if ( $openai_server->is_enabled() && ( ! $openai_status || empty( $openai_status['ok'] ) ) ) {
                        $openai_server->run_test();
                    }
                }
                ?>
                <form method="post" action="options.php">
                    <?php
                    settings_fields( 'halfborg_pixel_settings' );
                    do_settings_sections( 'halfborg-pixel-settings' );
                    submit_button();
                    ?>
                </form>
            </div>
            <?php
        }
    }

    new HALFBORG_PIXEL_Admin_Page();

endif;