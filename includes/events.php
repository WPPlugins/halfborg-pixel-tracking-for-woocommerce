<?php
/**
 * Non-order funnel events: ViewContent, InitiateCheckout, AddToCart.
 *
 * ViewContent and InitiateCheckout are page-load events: a single render both
 * sends the CAPI event and queues the matching browser pixel (shared event_id),
 * so Meta deduplicates. AddToCart is browser-initiated (the event_id is minted in
 * JS, fired via fbq, then reported here) so this class exposes a REST endpoint
 * that sends the CAPI half with the same id.
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_Events' ) ) :

	/**
	 * HALFBORG_PIXEL_Events Class.
	 */
	class HALFBORG_PIXEL_Events {

		/**
		 * Guard so ViewContent fires at most once per request.
		 *
		 * @var bool
		 */
		private $view_content_done = false;

		/**
		 * Guard so InitiateCheckout fires at most once per request.
		 *
		 * @var bool
		 */
		private $initiate_checkout_done = false;

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_action( 'wp_footer', array( $this, 'maybe_view_content' ), 10 );
			add_action( 'wp_footer', array( $this, 'maybe_initiate_checkout' ), 10 );
			add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		}

		/**
		 * Fires ViewContent (CAPI + browser) on a single product page.
		 */
		public function maybe_view_content() {
			if ( $this->view_content_done || ! function_exists( 'is_product' ) || ! is_product() ) {
				return;
			}

			$product = wc_get_product( get_queried_object_id() );
			if ( ! $product ) {
				return;
			}
			$this->view_content_done = true;

			$custom_data = array(
				'content_ids'  => array( (string) $product->get_id() ),
				'content_name' => $product->get_name(),
				'content_type' => 'product',
				'value'        => (string) wc_get_price_to_display( $product ),
				'currency'     => get_woocommerce_currency(),
			);

			$this->dispatch( 'ViewContent', wp_generate_uuid4(), $custom_data );
		}

		/**
		 * Fires InitiateCheckout (CAPI + browser) on the checkout page.
		 */
		public function maybe_initiate_checkout() {
			if ( $this->initiate_checkout_done || ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
				return;
			}
			if ( is_wc_endpoint_url( 'order-received' ) ) {
				return;
			}
			if ( ! WC()->cart || WC()->cart->is_empty() ) {
				return;
			}
			$this->initiate_checkout_done = true;

			$content_ids = array();
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				$content_ids[] = (string) $cart_item['product_id'];
			}

			$custom_data = array(
				'content_ids'  => $content_ids,
				'content_type' => 'product',
				'num_items'    => WC()->cart->get_cart_contents_count(),
				'value'        => (string) WC()->cart->get_total( 'edit' ),
				'currency'     => get_woocommerce_currency(),
			);

			$this->dispatch( 'InitiateCheckout', wp_generate_uuid4(), $custom_data );
		}

		/**
		 * Sends the CAPI half and queues the matching browser pixel for a page-load event.
		 *
		 * @param string $event_name  Standard event name.
		 * @param string $event_id    Shared deduplication id.
		 * @param array  $custom_data Event custom_data.
		 */
		private function dispatch( $event_name, $event_id, $custom_data ) {
			$client = HALFBORG_PIXEL_Client::instance();
			$client->send( $event_name, $event_id, $custom_data, $client->build_user_data_current(), $this->current_url() );
			HALFBORG_PIXEL_Pixel::instance()->queue_browser_event( $event_name, $custom_data, $event_id );
		}

		/**
		 * Registers the AddToCart REST route.
		 */
		public function register_routes() {
			register_rest_route(
				'halfborg-pixel/v1',
				'/add-to-cart',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'rest_add_to_cart' ),
					'permission_callback' => array( $this, 'verify_rest_nonce' ),
				)
			);
		}

		/**
		 * Validates the REST nonce (works for guests and logged-in users).
		 *
		 * @param WP_REST_Request $request Request object.
		 * @return bool
		 */
		public function verify_rest_nonce( $request ) {
			return (bool) wp_verify_nonce( $request->get_header( 'X-WP-Nonce' ), 'wp_rest' );
		}

		/**
		 * Sends the AddToCart CAPI event using the browser-supplied event_id.
		 *
		 * The value is recomputed server-side from the product; the client value is
		 * never trusted.
		 *
		 * @param WP_REST_Request $request Request object.
		 * @return WP_REST_Response
		 */
		public function rest_add_to_cart( $request ) {
			$event_id   = sanitize_text_field( (string) $request->get_param( 'event_id' ) );
			$product_id = absint( $request->get_param( 'product_id' ) );
			$quantity   = max( 1, absint( $request->get_param( 'quantity' ) ) );

			if ( '' === $event_id || ! $product_id ) {
				return new WP_REST_Response( array( 'success' => false ), 400 );
			}

			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				return new WP_REST_Response( array( 'success' => false ), 404 );
			}

			$custom_data = array(
				'content_ids'  => array( (string) $product_id ),
				'content_name' => $product->get_name(),
				'content_type' => 'product',
				'contents'     => array(
					array(
						'id'       => (string) $product_id,
						'quantity' => $quantity,
					),
				),
				'value'        => (string) ( (float) wc_get_price_to_display( $product ) * $quantity ),
				'currency'     => get_woocommerce_currency(),
			);

			$client = HALFBORG_PIXEL_Client::instance();
			$client->send(
				'AddToCart',
				$event_id,
				$custom_data,
				$client->build_user_data_current(),
				esc_url_raw( (string) $request->get_header( 'referer' ) )
			);

			return new WP_REST_Response( array( 'success' => true ), 200 );
		}

		/**
		 * Returns the current request URL.
		 *
		 * @return string
		 */
		private function current_url() {
			$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			return esc_url_raw( home_url( $request_uri ) );
		}
	}

	new HALFBORG_PIXEL_Events();

endif;
