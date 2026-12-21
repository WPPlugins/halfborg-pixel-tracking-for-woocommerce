<?php
/**
 * WooCommerce Facebook Conversions API Event Handler
 *
 * Handles the Purchase event: captures the _fbc/_fbp cookies at checkout onto the
 * order, then sends the server-side Purchase event on the thank-you page. The
 * matching browser-side Purchase pixel (with the same event_id) is emitted by
 * HALFBORG_PIXEL_Pixel.
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_Event_Handler' ) ) :

	/**
	 * HALFBORG_PIXEL_Event_Handler Class.
	 */
	class HALFBORG_PIXEL_Event_Handler {

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_action( 'woocommerce_thankyou', array( $this, 'send_purchase_event' ), 10, 1 );

			// Capture the Facebook cookies while the order is being created, when the
			// browser reliably sends them, and persist them on the order for later use.
			add_action( 'woocommerce_checkout_order_processed', array( $this, 'capture_fb_cookies' ), 10, 3 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture_fb_cookies' ), 10, 1 );
		}

		/**
		 * Captures the _fbc / _fbp cookies at checkout and stores them on the order.
		 *
		 * Hooked from both classic checkout (woocommerce_checkout_order_processed,
		 * which passes the order id first) and block checkout
		 * (woocommerce_store_api_checkout_order_processed, which passes the order).
		 *
		 * @param int|WC_Order $order Order id or order object, depending on the hook.
		 */
		public function capture_fb_cookies( $order ) {
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order );
			}
			if ( ! $order ) {
				return;
			}

			$client = HALFBORG_PIXEL_Client::instance();
			$fbc    = $client->get_cookie( '_fbc' );
			$fbp    = $client->get_cookie( '_fbp' );

			$changed = false;
			if ( ! empty( $fbc ) ) {
				$order->update_meta_data( HALFBORG_PIXEL_Client::FBC_META_KEY, $fbc );
				$changed = true;
			}
			if ( ! empty( $fbp ) ) {
				$order->update_meta_data( HALFBORG_PIXEL_Client::FBP_META_KEY, $fbp );
				$changed = true;
			}

			if ( $changed ) {
				$order->save();
			}
		}

		/**
		 * Sends the Purchase event to the Facebook Conversions API.
		 *
		 * The event_id is the order id so it deduplicates against the browser-side
		 * Purchase pixel emitted on the same thank-you page.
		 *
		 * @param int $order_id The ID of the order.
		 */
		public function send_purchase_event( $order_id ) {
			if ( ! $order_id ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}

			// An old order's thank-you page being reopened is not a new purchase.
			if ( ! HALFBORG_PIXEL_Client::instance()->is_recent_order( $order ) ) {
				return;
			}

			$event_id = (string) $order->get_id();

			$content_ids = array();
			foreach ( $order->get_items() as $item ) {
				$content_ids[] = (string) $item->get_product_id();
			}

			$custom_data = array(
				'content_ids'  => $content_ids,
				'content_type' => 'product',
				'num_items'    => $order->get_item_count(),
				'currency'     => $order->get_currency(),
				'value'        => (string) $order->get_total(),
			);

			$client = HALFBORG_PIXEL_Client::instance();

			$client->send(
				'Purchase',
				$event_id,
				$custom_data,
				$client->build_user_data_from_order( $order ),
				$order->get_checkout_order_received_url(),
				array(
					'attribution_data'    => array(
						'attribution_share' => '0.3', // Fixed value as per plan.
					),
					'original_event_data' => array(
						'event_name' => 'Purchase',
						'event_time' => time(),
					),
				)
			);

			// Emit the matching browser-side Purchase pixel (same event_id) so the two
			// deduplicate. The thank-you page renders before wp_footer, where it prints.
			HALFBORG_PIXEL_Pixel::instance()->queue_browser_event( 'Purchase', $custom_data, $event_id );
		}
	}

	new HALFBORG_PIXEL_Event_Handler();

endif;
