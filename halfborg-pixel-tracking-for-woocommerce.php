<?php
/**
 * Plugin Name:       Halfborg Pixel Tracking for WooCommerce
 * Plugin URI:        https://halfborg.com/facebook-conversion-api-plugin-for-woocommerce/
 * Description:       Sends WooCommerce e-commerce events to the Meta Pixel and Conversions API, Google Analytics 4, Google Ads and ChatGPT Ads.
 * Version:           1.5.1
 * Author:            alexhalfborg
 * Author URI:        https://halfborg.com/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       halfborg-pixel-tracking-for-woocommerce
 * Requires Plugins:  woocommerce
 * WC requires at least: 6.0
 * WC tested up to:   8.0
 * HPOS compatible: true
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants.
define( 'HALFBORG_PIXEL_VERSION', '1.5.1' );
define( 'HALFBORG_PIXEL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'HALFBORG_PIXEL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Checks if WooCommerce is active.
 * If not, displays an admin notice and deactivates the plugin.
 */
function halfborg_pixel_check_woocommerce_active() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'halfborg_pixel_woocommerce_not_active_notice' );
		deactivate_plugins( plugin_basename( __FILE__ ) );
		// Check nonce before processing GET parameters
		if ( isset( $_GET['activate'] ) && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_key( $_GET['_wpnonce'] ), 'activate-plugin_' . plugin_basename( __FILE__ ) ) ) {
			unset( $_GET['activate'] );
		}
	}
}
add_action( 'admin_init', 'halfborg_pixel_check_woocommerce_active' );

/**
 * Admin notice if WooCommerce is not active.
 */
function halfborg_pixel_woocommerce_not_active_notice() {
	?>
	<div class="error">
		<p><?php echo esc_html('Halfborg Pixel Tracking for WooCommerce requires WooCommerce to be installed and active. The plugin has been deactivated.'); ?></p>
	</div>
	<?php
}

/**
 * Flags that the plugin was just activated, so we can redirect once on the next admin_init.
 */
function halfborg_pixel_activate() {
	set_transient( 'halfborg_pixel_activation_redirect', true, 30 );
}
register_activation_hook( __FILE__, 'halfborg_pixel_activate' );

/**
 * Redirects to the settings screen after a single-plugin activation.
 * Skips bulk/network activation and cases where WooCommerce isn't active.
 */
function halfborg_pixel_maybe_redirect_after_activation() {
	if ( ! get_transient( 'halfborg_pixel_activation_redirect' ) ) {
		return;
	}
	delete_transient( 'halfborg_pixel_activation_redirect' );

	// No nonce check: this is not form processing. The redirect is gated on the
	// transient above, which we set ourselves in the activation hook and have just
	// deleted, so it fires at most once. `activate-multi` is merely WordPress core's
	// marker for a bulk activation -- its presence is checked, never its value -- and
	// suppresses the redirect so we don't hijack a multi-plugin activation.
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( wp_doing_ajax() || isset( $_GET['activate-multi'] ) || ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	wp_safe_redirect( admin_url( 'admin.php?page=halfborg-pixel-settings' ) );
	exit;
}
add_action( 'admin_init', 'halfborg_pixel_maybe_redirect_after_activation' );

/**
 * Declare compatibility with WooCommerce HPOS (High-Performance Order Storage).
 */
function halfborg_pixel_declare_hpos_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
			'custom_order_tables',
			__FILE__,
			true
		);
	}
}
add_action( 'before_woocommerce_init', 'halfborg_pixel_declare_hpos_compatibility' );

/**
 * Add a Settings link to the plugin's action links on the Plugins screen.
 *
 * @param string[] $links Existing action links.
 * @return string[] Links with the Settings link prepended.
 */
function halfborg_pixel_plugin_action_links( $links ) {
	$settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=halfborg-pixel-settings' ) ) . '">'
		. esc_html__( 'Settings', 'halfborg-pixel-tracking-for-woocommerce' ) . '</a>';
	array_unshift( $links, $settings_link );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'halfborg_pixel_plugin_action_links' );

/**
 * Load plugin files.
 */
function halfborg_pixel_load_plugin() {
	// Only load if WooCommerce is active
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/admin-page.php';
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/admin-notices.php';
	// Load the shared client before the classes that depend on it.
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/client.php';
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/event-handler.php';
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/pixel.php';
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/events.php';
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/google.php';
	// Server-side Google Ads purchases build on the Google class.
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/google-server.php';
	// ChatGPT Ads: the pixel, then the server-side sender that builds on it.
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/openai.php';
	require_once HALFBORG_PIXEL_PLUGIN_DIR . 'includes/openai-server.php';
}
add_action( 'init', 'halfborg_pixel_load_plugin', 15 );

?>