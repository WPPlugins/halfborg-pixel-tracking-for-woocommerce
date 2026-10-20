<?php
/**
 * Browser-side Meta Pixel output.
 *
 * Enqueues the pixel base code + a single PageView on every page, enqueues the
 * AddToCart helper script, and emits deduplicated browser `fbq('track', ...)`
 * calls (with eventID) for the page-load events queued by
 * HALFBORG_PIXEL_Events.
 *
 * All JavaScript goes through the WordPress enqueue system (wp_enqueue_script /
 * wp_add_inline_script); nothing is printed as a raw <script> tag.
 *
 * This runs only when a Pixel ID is configured, and assumes no other plugin loads
 * a Meta pixel, so this is the only Meta pixel on the page. Google tracking is a
 * separate class, HALFBORG_PIXEL_Google.
 *
 * @package HalfborgPixelTrackingForWooCommerce
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'HALFBORG_PIXEL_Pixel' ) ) :

	/**
	 * HALFBORG_PIXEL_Pixel Class.
	 */
	class HALFBORG_PIXEL_Pixel {

		/**
		 * Script handle for the AddToCart helper (footer).
		 */
		const SCRIPT_HANDLE = 'halfborg-pixel';

		/**
		 * Script handle carrying the inline pixel base code (head, inline-only).
		 */
		const BASE_HANDLE = 'halfborg-pixel-base';

		/**
		 * Singleton instance.
		 *
		 * @var HALFBORG_PIXEL_Pixel|null
		 */
		private static $instance = null;

		/**
		 * Browser events queued for output in the footer.
		 *
		 * @var array
		 */
		private $queued_events = array();

		/**
		 * Returns the shared instance, registering hooks on first call.
		 *
		 * @return HALFBORG_PIXEL_Pixel
		 */
		public static function instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor. Wires up the browser-side hooks.
		 */
		private function __construct() {
			add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_script' ) );
			add_action( 'wp_head', array( $this, 'print_noscript_fallback' ), 5 );

			// Priority 15 is deliberate: HALFBORG_PIXEL_Events queues ViewContent /
			// InitiateCheckout on wp_footer at priority 10, and core prints the footer
			// scripts via wp_print_footer_scripts on wp_footer at priority 20. Attaching
			// the inline events at 15 therefore runs after everything is queued but
			// before the footer scripts are rendered.
			add_action( 'wp_footer', array( $this, 'add_queued_events_inline' ), 15 );
		}

		/**
		 * The configured Pixel ID, or empty string.
		 *
		 * @return string
		 */
		private function pixel_id() {
			return HALFBORG_PIXEL_Client::instance()->get_pixel_id();
		}

		/**
		 * Queues a browser event for footer output.
		 *
		 * @param string $event    Standard event name.
		 * @param array  $data     custom_data for the browser pixel (no PII).
		 * @param string $event_id Shared deduplication id (matches the CAPI event).
		 */
		public function queue_browser_event( $event, $data, $event_id ) {
			$this->queued_events[] = array(
				'event'    => $event,
				'data'     => $data,
				'event_id' => (string) $event_id,
			);
		}

		/**
		 * Enqueues the pixel base code and the AddToCart helper script.
		 */
		public function enqueue_script() {
			$pixel_id = $this->pixel_id();
			if ( '' === $pixel_id ) {
				return;
			}

			// Inline-only handle (src = false) so the base code is emitted through the
			// enqueue system rather than a hand-printed <script> tag. Registered for the
			// head (last arg false) to preserve the early load order the pixel needs.
			wp_register_script( self::BASE_HANDLE, false, array(), HALFBORG_PIXEL_VERSION, false );
			wp_enqueue_script( self::BASE_HANDLE );
			wp_add_inline_script( self::BASE_HANDLE, $this->get_base_code( $pixel_id ) );

			wp_enqueue_script(
				self::SCRIPT_HANDLE,
				HALFBORG_PIXEL_PLUGIN_URL . 'assets/js/halfborg-pixel.js',
				array( 'jquery' ),
				HALFBORG_PIXEL_VERSION,
				true
			);

			wp_localize_script(
				self::SCRIPT_HANDLE,
				'halfborgPixel',
				array(
					'restUrl'  => esc_url_raw( rest_url( 'halfborg-pixel/v1/add-to-cart' ) ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
					'currency' => get_woocommerce_currency(),
				)
			);
		}

		/**
		 * Builds the Meta Pixel base code (loader + init + PageView).
		 *
		 * The stock Meta snippet loads fbevents.js itself, so it is not enqueued
		 * separately — doing both would fetch the script twice.
		 *
		 * @param string $pixel_id The configured Pixel ID.
		 * @return string JavaScript, ready for wp_add_inline_script().
		 */
		private function get_base_code( $pixel_id ) {
			$snippet = "!function(f,b,e,v,n,t,s)"
				. "{if(f.fbq)return;n=f.fbq=function(){n.callMethod?"
				. "n.callMethod.apply(n,arguments):n.queue.push(arguments)};"
				. "if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';"
				. "n.queue=[];t=b.createElement(e);t.async=!0;"
				. "t.src=v;s=b.getElementsByTagName(e)[0];"
				. "s.parentNode.insertBefore(t,s)}(window, document,'script',"
				. "'https://connect.facebook.net/en_US/fbevents.js');\n";

			$snippet .= sprintf( "fbq('init', %s);\n", wp_json_encode( $pixel_id ) );
			$snippet .= "fbq('track', 'PageView');";

			return $snippet;
		}

		/**
		 * Prints the <noscript> tracking-pixel fallback.
		 *
		 * This is an <img>, not a script, so it cannot be enqueued.
		 */
		public function print_noscript_fallback() {
			$pixel_id = $this->pixel_id();
			if ( '' === $pixel_id ) {
				return;
			}
			?>
			<!-- Halfborg Pixel (noscript fallback) -->
			<noscript><img height="1" width="1" style="display:none"
			src="https://www.facebook.com/tr?id=<?php echo esc_attr( rawurlencode( $pixel_id ) ); ?>&ev=PageView&noscript=1"
			alt="" /></noscript>
			<!-- End Halfborg Pixel -->
			<?php
		}

		/**
		 * Attaches the queued page-load browser events (with eventID for dedup) as an
		 * inline script on the footer handle.
		 */
		public function add_queued_events_inline() {
			if ( empty( $this->queued_events ) || '' === $this->pixel_id() ) {
				return;
			}

			$js = '';
			foreach ( $this->queued_events as $queued ) {
				$js .= sprintf(
					"if ( typeof fbq === 'function' ) { fbq('track', %s, %s, { eventID: %s }); }\n",
					wp_json_encode( $queued['event'] ),
					wp_json_encode( (object) $queued['data'] ),
					wp_json_encode( $queued['event_id'] )
				);
			}

			wp_add_inline_script( self::SCRIPT_HANDLE, $js, 'after' );

			$this->queued_events = array();
		}
	}

	HALFBORG_PIXEL_Pixel::instance();

endif;
