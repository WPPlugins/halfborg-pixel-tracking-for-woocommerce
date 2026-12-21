<?php
/**
 * Google Analytics 4 and Google Ads tracking (gtag.js).
 *
 * Loads one Google tag at the top of <head> and sends the WooCommerce funnel to
 * GA4 and Google Ads:
 *
 * - Page-load events (view_item_list, view_item, view_cart, begin_checkout) are
 *   queued during the render and printed on the footer handle, the same way
 *   HALFBORG_PIXEL_Pixel prints the Meta page-load events. Product lists come
 *   from classic shop loops and from Product Collection blocks.
 * - add_to_cart / remove_from_cart are captured server-side on the cart hooks and
 *   held in the WooCommerce session. The next full page render prints them; after
 *   an AJAX cart update the browser collects them from a wc-ajax endpoint instead.
 *   That covers form posts, ?add-to-cart= links and AJAX changes alike, with the
 *   real cart line (variation, quantity, price) rather than whatever the DOM
 *   exposes.
 * - select_item and add_shipping_info / add_payment_info are browser interactions
 *   handled by assets/js/halfborg-google.js, for both the classic checkout and
 *   the Checkout block.
 * - purchase (GA4), the Google Ads purchase conversion and the Ads remarketing
 *   purchase fire on the thank-you page (classic or block order confirmation),
 *   at most once per order.
 *
 * Every gtag event carries an explicit send_to, so GA4 and Ads each get the item
 * format they expect: GA4 items use the SKU, Ads remarketing items use the ID that
 * matches the Merchant Center feed.
 *
 * All JavaScript goes through the WordPress enqueue system; nothing is printed as
 * a raw <script> tag.
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_Google' ) ) :

	/**
	 * HALFBORG_PIXEL_Google Class.
	 */
	class HALFBORG_PIXEL_Google {

		/**
		 * GA4 measurement ID option name (G-XXXXXXX).
		 */
		const GA4_ID_OPTION = 'halfborg_pixel_ga4_id';

		/**
		 * Google Ads tag ID option name (AW-XXXXXXX).
		 */
		const ADS_ID_OPTION = 'halfborg_pixel_gads_id';

		/**
		 * Google Ads purchase conversion label option name.
		 */
		const ADS_LABEL_OPTION = 'halfborg_pixel_gads_purchase_label';

		/**
		 * Option name for where Google Ads counts purchases from ('ads_tag' / 'ga4_import').
		 */
		const ADS_PURCHASE_SOURCE_OPTION = 'halfborg_pixel_gads_purchase_source';

		/**
		 * Option name for the product ID format sent to Ads remarketing.
		 */
		const ADS_ITEM_ID_FORMAT_OPTION = 'halfborg_pixel_gads_item_id_format';

		/**
		 * Option name for how the feed lists variations ('variation' / 'parent').
		 */
		const ADS_VARIATION_IDS_OPTION = 'halfborg_pixel_gads_variation_ids';

		/**
		 * Merchant Center ID option name; empty means no cart data on conversions.
		 */
		const ADS_MERCHANT_ID_OPTION = 'halfborg_pixel_gads_merchant_id';

		/**
		 * Feed country option name (empty = the store's base country).
		 */
		const ADS_FEED_COUNTRY_OPTION = 'halfborg_pixel_gads_feed_country';

		/**
		 * Feed language option name (empty = the site language).
		 */
		const ADS_FEED_LANGUAGE_OPTION = 'halfborg_pixel_gads_feed_language';

		/**
		 * Option name for which order amount is the Ads conversion value.
		 */
		const ADS_VALUE_OPTION = 'halfborg_pixel_gads_conversion_value';

		/**
		 * Enhanced conversions toggle option name ('yes' / 'no').
		 */
		const ENHANCED_CONVERSIONS_OPTION = 'halfborg_pixel_gads_enhanced_conversions';

		/**
		 * Exclude-shop-managers toggle option name ('yes' / 'no', default 'yes').
		 */
		const EXCLUDE_ADMINS_OPTION = 'halfborg_pixel_google_exclude_admins';

		/**
		 * Order meta flag set once the purchase events have been printed.
		 */
		const PURCHASE_META_KEY = '_halfborg_pixel_google_purchase_sent';

		/**
		 * WooCommerce session key holding cart events awaiting the next page render.
		 */
		const SESSION_KEY = 'halfborg_pixel_google_pending';

		/**
		 * wc-ajax action that hands held cart events to the browser after an AJAX
		 * cart update.
		 */
		const AJAX_ACTION = 'halfborg_pixel_google_events';

		/**
		 * Script handle for gtag.js plus the inline consent/config code (head).
		 */
		const TAG_HANDLE = 'halfborg-pixel-gtag';

		/**
		 * Script handle for the interaction helper and queued events (footer).
		 */
		const SCRIPT_HANDLE = 'halfborg-pixel-google';

		/**
		 * Maximum number of items sent in one view_item_list event.
		 */
		const MAX_LIST_ITEMS = 50;

		/**
		 * Singleton instance.
		 *
		 * @var HALFBORG_PIXEL_Google|null
		 */
		private static $instance = null;

		/**
		 * Cached result of is_active() for this request.
		 *
		 * @var bool|null
		 */
		private $active = null;

		/**
		 * gtag() argument lists queued for footer output.
		 *
		 * @var array
		 */
		private $commands = array();

		/**
		 * Products rendered in shop loops on this page, keyed by product ID.
		 *
		 * @var WC_Product[]
		 */
		private $list_products = array();

		/**
		 * Checkout data handed to the browser for add_shipping_info / add_payment_info.
		 *
		 * @var array|null
		 */
		private $checkout = null;

		/**
		 * Cart lines whose quantity change was already reported in this request.
		 *
		 * WC_Cart::add_to_cart() on a line that is already in the cart calls
		 * set_quantity() (reported by on_cart_quantity_update()) and then fires
		 * woocommerce_add_to_cart, which must not report the same add again.
		 *
		 * @var array Cart item key => true.
		 */
		private $quantity_reported = array();

		/**
		 * Returns the shared instance, registering hooks on first call.
		 *
		 * @return HALFBORG_PIXEL_Google
		 */
		public static function instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor. Wires up the hooks.
		 */
		private function __construct() {
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

			// wp_enqueue_scripts runs on wp_head priority 1, so by priority 2 the tag is
			// registered and can be printed straight away, near the top of <head>,
			// instead of waiting for core's head-scripts pass at priority 9.
			add_action( 'wp_head', array( $this, 'print_tag' ), 2 );

			// Products rendered in shop loops, for view_item_list. Flatsome's product
			// shortcode has a layout that only fires the _title hook, so both are
			// hooked; collect_list_product() dedupes by product ID.
			add_action( 'woocommerce_after_shop_loop_item', array( $this, 'collect_list_product' ), 999 );
			add_action( 'woocommerce_after_shop_loop_item_title', array( $this, 'collect_list_product' ), 999 );

			// Products rendered by Product Collection blocks outside product archives
			// (home page grids, related products, cross-sells), where WooCommerce's
			// block-template compatibility layer doesn't fire the loop hooks above.
			add_filter( 'render_block', array( $this, 'collect_block_product' ), 10, 3 );

			add_action( 'woocommerce_add_to_cart', array( $this, 'on_add_to_cart' ), 10, 6 );
			add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'on_cart_quantity_update' ), 10, 4 );
			add_action( 'woocommerce_remove_cart_item', array( $this, 'on_remove_cart_item' ), 10, 2 );

			// wc-ajax rather than REST: WooCommerce only loads the visitor's session (and
			// so the held events) for wc-ajax and frontend requests.
			add_action( 'wc_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_pending_events' ) );

			add_action( 'woocommerce_thankyou', array( $this, 'purchase' ), 10, 1 );

			// Page-load events queue on wp_footer priority 10 and print at 15, the same
			// window HALFBORG_PIXEL_Pixel uses: after the page has rendered (so the shop
			// loops have run) and before core prints the footer scripts at 20.
			add_action( 'wp_footer', array( $this, 'queue_page_events' ), 10 );
			add_action( 'wp_footer', array( $this, 'add_inline_scripts' ), 15 );
		}

		/**
		 * The configured GA4 measurement ID, or empty string.
		 *
		 * @return string
		 */
		public function ga4_id() {
			return (string) get_option( self::GA4_ID_OPTION );
		}

		/**
		 * The configured Google Ads tag ID (AW-...), or empty string.
		 *
		 * @return string
		 */
		public function ads_id() {
			return (string) get_option( self::ADS_ID_OPTION );
		}

		/**
		 * Whether Google tracking should run for this request.
		 *
		 * Off when neither ID is set, and (by default) for shop managers and admins
		 * so the store's own visits stay out of GA4 and Ads.
		 *
		 * @return bool
		 */
		public function is_active() {
			if ( null === $this->active ) {
				$this->active = ( '' !== $this->ga4_id() || '' !== $this->ads_id() )
					&& ! ( 'yes' === get_option( self::EXCLUDE_ADMINS_OPTION, 'yes' ) && current_user_can( 'manage_woocommerce' ) );
			}
			return $this->active;
		}

		/**
		 * Registers and enqueues the Google tag (head) and the helper script (footer).
		 */
		public function enqueue_scripts() {
			if ( ! $this->is_active() ) {
				return;
			}

			$tag_id = '' !== $this->ga4_id() ? $this->ga4_id() : $this->ads_id();

			// $ver = null: no ?ver= on Google's URL. The consent/config code goes in a
			// 'before' inline script because an 'after' one would stop WordPress
			// printing the tag as async.
			wp_register_script(
				self::TAG_HANDLE,
				'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $tag_id ),
				array(),
				null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- third-party URL, a version query would only bust Google's cache.
				array(
					'in_footer' => false,
					'strategy'  => 'async',
				)
			);
			wp_add_inline_script( self::TAG_HANDLE, $this->get_base_code(), 'before' );
			wp_enqueue_script( self::TAG_HANDLE );

			wp_enqueue_script(
				self::SCRIPT_HANDLE,
				HALFBORG_PIXEL_PLUGIN_URL . 'assets/js/halfborg-google.js',
				array(),
				HALFBORG_PIXEL_VERSION,
				true
			);
		}

		/**
		 * Prints the Google tag early in <head>.
		 *
		 * wp_print_scripts() marks the handle as done, so core does not print it a
		 * second time in its own head pass.
		 */
		public function print_tag() {
			if ( $this->is_active() && wp_script_is( self::TAG_HANDLE, 'enqueued' ) ) {
				wp_print_scripts( array( self::TAG_HANDLE ) );
			}
		}

		/**
		 * Builds the dataLayer/gtag bootstrap, consent defaults and config calls.
		 *
		 * @return string JavaScript, ready for wp_add_inline_script().
		 */
		private function get_base_code() {
			$js = "window.dataLayer = window.dataLayer || [];\n"
				. "function gtag(){dataLayer.push(arguments);}\n";

			foreach ( $this->consent_defaults() as $defaults ) {
				$js .= sprintf( "gtag('consent', 'default', %s);\n", wp_json_encode( (object) $defaults ) );
			}

			$js .= "gtag('js', new Date());\n";

			if ( '' !== $this->ga4_id() ) {
				$js .= sprintf( "gtag('config', %s);\n", wp_json_encode( $this->ga4_id() ) );
			}
			if ( '' !== $this->ads_id() ) {
				$ads_config = $this->enhanced_conversions_enabled() ? array( 'allow_enhanced_conversions' => true ) : array();
				$js        .= sprintf( "gtag('config', %s, %s);\n", wp_json_encode( $this->ads_id() ), wp_json_encode( (object) $ads_config ) );
			}

			return $js;
		}

		/**
		 * The Consent Mode defaults set before any tag fires.
		 *
		 * @return array[] Consent default parameter sets.
		 */
		public function consent_defaults() {
			/**
			 * Filters the Consent Mode defaults set before any tag fires.
			 *
			 * Each entry becomes one gtag('consent', 'default', $entry) call. The default
			 * denies storage in the EEA, UK and Switzerland until a consent tool updates
			 * it, and leaves every other region granted. Return an empty array to skip.
			 *
			 * @param array[] $defaults Consent default parameter sets.
			 */
			return (array) apply_filters(
				'halfborg_pixel_google_consent_defaults',
				array(
					array(
						'ad_storage'         => 'denied',
						'analytics_storage'  => 'denied',
						'ad_user_data'       => 'denied',
						'ad_personalization' => 'denied',
						'region'             => array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IS', 'IE', 'IT', 'LV', 'LI', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'CH' ),
						'wait_for_update'    => 500,
					),
				)
			);
		}

		/**
		 * Where Google Ads counts purchases from.
		 *
		 * 'ads_tag' (default): the plugin sends the purchase conversion itself.
		 * 'ga4_import': Google Ads imports the purchase from a linked GA4 property,
		 * so the plugin sends no Ads conversion (browser or server).
		 *
		 * @return string 'ads_tag' or 'ga4_import'.
		 */
		public function purchase_source() {
			return 'ga4_import' === get_option( self::ADS_PURCHASE_SOURCE_OPTION, 'ads_tag' ) ? 'ga4_import' : 'ads_tag';
		}

		/**
		 * Whether enhanced conversions are switched on (and there is an Ads
		 * conversion of the plugin's own to use them).
		 *
		 * @return bool
		 */
		public function enhanced_conversions_enabled() {
			return '' !== $this->ads_id()
				&& 'ads_tag' === $this->purchase_source()
				&& 'yes' === get_option( self::ENHANCED_CONVERSIONS_OPTION, 'no' );
		}

		/**
		 * Queues one gtag() call for footer output.
		 *
		 * @param array $args The gtag() arguments, e.g. array( 'event', 'view_item', $params ).
		 */
		private function queue_command( $args ) {
			$this->commands[] = $args;
		}

		/**
		 * Builds a GA4 event call, or null when no GA4 ID is set.
		 *
		 * @param string $name   GA4 event name.
		 * @param array  $params Event parameters.
		 * @return array|null gtag() arguments.
		 */
		private function ga4_event( $name, $params ) {
			if ( '' === $this->ga4_id() ) {
				return null;
			}
			return array( 'event', $name, array_merge( $params, array( 'send_to' => $this->ga4_id() ) ) );
		}

		/**
		 * Builds a Google Ads remarketing event call, or null when no Ads ID is set.
		 *
		 * @param string $name   Event name (view_item_list, view_item, add_to_cart, purchase).
		 * @param array  $params Event parameters.
		 * @return array|null gtag() arguments.
		 */
		private function ads_event( $name, $params ) {
			if ( '' === $this->ads_id() ) {
				return null;
			}
			return array( 'event', $name, array_merge( $params, array( 'send_to' => $this->ads_id() ) ) );
		}

		/**
		 * Queues each non-null gtag() call.
		 *
		 * @param array ...$calls gtag() argument lists (nulls are skipped).
		 */
		private function queue_calls( ...$calls ) {
			foreach ( $calls as $call ) {
				if ( null !== $call ) {
					$this->queue_command( $call );
				}
			}
		}

		/**
		 * Records a product rendered in a shop loop (view_item_list).
		 */
		public function collect_list_product() {
			global $product;
			if ( ! $product instanceof WC_Product || count( $this->list_products ) >= self::MAX_LIST_ITEMS ) {
				return;
			}
			if ( ! isset( $this->list_products[ $product->get_id() ] ) ) {
				$this->list_products[ $product->get_id() ] = $product;
			}
		}

		/**
		 * Records a product rendered inside a Product Collection block (view_item_list).
		 *
		 * Blocks inside a product template carry the product as postId plus the
		 * collection's queryId in their context; the single product page's own blocks
		 * have no queryId, so they are not mistaken for a list. The collection's
		 * wrapper blocks (the product template itself, pagination) do have a queryId
		 * but inherit the page's own postId, so the queried object is skipped.
		 *
		 * @param string        $block_content Rendered block HTML (returned unchanged).
		 * @param array         $block         Parsed block.
		 * @param WP_Block|null $instance      Block instance.
		 * @return string
		 */
		public function collect_block_product( $block_content, $block, $instance = null ) {
			if ( ! $instance instanceof WP_Block || empty( $instance->context['postId'] ) || ! isset( $instance->context['queryId'] ) ) {
				return $block_content;
			}
			$product_id = (int) $instance->context['postId'];
			if ( get_queried_object_id() === $product_id || isset( $this->list_products[ $product_id ] ) || count( $this->list_products ) >= self::MAX_LIST_ITEMS || 'product' !== get_post_type( $product_id ) ) {
				return $block_content;
			}
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$this->list_products[ $product_id ] = $product;
			}
			return $block_content;
		}

		/**
		 * Queues the page-load events for the current page.
		 */
		public function queue_page_events() {
			if ( ! $this->is_active() ) {
				return;
			}

			$this->queue_pending_cart_events();

			// Purchase normally fires on woocommerce_thankyou. The block order
			// confirmation template only fires that from one of its blocks, so a
			// template edited without it would lose the purchase; this catches it.
			// purchase() is once-per-order, so a page that did fire the hook is unaffected.
			if ( is_wc_endpoint_url( 'order-received' ) ) {
				$this->purchase_from_request();
			}

			if ( is_product() ) {
				$product = wc_get_product( get_queried_object_id() );
				if ( $product ) {
					$value    = $this->price( $product );
					$ads_item = $this->ads_item( $product );
					$this->queue_calls(
						$this->ga4_event(
							'view_item',
							array(
								'currency' => get_woocommerce_currency(),
								'value'    => $value,
								'items'    => array( $this->ga4_item( $product ) ),
							)
						),
						$this->ads_event(
							'view_item',
							array(
								// A variable product is sent as one variation, so value its price.
								'value' => $ads_item['price'],
								'items' => array( $ads_item ),
							)
						)
					);
				}
			}

			if ( ! empty( $this->list_products ) ) {
				$list      = $this->list_context();
				$ga4_items = array();
				$ads_items = array();
				$index     = 0;
				foreach ( $this->list_products as $product ) {
					$ga4_items[] = $this->ga4_item( $product, 1, $this->list_fields( $list, $index++ ) );
					$ads_items[] = $this->ads_item( $product );
				}
				$this->queue_calls(
					$this->ga4_event(
						'view_item_list',
						array(
							'item_list_id'   => $list['id'],
							'item_list_name' => $list['name'],
							'items'          => $ga4_items,
						)
					),
					$this->ads_event( 'view_item_list', array( 'items' => $ads_items ) )
				);
			}

			if ( is_cart() && WC()->cart && ! WC()->cart->is_empty() ) {
				$cart = $this->cart_data();
				$this->queue_calls(
					$this->ga4_event(
						'view_cart',
						array(
							'currency' => $cart['currency'],
							'value'    => $cart['value'],
							'items'    => $cart['items'],
						)
					)
				);
			}

			if ( is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && WC()->cart && ! WC()->cart->is_empty() ) {
				$cart           = $this->cart_data();
				$this->checkout = $cart;
				$this->queue_calls( $this->ga4_event( 'begin_checkout', $cart ) );
			}
		}

		/**
		 * Moves cart events held in the session into this page's queue.
		 *
		 * Only done for real page loads. WooCommerce's classic cart script re-fetches
		 * the cart page by XHR after a remove or update and keeps only the cart markup,
		 * and block scripts fetch pages too, so events printed into those responses
		 * would never run. Browsers mark navigations with Sec-Fetch-Mode: navigate;
		 * anything else (or an X-Requested-With XHR) leaves the events held for
		 * halfborg-google.js to collect via ajax_pending_events().
		 */
		private function queue_pending_cart_events() {
			if ( ! $this->is_page_navigation() ) {
				return;
			}
			foreach ( $this->take_pending_cart_events() as $call ) {
				$this->queue_command( $call );
			}
		}

		/**
		 * Whether this request is the browser loading a page (not a script fetching one).
		 *
		 * Browsers without Sec-Fetch-* headers are treated as navigations unless they
		 * send X-Requested-With.
		 *
		 * @return bool
		 */
		private function is_page_navigation() {
			$requested_with = isset( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) : '';
			if ( 'xmlhttprequest' === strtolower( $requested_with ) ) {
				return false;
			}
			$fetch_mode = isset( $_SERVER['HTTP_SEC_FETCH_MODE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_MODE'] ) ) : '';
			return '' === $fetch_mode || 'navigate' === strtolower( $fetch_mode );
		}

		/**
		 * Returns the cart events held in the session and clears them.
		 *
		 * @return array gtag() argument lists.
		 */
		private function take_pending_cart_events() {
			if ( ! WC()->session ) {
				return array();
			}
			$pending = WC()->session->get( self::SESSION_KEY );
			if ( empty( $pending ) || ! is_array( $pending ) ) {
				return array();
			}
			WC()->session->set( self::SESSION_KEY, null );
			return $pending;
		}

		/**
		 * wc-ajax handler: sends the held cart events to the browser as JSON.
		 *
		 * No nonce: the response is the caller's own events from their own session,
		 * and the only side effect is emptying that queue. A nonce would also go stale
		 * on full-page-cached pages and silently drop the events.
		 */
		public function ajax_pending_events() {
			wp_send_json( $this->is_active() ? $this->take_pending_cart_events() : array() );
		}

		/**
		 * Holds gtag() calls in the session until the next page render prints them.
		 *
		 * @param array ...$calls gtag() argument lists (nulls are skipped).
		 */
		private function hold_for_next_page( ...$calls ) {
			if ( ! WC()->session ) {
				return;
			}
			$pending = WC()->session->get( self::SESSION_KEY );
			$pending = is_array( $pending ) ? $pending : array();
			foreach ( $calls as $call ) {
				if ( null !== $call ) {
					$pending[] = $call;
				}
			}
			WC()->session->set( self::SESSION_KEY, $pending );
		}

		/**
		 * Captures an add to cart (any route: form post, ?add-to-cart= link, AJAX).
		 *
		 * @param string $cart_item_key Cart item key.
		 * @param int    $product_id    Product ID.
		 * @param int    $quantity      Quantity added.
		 * @param int    $variation_id  Variation ID, 0 for simple products.
		 * @param array  $variation     Variation attributes (unused).
		 * @param array  $cart_item_data Extra cart item data (unused).
		 */
		public function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
			if ( isset( $this->quantity_reported[ $cart_item_key ] ) ) {
				unset( $this->quantity_reported[ $cart_item_key ] );
				return;
			}
			$product = wc_get_product( $variation_id ? $variation_id : $product_id );
			if ( $product ) {
				$this->hold_cart_event( 'add_to_cart', $product, $quantity );
			}
		}

		/**
		 * Captures a quantity change on a line already in the cart.
		 *
		 * This is how WooCommerce records adding more of a product that is already in
		 * the cart (the Store API used by the cart blocks never fires
		 * woocommerce_add_to_cart for it), as well as the cart page's quantity
		 * inputs and the cart block's quantity stepper. An increase is reported as
		 * add_to_cart and a decrease as remove_from_cart, each for the difference.
		 * Setting a quantity to 0 removes the line instead, which on_remove_cart_item()
		 * reports.
		 *
		 * @param string  $cart_item_key Cart item key.
		 * @param int     $quantity      New quantity.
		 * @param int     $old_quantity  Previous quantity.
		 * @param WC_Cart $cart          Cart object.
		 */
		public function on_cart_quantity_update( $cart_item_key, $quantity, $old_quantity, $cart ) {
			$delta = (int) $quantity - (int) $old_quantity;
			if ( 0 === $delta || empty( $cart->cart_contents[ $cart_item_key ]['data'] ) ) {
				return;
			}
			$this->quantity_reported[ $cart_item_key ] = true;
			$this->hold_cart_event(
				$delta > 0 ? 'add_to_cart' : 'remove_from_cart',
				$cart->cart_contents[ $cart_item_key ]['data'],
				abs( $delta )
			);
		}

		/**
		 * Captures a cart line removal (cart page link, quantity set to 0, mini-cart).
		 *
		 * Hooked before WooCommerce removes the line, so it is still in the cart.
		 *
		 * @param string  $cart_item_key Cart item key.
		 * @param WC_Cart $cart          Cart object.
		 */
		public function on_remove_cart_item( $cart_item_key, $cart ) {
			if ( empty( $cart->cart_contents[ $cart_item_key ]['data'] ) ) {
				return;
			}
			$line = $cart->cart_contents[ $cart_item_key ];
			$this->hold_cart_event( 'remove_from_cart', $line['data'], $line['quantity'] );
		}

		/**
		 * Holds an add_to_cart (GA4 + Ads) or remove_from_cart (GA4) event for the
		 * next page render or AJAX collection.
		 *
		 * @param string     $name     'add_to_cart' or 'remove_from_cart'.
		 * @param WC_Product $product  Product or variation.
		 * @param int        $quantity Quantity added or removed.
		 */
		private function hold_cart_event( $name, $product, $quantity ) {
			if ( ! $this->is_active() ) {
				return;
			}
			$quantity = max( 1, (int) $quantity );
			$value    = round( $this->price( $product ) * $quantity, 2 );

			$this->hold_for_next_page(
				$this->ga4_event(
					$name,
					array(
						'currency' => get_woocommerce_currency(),
						'value'    => $value,
						'items'    => array( $this->ga4_item( $product, $quantity ) ),
					)
				),
				'add_to_cart' === $name ? $this->ads_event(
					'add_to_cart',
					array(
						'value' => $value,
						'items' => array( $this->ads_item( $product, $quantity ) ),
					)
				) : null
			);
		}

		/**
		 * Queues the purchase events on the thank-you page, once per order.
		 *
		 * @param int $order_id The ID of the order.
		 */
		public function purchase( $order_id ) {
			if ( ! $order_id || ! $this->is_active() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order || $order->has_status( 'failed' ) || $order->get_meta( self::PURCHASE_META_KEY ) ) {
				return;
			}

			// An old order's thank-you page being reopened is not a new purchase. The
			// order is left unflagged; it simply never qualifies.
			if ( ! HALFBORG_PIXEL_Client::instance()->is_recent_order( $order ) ) {
				return;
			}

			// Flag first: a reload of the thank-you page must never count the sale again.
			$order->update_meta_data( self::PURCHASE_META_KEY, time() );
			$order->save();

			$currency  = $order->get_currency();
			$ga4_items = array();
			$ads_items = array();
			foreach ( $order->get_items() as $item ) {
				$product  = $item->get_product();
				$quantity = max( 1, (int) $item->get_quantity() );
				$price    = round( (float) $order->get_item_total( $item, $this->display_prices_include_tax() ), 2 );
				if ( $product ) {
					$ga4_items[] = $this->ga4_item( $product, $quantity, array( 'price' => $price ) );
					$ads_items[] = $this->ads_item( $product, $quantity, $price );
				} else {
					// The product has been deleted since the order was placed.
					$ga4_items[] = array(
						'item_id'   => (string) $item->get_product_id(),
						'item_name' => $item->get_name(),
						'price'     => $price,
						'quantity'  => $quantity,
					);
				}
			}

			$ga4_purchase = array(
				'transaction_id' => (string) $order->get_order_number(),
				'currency'       => $currency,
				'value'          => round( (float) $order->get_total(), 2 ),
				'tax'            => round( (float) $order->get_total_tax(), 2 ),
				'shipping'       => round( (float) $order->get_shipping_total(), 2 ),
				'items'          => $ga4_items,
			);
			$coupons = implode( ',', $order->get_coupon_codes() );
			if ( '' !== $coupons ) {
				$ga4_purchase['coupon'] = $coupons;
			}
			$this->queue_calls( $this->ga4_event( 'purchase', $ga4_purchase ) );

			if ( '' === $this->ads_id() ) {
				return;
			}

			$ads_value = $this->ads_conversion_value( $order );

			// With purchases imported from GA4, Google Ads counts the GA4 purchase and
			// the plugin sends no conversion of its own (remarketing still goes out).
			$label = (string) get_option( self::ADS_LABEL_OPTION );
			if ( '' !== $label && 'ads_tag' === $this->purchase_source() ) {
				if ( $this->enhanced_conversions_enabled() ) {
					$user_data = $this->enhanced_conversion_data( $order );
					if ( ! empty( $user_data ) ) {
						$this->queue_command( array( 'set', 'user_data', $user_data ) );
					}
				}

				$conversion = array(
					'send_to'        => $this->ads_id() . '/' . $label,
					'value'          => $ads_value,
					'currency'       => $currency,
					'transaction_id' => (string) $order->get_order_number(),
				);
				$new_customer = $this->is_new_customer( $order );
				if ( null !== $new_customer ) {
					$conversion['new_customer'] = $new_customer;
				}
				$conversion = array_merge( $conversion, $this->cart_data_params( $order, $ads_items ) );
				$this->queue_command( array( 'event', 'conversion', $conversion ) );
			}

			$this->queue_calls(
				$this->ads_event(
					'purchase',
					array(
						'value' => $ads_value,
						'items' => $ads_items,
					)
				)
			);
		}

		/**
		 * Fires the purchase for the order on the current order-received page, when
		 * the URL carries that order's key (the same check WooCommerce uses before it
		 * shows the order).
		 */
		private function purchase_from_request() {
			$order_id = absint( get_query_var( 'order-received' ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the authorisation here, verified below.
			$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
			$order = $order_id ? wc_get_order( $order_id ) : false;
			if ( $order && '' !== $key && hash_equals( $order->get_order_key(), $key ) ) {
				$this->purchase( $order_id );
			}
		}

		/**
		 * Attaches the browser config and queued gtag() calls to the footer handle.
		 */
		public function add_inline_scripts() {
			if ( ! $this->is_active() || ! wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ) ) {
				return;
			}

			// Loop products for select_item, keyed by product ID (the post-{ID} class
			// on each product card).
			$products = array();
			if ( ! empty( $this->list_products ) ) {
				$list  = $this->list_context();
				$index = 0;
				foreach ( $this->list_products as $id => $product ) {
					$products[ $id ] = $this->ga4_item( $product, 1, $this->list_fields( $list, $index++ ) );
				}
			}

			$config = array(
				'ga4'       => $this->ga4_id(),
				'eventsUrl' => esc_url_raw( WC_AJAX::get_endpoint( self::AJAX_ACTION ) ),
				'products'  => (object) $products,
				'checkout'  => $this->checkout,
			);
			wp_add_inline_script(
				self::SCRIPT_HANDLE,
				'window.halfborgGoogle = ' . wp_json_encode( $config ) . ';',
				'before'
			);

			if ( empty( $this->commands ) ) {
				return;
			}

			$js = "if ( typeof gtag === 'function' ) {\n";
			foreach ( $this->commands as $args ) {
				$js .= "\tgtag(" . implode( ', ', array_map( 'wp_json_encode', $args ) ) . ");\n";
			}
			$js .= '}';

			wp_add_inline_script( self::SCRIPT_HANDLE, $js, 'after' );

			$this->commands = array();
		}

		/**
		 * Builds a GA4 item.
		 *
		 * item_id is the SKU (falling back to the product ID); a variation keeps its
		 * parent's name and categories and reports its attributes as item_variant.
		 *
		 * @param WC_Product $product  Product or variation.
		 * @param int        $quantity Quantity.
		 * @param array      $extra    Fields to add or override (price, index, list).
		 * @return array
		 */
		public function ga4_item( $product, $quantity = 1, $extra = array() ) {
			$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
			$base   = $parent ? $parent : $product;
			$sku    = (string) $product->get_sku();

			$item = array(
				'item_id'   => '' !== $sku ? $sku : (string) $product->get_id(),
				'item_name' => $base->get_name(),
				'price'     => $this->price( $product ),
				'quantity'  => (int) $quantity,
			);

			$categories = wc_get_product_terms(
				$base->get_id(),
				'product_cat',
				array(
					'orderby' => 'parent',
					'order'   => 'ASC',
					'fields'  => 'names',
				)
			);
			foreach ( array_slice( (array) $categories, 0, 5 ) as $i => $name ) {
				$item[ 0 === $i ? 'item_category' : 'item_category' . ( $i + 1 ) ] = html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
			}

			if ( $parent ) {
				$variant = wc_get_formatted_variation( $product, true, false );
				if ( '' !== $variant ) {
					$item['item_variant'] = wp_strip_all_tags( $variant );
				}
			}

			/**
			 * Filters a GA4 item before it is sent.
			 *
			 * @param array      $item    GA4 item.
			 * @param WC_Product $product Product or variation.
			 */
			return apply_filters( 'halfborg_pixel_google_ga4_item', array_merge( $item, $extra ), $product );
		}

		/**
		 * Builds a Google Ads dynamic remarketing item.
		 *
		 * @param WC_Product $product  Product or variation.
		 * @param int        $quantity Quantity.
		 * @param float|null $price    Price override (e.g. the price actually paid).
		 * @return array
		 */
		public function ads_item( $product, $quantity = 1, $price = null ) {
			$feed_product = $this->feed_product( $product );

			return array(
				'id'                       => $this->ads_item_id( $feed_product, $product ),
				'google_business_vertical' => 'retail',
				'quantity'                 => (int) $quantity,
				'price'                    => null === $price ? $this->price( $feed_product ) : $price,
			);
		}

		/**
		 * The order's lines as Ads items, priced at what was actually paid.
		 *
		 * Lines whose product has since been deleted are left out, as they can't be
		 * matched to a feed item.
		 *
		 * @param WC_Order $order Order.
		 * @return array[] Items built by ads_item().
		 */
		public function ads_items_for_order( $order ) {
			$items = array();
			foreach ( $order->get_items() as $item ) {
				$product = $item->get_product();
				if ( ! $product ) {
					continue;
				}
				$items[] = $this->ads_item(
					$product,
					max( 1, (int) $item->get_quantity() ),
					round( (float) $order->get_item_total( $item, $this->display_prices_include_tax() ), 2 )
				);
			}
			return $items;
		}

		/**
		 * The Merchant Center feed's ID, country and language for cart data, or an
		 * empty array when no Merchant Center ID is configured.
		 *
		 * @return array merchant_id, country and language.
		 */
		public function merchant_feed() {
			$merchant_id = (string) get_option( self::ADS_MERCHANT_ID_OPTION );
			if ( '' === $merchant_id ) {
				return array();
			}

			$country = (string) get_option( self::ADS_FEED_COUNTRY_OPTION );
			if ( '' === $country ) {
				$country = WC()->countries->get_base_country();
			}
			$language = (string) get_option( self::ADS_FEED_LANGUAGE_OPTION );
			if ( '' === $language ) {
				$language = strtolower( substr( get_locale(), 0, 2 ) );
			}

			return array(
				'merchant_id' => $merchant_id,
				'country'     => $country,
				'language'    => $language,
			);
		}

		/**
		 * The product that represents $product in the Merchant Center feed.
		 *
		 * When the feed lists variations separately (the default), a variation is
		 * its own feed item and a variable parent, which is not in the feed, is
		 * represented by its default or first in-stock variation. When the feed
		 * lists parent products only, a variation is represented by its parent.
		 *
		 * @param WC_Product $product Product or variation.
		 * @return WC_Product
		 */
		private function feed_product( $product ) {
			if ( 'parent' === get_option( self::ADS_VARIATION_IDS_OPTION, 'variation' ) ) {
				$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
				return $parent ? $parent : $product;
			}

			if ( $product->is_type( 'variable' ) ) {
				$variation = $this->feed_variation( $product );
				return $variation ? $variation : $product;
			}

			return $product;
		}

		/**
		 * A variable product's default variation, else its first in-stock one.
		 *
		 * @param WC_Product_Variable $product Variable product.
		 * @return WC_Product|null
		 */
		private function feed_variation( $product ) {
			$defaults = array();
			foreach ( $product->get_default_attributes() as $name => $value ) {
				$defaults[ 'attribute_' . sanitize_title( $name ) ] = $value;
			}
			if ( $defaults ) {
				$variation_id = ( new WC_Product_Data_Store_CPT() )->find_matching_product_variation( $product, $defaults );
				$variation    = $variation_id ? wc_get_product( $variation_id ) : null;
				if ( $variation && $variation->is_purchasable() ) {
					return $variation;
				}
			}

			foreach ( $product->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( $child && $child->is_purchasable() && $child->is_in_stock() ) {
					return $child;
				}
			}

			return null;
		}

		/**
		 * The feed product's ID as it appears in the Merchant Center feed.
		 *
		 * @param WC_Product $feed_product Product as listed in the feed (see feed_product()).
		 * @param WC_Product $product      Product or variation in the event.
		 * @return string
		 */
		private function ads_item_id( $feed_product, $product ) {
			$id = (string) $feed_product->get_id();

			switch ( get_option( self::ADS_ITEM_ID_FORMAT_OPTION, 'id' ) ) {
				case 'sku':
					$sku = (string) $feed_product->get_sku();
					$id  = '' !== $sku ? $sku : $id;
					break;
				case 'gpf':
					$id = 'woocommerce_gpf_' . $id;
					break;
				case 'gla':
					$id = 'gla_' . $id;
					break;
			}

			/**
			 * Filters the product ID sent to Google Ads remarketing.
			 *
			 * @param string     $id      Feed product ID.
			 * @param WC_Product $product Product or variation in the event.
			 */
			return (string) apply_filters( 'halfborg_pixel_google_ads_item_id', $id, $product );
		}

		/**
		 * The product's display price, rounded to cents.
		 *
		 * @param WC_Product $product Product.
		 * @return float
		 */
		private function price( $product ) {
			return round( (float) wc_get_price_to_display( $product ), 2 );
		}

		/**
		 * Whether the store displays prices including tax (cart/checkout setting).
		 *
		 * @return bool
		 */
		private function display_prices_include_tax() {
			return 'incl' === get_option( 'woocommerce_tax_display_cart' );
		}

		/**
		 * The current cart as GA4 ecommerce parameters.
		 *
		 * @return array currency, value, items and (when applied) coupon.
		 */
		private function cart_data() {
			$items = array();
			$value = 0.0;
			foreach ( WC()->cart->get_cart() as $line ) {
				if ( empty( $line['data'] ) ) {
					continue;
				}
				$quantity = max( 1, (int) $line['quantity'] );
				$item     = $this->ga4_item( $line['data'], $quantity );
				$items[]  = $item;
				$value   += $item['price'] * $quantity;
			}

			$data = array(
				'currency' => get_woocommerce_currency(),
				'value'    => round( $value, 2 ),
				'items'    => $items,
			);
			$coupons = implode( ',', WC()->cart->get_applied_coupons() );
			if ( '' !== $coupons ) {
				$data['coupon'] = $coupons;
			}
			return $data;
		}

		/**
		 * Names the product list on the current page.
		 *
		 * @return array id and name.
		 */
		private function list_context() {
			if ( is_search() ) {
				$name = 'Search results';
			} elseif ( is_product_category() || is_product_tag() ) {
				$name = ( is_product_category() ? 'Category: ' : 'Tag: ' ) . single_term_title( '', false );
			} elseif ( is_shop() ) {
				$name = 'Shop';
			} elseif ( is_product() ) {
				$name = 'Related products';
			} elseif ( is_cart() ) {
				$name = 'Cart cross-sells';
			} elseif ( is_front_page() ) {
				$name = 'Home';
			} else {
				$name = 'Product list';
			}

			/**
			 * Filters the product list name sent with view_item_list and select_item.
			 *
			 * @param string $name List name.
			 */
			$name = (string) apply_filters( 'halfborg_pixel_google_list_name', $name );

			return array(
				'id'   => sanitize_title( $name ),
				'name' => $name,
			);
		}

		/**
		 * The list fields a GA4 item carries inside a product list.
		 *
		 * @param array $list  list_context() result.
		 * @param int   $index Zero-based position in the list.
		 * @return array
		 */
		private function list_fields( $list, $index ) {
			return array(
				'item_list_id'   => $list['id'],
				'item_list_name' => $list['name'],
				'index'          => $index,
			);
		}

		/**
		 * The amount reported as the Google Ads conversion value.
		 *
		 * @param WC_Order $order Order.
		 * @return float
		 */
		public function ads_conversion_value( $order ) {
			$value = (float) $order->get_total();
			if ( 'total_excl_shipping' === get_option( self::ADS_VALUE_OPTION, 'total' ) ) {
				$value -= (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
			}
			return round( max( 0, $value ), 2 );
		}

		/**
		 * The conversions-with-cart-data parameters for the Ads purchase conversion.
		 *
		 * Google Ads reads the sold items only from the conversion event itself (not
		 * from the remarketing purchase), and only with the Merchant Center ID and the
		 * feed's country and language alongside. Empty when no Merchant Center ID is
		 * configured or the order has no items left in the catalogue.
		 *
		 * @param WC_Order $order     Order.
		 * @param array    $ads_items Items built by ads_item().
		 * @return array
		 */
		private function cart_data_params( $order, $ads_items ) {
			$feed = $this->merchant_feed();
			if ( empty( $feed ) || empty( $ads_items ) ) {
				return array();
			}

			$items = array();
			foreach ( $ads_items as $item ) {
				$items[] = array(
					'id'       => $item['id'],
					'quantity' => $item['quantity'],
					'price'    => $item['price'],
				);
			}

			return array(
				'aw_merchant_id'   => (int) $feed['merchant_id'],
				'aw_feed_country'  => $feed['country'],
				'aw_feed_language' => $feed['language'],
				'discount'         => round( (float) $order->get_total_discount(), 2 ),
				'items'            => $items,
			);
		}

		/**
		 * Whether this is the customer's first paid order, or null when unknown.
		 *
		 * @param WC_Order $order Order.
		 * @return bool|null
		 */
		private function is_new_customer( $order ) {
			$email = $order->get_billing_email();
			if ( '' === $email ) {
				return null;
			}
			$previous = wc_get_orders(
				array(
					'billing_email' => $email,
					'status'        => wc_get_is_paid_statuses(),
					'exclude'       => array( $order->get_id() ),
					'limit'         => 1,
					'return'        => 'ids',
				)
			);
			return empty( $previous );
		}

		/**
		 * Builds the enhanced conversions user_data block from the order.
		 *
		 * Identifiers are normalised and SHA-256 hashed here, so the raw values never
		 * reach the page. City, region, postcode and country go unhashed, as Google
		 * expects.
		 *
		 * @param WC_Order $order Order.
		 * @return array
		 */
		private function enhanced_conversion_data( $order ) {
			$data = array();

			$email = $this->normalize_email( $order->get_billing_email() );
			if ( '' !== $email ) {
				$data['sha256_email_address'] = hash( 'sha256', $email );
			}

			$phone = $this->e164_phone( $order->get_billing_phone(), $order->get_billing_country() );
			if ( '' !== $phone ) {
				$data['sha256_phone_number'] = hash( 'sha256', $phone );
			}

			$address = array();
			$hashed  = array(
				'sha256_first_name' => $order->get_billing_first_name(),
				'sha256_last_name'  => $order->get_billing_last_name(),
				'sha256_street'     => $order->get_billing_address_1(),
			);
			foreach ( $hashed as $key => $raw ) {
				$raw = strtolower( trim( (string) $raw ) );
				if ( '' !== $raw ) {
					$address[ $key ] = hash( 'sha256', $raw );
				}
			}
			$plain = array(
				'city'        => $order->get_billing_city(),
				'region'      => $order->get_billing_state(),
				'postal_code' => $order->get_billing_postcode(),
				'country'     => $order->get_billing_country(),
			);
			foreach ( $plain as $key => $raw ) {
				$raw = trim( (string) $raw );
				if ( '' !== $raw ) {
					$address[ $key ] = $raw;
				}
			}
			if ( ! empty( $address ) ) {
				$data['address'] = $address;
			}

			return $data;
		}

		/**
		 * Lowercases and trims an email; strips dots from Gmail local parts, as Google
		 * normalises them.
		 *
		 * @param string $email Raw email.
		 * @return string
		 */
		public function normalize_email( $email ) {
			$email = strtolower( trim( (string) $email ) );
			if ( false === strpos( $email, '@' ) ) {
				return '';
			}
			list( $local, $domain ) = explode( '@', $email, 2 );
			if ( in_array( $domain, array( 'gmail.com', 'googlemail.com' ), true ) ) {
				$local = str_replace( '.', '', $local );
			}
			return $local . '@' . $domain;
		}

		/**
		 * Converts a phone number to E.164 (+6591234567), or empty when it can't.
		 *
		 * A number without a leading + or 00 is treated as national and gets the
		 * billing country's calling code, unless it already starts with that code and
		 * leaves at least 8 digits after it.
		 *
		 * @param string $phone   Raw phone number.
		 * @param string $country Billing country code.
		 * @return string
		 */
		public function e164_phone( $phone, $country ) {
			$phone  = trim( (string) $phone );
			$digits = preg_replace( '/\D/', '', $phone );
			if ( '' === $digits ) {
				return '';
			}
			if ( 0 === strpos( $phone, '+' ) ) {
				return '+' . $digits;
			}
			if ( 0 === strpos( $digits, '00' ) ) {
				return '+' . substr( $digits, 2 );
			}

			$code = WC()->countries ? WC()->countries->get_country_calling_code( $country ) : '';
			if ( is_array( $code ) ) {
				$code = reset( $code );
			}
			$code = preg_replace( '/\D/', '', (string) $code );
			if ( '' === $code ) {
				return '';
			}

			$digits = ltrim( $digits, '0' );
			if ( 0 === strpos( $digits, $code ) && strlen( $digits ) - strlen( $code ) >= 8 ) {
				return '+' . $digits;
			}
			return '+' . $code . $digits;
		}
	}

	HALFBORG_PIXEL_Google::instance();

endif;
