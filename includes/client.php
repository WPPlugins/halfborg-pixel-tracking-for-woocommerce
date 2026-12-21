<?php
/**
 * Facebook Conversions API client.
 *
 * Shared sender and user-data helpers used by every event (Purchase, ViewContent,
 * AddToCart, InitiateCheckout). Owns the Graph API call and the SHA-256 hashing /
 * cookie discipline so individual event handlers only assemble custom_data.
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_Client' ) ) :

	/**
	 * HALFBORG_PIXEL_Client Class.
	 */
	class HALFBORG_PIXEL_Client {

		/**
		 * Access Token option name.
		 */
		const ACCESS_TOKEN_OPTION = 'halfborg_pixel_access_token';

		/**
		 * Pixel ID option name.
		 */
		const PIXEL_ID_OPTION = 'halfborg_pixel_id';

		/**
		 * Order meta key for the captured Facebook Click ID (_fbc).
		 */
		const FBC_META_KEY = '_halfborg_pixel_fbc';

		/**
		 * Order meta key for the captured Facebook Browser ID (_fbp).
		 */
		const FBP_META_KEY = '_halfborg_pixel_fbp';

		/**
		 * Graph API version.
		 */
		const API_VERSION = 'v22.0';

		/**
		 * Singleton instance.
		 *
		 * @var HALFBORG_PIXEL_Client|null
		 */
		private static $instance = null;

		/**
		 * Returns the shared instance.
		 *
		 * @return HALFBORG_PIXEL_Client
		 */
		public static function instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Returns the configured Pixel ID.
		 *
		 * @return string
		 */
		public function get_pixel_id() {
			return (string) get_option( self::PIXEL_ID_OPTION );
		}

		/**
		 * Whether both the access token and pixel ID are configured.
		 *
		 * @return bool
		 */
		public function is_configured() {
			return '' !== $this->get_pixel_id() && '' !== (string) get_option( self::ACCESS_TOKEN_OPTION );
		}

		/**
		 * Whether an order is recent enough to be reported as a new purchase.
		 *
		 * The thank-you page of an old order can be reopened at any time (a saved
		 * link, an email, a payment page's return button); that visit must not be
		 * reported as a sale. An order counts as recent when it was created or paid
		 * within the limit, so one paid days after it was placed still qualifies.
		 * Shared by the Meta and Google purchase events.
		 *
		 * @param WC_Order $order Order.
		 * @return bool
		 */
		public function is_recent_order( $order ) {
			/**
			 * Filters how old an order may be, in seconds, for its thank-you page to
			 * still send purchase events. Return 0 to switch the check off.
			 *
			 * @param int      $max_age Maximum age in seconds (default one day).
			 * @param WC_Order $order   Order.
			 */
			$max_age = (int) apply_filters( 'halfborg_pixel_purchase_max_age', DAY_IN_SECONDS, $order );
			if ( $max_age <= 0 ) {
				return true;
			}

			$latest = 0;
			foreach ( array( $order->get_date_created(), $order->get_date_paid() ) as $date ) {
				if ( $date ) {
					$latest = max( $latest, $date->getTimestamp() );
				}
			}

			return 0 === $latest || ( time() - $latest ) <= $max_age;
		}

		/**
		 * Reads and sanitizes a cookie value.
		 *
		 * @param string $name Cookie name.
		 * @return string Sanitized cookie value, or empty string when absent.
		 */
		public function get_cookie( $name ) {
			return isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		}

		/**
		 * Normalizes then SHA-256 hashes a value for Facebook Advanced Matching.
		 *
		 * @param string $value Raw value.
		 * @return string Hashed value, or empty string when the input is empty.
		 */
		public function hash_field( $value ) {
			$value = strtolower( trim( (string) $value ) );
			return '' === $value ? '' : hash( 'sha256', $value );
		}

		/**
		 * Builds the user_data block from a completed order (Purchase).
		 *
		 * @param WC_Order $order Order object.
		 * @return array
		 */
		public function build_user_data_from_order( $order ) {
			$user_data = array(
				'em'                => array( hash( 'sha256', strtolower( trim( $order->get_billing_email() ) ) ) ),
				'client_ip_address' => $order->get_customer_ip_address(),
				'client_user_agent' => $order->get_customer_user_agent(),
			);

			$phone_number = preg_replace( '/[^0-9]/', '', $order->get_billing_phone() );
			if ( ! empty( $phone_number ) ) {
				$user_data['ph'] = array( hash( 'sha256', $phone_number ) );
			}

			$fields = array(
				'fn'      => $order->get_billing_first_name(),
				'ln'      => $order->get_billing_last_name(),
				'st'      => $order->get_billing_state(),
				'zp'      => $order->get_billing_postcode(),
				'country' => $order->get_billing_country(),
			);
			foreach ( $fields as $key => $raw ) {
				$hashed = $this->hash_field( $raw );
				if ( '' !== $hashed ) {
					$user_data[ $key ] = array( $hashed );
				}
			}

			// City: lowercase and strip everything but letters/digits before hashing.
			$city = preg_replace( '/[^a-z0-9]/', '', strtolower( trim( $order->get_billing_city() ) ) );
			if ( ! empty( $city ) ) {
				$user_data['ct'] = array( hash( 'sha256', $city ) );
			}

			// fbc: order meta (captured at checkout) -> live cookie -> reconstruct from fbclid.
			$fbc = $order->get_meta( self::FBC_META_KEY );
			if ( empty( $fbc ) ) {
				$fbc = $this->get_cookie( '_fbc' );
			}
			if ( empty( $fbc ) ) {
				$fbc = $this->reconstruct_fbc();
			}
			if ( ! empty( $fbc ) ) {
				$user_data['fbc'] = $fbc;
			}

			// fbp: order meta -> live cookie.
			$fbp = $order->get_meta( self::FBP_META_KEY );
			if ( empty( $fbp ) ) {
				$fbp = $this->get_cookie( '_fbp' );
			}
			if ( ! empty( $fbp ) ) {
				$user_data['fbp'] = $fbp;
			}

			return $user_data;
		}

		/**
		 * Builds the user_data block for a non-order event from the current request.
		 *
		 * Guests contribute fbp/fbc + IP + user agent; logged-in customers also
		 * contribute hashed email and name.
		 *
		 * @return array
		 */
		public function build_user_data_current() {
			$user_data = array(
				'client_ip_address' => WC_Geolocation::get_ip_address(),
				'client_user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			);

			$fbc = $this->get_cookie( '_fbc' );
			if ( empty( $fbc ) ) {
				$fbc = $this->reconstruct_fbc();
			}
			if ( ! empty( $fbc ) ) {
				$user_data['fbc'] = $fbc;
			}

			$fbp = $this->get_cookie( '_fbp' );
			if ( ! empty( $fbp ) ) {
				$user_data['fbp'] = $fbp;
			}

			if ( is_user_logged_in() ) {
				$current_user = wp_get_current_user();
				$email        = $this->hash_field( $current_user->user_email );
				if ( '' !== $email ) {
					$user_data['em'] = array( $email );
				}

				$customer = ( function_exists( 'WC' ) && WC()->customer ) ? WC()->customer : null;
				if ( $customer ) {
					$first = $this->hash_field( $customer->get_billing_first_name() );
					if ( '' !== $first ) {
						$user_data['fn'] = array( $first );
					}
					$last = $this->hash_field( $customer->get_billing_last_name() );
					if ( '' !== $last ) {
						$user_data['ln'] = array( $last );
					}
				}
			}

			return $user_data;
		}

		/**
		 * Reconstructs an fbc value from an fbclid URL parameter when present.
		 *
		 * @return string fbc string, or empty when no fbclid is present.
		 */
		private function reconstruct_fbc() {
			if ( ! isset( $_GET['fbclid'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return '';
			}
			$fbclid = sanitize_text_field( wp_unslash( $_GET['fbclid'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return '' === $fbclid ? '' : 'fb.1.' . time() . '.' . $fbclid;
		}

		/**
		 * Sends a single event to the Facebook Conversions API.
		 *
		 * @param string $event_name       Standard event name (e.g. 'Purchase').
		 * @param string $event_id         Shared deduplication id (matches the browser pixel).
		 * @param array  $custom_data      Event custom_data (currency, value, content_ids, ...).
		 * @param array  $user_data        Prepared user_data block.
		 * @param string $event_source_url URL where the event occurred.
		 * @param array  $extra            Optional extra top-level event fields (e.g. attribution_data).
		 */
		public function send( $event_name, $event_id, $custom_data, $user_data, $event_source_url = '', $extra = array() ) {
			if ( ! $this->is_configured() ) {
				return;
			}

			$current_timestamp = time();

			$event = array(
				'event_name'    => $event_name,
				'event_time'    => $current_timestamp,
				'action_source' => 'website',
				'event_id'      => (string) $event_id,
				'user_data'     => $user_data,
				'custom_data'   => $custom_data,
			);

			if ( ! empty( $event_source_url ) ) {
				$event['event_source_url'] = $event_source_url;
			}

			if ( ! empty( $extra ) ) {
				$event = array_merge( $event, $extra );
			}

			$this->post( array( 'data' => array( $event ) ) );
		}

		/**
		 * POSTs the payload to the Facebook Conversions API.
		 *
		 * @param array $payload Data payload to send.
		 */
		private function post( $payload ) {
			$url = sprintf(
				'https://graph.facebook.com/%s/%s/events?access_token=%s',
				self::API_VERSION,
				rawurlencode( $this->get_pixel_id() ),
				rawurlencode( (string) get_option( self::ACCESS_TOKEN_OPTION ) )
			);

			$args = array(
				'body'    => wp_json_encode( $payload ),
				'headers' => array(
					'Content-Type' => 'application/json',
				),
				'timeout' => 15, // Connection timeout in seconds.
			);

			$response = wp_remote_post( $url, $args );

			// As per requirements, no error logging is implemented here.
			// For debugging, one might check:
			// if ( is_wp_error( $response ) ) {
			//    error_log( 'FB CAPI Error: ' . $response->get_error_message() );
			// } else {
			//    error_log( 'FB CAPI Response Code: ' . wp_remote_retrieve_response_code( $response ) );
			//    error_log( 'FB CAPI Response Body: ' . wp_remote_retrieve_body( $response ) );
			// }
			unset( $response );
		}
	}

endif;
