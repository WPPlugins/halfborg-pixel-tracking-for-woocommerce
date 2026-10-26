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
         * Constructor.
         */
        public function __construct() {
            // Add admin menu
            add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
            
            // Register settings
            add_action( 'admin_init', array( $this, 'register_settings' ) );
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
            );
            foreach ( $settings as $option => $sanitize ) {
                register_setting(
                    'halfborg_pixel_settings',
                    $option,
                    array( 'sanitize_callback' => $sanitize )
                );
            }

            add_settings_section(
                'halfborg_pixel_google_section',
                __( 'Google Analytics 4 & Google Ads', 'halfborg-pixel-tracking-for-woocommerce' ),
                array( $this, 'google_section_callback' ),
                'halfborg-pixel-settings'
            );

            $fields = array(
                'halfborg_pixel_ga4_id'                    => __( 'GA4 Measurement ID', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_id'                   => __( 'Google Ads Conversion ID', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_purchase_label'       => __( 'Purchase Conversion Label', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_conversion_value'     => __( 'Conversion Value', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_item_id_format'       => __( 'Remarketing Product ID', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_variation_ids'        => __( 'Product Variations in Feed', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_merchant_id'          => __( 'Merchant Center ID', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_feed_country'         => __( 'Feed Country', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_feed_language'        => __( 'Feed Language', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_gads_enhanced_conversions' => __( 'Enhanced Conversions', 'halfborg-pixel-tracking-for-woocommerce' ),
                'halfborg_pixel_google_exclude_admins'     => __( 'Exclude Shop Staff', 'halfborg-pixel-tracking-for-woocommerce' ),
            );
            foreach ( $fields as $option => $title ) {
                add_settings_field(
                    $option,
                    $title,
                    array( $this, 'google_field_callback' ),
                    'halfborg-pixel-settings',
                    'halfborg_pixel_google_section',
                    array(
                        'option'    => $option,
                        'label_for' => $option,
                    )
                );
            }
        }

        /**
         * Google section callback.
         */
        public function google_section_callback() {
            echo '<p>' . esc_html__( 'Loads the Google tag at the top of every page and sends the WooCommerce funnel (product lists, product views, cart, checkout and purchases) to Google Analytics 4 and Google Ads. Leave both IDs empty to switch Google tracking off. Deactivate any other plugin that sends these events to Google, or they will be counted twice.', 'halfborg-pixel-tracking-for-woocommerce' ) . '</p>';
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