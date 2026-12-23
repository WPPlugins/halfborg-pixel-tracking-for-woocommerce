<?php
/**
 * ChatGPT Ads (OpenAI) measurement pixel.
 *
 * Loads OpenAI's pixel in the browser and reports the WooCommerce funnel to it:
 * page_viewed, contents_viewed, items_added, checkout_started and order_created.
 * Entirely independent of the Meta and Google classes.
 *
 * - The pixel loader and its init call are an inline-only head script.
 * - Page-load events queue on wp_footer priority 10 and print at 15, the same
 *   window the other platforms use.
 * - Adds to cart are captured from WooCommerce's cart hooks and held in the
 *   session, then printed on the next page load or collected over wc-ajax by
 *   assets/js/halfborg-openai.js. Nothing depends on a nonce, so this works on
 *   full-page-cached pages.
 * - The purchase carries the event ID "order_<order id>". The server-side sender
 *   (HALFBORG_PIXEL_OpenAI_Server) uses the same ID, so OpenAI counts an order
 *   seen by both once.
 * - When switched on in the settings, the customer's details (contact details
 *   hashed) go with the pixel's init call, but only on pages no cache may store: with the purchase on the
 *   thank-you page, and for logged-in customers on the cart, checkout and
 *   account pages.
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_OpenAI' ) ) :

	/**
	 * HALFBORG_PIXEL_OpenAI Class.
	 */
	class HALFBORG_PIXEL_OpenAI {

		/**
		 * Pixel ID option name.
		 */
		const PIXEL_ID_OPTION = 'halfborg_pixel_openai_pixel_id';

		/**
		 * Exclude-shop-staff option name ('yes' / 'no', default 'yes').
		 */
		const EXCLUDE_ADMINS_OPTION = 'halfborg_pixel_openai_exclude_admins';

		/**
		 * Send-customer-details option name ('yes' / 'no', default 'no').
		 */
		const USER_DATA_OPTION = 'halfborg_pixel_openai_user_data';

		/**
		 * Order meta set once the browser purchase has been printed.
		 */
		const PURCHASE_META_KEY = '_halfborg_pixel_openai_purchase_sent';

		/**
		 * WooCommerce session key holding cart events until they can be printed.
		 */
		const SESSION_KEY = 'halfborg_pixel_openai_pending';

		/**
		 * wc-ajax action that hands held cart events to the browser.
		 */
		const AJAX_ACTION = 'halfborg_pixel_openai_events';

		/**
		 * Inline-only script handle for the pixel loader and init call (head).
		 */
		const BASE_HANDLE = 'halfborg-pixel-openai-base';

		/**
		 * Script handle for the cart helper and queued events (footer).
		 */
		const SCRIPT_HANDLE = 'halfborg-pixel-openai';

		/**
		 * OpenAI's pixel SDK.
		 */
		const SDK_URL = 'https://bzrcdn.openai.com/sdk/oaiq.min.js';

		/**
		 * Singleton instance.
		 *
		 * @var HALFBORG_PIXEL_OpenAI|null
		 */
		private static $instance = null;

		/**
		 * Cached result of is_active() for this request.
		 *
		 * @var bool|null
		 */
		private $active = null;

		/**
		 * Events queued for footer output: array( name, data, options ).
		 *
		 * @var array[]
		 */
		private $events = array();

		/**
		 * Customer details of the order whose purchase is queued, for the init call
		 * printed ahead of it.
		 *
		 * @var array
		 */
		private $purchase_user = array();

		/**
		 * Cart lines whose quantity change was already reported in this request.
		 *
		 * WC_Cart::add_to_cart() on a line already in the cart reports through the
		 * quantity hook and then fires woocommerce_add_to_cart for the same add.
		 *
		 * @var array Cart item key => true.
		 */
		private $quantity_reported = array();

		/**
		 * Returns the shared instance, registering hooks on first call.
		 *
		 * @return HALFBORG_PIXEL_OpenAI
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

			add_action( 'woocommerce_add_to_cart', array( $this, 'on_add_to_cart' ), 10, 4 );
			add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'on_cart_quantity_update' ), 10, 4 );

			// wc-ajax rather than REST: WooCommerce only loads the visitor's session
			// (and so the held events) for wc-ajax and frontend requests.
			add_action( 'wc_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_pending_events' ) );

			add_action( 'woocommerce_thankyou', array( $this, 'purchase' ), 10, 1 );

			add_action( 'wp_footer', array( $this, 'queue_page_events' ), 10 );
			add_action( 'wp_footer', array( $this, 'add_inline_scripts' ), 15 );
		}

		/**
		 * The configured pixel ID, or empty string.
		 *
		 * @return string
		 */
		public function pixel_id() {
			return (string) get_option( self::PIXEL_ID_OPTION );
		}

		/**
		 * Whether the pixel should run for this request.
		 *
		 * Off when no pixel ID is set, and (by default) for shop managers and
		 * admins so the store's own visits and test orders stay out of the reports.
		 *
		 * @return bool
		 */
		public function is_active() {
			if ( null === $this->active ) {
				$this->active = '' !== $this->pixel_id()
					&& ! ( 'yes' === get_option( self::EXCLUDE_ADMINS_OPTION, 'yes' ) && current_user_can( 'manage_woocommerce' ) );
			}
			return $this->active;
		}

		/**
		 * Enqueues the pixel (head) and the cart helper script (footer).
		 */
		public function enqueue_scripts() {
			if ( ! $this->is_active() ) {
				return;
			}

			// Inline-only handle (src = false): OpenAI's loader fetches the SDK itself,
			// so enqueueing the SDK as well would load it twice.
			wp_register_script( self::BASE_HANDLE, false, array(), HALFBORG_PIXEL_VERSION, false );
			wp_enqueue_script( self::BASE_HANDLE );
			wp_add_inline_script( self::BASE_HANDLE, $this->get_base_code() );

			wp_enqueue_script(
				self::SCRIPT_HANDLE,
				HALFBORG_PIXEL_PLUGIN_URL . 'assets/js/halfborg-openai.js',
				array(),
				HALFBORG_PIXEL_VERSION,
				true
			);
		}

		/**
		 * Builds OpenAI's pixel loader, the consent default and the init call.
		 *
		 * @return string JavaScript, ready for wp_add_inline_script().
		 */
		private function get_base_code() {
			$js = '!function(w,d,s,u){if(w.oaiq)return;var q=function(){q.q.push(arguments)};q.q=[];w.oaiq=q;'
				. 'var j=d.createElement(s);j.async=1;j.src=u;var f=d.getElementsByTagName(s)[0];f.parentNode.insertBefore(j,f);}'
				. '(window,document,"script",' . wp_json_encode( self::SDK_URL ) . ");\n";

			/**
			 * Filters whether the pixel starts with measurement consent granted.
			 *
			 * OpenAI's pixel treats consent as granted unless told otherwise. Return
			 * false to start it denied: nothing is sent and no cookies are set until
			 * your consent tool calls oaiq("consent", true) in the browser.
			 *
			 * @param bool $granted Whether consent is granted by default.
			 */
			if ( ! apply_filters( 'halfborg_pixel_openai_consent_default', true ) ) {
				$js .= "oaiq(\"consent\", false);\n";
			}

			return $js . $this->init_call( $this->visitor_user_data() );
		}

		/**
		 * Builds an oaiq("init") call. Calling init again on the same page with
		 * customer details is how OpenAI wants details added that weren't known when
		 * the pixel loaded.
		 *
		 * @param array $user Customer details; may be empty.
		 * @return string JavaScript.
		 */
		private function init_call( $user = array() ) {
			$config = array( 'pixelId' => $this->pixel_id() );
			if ( ! empty( $user ) ) {
				$config['user'] = $user;
			}
			// The city and postcode are typed by the customer, so tags are escaped too.
			return sprintf( "oaiq(\"init\", %s);\n", wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) );
		}

		/**
		 * Whether the pixel may be given customer details at all. Off until switched
		 * on, so updating the plugin never starts sending them. Server-side
		 * purchases have their own switch: the Conversions API key.
		 *
		 * @return bool
		 */
		public function user_data_enabled() {
			return 'yes' === get_option( self::USER_DATA_OPTION, 'no' );
		}

		/**
		 * The logged-in customer's details, on the cart, checkout and account pages.
		 *
		 * Everywhere else a page cache may store the page and serve one customer's
		 * details to another visitor, so nothing is added there.
		 *
		 * @return array Empty when there is nothing to send.
		 */
		private function visitor_user_data() {
			if ( ! $this->user_data_enabled() || ! is_user_logged_in() || ! ( is_cart() || is_checkout() || is_account_page() ) ) {
				return array();
			}
			// WooCommerce sets this on its own cart, checkout and account pages. A cart
			// shortcode on some other page doesn't get it, and could be cached.
			if ( ! defined( 'DONOTCACHEPAGE' ) || ! DONOTCACHEPAGE ) {
				return array();
			}
			$customer = new WC_Customer( get_current_user_id() );
			// Without a country there is no telling whether consent can be assumed.
			if ( '' === (string) $customer->get_billing_country() ) {
				return array();
			}
			return $this->pixel_user_data( $customer );
		}

		/**
		 * Customer details for the pixel, or nothing when the setting is off or
		 * consent can't be assumed.
		 *
		 * @param WC_Order|WC_Customer $source Order or customer.
		 * @return array
		 */
		private function pixel_user_data( $source ) {
			if ( ! $this->user_data_enabled() ) {
				return array();
			}

			/**
			 * Filters whether the pixel may be given a customer's details.
			 *
			 * @param bool                 $granted Whether consent is assumed.
			 * @param WC_Order|WC_Customer $source  Order or customer the details come from.
			 */
			$granted = (bool) apply_filters( 'halfborg_pixel_openai_user_data_consent', $this->consent_assumed( $source->get_billing_country() ), $source );

			return $granted ? $this->user_data( $source ) : array();
		}

		/**
		 * Queues one pixel event for footer output.
		 *
		 * @param string $name    Event name.
		 * @param array  $data    Event data.
		 * @param array  $options Event options (event_id); may be empty.
		 */
		private function queue_event( $name, $data, $options = array() ) {
			$this->events[] = $this->event( $name, $data, $options );
		}

		/**
		 * Builds the argument list that follows "measure" in an oaiq() call.
		 *
		 * @param string $name    Event name.
		 * @param array  $data    Event data.
		 * @param array  $options Event options; may be empty.
		 * @return array
		 */
		private function event( $name, $data, $options = array() ) {
			$args = array( $name, $data );
			if ( ! empty( $options ) ) {
				$args[] = $options;
			}
			return $args;
		}

		/**
		 * Queues the page-load events for the current page.
		 */
		public function queue_page_events() {
			if ( ! $this->is_active() ) {
				return;
			}

			if ( $this->is_page_navigation() ) {
				foreach ( $this->take_pending_cart_events() as $args ) {
					$this->events[] = $args;
				}
			}

			$this->queue_event(
				'page_viewed',
				array(
					'type'     => 'contents',
					'contents' => array(
						array(
							'id'           => (string) ( get_queried_object_id() ? get_queried_object_id() : 'page' ),
							'name'         => html_entity_decode( wp_strip_all_tags( wp_get_document_title() ), ENT_QUOTES, 'UTF-8' ),
							'content_type' => 'page',
						),
					),
				)
			);

			// The block order confirmation template only fires woocommerce_thankyou
			// from one of its blocks; this catches a template edited without it.
			// purchase() is once-per-order, so a page that did fire the hook is unaffected.
			if ( is_wc_endpoint_url( 'order-received' ) ) {
				$this->purchase_from_request();
			}

			if ( is_product() ) {
				$product = wc_get_product( get_queried_object_id() );
				if ( $product ) {
					$item = $this->item( $product );
					$this->queue_event(
						'contents_viewed',
						array(
							'type'     => 'contents',
							'amount'   => $item['amount'],
							'currency' => get_woocommerce_currency(),
							'contents' => array( $item ),
						)
					);
				}
			}

			if ( is_checkout() && ! is_wc_endpoint_url( 'order-received' ) && WC()->cart && ! WC()->cart->is_empty() ) {
				$currency = get_woocommerce_currency();
				$items    = array();
				foreach ( WC()->cart->get_cart() as $line ) {
					if ( ! empty( $line['data'] ) && $line['data'] instanceof WC_Product ) {
						$items[] = $this->item( $line['data'], (int) $line['quantity'] );
					}
				}
				$this->queue_event(
					'checkout_started',
					array(
						'type'     => 'contents',
						'amount'   => $this->amount_minor( (float) WC()->cart->get_total( 'edit' ), $currency ),
						'currency' => $currency,
						'contents' => $items,
					)
				);
			}
		}

		/**
		 * Whether this request is the browser loading a page (not a script fetching one).
		 *
		 * WooCommerce's cart script and the cart blocks fetch pages by XHR and keep
		 * only part of the markup, so events printed into those responses would
		 * never run.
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
		 * @return array[] Event argument lists.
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
		 * and the only side effect is emptying that queue. A nonce would also go
		 * stale on full-page-cached pages and silently drop the events.
		 */
		public function ajax_pending_events() {
			wp_send_json( $this->is_active() ? $this->take_pending_cart_events() : array() );
		}

		/**
		 * Captures an add to cart (any route: form post, ?add-to-cart= link, AJAX).
		 *
		 * @param string $cart_item_key Cart item key.
		 * @param int    $product_id    Product ID.
		 * @param int    $quantity      Quantity added.
		 * @param int    $variation_id  Variation ID, 0 for simple products.
		 */
		public function on_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0 ) {
			if ( isset( $this->quantity_reported[ $cart_item_key ] ) ) {
				unset( $this->quantity_reported[ $cart_item_key ] );
				return;
			}
			$product = wc_get_product( $variation_id ? $variation_id : $product_id );
			if ( $product ) {
				$this->hold_items_added( $product, $quantity );
			}
		}

		/**
		 * Captures more of a product that is already in the cart.
		 *
		 * The Store API used by the cart blocks never fires woocommerce_add_to_cart
		 * for that. Only increases are reported, for the difference.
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
			if ( $delta > 0 ) {
				$this->hold_items_added( $cart->cart_contents[ $cart_item_key ]['data'], $delta );
			}
		}

		/**
		 * Holds an items_added event in the session for the next page render or
		 * AJAX collection.
		 *
		 * @param WC_Product $product  Product or variation.
		 * @param int        $quantity Quantity added.
		 */
		private function hold_items_added( $product, $quantity ) {
			if ( ! $this->is_active() || ! WC()->session ) {
				return;
			}
			$quantity = max( 1, (int) $quantity );
			$item     = $this->item( $product, $quantity );

			$pending   = WC()->session->get( self::SESSION_KEY );
			$pending   = is_array( $pending ) ? $pending : array();
			$pending[] = $this->event(
				'items_added',
				array(
					'type'     => 'contents',
					'amount'   => $item['amount'] * $quantity,
					'currency' => get_woocommerce_currency(),
					'contents' => array( $item ),
				)
			);
			WC()->session->set( self::SESSION_KEY, $pending );
		}

		/**
		 * Queues the purchase on the thank-you page, once per order.
		 *
		 * WooCommerce only fires woocommerce_thankyou once it has made sure the visitor
		 * is the customer, so the customer's details can go with it.
		 *
		 * @param int $order_id The ID of the order.
		 */
		public function purchase( $order_id ) {
			$this->queue_purchase( $order_id, true );
		}

		/**
		 * Queues an order's purchase, once per order.
		 *
		 * @param int  $order_id  The ID of the order.
		 * @param bool $with_user Whether the visitor is known to be the order's customer.
		 */
		private function queue_purchase( $order_id, $with_user ) {
			if ( ! $order_id || ! $this->is_active() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order || $order->has_status( 'failed' ) || $order->get_meta( self::PURCHASE_META_KEY ) ) {
				return;
			}

			// An old order's thank-you page being reopened is not a new purchase.
			if ( ! HALFBORG_PIXEL_Client::instance()->is_recent_order( $order ) ) {
				return;
			}

			// Flag first: a reload of the thank-you page must never print it again.
			$order->update_meta_data( self::PURCHASE_META_KEY, time() );
			$order->save();

			if ( $with_user ) {
				$this->purchase_user = $this->pixel_user_data( $order );
			}
			$this->queue_event( 'order_created', $this->order_data( $order ), array( 'event_id' => $this->order_event_id( $order ) ) );
		}

		/**
		 * Fires the purchase for the order on the current order-received page, when
		 * the URL carries that order's key.
		 */
		private function purchase_from_request() {
			$order_id = absint( get_query_var( 'order-received' ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the authorisation here, verified below.
			$key   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
			$order = $order_id ? wc_get_order( $order_id ) : false;
			if ( $order && '' !== $key && hash_equals( $order->get_order_key(), $key ) ) {
				$this->queue_purchase( $order_id, $this->is_order_customer( $order ) );
			}
		}

		/**
		 * Whether this visitor is recognisably the order's customer.
		 *
		 * The order key alone isn't enough to print the customer's details: the link
		 * can be forwarded, and WooCommerce itself asks for a login or an email check
		 * before it shows them.
		 *
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		private function is_order_customer( $order ) {
			if ( $order->get_customer_id() ) {
				return get_current_user_id() === (int) $order->get_customer_id();
			}
			$email = strtolower( trim( (string) $order->get_billing_email() ) );
			return '' !== $email && WC()->customer && strtolower( trim( (string) WC()->customer->get_billing_email() ) ) === $email;
		}

		/**
		 * Attaches the browser config and the queued events to the footer handle.
		 */
		public function add_inline_scripts() {
			if ( ! $this->is_active() || ! wp_script_is( self::SCRIPT_HANDLE, 'enqueued' ) ) {
				return;
			}

			wp_add_inline_script(
				self::SCRIPT_HANDLE,
				'window.halfborgOpenAI = ' . wp_json_encode( array( 'eventsUrl' => esc_url_raw( WC_AJAX::get_endpoint( self::AJAX_ACTION ) ) ) ) . ';',
				'before'
			);

			if ( empty( $this->events ) ) {
				return;
			}

			$js = "if ( typeof oaiq === 'function' ) {\n";
			if ( ! empty( $this->purchase_user ) ) {
				$js .= "\t" . $this->init_call( $this->purchase_user );
			}
			foreach ( $this->events as $args ) {
				$js .= "\toaiq(\"measure\", " . implode( ', ', array_map( 'wp_json_encode', $args ) ) . ");\n";
			}
			$js .= '}';

			wp_add_inline_script( self::SCRIPT_HANDLE, $js, 'after' );

			$this->events = array();
		}

		/**
		 * The event ID shared by the browser and server halves of an order's purchase.
		 *
		 * @param WC_Order $order Order.
		 * @return string
		 */
		public function order_event_id( $order ) {
			return 'order_' . $order->get_id();
		}

		/**
		 * An order as order_created event data. Used by the browser and the server,
		 * so both halves report the same value and items.
		 *
		 * @param WC_Order $order Order.
		 * @return array
		 */
		public function order_data( $order ) {
			$currency = $order->get_currency();
			$incl_tax = 'incl' === get_option( 'woocommerce_tax_display_cart' );
			$items    = array();

			foreach ( $order->get_items() as $line ) {
				$product  = $line->get_product();
				$quantity = max( 1, (int) $line->get_quantity() );
				$amount   = $this->amount_minor( (float) $order->get_item_total( $line, $incl_tax ), $currency );
				if ( $product ) {
					$item             = $this->item( $product, $quantity, $currency );
					$item['amount']   = $amount;
					$item['quantity'] = $quantity;
				} else {
					// The product has been deleted since the order was placed.
					$item = array(
						'id'           => (string) ( $line->get_variation_id() ? $line->get_variation_id() : $line->get_product_id() ),
						'name'         => $line->get_name(),
						'content_type' => 'product',
						'quantity'     => $quantity,
						'amount'       => $amount,
					);
				}
				$items[] = $item;
			}

			$data = array(
				'type'     => 'contents',
				'amount'   => $this->amount_minor( (float) $order->get_total(), $currency ),
				'currency' => $currency,
				'contents' => $items,
			);

			/**
			 * Filters an order's order_created data before it is sent to OpenAI.
			 *
			 * @param array    $data  Event data: type, amount, currency and contents.
			 * @param WC_Order $order Order.
			 */
			return (array) apply_filters( 'halfborg_pixel_openai_order_data', $data, $order );
		}

		/**
		 * Builds one contents[] item for a product.
		 *
		 * @param WC_Product $product  Product or variation.
		 * @param int        $quantity Quantity.
		 * @param string     $currency Currency code; the store's when empty.
		 * @return array id, name, content_type, quantity and amount (per unit).
		 */
		public function item( $product, $quantity = 1, $currency = '' ) {
			$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;

			$item = array(
				'id'           => (string) $product->get_id(),
				'name'         => $parent ? $parent->get_name() : $product->get_name(),
				'content_type' => 'product',
				'quantity'     => max( 1, (int) $quantity ),
				'amount'       => $this->amount_minor( (float) wc_get_price_to_display( $product ), '' !== $currency ? $currency : get_woocommerce_currency() ),
			);

			/**
			 * Filters a contents[] item before it is sent to OpenAI.
			 *
			 * @param array      $item    id, name, content_type, quantity and amount.
			 * @param WC_Product $product Product or variation.
			 */
			return (array) apply_filters( 'halfborg_pixel_openai_item', $item, $product );
		}

		/**
		 * Converts an amount to the integer minor units OpenAI expects (25.99 SGD
		 * is 2599, 500 JPY is 500).
		 *
		 * Follows the currency's own minor unit, not the store's display decimals.
		 *
		 * @param float  $amount   Amount in major units.
		 * @param string $currency ISO 4217 currency code.
		 * @return int
		 */
		public function amount_minor( $amount, $currency ) {
			$currency = strtoupper( (string) $currency );
			$decimals = 2;
			if ( in_array( $currency, array( 'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' ), true ) ) {
				$decimals = 0;
			} elseif ( in_array( $currency, array( 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' ), true ) ) {
				$decimals = 3;
			}

			/**
			 * Filters how many decimal places a currency's minor unit has.
			 *
			 * @param int    $decimals Decimal places (2 for most currencies).
			 * @param string $currency ISO 4217 currency code.
			 */
			$decimals = max( 0, (int) apply_filters( 'halfborg_pixel_openai_currency_decimals', $decimals, $currency ) );

			return (int) round( (float) $amount * pow( 10, $decimals ) );
		}

		/**
		 * Whether consent to share a customer's details can be assumed.
		 *
		 * The plugin can't see what a consent banner recorded. Where the pixel is set
		 * to start without consent, or the customer is in the EEA, the UK or
		 * Switzerland, it is not assumed.
		 *
		 * @param string $country Billing country code.
		 * @return bool
		 */
		public function consent_assumed( $country ) {
			$denied = array( 'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IS', 'IE', 'IT', 'LV', 'LI', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'GB', 'CH' );

			/** This filter is documented in get_base_code() above. */
			return (bool) apply_filters( 'halfborg_pixel_openai_consent_default', true ) && ! in_array( strtoupper( (string) $country ), $denied, true );
		}

		/**
		 * A customer's details as OpenAI expects them: email, phone, names and
		 * customer ID SHA-256 hashed, location as it is. Used by the browser and the
		 * server, so both halves describe the customer the same way.
		 *
		 * @param WC_Order|WC_Customer $source Order or customer.
		 * @return array Field names as the pixel takes them; empty fields left out.
		 */
		public function user_data( $source ) {
			$is_order = $source instanceof WC_Order;
			$email    = (string) $source->get_billing_email();
			$first    = (string) $source->get_billing_first_name();
			$last     = (string) $source->get_billing_last_name();
			$country  = strtoupper( trim( (string) $source->get_billing_country() ) );
			if ( ! $is_order ) {
				$email = '' !== $email ? $email : (string) $source->get_email();
				$first = '' !== $first ? $first : (string) $source->get_first_name();
				$last  = '' !== $last ? $last : (string) $source->get_last_name();
			}
			$customer_id = (int) ( $is_order ? $source->get_customer_id() : $source->get_id() );

			$hashed = array(
				'email_sha256'        => strtolower( trim( $email ) ),
				'phone_number_sha256' => $this->normalize_phone( $source->get_billing_phone(), $country ),
				'external_id_sha256'  => $customer_id > 0 ? (string) $customer_id : '',
				'first_name_sha256'   => $this->normalize_name( $first ),
				'last_name_sha256'    => $this->normalize_name( $last ),
			);
			$user   = array();
			foreach ( $hashed as $field => $value ) {
				if ( '' !== $value ) {
					$user[ $field ] = hash( 'sha256', $value );
				}
			}

			// Value and the longest OpenAI accepts.
			$places = array(
				'country'     => array( $country, 2 ),
				'region'      => array( trim( (string) $source->get_billing_state() ), 128 ),
				'city'        => array( trim( (string) $source->get_billing_city() ), 128 ),
				'postal_code' => array( trim( (string) $source->get_billing_postcode() ), 32 ),
			);
			foreach ( $places as $field => $place ) {
				$length = function_exists( 'mb_strlen' ) ? mb_strlen( $place[0], 'UTF-8' ) : strlen( $place[0] );
				if ( '' !== $place[0] && $length <= $place[1] ) {
					$user[ $field ] = $place[0];
				}
			}
			// OpenAI takes letters, digits, spaces and hyphens in a postcode.
			if ( isset( $user['postal_code'] ) && ! preg_match( '/^[A-Za-z0-9 -]+$/', $user['postal_code'] ) ) {
				unset( $user['postal_code'] );
			}

			/**
			 * Filters a customer's details before they go to OpenAI, from the pixel or
			 * the server. Return an empty array to send none.
			 *
			 * @param array                $user   Details, contact fields already hashed.
			 * @param WC_Order|WC_Customer $source Order or customer.
			 */
			return (array) apply_filters( 'halfborg_pixel_openai_user_data', $user, $source );
		}

		/**
		 * Normalises a phone number as OpenAI asks: digits only, with the country
		 * code and without a leading + or zeroes. Empty when it can't be done.
		 *
		 * @param string $phone   Raw phone number.
		 * @param string $country Billing country code.
		 * @return string 8 to 15 digits, or empty string.
		 */
		private function normalize_phone( $phone, $country ) {
			// The Google class already turns a national number into an international
			// one using the billing country's calling code.
			$digits = ltrim( preg_replace( '/\D/', '', HALFBORG_PIXEL_Google::instance()->e164_phone( $phone, $country ) ), '0' );
			return preg_match( '/^\d{8,15}$/', $digits ) ? $digits : '';
		}

		/**
		 * Normalises a name as OpenAI asks: lowercase, without whitespace or ASCII
		 * punctuation. Accents and other non-ASCII characters are kept.
		 *
		 * @param string $name Raw name.
		 * @return string
		 */
		private function normalize_name( $name ) {
			$name = (string) $name;
			$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
			return (string) preg_replace( '/[\s\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]+/u', '', $name );
		}
	}

	HALFBORG_PIXEL_OpenAI::instance();

endif;
