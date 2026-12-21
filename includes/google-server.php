<?php
/**
 * Server-side Google Ads purchase conversions (Google Data Manager API).
 *
 * The browser tag in HALFBORG_PIXEL_Google only records a purchase when the
 * thank-you page loads and gtag.js runs. This class sends the same purchase from
 * the server once the order is paid, into the same Google Ads conversion action,
 * so a sale still counts when the tag was blocked or the customer never came
 * back from the payment page. Google deduplicates the two on the transaction ID
 * (the order number), so an order seen by both is counted once.
 *
 * - At checkout, the Google click ID cookies are saved on the order, but only when
 *   the Google tag was active for that visitor. That saved context is what marks
 *   an order as eligible: orders made by shop staff, created in the admin, or
 *   placed before this was switched on never have it and are never sent.
 * - When the order is paid, a single Action Scheduler job is queued a few minutes
 *   out, so nothing slows the checkout down and the tag's own event lands first.
 * - The job signs a service-account JWT, exchanges it for an access token and
 *   POSTs one event to the Data Manager API. Each order is sent at most once.
 *
 * Only purchases go server-side. The rest of the funnel is remarketing data that
 * depends on the browser's own cookies, and stays with the tag.
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_Google_Server' ) ) :

	/**
	 * HALFBORG_PIXEL_Google_Server Class.
	 */
	class HALFBORG_PIXEL_Google_Server {

		/**
		 * Server-side toggle option name ('yes' / 'no', default 'no').
		 */
		const ENABLED_OPTION = 'halfborg_pixel_gads_server_enabled';

		/**
		 * Option holding the service account key as JSON (client_email, private_key,
		 * private_key_id). Not autoloaded.
		 */
		const SERVICE_ACCOUNT_OPTION = 'halfborg_pixel_gads_service_account';

		/**
		 * Google Ads customer (account) ID option name, digits only.
		 */
		const CUSTOMER_ID_OPTION = 'halfborg_pixel_gads_customer_id';

		/**
		 * Purchase conversion action ID option name, digits only.
		 */
		const CONVERSION_ACTION_OPTION = 'halfborg_pixel_gads_conversion_action_id';

		/**
		 * Manager (login) account ID option name; empty when access is direct.
		 */
		const LOGIN_CUSTOMER_ID_OPTION = 'halfborg_pixel_gads_login_customer_id';

		/**
		 * Order meta holding the click IDs captured at checkout. Its presence marks
		 * the order as eligible for a server-side send.
		 */
		const CONTEXT_META_KEY = '_halfborg_pixel_google_ctx';

		/**
		 * Order meta set once Google has accepted the server-side purchase.
		 */
		const SENT_META_KEY = '_halfborg_pixel_google_server_sent';

		/**
		 * Order meta holding the last failure message, so a failing order gets one
		 * order note rather than one per attempt.
		 */
		const ERROR_META_KEY = '_halfborg_pixel_google_server_error';

		/**
		 * Action Scheduler hook that sends one order.
		 */
		const SEND_ACTION = 'halfborg_pixel_google_server_send';

		/**
		 * Action Scheduler group.
		 */
		const ACTION_GROUP = 'halfborg-pixel';

		/**
		 * admin-post action behind the settings page's "Test connection" button.
		 */
		const TEST_ACTION = 'halfborg_pixel_google_test';

		/**
		 * Transient prefix for the cached access token.
		 */
		const TOKEN_TRANSIENT = 'halfborg_pixel_google_token_';

		/**
		 * Transient holding the most recent failure, shown on the settings page.
		 */
		const ERROR_TRANSIENT = 'halfborg_pixel_google_server_error';

		/**
		 * Option holding the last connection test's outcome (not autoloaded).
		 */
		const TEST_OPTION = 'halfborg_pixel_gads_server_test';

		/**
		 * Data Manager API events endpoint.
		 */
		const ENDPOINT = 'https://datamanager.googleapis.com/v1/events:ingest';

		/**
		 * Google's OAuth 2.0 token endpoint. Fixed here rather than read from the
		 * pasted key file, so a doctored key can't point the plugin somewhere else.
		 */
		const TOKEN_URL = 'https://oauth2.googleapis.com/token';

		/**
		 * OAuth scope for the Data Manager API.
		 */
		const SCOPE = 'https://www.googleapis.com/auth/datamanager';

		/**
		 * Singleton instance.
		 *
		 * @var HALFBORG_PIXEL_Google_Server|null
		 */
		private static $instance = null;

		/**
		 * Returns the shared instance, registering hooks on first call.
		 *
		 * @return HALFBORG_PIXEL_Google_Server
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
			// (bank transfer, cheque) only move the status. schedule_send() queues one
			// job per order however many of these fire.
			add_action( 'woocommerce_payment_complete', array( $this, 'schedule_send' ), 10, 1 );
			add_action( 'woocommerce_order_status_processing', array( $this, 'schedule_send' ), 10, 1 );
			add_action( 'woocommerce_order_status_completed', array( $this, 'schedule_send' ), 10, 1 );

			add_action( self::SEND_ACTION, array( $this, 'send_order' ), 10, 1 );

			add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'handle_test' ) );
		}

		/**
		 * The saved service account key, or null when none (or a broken one) is saved.
		 *
		 * @return array|null client_email, private_key and private_key_id.
		 */
		private function service_account() {
			$account = json_decode( (string) get_option( self::SERVICE_ACCOUNT_OPTION ), true );
			if ( ! is_array( $account ) || empty( $account['client_email'] ) || empty( $account['private_key'] ) ) {
				return null;
			}
			return $account;
		}

		/**
		 * The saved service account's email address, or empty string.
		 *
		 * @return string
		 */
		public function service_account_email() {
			$account = $this->service_account();
			return $account ? (string) $account['client_email'] : '';
		}

		/**
		 * What is still missing before a request can be made, as admin-facing text.
		 *
		 * @return string[] Empty when everything needed is in place.
		 */
		public function missing_settings() {
			$missing = array();
			if ( ! $this->service_account() ) {
				$missing[] = __( 'the service account key', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( '' === (string) get_option( self::CUSTOMER_ID_OPTION ) ) {
				$missing[] = __( 'the Google Ads account ID', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( '' === (string) get_option( self::CONVERSION_ACTION_OPTION ) ) {
				$missing[] = __( 'the conversion action ID', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			return $missing;
		}

		/**
		 * Whether server-side purchases are switched on and fully configured.
		 *
		 * Off when purchases are imported from GA4: Google Ads then counts the GA4
		 * purchase, and a server-side conversion would be a second one.
		 *
		 * @return bool
		 */
		public function is_enabled() {
			$google = HALFBORG_PIXEL_Google::instance();
			return 'yes' === get_option( self::ENABLED_OPTION, 'no' )
				&& '' !== $google->ads_id()
				&& 'ads_tag' === $google->purchase_source()
				&& empty( $this->missing_settings() );
		}

		/**
		 * Saves the Google click IDs on the order as it is placed.
		 *
		 * Only when the Google tag is active for this visitor, so staff orders are
		 * left out exactly as they are in the browser.
		 *
		 * @param int|WC_Order $order Order ID or order object, depending on the hook.
		 */
		public function capture_context( $order ) {
			if ( ! $this->is_enabled() || ! HALFBORG_PIXEL_Google::instance()->is_active() ) {
				return;
			}
			if ( ! $order instanceof WC_Order ) {
				$order = wc_get_order( $order );
			}
			if ( ! $order ) {
				return;
			}

			$context = array( 'time' => time() );

			// Google's conversion linker stores the last ad click as
			// "<prefix>.<timestamp>.<click id>": gclid in _gcl_aw, gbraid in _gcl_gb.
			$cookies = array(
				'gclid'  => '_gcl_aw',
				'gbraid' => '_gcl_gb',
			);
			foreach ( $cookies as $key => $cookie ) {
				$click_id = $this->click_id_from_cookie( $cookie );
				if ( '' !== $click_id ) {
					$context[ $key ] = $click_id;
				}
			}

			/**
			 * Filters the Google click context saved on an order at checkout.
			 *
			 * @param array    $context time, plus gclid / gbraid / wbraid when known.
			 * @param WC_Order $order   Order.
			 */
			$context = (array) apply_filters( 'halfborg_pixel_google_server_context', $context, $order );

			$order->update_meta_data( self::CONTEXT_META_KEY, $context );
			$order->save();
		}

		/**
		 * Reads a click ID out of one of Google's conversion linker cookies.
		 *
		 * @param string $name Cookie name.
		 * @return string The click ID, or empty when absent or not shaped like one.
		 */
		private function click_id_from_cookie( $name ) {
			if ( ! isset( $_COOKIE[ $name ] ) ) {
				return '';
			}
			$value    = sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
			$position = strrpos( $value, '.' );
			$click_id = false === $position ? $value : substr( $value, $position + 1 );
			return preg_match( '/^[A-Za-z0-9_-]{10,}$/', $click_id ) ? $click_id : '';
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
			 * The wait lets the browser tag's own conversion arrive first.
			 *
			 * @param int      $delay Delay in seconds (default 15 minutes).
			 * @param WC_Order $order Order.
			 */
			$delay = max( 0, (int) apply_filters( 'halfborg_pixel_google_server_delay', 15 * MINUTE_IN_SECONDS, $order ) );

			as_schedule_single_action( time() + $delay, self::SEND_ACTION, $args, self::ACTION_GROUP );
		}

		/**
		 * Sends one order's purchase to Google Ads (the Action Scheduler job).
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

			$event  = $this->build_event( $order );
			$result = $this->request( $this->build_request( array( $event ), false ) );

			// Cart data is the part most likely to be rejected (an ID that isn't in the
			// feed, a feed setting that doesn't match). The sale matters more than its
			// basket, so a rejected event is tried once more without it.
			if ( ! $result['ok'] && 400 === $result['code'] && isset( $event['cartData'] ) ) {
				unset( $event['cartData'] );
				$retry = $this->request( $this->build_request( array( $event ), false ) );
				if ( $retry['ok'] ) {
					$result = $retry;
				}
			}

			if ( $result['ok'] ) {
				$order->update_meta_data( self::SENT_META_KEY, '' !== $result['request_id'] ? $result['request_id'] : (string) time() );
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
						/* translators: %s: error message returned by Google. */
						__( 'Halfborg Pixel Tracking: the server-side Google Ads purchase could not be sent. %s', 'halfborg-pixel-tracking-for-woocommerce' ),
						trim( $result['message'] . ' ' . $this->hint_for( $result['message'] ) )
					)
				);
			}
			$order->update_meta_data( self::ERROR_META_KEY, $result['message'] );
			$order->save();
		}

		/**
		 * Whether the customer's ad consent can be assumed for a server-side send.
		 *
		 * The server can't see what a consent banner recorded in the browser, so it
		 * follows the Consent Mode defaults: where those deny ad_user_data for the
		 * billing country, nothing is sent. Sites whose consent tool records the
		 * customer's choice can grant it through the filter.
		 *
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		private function consent_granted( $order ) {
			$granted = true;
			$country = strtoupper( (string) $order->get_billing_country() );

			foreach ( HALFBORG_PIXEL_Google::instance()->consent_defaults() as $defaults ) {
				if ( ! is_array( $defaults ) || ! isset( $defaults['ad_user_data'] ) || 'denied' !== $defaults['ad_user_data'] ) {
					continue;
				}
				if ( empty( $defaults['region'] ) || in_array( $country, (array) $defaults['region'], true ) ) {
					$granted = false;
				}
			}

			/**
			 * Filters whether an order's purchase may be sent to Google Ads server-side.
			 *
			 * @param bool     $granted Whether ad consent is assumed.
			 * @param WC_Order $order   Order.
			 */
			return (bool) apply_filters( 'halfborg_pixel_google_server_consent', $granted, $order );
		}

		/**
		 * Builds the Data Manager event for an order's purchase.
		 *
		 * @param WC_Order $order Order.
		 * @return array
		 */
		private function build_event( $order ) {
			$google = HALFBORG_PIXEL_Google::instance();

			$date = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();

			$event = array(
				// The same ID the browser tag sends, which is what Google dedups on.
				'transactionId'   => (string) $order->get_order_number(),
				'eventTimestamp'  => gmdate( 'Y-m-d\TH:i:s\Z', $date ? $date->getTimestamp() : time() ),
				'eventSource'     => 'WEB',
				'conversionValue' => $google->ads_conversion_value( $order ),
				'currency'        => $order->get_currency(),
			);

			// One click ID per event: the gclid when there is one, else the gbraid /
			// wbraid that iOS ad clicks carry instead.
			$context = (array) $order->get_meta( self::CONTEXT_META_KEY );
			foreach ( array( 'gclid', 'gbraid', 'wbraid' ) as $key ) {
				if ( ! empty( $context[ $key ] ) ) {
					$event['adIdentifiers'] = array( $key => (string) $context[ $key ] );
					break;
				}
			}

			$device = array_filter(
				array(
					'userAgent' => (string) $order->get_customer_user_agent(),
					'ipAddress' => (string) $order->get_customer_ip_address(),
				)
			);
			if ( ! empty( $device ) ) {
				$event['eventDeviceInfo'] = $device;
			}

			if ( $google->enhanced_conversions_enabled() ) {
				$identifiers = $this->user_identifiers( $order );
				if ( ! empty( $identifiers ) ) {
					$event['userData'] = array( 'userIdentifiers' => $identifiers );
				}
			}

			$cart = $this->cart_data( $order );
			if ( ! empty( $cart ) ) {
				$event['cartData'] = $cart;
			}

			/**
			 * Filters the server-side purchase event before it is sent to Google.
			 *
			 * @param array    $event Data Manager API event.
			 * @param WC_Order $order Order.
			 */
			return (array) apply_filters( 'halfborg_pixel_google_server_event', $event, $order );
		}

		/**
		 * The customer's hashed identifiers, as the Data Manager API expects them.
		 *
		 * Email and phone are normalised exactly as for the browser's enhanced
		 * conversions. The address is only sent whole: Google requires the name,
		 * country and postcode together.
		 *
		 * @param WC_Order $order Order.
		 * @return array[] userIdentifiers.
		 */
		private function user_identifiers( $order ) {
			$google      = HALFBORG_PIXEL_Google::instance();
			$identifiers = array();

			$email = $google->normalize_email( $order->get_billing_email() );
			if ( '' !== $email ) {
				$identifiers[] = array( 'emailAddress' => hash( 'sha256', $email ) );
			}

			$phone = $google->e164_phone( $order->get_billing_phone(), $order->get_billing_country() );
			if ( '' !== $phone ) {
				$identifiers[] = array( 'phoneNumber' => hash( 'sha256', $phone ) );
			}

			$given    = $this->hash_name( $order->get_billing_first_name() );
			$family   = $this->hash_name( $order->get_billing_last_name() );
			$country  = strtoupper( trim( (string) $order->get_billing_country() ) );
			$postcode = trim( (string) $order->get_billing_postcode() );
			if ( '' !== $given && '' !== $family && '' !== $country && '' !== $postcode ) {
				$identifiers[] = array(
					'address' => array(
						'givenName'  => $given,
						'familyName' => $family,
						'regionCode' => $country,
						'postalCode' => $postcode,
					),
				);
			}

			return $identifiers;
		}

		/**
		 * Normalises a name as Google asks (lowercase, no punctuation, trimmed) and
		 * SHA-256 hashes it.
		 *
		 * @param string $name Raw name.
		 * @return string Hash, or empty string when the name is empty.
		 */
		private function hash_name( $name ) {
			$name = trim( (string) $name );
			$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
			$name = trim( (string) preg_replace( '/[[:punct:]]+/u', '', $name ) );
			return '' === $name ? '' : hash( 'sha256', $name );
		}

		/**
		 * The order's basket as Data Manager cart data, or an empty array when no
		 * Merchant Center ID is configured or nothing in the order is still in the
		 * catalogue.
		 *
		 * @param WC_Order $order Order.
		 * @return array
		 */
		private function cart_data( $order ) {
			$google = HALFBORG_PIXEL_Google::instance();
			$feed   = $google->merchant_feed();
			if ( empty( $feed ) ) {
				return array();
			}

			$items = array();
			foreach ( $google->ads_items_for_order( $order ) as $item ) {
				$items[] = array(
					'merchantProductId' => (string) $item['id'],
					'quantity'          => (string) $item['quantity'],
					'unitPrice'         => (float) $item['price'],
				);
			}
			if ( empty( $items ) ) {
				return array();
			}

			return array(
				'merchantId'               => (string) $feed['merchant_id'],
				'merchantFeedLabel'        => (string) $feed['country'],
				'merchantFeedLanguageCode' => (string) $feed['language'],
				'transactionDiscount'      => round( (float) $order->get_total_discount(), 2 ),
				'items'                    => $items,
			);
		}

		/**
		 * Wraps events in a Data Manager ingest request for the configured account.
		 *
		 * @param array[] $events        Events.
		 * @param bool    $validate_only Whether Google should only validate the request.
		 * @return array
		 */
		private function build_request( $events, $validate_only ) {
			$customer_id = (string) get_option( self::CUSTOMER_ID_OPTION );
			$login_id    = (string) get_option( self::LOGIN_CUSTOMER_ID_OPTION );

			$request = array(
				'destinations' => array(
					array(
						'operatingAccount'     => array(
							'accountType' => 'GOOGLE_ADS',
							'accountId'   => $customer_id,
						),
						// The account the service account was added to: the manager
						// account when one is given, else the Ads account itself.
						'loginAccount'         => array(
							'accountType' => 'GOOGLE_ADS',
							'accountId'   => '' !== $login_id ? $login_id : $customer_id,
						),
						'productDestinationId' => (string) get_option( self::CONVERSION_ACTION_OPTION ),
					),
				),
				'encoding'     => 'HEX',
				'consent'      => array(
					'adUserData'        => 'CONSENT_GRANTED',
					'adPersonalization' => 'CONSENT_GRANTED',
				),
				'events'       => array_values( $events ),
			);
			if ( $validate_only ) {
				$request['validateOnly'] = true;
			}
			return $request;
		}

		/**
		 * POSTs an ingest request to the Data Manager API.
		 *
		 * @param array $payload Request body.
		 * @param bool  $retry   Whether a rejected access token may be refreshed and the request repeated.
		 * @return array ok (bool), code (int HTTP status, 0 when none), request_id and message.
		 */
		private function request( $payload, $retry = true ) {
			$result = array(
				'ok'         => false,
				'code'       => 0,
				'request_id' => '',
				'message'    => '',
			);

			$token = $this->access_token();
			if ( is_wp_error( $token ) ) {
				$result['message'] = $token->get_error_message();
				return $result;
			}

			$response = wp_remote_post(
				self::ENDPOINT,
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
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
			$body           = json_decode( wp_remote_retrieve_body( $response ), true );
			$body           = is_array( $body ) ? $body : array();

			if ( $result['code'] >= 200 && $result['code'] < 300 ) {
				$result['ok']         = true;
				$result['request_id'] = isset( $body['requestId'] ) ? (string) $body['requestId'] : '';
				return $result;
			}

			// A rejected token (revoked, or expired early) is dropped and the request
			// tried once more with a fresh one.
			if ( 401 === $result['code'] ) {
				delete_transient( $this->token_transient_name() );
				if ( $retry ) {
					return $this->request( $payload, false );
				}
			}

			$result['message'] = $this->error_message( $body, $result['code'] );
			return $result;
		}

		/**
		 * Turns a Google API error body into one line of text.
		 *
		 * @param array $body Decoded response body.
		 * @param int   $code HTTP status.
		 * @return string
		 */
		private function error_message( $body, $code ) {
			$parts = array();
			if ( isset( $body['error']['message'] ) ) {
				$parts[] = (string) $body['error']['message'];
			} elseif ( isset( $body['error_description'] ) ) {
				$parts[] = (string) $body['error_description'];
			}
			if ( isset( $body['error']['details'] ) && is_array( $body['error']['details'] ) ) {
				foreach ( $body['error']['details'] as $detail ) {
					if ( empty( $detail['fieldViolations'] ) || ! is_array( $detail['fieldViolations'] ) ) {
						continue;
					}
					foreach ( $detail['fieldViolations'] as $violation ) {
						$field       = isset( $violation['field'] ) ? (string) $violation['field'] : '';
						$description = isset( $violation['description'] ) ? (string) $violation['description'] : '';
						$parts[]     = trim( $field . ': ' . $description, ': ' );
					}
				}
			}

			$message = sanitize_text_field( implode( ' ', array_filter( $parts ) ) );
			if ( '' === $message ) {
				/* translators: %d: HTTP status code. */
				$message = sprintf( __( 'Google answered with HTTP status %d.', 'halfborg-pixel-tracking-for-woocommerce' ), $code );
			}
			return $message;
		}

		/**
		 * Name of the transient caching the access token for the saved key.
		 *
		 * Derived from the key, so saving a different key never reuses an old token.
		 *
		 * @return string
		 */
		private function token_transient_name() {
			$account = $this->service_account();
			return self::TOKEN_TRANSIENT . md5( $account ? $account['client_email'] . '|' . $account['private_key'] : '' );
		}

		/**
		 * Returns an OAuth access token for the service account, cached until shortly
		 * before it expires.
		 *
		 * @return string|WP_Error
		 */
		private function access_token() {
			$account = $this->service_account();
			if ( ! $account ) {
				return new WP_Error( 'halfborg_pixel_no_key', __( 'No service account key is saved.', 'halfborg-pixel-tracking-for-woocommerce' ) );
			}

			$cached = get_transient( $this->token_transient_name() );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}

			if ( ! function_exists( 'openssl_sign' ) ) {
				return new WP_Error( 'halfborg_pixel_no_openssl', __( 'The PHP OpenSSL extension is needed to sign in to Google, and it is not available on this server.', 'halfborg-pixel-tracking-for-woocommerce' ) );
			}

			$now       = time();
			$unsigned  = $this->base64url( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) ) . '.' . $this->base64url(
				wp_json_encode(
					array(
						'iss'   => $account['client_email'],
						'scope' => self::SCOPE,
						'aud'   => self::TOKEN_URL,
						'iat'   => $now,
						'exp'   => $now + HOUR_IN_SECONDS,
					)
				)
			);
			$signature = '';
			// The @ only silences PHP's warning for a malformed key; the failure itself
			// is reported through the return value just below.
			if ( ! @openssl_sign( $unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				return new WP_Error( 'halfborg_pixel_bad_key', __( 'The service account key could not be used to sign in. Paste the JSON key file again.', 'halfborg-pixel-tracking-for-woocommerce' ) );
			}

			$response = wp_remote_post(
				self::TOKEN_URL,
				array(
					'body'    => array(
						'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
						'assertion'  => $unsigned . '.' . $this->base64url( $signature ),
					),
					'timeout' => 15,
				)
			);
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			$body = is_array( $body ) ? $body : array();
			if ( 200 !== $code || empty( $body['access_token'] ) ) {
				return new WP_Error(
					'halfborg_pixel_token',
					sprintf(
						/* translators: %s: error message returned by Google. */
						__( 'Google did not accept the service account key. %s', 'halfborg-pixel-tracking-for-woocommerce' ),
						$this->error_message( $body, $code )
					)
				);
			}

			$lifetime = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : HOUR_IN_SECONDS;
			set_transient( $this->token_transient_name(), (string) $body['access_token'], max( MINUTE_IN_SECONDS, $lifetime - 5 * MINUTE_IN_SECONDS ) );

			return (string) $body['access_token'];
		}

		/**
		 * URL-safe base64 without padding, as JWTs use.
		 *
		 * @param string $data Raw data.
		 * @return string
		 */
		private function base64url( $data ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- JWT encoding for Google's OAuth endpoint, not obfuscation.
			return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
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
		 * URL of the "Test connection" action.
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
			return md5(
				implode(
					'|',
					array(
						(string) get_option( self::SERVICE_ACCOUNT_OPTION ),
						(string) get_option( self::CUSTOMER_ID_OPTION ),
						(string) get_option( self::CONVERSION_ACTION_OPTION ),
						(string) get_option( self::LOGIN_CUSTOMER_ID_OPTION ),
					)
				)
			);
		}

		/**
		 * The result of the last connection test, if it was run against the settings
		 * saved now.
		 *
		 * @return array|null ok (bool), message and time.
		 */
		public function test_status() {
			$status = get_option( self::TEST_OPTION );
			if ( ! is_array( $status ) || ! isset( $status['signature'] ) || $status['signature'] !== $this->settings_signature() ) {
				return null;
			}
			return $status;
		}

		/**
		 * Explains a Google error in terms of what to change, where one is recognised.
		 *
		 * Google's own wording names API fields; this maps the failures a new setup
		 * actually runs into onto the setting or Google screen that fixes them.
		 *
		 * @param string $message Error message from Google (or from this class).
		 * @return string Advice, or empty string when the error isn't a known one.
		 */
		public function hint_for( $message ) {
			$message = (string) $message;

			if ( preg_match( '/conversion action type is not valid/i', $message ) ) {
				return __( 'The Conversion Action ID belongs to a conversion that Google Ads does not count from your website (for example one imported from Google Analytics). In Google Ads, under Goals > Conversions, open the purchase action whose Source is "Website" and use the number after ctId= in that page\'s address.', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( preg_match( '/product_destination_id/i', $message ) ) {
				return __( 'Google Ads could not use that Conversion Action ID. Check the number, and check that the Google Ads Account ID is the account that owns the conversion.', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( preg_match( '/has not been used in project|it is disabled|SERVICE_DISABLED/i', $message ) ) {
				return __( 'The Data Manager API is not switched on in the service account\'s Google Cloud project. Enable it (step 1), wait a minute, then test again.', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( preg_match( '/serviceusage|Service Usage/i', $message ) ) {
				return __( 'The service account may not use its Google Cloud project yet. In Google Cloud, under IAM, give it the "Service Usage Consumer" role.', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( preg_match( '/invalid_grant|invalid jwt|account not found|could not be used to sign in|did not accept the service account key/i', $message ) ) {
				return __( 'Google did not accept the key. It may have been deleted, or the service account disabled. Create a new JSON key for the service account and upload it.', 'halfborg-pixel-tracking-for-woocommerce' );
			}
			if ( preg_match( '/permission|not authorized|unauthorized|access/i', $message ) ) {
				return sprintf(
					/* translators: %s: service account email address. */
					__( 'The service account cannot use this Google Ads account. In Google Ads, under Admin > Access and security, add %s as a user with Standard access. If you added it to a manager account instead, enter that account\'s number as the Manager Account ID.', 'halfborg-pixel-tracking-for-woocommerce' ),
					$this->service_account_email()
				);
			}
			return '';
		}

		/**
		 * Asks Google to validate a sample purchase against the saved settings,
		 * without recording anything, and remembers the outcome.
		 *
		 * @return array ok (bool), message and time.
		 */
		public function run_test() {
			$missing = $this->missing_settings();
			if ( ! empty( $missing ) ) {
				$outcome = array(
					'ok'      => false,
					'message' => sprintf(
						/* translators: %s: comma-separated list of missing settings. */
						__( 'Still needed: %s.', 'halfborg-pixel-tracking-for-woocommerce' ),
						implode( ', ', $missing )
					),
				);
			} else {
				$result  = $this->request(
					$this->build_request(
						array(
							array(
								'transactionId'   => 'halfborg-pixel-test',
								'eventTimestamp'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
								'eventSource'     => 'WEB',
								'conversionValue' => 1.0,
								'currency'        => get_woocommerce_currency(),
								'userData'        => array(
									'userIdentifiers' => array(
										array( 'emailAddress' => hash( 'sha256', 'test@example.com' ) ),
									),
								),
							),
						),
						true
					)
				);
				$outcome = array(
					'ok'      => $result['ok'],
					'message' => $result['ok'] ? '' : $result['message'],
				);
			}

			$outcome['time']      = time();
			$outcome['signature'] = $this->settings_signature();
			update_option( self::TEST_OPTION, $outcome, false );

			return $outcome;
		}

		/**
		 * Handles the "Test connection" button.
		 */
		public function handle_test() {
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'You do not have permission to do this.', 'halfborg-pixel-tracking-for-woocommerce' ) );
			}
			check_admin_referer( self::TEST_ACTION );

			$this->run_test();

			wp_safe_redirect( admin_url( 'admin.php?page=halfborg-pixel-settings' ) );
			exit;
		}
	}

	HALFBORG_PIXEL_Google_Server::instance();

endif;
