<?php
/**
 * Server-side ChatGPT Ads purchases (OpenAI Conversions API).
 *
 * The browser pixel in HALFBORG_PIXEL_OpenAI only records a purchase when the
 * thank-you page loads and the pixel runs. This class sends the same purchase
 * from the server once the order is paid, so a sale still counts when the pixel
 * was blocked or the customer never came back from the payment page. Both halves
 * carry the event ID "order_<order id>", so OpenAI counts an order seen by both
 * once.
 *
 * - At checkout, the pixel's click and browser reference cookies are saved on
 *   the order, but only when the pixel was active for that visitor. That saved
 *   context is what marks an order as eligible: orders made by shop staff,
 *   created in the admin, or placed before this was switched on never have it
 *   and are never sent.
 * - When the order is paid, a single Action Scheduler job is queued, so nothing
 *   slows the checkout down.
 * - The job POSTs one order_created event. Each order is sent at most once.
 *
 * Only purchases go server-side; the rest of the funnel stays with the pixel.
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_OpenAI_Server' ) ) :

	/**
	 * HALFBORG_PIXEL_OpenAI_Server Class.
	 */
	class HALFBORG_PIXEL_OpenAI_Server {

		/**
		 * Option holding the Conversions API key. Not autoloaded.
		 */
		const API_KEY_OPTION = 'halfborg_pixel_openai_api_key';

		/**
		 * Order meta holding the pixel cookies captured at checkout. Its presence
		 * marks the order as eligible for a server-side send.
		 */
		const CONTEXT_META_KEY = '_halfborg_pixel_openai_ctx';

		/**
		 * Order meta set once OpenAI has accepted the server-side purchase.
		 */
		const SENT_META_KEY = '_halfborg_pixel_openai_server_sent';

		/**
		 * Order meta holding the last failure message, so a failing order gets one
		 * order note rather than one per attempt.
		 */
		const ERROR_META_KEY = '_halfborg_pixel_openai_server_error';

		/**
		 * Action Scheduler hook that sends one order.
		 */
		const SEND_ACTION = 'halfborg_pixel_openai_server_send';

		/**
		 * Action Scheduler group.
		 */
		const ACTION_GROUP = 'halfborg-pixel';

		/**
		 * admin-post action behind the settings page's "Check again" button.
		 */
		const TEST_ACTION = 'halfborg_pixel_openai_test';

		/**
		 * Transient holding the most recent failure, shown on the settings page.
		 */
		const ERROR_TRANSIENT = 'halfborg_pixel_openai_server_error';

		/**
		 * Option holding the last connection test's outcome (not autoloaded).
		 */
		const TEST_OPTION = 'halfborg_pixel_openai_server_test';

		/**
		 * Conversions API events endpoint. The pixel ID goes in the pid parameter.
		 */
		const ENDPOINT = 'https://bzr.openai.com/v1/events';

		/**
		 * Value sent as integration_source, so OpenAI can tell where events come from.
		 */
		const INTEGRATION_SOURCE = 'halfborg-pixel-woocommerce';

		/**
		 * OpenAI accepts events up to seven days old; older orders are not sent.
		 */
		const MAX_EVENT_AGE = 7 * DAY_IN_SECONDS;

		/**
		 * Singleton instance.
		 *
		 * @var HALFBORG_PIXEL_OpenAI_Server|null
		 */
		private static $instance = null;

		/**
		 * Returns the shared instance, registering hooks on first call.
		 *
		 * @return HALFBORG_PIXEL_OpenAI_Server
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
			// Classic checkout passes the order ID, the Checkout block the order.
			add_action( 'woocommerce_checkout_order_processed', array( $this, 'capture_context' ), 10, 1 );
			add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'capture_context' ), 10, 1 );

			// Paid: gateways that confirm payment call payment_complete; manual ones
			// (bank transfer, PayNow by hand) only move the status. schedule_send()
			// queues one job per order however many of these fire.
			add_action( 'woocommerce_payment_complete', array( $this, 'schedule_send' ), 10, 1 );
			add_action( 'woocommerce_order_status_processing', array( $this, 'schedule_send' ), 10, 1 );
			add_action( 'woocommerce_order_status_completed', array( $this, 'schedule_send' ), 10, 1 );

			add_action( self::SEND_ACTION, array( $this, 'send_order' ), 10, 1 );

			add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'handle_test' ) );
		}

		/**
		 * The saved Conversions API key, or empty string.
		 *
		 * @return string
		 */
		private function api_key() {
			return (string) get_option( self::API_KEY_OPTION );
		}

		/**
		 * Whether a Conversions API key is saved.
		 *
		 * @return bool
		 */
		public function has_api_key() {
			return '' !== $this->api_key();
		}

		/**
		 * Whether server-side purchases can be sent: a pixel ID and a key are saved.
		 *
		 * @return bool
		 */
		public function is_enabled() {
			return '' !== HALFBORG_PIXEL_OpenAI::instance()->pixel_id() && $this->has_api_key();
		}

		/**
		 * Saves the pixel's cookies on the order as it is placed.
		 *
		 * Only when the pixel is active for this visitor, so staff orders are left
		 * out exactly as they are in the browser.
		 *
		 * @param int|WC_Order $order Order ID or order object, depending on the hook.
		 */
		public function capture_context( $order ) {
			if ( ! $this->is_enabled() || ! HALFBORG_PIXEL_OpenAI::instance()->is_active() ) {
				return;
			}
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order );
			}
			if ( ! $order ) {
				return;
			}

			$context = array( 'time' => time() );

			// __oppref is the ad click the visit came from (kept 30 days); __obref is
			// the pixel's random browser reference.
			$cookies = array(
				'oppref' => '__oppref',
				'obref'  => '__obref',
			);
			foreach ( $cookies as $key => $cookie ) {
				$value = $this->cookie_value( $cookie );
				if ( '' !== $value ) {
					$context[ $key ] = $value;
				}
			}

			/**
			 * Filters the OpenAI click context saved on an order at checkout.
			 *
			 * @param array    $context time, plus oppref / obref when known.
			 * @param WC_Order $order   Order.
			 */
			$context = (array) apply_filters( 'halfborg_pixel_openai_server_context', $context, $order );

			$order->update_meta_data( self::CONTEXT_META_KEY, $context );
			$order->save();
		}

		/**
		 * Reads one of the pixel's cookies.
		 *
		 * OpenAI asks for these values back exactly as issued, so the value is
		 * checked rather than cleaned: anything that isn't a plain printable token
		 * is dropped.
		 *
		 * @param string $name Cookie name.
		 * @return string The value, or empty when absent or not shaped like a reference.
		 */
		private function cookie_value( $name ) {
			if ( ! isset( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
				return '';
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated against a strict pattern on the next line instead, so the value is passed back unmodified.
			$value = wp_unslash( $_COOKIE[ $name ] );
			return preg_match( '/^[\x21-\x7E]{1,1024}$/', $value ) && ! preg_match( '/[<>"\'\\\\]/', $value ) ? $value : '';
		}

		/**
		 * Queues the server-side send for a paid order, once.
		 *
		 * @param int $order_id Order ID.
		 */
		public function schedule_send( $order_id ) {
			if ( ! $this->is_enabled() || ! function_exists( 'as_schedule_single_action' ) ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order || ! $order->get_meta( self::CONTEXT_META_KEY ) || $order->get_meta( self::SENT_META_KEY ) ) {
				return;
			}

			$args = array( (int) $order->get_id() );
			if ( as_next_scheduled_action( self::SEND_ACTION, $args, self::ACTION_GROUP ) ) {
				return;
			}

			/**
			 * Filters how long after payment the server-side purchase is sent, in seconds.
			 *
			 * @param int      $delay Delay in seconds (default one minute).
			 * @param WC_Order $order Order.
			 */
			$delay = max( 0, (int) apply_filters( 'halfborg_pixel_openai_server_delay', MINUTE_IN_SECONDS, $order ) );

			as_schedule_single_action( time() + $delay, self::SEND_ACTION, $args, self::ACTION_GROUP );
		}

		/**
		 * Sends one order's purchase to OpenAI (the Action Scheduler job).
		 *
		 * @param int $order_id Order ID.
		 */
		public function send_order( $order_id ) {
			if ( ! $this->is_enabled() ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order || ! $order->is_paid() || ! $order->get_meta( self::CONTEXT_META_KEY ) || $order->get_meta( self::SENT_META_KEY ) ) {
				return;
			}
			if ( ! $this->consent_granted( $order ) ) {
				return;
			}
			// OpenAI refuses events older than seven days (an order paid long after
			// it was placed keeps its paid date, so this is rare).
			if ( time() - $this->order_timestamp( $order ) > self::MAX_EVENT_AGE - HOUR_IN_SECONDS ) {
				return;
			}

			$payload = $this->build_request( array( $this->build_event( $order ) ), false );
			$result  = $this->request( $payload );

			// A network failure or a server error on OpenAI's side is tried once more.
			// The event keeps its ID, so a first attempt that did land is not doubled.
			if ( ! $result['ok'] && ( 0 === $result['code'] || $result['code'] >= 500 ) ) {
				$result = $this->request( $payload );
			}

			if ( $result['ok'] ) {
				$order->update_meta_data( self::SENT_META_KEY, (string) time() );
				$order->delete_meta_data( self::ERROR_META_KEY );
				$order->save();
				delete_transient( self::ERROR_TRANSIENT );
				return;
			}

			set_transient(
				self::ERROR_TRANSIENT,
				array(
					'time'     => time(),
					'order_id' => (int) $order->get_id(),
					'message'  => $result['message'],
				),
				WEEK_IN_SECONDS
			);

			if ( ! $order->get_meta( self::ERROR_META_KEY ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: error message returned by OpenAI. */
						__( 'Halfborg Pixel Tracking: the server-side ChatGPT Ads purchase could not be sent. %s', 'halfborg-pixel-tracking-for-woocommerce' ),
						trim( $result['message'] . ' ' . $this->hint_for( $result['code'] ) )
					)
				);
			}
			$order->update_meta_data( self::ERROR_META_KEY, $result['message'] );
			$order->save();
		}

		/**
		 * Whether the customer's consent can be assumed for a server-side send.
		 *
		 * The server can't see what a consent banner recorded in the browser. Where
		 * the pixel is set to start without consent, or the billing country is in
		 * the EEA, the UK or Switzerland, nothing is sent. Sites whose consent tool
		 * records the customer's choice can grant it through the filter.
		 *
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		private function consent_granted( $order ) {
			$granted = HALFBORG_PIXEL_OpenAI::instance()->consent_assumed( $order->get_billing_country() );

			/**
			 * Filters whether an order's purchase may be sent to OpenAI server-side.
			 *
			 * @param bool     $granted Whether consent is assumed.
			 * @param WC_Order $order   Order.
			 */
			return (bool) apply_filters( 'halfborg_pixel_openai_server_consent', $granted, $order );
		}

		/**
		 * When the order was paid (or, failing that, placed), as a Unix timestamp.
		 *
		 * @param WC_Order $order Order.
		 * @return int
		 */
		private function order_timestamp( $order ) {
			$date = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
			return $date ? (int) $date->getTimestamp() : time();
		}

		/**
		 * Builds the Conversions API event for an order's purchase.
		 *
		 * @param WC_Order $order Order.
		 * @return array
		 */
		private function build_event( $order ) {
			$openai  = HALFBORG_PIXEL_OpenAI::instance();
			$context = (array) $order->get_meta( self::CONTEXT_META_KEY );

			$event = array(
				// The same ID the pixel sends, which is what OpenAI dedups on.
				'id'            => $openai->order_event_id( $order ),
				'type'          => 'order_created',
				'timestamp_ms'  => $this->order_timestamp( $order ) * 1000,
				'action_source' => 'web',
				// The site's address only, as the pixel sends: the thank-you page's own
				// URL carries the order key and must not leave the site.
				'source_url'    => home_url( '/' ),
			);
			if ( ! empty( $context['oppref'] ) ) {
				$event['oppref'] = (string) $context['oppref'];
			}

			$user = $this->user_data( $order );
			if ( ! empty( $context['obref'] ) ) {
				$user = array_merge( array( 'obref' => (string) $context['obref'] ), $user );
			}
			if ( ! empty( $user ) ) {
				$event['user'] = $user;
			}

			$event['data'] = $openai->order_data( $order );

			/**
			 * Filters the server-side purchase event before it is sent to OpenAI.
			 *
			 * @param array    $event Conversions API event.
			 * @param WC_Order $order Order.
			 */
			return (array) apply_filters( 'halfborg_pixel_openai_server_event', $event, $order );
		}

		/**
		 * The customer's details as the Conversions API expects them: contact
		 * details SHA-256 hashed, location, IP address and user agent as they are.
		 *
		 * @param WC_Order $order Order.
		 * @return array
		 */
		private function user_data( $order ) {
			// The pixel takes one value per field, the Conversions API a list under a
			// plural name.
			$fields = array(
				'email_sha256'        => 'emails_sha256',
				'phone_number_sha256' => 'phone_numbers_sha256',
				'external_id_sha256'  => 'external_ids_sha256',
				'first_name_sha256'   => 'first_names_sha256',
				'last_name_sha256'    => 'last_names_sha256',
				'country'             => 'countries',
				'region'              => 'regions',
				'city'                => 'cities',
				'postal_code'         => 'postal_codes',
			);
			$user   = array();
			foreach ( HALFBORG_PIXEL_OpenAI::instance()->user_data( $order ) as $field => $value ) {
				if ( isset( $fields[ $field ] ) ) {
					$user[ $fields[ $field ] ] = array( $value );
				}
			}

			$ip = (string) $order->get_customer_ip_address();
			if ( '' !== $ip && rest_is_ip_address( $ip ) ) {
				$user['ip_address'] = $ip;
			}
			$agent = (string) $order->get_customer_user_agent();
			if ( '' !== $agent ) {
				$user['user_agent'] = $agent;
			}

			return $user;
		}

		/**
		 * Wraps events in a Conversions API request body.
		 *
		 * @param array[] $events        Events.
		 * @param bool    $validate_only Whether OpenAI should only validate the events.
		 * @return array
		 */
		private function build_request( $events, $validate_only ) {
			return array(
				'validate_only'      => (bool) $validate_only,
				'integration_source' => self::INTEGRATION_SOURCE,
				'events'             => array_values( $events ),
			);
		}

		/**
		 * POSTs a request to the Conversions API.
		 *
		 * @param array $payload Request body.
		 * @return array ok (bool), code (int HTTP status, 0 when none) and message.
		 */
		private function request( $payload ) {
			$result = array(
				'ok'      => false,
				'code'    => 0,
				'message' => '',
			);

			$response = wp_remote_post(
				add_query_arg( 'pid', rawurlencode( HALFBORG_PIXEL_OpenAI::instance()->pixel_id() ), self::ENDPOINT ),
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $this->api_key(),
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode( $payload ),
					'timeout' => 15,
				)
			);
			if ( is_wp_error( $response ) ) {
				$result['message'] = $response->get_error_message();
				return $result;
			}

			$result['code'] = (int) wp_remote_retrieve_response_code( $response );
			if ( $result['code'] >= 200 && $result['code'] < 300 ) {
				$result['ok'] = true;
				return $result;
			}

			$result['message'] = $this->error_message( (string) wp_remote_retrieve_body( $response ), $result['code'] );
			return $result;
		}

		/**
		 * Turns an error response into one line of text.
		 *
		 * OpenAI does not document the shape of its error responses, so this looks
		 * for the usual message fields and otherwise shows the start of the body.
		 *
		 * @param string $raw  Response body.
		 * @param int    $code HTTP status.
		 * @return string
		 */
		private function error_message( $raw, $code ) {
			$body    = json_decode( $raw, true );
			$message = '';
			if ( is_array( $body ) ) {
				if ( isset( $body['error']['message'] ) && is_string( $body['error']['message'] ) ) {
					$message = $body['error']['message'];
				} elseif ( isset( $body['error'] ) && is_string( $body['error'] ) ) {
					$message = $body['error'];
				} elseif ( isset( $body['message'] ) && is_string( $body['message'] ) ) {
					$message = $body['message'];
				} elseif ( isset( $body['detail'] ) && is_string( $body['detail'] ) ) {
					$message = $body['detail'];
				}
			}
			if ( '' === $message ) {
				$message = substr( $raw, 0, 300 );
			}

			$message = sanitize_text_field( $message );
			/* translators: %d: HTTP status code. */
			$status = sprintf( __( 'OpenAI answered with HTTP status %d.', 'halfborg-pixel-tracking-for-woocommerce' ), $code );
			return '' === $message ? $status : $status . ' ' . $message;
		}

		/**
		 * Explains a failure in terms of what to change, where the status says enough.
		 *
		 * @param int $code HTTP status of the failed request (0 when there was none).
		 * @return string Advice, or empty string.
		 */
		public function hint_for( $code ) {
			$code = (int) $code;
			if ( 401 === $code || 403 === $code ) {
				return __( 'OpenAI did not accept the Conversions API key for this pixel. In Ads Manager, under Conversions, check that the key belongs to the same pixel as the Pixel ID, or create a new key and save it here.', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( 404 === $code ) {
				return __( 'OpenAI does not know this Pixel ID. Copy it again from Ads Manager, under Conversions.', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( 0 === $code ) {
				return __( 'Your server could not reach bzr.openai.com. Check that outgoing HTTPS requests are allowed.', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			return '';
		}

		/**
		 * The most recent send failure, for the settings page.
		 *
		 * @return array|null time, order_id and message.
		 */
		public function last_error() {
			$error = get_transient( self::ERROR_TRANSIENT );
			return is_array( $error ) && ! empty( $error['message'] ) ? $error : null;
		}

		/**
		 * URL of the "Check again" action.
		 *
		 * @return string
		 */
		public function test_url() {
			return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::TEST_ACTION ), self::TEST_ACTION );
		}

		/**
		 * A fingerprint of the settings a connection test depends on, so a stored
		 * test result is only shown for the settings it was run against.
		 *
		 * @return string
		 */
		private function settings_signature() {
			return md5( HALFBORG_PIXEL_OpenAI::instance()->pixel_id() . '|' . $this->api_key() );
		}

		/**
		 * The result of the last connection test, if it was run against the settings
		 * saved now.
		 *
		 * @return array|null ok (bool), code, message and time.
		 */
		public function test_status() {
			$status = get_option( self::TEST_OPTION );
			if ( ! is_array( $status ) || ! isset( $status['signature'] ) || $status['signature'] !== $this->settings_signature() ) {
				return null;
			}
			return $status;
		}

		/**
		 * Asks OpenAI to validate a sample purchase against the saved settings,
		 * without recording anything, and remembers the outcome.
		 *
		 * @return array ok (bool), code, message and time.
		 */
		public function run_test() {
			$openai = HALFBORG_PIXEL_OpenAI::instance();
			$result = $this->request(
				$this->build_request(
					array(
						array(
							'id'            => 'halfborg-pixel-test',
							'type'          => 'order_created',
							'timestamp_ms'  => time() * 1000,
							'action_source' => 'web',
							'source_url'    => home_url( '/' ),
							'user'          => array(
								'emails_sha256' => array( hash( 'sha256', 'test@example.com' ) ),
							),
							'data'          => array(
								'type'     => 'contents',
								'amount'   => $openai->amount_minor( 1, get_woocommerce_currency() ),
								'currency' => get_woocommerce_currency(),
								'contents' => array(
									array(
										'id'       => 'test',
										'name'     => 'Connection test',
										'quantity' => 1,
										'amount'   => $openai->amount_minor( 1, get_woocommerce_currency() ),
									),
								),
							),
						),
					),
					true
				)
			);

			$outcome = array(
				'ok'        => $result['ok'],
				'code'      => $result['code'],
				'message'   => $result['ok'] ? '' : $result['message'],
				'time'      => time(),
				'signature' => $this->settings_signature(),
			);
			update_option( self::TEST_OPTION, $outcome, false );

			return $outcome;
		}

		/**
		 * Handles the "Check again" button.
		 */
		public function handle_test() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You do not have permission to do this.', 'halfborg-pixel-tracking-for-woocommerce' ) );
			}
			check_admin_referer( self::TEST_ACTION );

			if ( $this->is_enabled() ) {
				$this->run_test();
			}

			wp_safe_redirect( admin_url( 'admin.php?page=halfborg-pixel-settings' ) );
			exit;
		}
	}

	HALFBORG_PIXEL_OpenAI_Server::instance();

endif;
