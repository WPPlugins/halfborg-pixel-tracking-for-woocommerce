<?php
/**
 * Halfborg Pixel Tracking Admin Notices
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_Admin_Notices' ) ) :

    /**
     * HALFBORG_PIXEL_Admin_Notices Class.
     */
    class HALFBORG_PIXEL_Admin_Notices {

        /**
         * Constructor.
         */
        public function __construct() {
            add_action( 'admin_notices', array( $this, 'display_configuration_notice' ) );
        }

        /**
         * Display configuration notice if settings are not configured.
         */
        public function display_configuration_notice() {
            // Only show to users who can manage WooCommerce
            if ( ! current_user_can( 'manage_woocommerce' ) ) {
                return;
            }

            // Check if settings are configured
            $access_token = get_option( 'halfborg_pixel_access_token' );
            $pixel_id     = get_option( 'halfborg_pixel_id' );
            $settings_url = admin_url( 'admin.php?page=halfborg-pixel-settings' );
            $settings_link = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'visit the settings page', 'halfborg-pixel-tracking-for-woocommerce' ) . '</a>';

            $google_configured = '' !== (string) get_option( 'halfborg_pixel_ga4_id' ) || '' !== (string) get_option( 'halfborg_pixel_gads_id' );

            $openai_configured = '' !== (string) get_option( 'halfborg_pixel_openai_pixel_id' );

            if ( empty( $pixel_id ) && ! $google_configured && ! $openai_configured ) {
                // Nothing configured: nothing can fire.
                ?>
                <div class="notice notice-warning is-dismissible">
                    <p>
                        <?php
                        echo sprintf(
                            /* translators: %s: Settings page URL */
                            esc_html__( 'Halfborg Pixel Tracking is not fully configured. Please %s to enter the ID of at least one platform.', 'halfborg-pixel-tracking-for-woocommerce' ),
                            $settings_link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        );
                        ?>
                    </p>
                </div>
                <?php
            } elseif ( ! empty( $pixel_id ) && empty( $access_token ) ) {
                // Pixel ID set but no token: browser pixel fires, but the Conversions API
                // (and server/browser deduplication) stays off.
                ?>
                <div class="notice notice-warning is-dismissible">
                    <p>
                        <?php
                        echo sprintf(
                            /* translators: %s: Settings page URL */
                            esc_html__( 'Halfborg Pixel Tracking is running in browser-only mode: the Meta Pixel fires, but no Conversions API Access Token is set, so server-side events and deduplication are disabled. Add your Access Token to enable the Conversions API — %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
                            $settings_link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                        );
                        ?>
                    </p>
                </div>
                <?php
            }
        }
    }

    new HALFBORG_PIXEL_Admin_Notices();

endif;