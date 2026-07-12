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