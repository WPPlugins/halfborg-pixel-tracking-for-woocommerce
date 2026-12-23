=== Halfborg Pixel Tracking for WooCommerce ===
Contributors: alexhalfborg
Tags: woocommerce, conversion api, google analytics, google ads, pixel
Requires at least: 5.0
Tested up to: 7.0
Requires PHP: 7.2
Requires Plugins: woocommerce
Stable tag: 1.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends WooCommerce e-commerce events to the Meta Pixel and Conversions API, Google Analytics 4, Google Ads and ChatGPT Ads.

== Description ==

Halfborg Pixel Tracking for WooCommerce sends your store's e-commerce events to Meta, Google and ChatGPT Ads from one plugin.

For Meta, it sends events both from the browser (Meta Pixel) and from your server (Facebook Conversions API), so conversions are still recorded when the browser pixel is blocked. The two halves share an event ID so Meta counts each event once.

For Google, it loads one Google tag at the top of every page and sends the full WooCommerce funnel to Google Analytics 4 and Google Ads.

For ChatGPT Ads, it loads OpenAI's pixel and reports the funnel from the browser, and can also send each paid order from your server through OpenAI's Conversions API. The two share an event ID so OpenAI counts each order once.

= Features =

* Meta: ViewContent, AddToCart, InitiateCheckout and Purchase, sent from both the browser and the server with deduplication
* Google Analytics 4: view_item_list, select_item, view_item, add_to_cart, remove_from_cart, view_cart, begin_checkout, add_shipping_info, add_payment_info and purchase, with full item data
* Google Ads: purchase conversion with transaction ID, new-customer flag and optional cart data for Merchant Center, dynamic remarketing (retail) with product IDs that match your Merchant Center feed, and optional enhanced conversions
* Google Ads server-side purchases (optional): each paid order is also sent from your server, so the sale still counts when the browser tag is blocked or the customer never returns from the payment page. Google matches it to the browser conversion by order number and counts it once
* ChatGPT Ads: page views, product views, adds to cart, checkout starts and purchases from OpenAI's pixel, plus optional server-side purchases through OpenAI's Conversions API, deduplicated against the pixel. Optionally, hashed customer details go with the pixel to help OpenAI match purchases to ad clicks
* A clear choice of where Google Ads counts purchases from (the Google Ads tag, or an import from GA4), and a summary of what is being sent where
* Each Google purchase is reported once, even if the thank-you page is reloaded, and reopening an old order's thank-you page is not reported as a new sale
* Consent Mode defaults that deny storage in the EEA, UK and Switzerland until a consent tool updates them
* Shop managers and administrators are left out of Google tracking by default
* Works with WooCommerce's High-Performance Order Storage (HPOS)
* Works with the classic and the block-based cart and checkout, and with classic and block themes
* Customer data is SHA-256 hashed before it is sent

= How It Works =

1. As a visitor browses, adds to cart and checks out, the plugin sends each step to the services you have configured
2. Google add-to-cart and remove-from-cart events are recorded from WooCommerce's own cart, so they are captured whether the product was added from a product page, a shop page link, an AJAX button or a cart block, and when a quantity is changed
3. When a customer completes an order, the purchase is sent with its value, currency, items and order number
4. Customer data is hashed with SHA-256 before it leaves your server

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/halfborg-pixel-tracking-for-woocommerce` directory, or install the plugin through the WordPress plugins screen directly.
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Go to WooCommerce > Pixel Tracking to configure the plugin
4. For Meta, enter your Facebook Conversions API Access Token and Pixel ID
5. For Google, enter your GA4 Measurement ID and/or Google Ads Conversion ID and purchase conversion label
6. Deactivate any other plugin that sends the same events to Meta or Google, so nothing is counted twice

== Frequently Asked Questions ==

= Where do I find my Facebook Conversions API Access Token? =

You can generate an access token in Events Manager. Go to Events Manager > Data Sources > select your Pixel > Settings > Conversions API > Generate access token.

Facebook's official instructions: https://developers.facebook.com/docs/marketing-api/conversions-api/get-started/

= Where do I find my Facebook Pixel ID? =

Your Pixel ID can be found in Events Manager under Data Sources, next to your pixel name.

Facebook's official instructions: https://www.facebook.com/business/help/952192354843755

= Where do I find my GA4 Measurement ID? =

In Google Analytics, go to Admin > Data streams, open your web stream, and copy the Measurement ID (it starts with G-).

Google's official instructions: https://support.google.com/analytics/answer/9539598

= Where do I find my Google Ads Conversion ID and label? =

In Google Ads, go to Goals > Conversions, open your Purchase conversion action, and choose to set up the tag yourself. The event snippet contains send_to: 'AW-XXXXXXXXX/label'. The part before the slash is the Conversion ID and the part after it is the label.

Google's official instructions: https://support.google.com/google-ads/answer/6095821

= Google Ads says sold item IDs can't be matched to Merchant Center. What do I check? =

The product IDs the plugin sends must be the IDs in your Merchant Center feed. Check two settings under WooCommerce > Pixel Tracking: "Remarketing Product ID" must match your feed plugin's ID format, and "Product Variations in Feed" must match whether your feed lists each variation separately or only the parent product. Products you have excluded from your feed are not in Merchant Center, so they can never be matched; their sales still count as conversions.

= Google Ads shows 0% basket data coverage for my purchase conversion. Why? =

Google Ads only reads sold products from the purchase conversion when it also knows which Merchant Center account they belong to. Enter your Merchant Center ID under WooCommerce > Pixel Tracking. Feed Country and Feed Language default to your store's country and site language; change them only if your feed targets a different country or language.

= My GA4 property is linked to Google Ads. Which purchase should be Primary? =

Only one. If Google Ads has both its own Purchase conversion action and a purchase imported from GA4 set to Primary, every sale is counted twice.

Under WooCommerce > Pixel Tracking, "Google Ads Purchases" asks which one you use. "Counted by the Google Ads tag" is recommended, because enhanced conversions, cart data and server-side purchases only work on that conversion; in Google Ads (Goals > Conversions) keep that action as Primary and set the GA4 purchase to Secondary. If you choose "Imported from Google Analytics 4", the plugin stops sending its own purchase conversion to Google Ads and you keep the GA4 purchase as Primary. The plugin cannot change Primary and Secondary for you; that is set in Google Ads.

= How do I set up server-side purchases for Google Ads? =

Server-side purchases send each paid order to Google Ads from your server through Google's Data Manager API, into the same Purchase conversion action the browser tag uses. Under WooCommerce > Pixel Tracking, tick "Server-Side Purchases" and follow the five steps that appear. Each one links to the Google page it needs:

1. Service account key. In Google Cloud, enable the Data Manager API in a project, create a service account there with the "Service Usage Consumer" role, and download a JSON key for it. Choose that file on the settings page and save.
2. Give it access to Google Ads. The settings page now shows the service account's email address with a Copy button. In Google Ads, under Admin > Access and security, add it as a user with Standard access.
3. Google Ads Account ID. The 10-digit number at the top right of Google Ads.
4. Purchase conversion action. In Google Ads, under Goals > Conversions, open the Purchase conversion action your label comes from (its Source must be "Website"), copy the page address from your browser and paste it in. The plugin keeps the number after ctId=.
5. Connection check. Each time you save, the plugin asks Google to check the settings, without recording anything, and tells you whether they work or what to change.

Enter a Manager Account ID only if you added the service account to a manager account instead of the Google Ads account itself. Google's own background reading: https://developers.google.com/data-manager/api/devguides/quickstart/set-up-access

Orders are sent about 15 minutes after they are paid. Only orders placed through the checkout after you switch this on are sent; orders made by shop staff or created in the admin are not. For the first 14 days Google reports server-only conversions but does not use them for bidding.

= Why was a server-side purchase not sent for an order? =

A failed send adds a private note to the order and shows the reason, with what to change, under "Step 5: Connection check" on the settings page. Orders with a billing address in the EEA, the UK or Switzerland are not sent server-side by default, because the server cannot see what the customer chose in your consent banner; developers can grant consent with the `halfborg_pixel_google_server_consent` filter.

= How do I set up ChatGPT Ads tracking? =

Under WooCommerce > Pixel Tracking, in the ChatGPT Ads section, enter your Pixel ID from ChatGPT Ads Manager (Conversions). That loads the pixel and reports page views, product views, adds to cart, checkout starts and purchases. If you pasted OpenAI's pixel snippet into your theme or a snippets plugin before, remove it, or events are counted twice.

To also send purchases from your server, create a Conversions API key for the same pixel in Ads Manager and paste it into "Conversions API Key". Each time you save, the plugin asks OpenAI to check the settings, without recording anything. Paid orders are then sent about a minute after payment, with the same event ID as the pixel's purchase, so an order seen by both is counted once.

OpenAI's instructions: https://developers.openai.com/ads/measurement-pixel and https://developers.openai.com/ads/conversions-api

= Why was a ChatGPT Ads purchase not sent from the server for an order? =

Only orders placed through the checkout after you saved the key are sent; orders made by shop staff or created in the admin are not. A failed send adds a private note to the order and shows the reason under "Connection check" on the settings page. Orders with a billing address in the EEA, the UK or Switzerland are not sent server-side by default, because the server cannot see what the customer chose in your consent banner; developers can grant consent with the `halfborg_pixel_openai_server_consent` filter.

= Which customer details does the ChatGPT Ads pixel send? =

None, unless you tick "Customer Details in Pixel" in the ChatGPT Ads section. It is off by default.

When it is on, the pixel gets with each purchase the customer's email address, phone number, first and last name and customer ID, each SHA-256 hashed on your server, plus the billing country, state, city and postcode. Logged-in customers' account details are given to the pixel in the same way on the cart, checkout and account pages. They are never added to other pages, because a page cache could show one customer's details to another.

Nothing is added for customers with a billing address in the EEA, the UK or Switzerland, or when the pixel starts with consent denied. Developers can change that with the `halfborg_pixel_openai_user_data_consent` filter, and can change the details, or return an empty array to send none, with the `halfborg_pixel_openai_user_data` filter.

OpenAI also offers automatic advanced matching, a setting of your pixel at OpenAI rather than of this plugin. When it is on, OpenAI's script looks for customer details on your pages itself and hashes them in the browser, and the limits above do not apply to it.

= How do I make the ChatGPT Ads pixel wait for cookie consent? =

OpenAI's pixel treats consent as granted unless told otherwise. Return false from the `halfborg_pixel_openai_consent_default` filter and the pixel starts with consent denied: it sends nothing and sets no cookies until your consent tool calls `oaiq("consent", true)` in the browser. Server-side purchases are then also held back unless you grant them with the `halfborg_pixel_openai_server_consent` filter.

= Can I use it alongside other Google or Meta tracking plugins? =

Only if those plugins are not sending the same events. Two plugins sending GA4 or Google Ads events will count every page view, add to cart and purchase twice. Switch the duplicate tracking off in the other plugin, or deactivate it.

= Is this plugin compatible with WooCommerce HPOS? =

Yes, this plugin is fully compatible with WooCommerce's High-Performance Order Storage (HPOS) feature.

== Screenshots ==

1. Settings page

== External services ==

This plugin connects to Meta (Facebook), Google and OpenAI to send e-commerce tracking events. This is the core purpose of the plugin and it cannot function without them. Each service is used only once you enter its ID on the settings screen.

**1. Meta Conversions API (server-side)**

The plugin sends conversion events from your server to the Meta Conversions API endpoint at `https://graph.facebook.com`. This is what allows conversions to be attributed to your Meta ad campaigns even when the browser pixel is blocked.

Events are sent when a visitor views a product (ViewContent), adds a product to the cart (AddToCart), begins checkout (InitiateCheckout), and completes an order (Purchase).

The data sent with these events is: the customer's email address, phone number, first and last name, city, state, postcode and country — each of which is irreversibly hashed with SHA-256 before it leaves your server — together with the order or product value, the currency, the product IDs, the number of items, an event ID used for deduplication, the page URL, and the visitor's IP address, browser user-agent and Meta browser cookies (`_fbc` and `_fbp`), which Meta requires in unhashed form for attribution.

Nothing is sent until you enter a Pixel ID and a Conversions API Access Token on the settings screen. If either is missing, no server-side event is sent.

**2. Meta Pixel (browser-side)**

When a Pixel ID is configured, the plugin loads Meta's tracking script `fbevents.js` from `https://connect.facebook.net` into your visitors' browsers, and the pixel reports page views and the events listed above to `https://www.facebook.com`. Each browser event carries the same event ID as its server-side counterpart so Meta can deduplicate the pair. A `<noscript>` image fallback to `https://www.facebook.com/tr` is included for visitors with JavaScript disabled.

This service is provided by Meta Platforms, Inc. Please review their terms and privacy policy, and make sure your site's own privacy policy and cookie consent notice disclose this tracking to your visitors:

* Meta Terms of Service: https://www.facebook.com/legal/terms/
* Meta Business Tools Terms: https://www.facebook.com/legal/terms/businesstools
* Meta Privacy Policy: https://www.facebook.com/privacy/policy/

**3. Google Analytics 4 and Google Ads (browser-side)**

When a GA4 Measurement ID or Google Ads Conversion ID is configured, the plugin loads Google's tag `gtag.js` from `https://www.googletagmanager.com` into your visitors' browsers. Nothing is loaded for Google if both IDs are empty.

The tag reports page views and the following events to Google Analytics (`google-analytics.com`) and Google Ads (`google.com`, `googleadservices.com`, `doubleclick.net`): product list views, product clicks, product views, add to cart, remove from cart, cart views, begin checkout, shipping and payment method selection, and purchases. These events carry the product IDs, SKUs, names, categories, prices and quantities involved, the cart or order value, the currency, any coupon codes, and for purchases the order number, tax and shipping. If you enter a Merchant Center ID, the Google Ads purchase conversion also carries that ID, your feed's country and language, the sold product IDs, prices and quantities, and the order discount. Google's tag also collects the page URL, the visitor's IP address, browser details and Google cookies.

If you turn on enhanced conversions, the purchase conversion also includes the customer's billing email address, phone number, first and last name and street address, each SHA-256 hashed before it is added to the page, plus their unhashed city, state, postcode and country.

This service is provided by Google LLC. Please review their terms and privacy policy, and make sure your site's own privacy policy and cookie consent notice disclose this tracking to your visitors:

* Google Terms of Service: https://policies.google.com/terms
* Google Analytics Terms of Service: https://marketingplatform.google.com/about/analytics/terms/us/
* Google Privacy Policy: https://policies.google.com/privacy

**4. Google Ads server-side purchases (Google Data Manager API)**

This is off by default. When you tick "Server-Side Purchases" and enter a service account key, your Google Ads account ID and a conversion action ID, the plugin sends each paid order from your server to Google's Data Manager API at `https://datamanager.googleapis.com`, so Google Ads can record the purchase even when the browser tag did not run. To sign in, the plugin first exchanges a token signed with your service account key at Google's OAuth endpoint, `https://oauth2.googleapis.com`; that request carries the service account's email address and no customer data.

One request is sent per order, about 15 minutes after the order is paid, and only for orders placed through the checkout by visitors the Google tag was active for. Orders with a billing address in the EEA, the UK or Switzerland are not sent unless a developer grants consent through a filter.

The data sent with each order is: the order number, the time it was paid, the conversion value and currency, your Google Ads account ID and conversion action ID, the Google click ID stored in the visitor's Google cookies (`_gcl_aw` or `_gcl_gb`) when there is one, and the customer's IP address and browser user-agent as recorded on the order. If enhanced conversions are on, it also includes the customer's billing email address, phone number, first name and last name, each SHA-256 hashed before it leaves your server, plus their unhashed country and postcode. If you entered a Merchant Center ID, it also includes that ID, your feed's country and language, the sold product IDs, prices and quantities, and the order discount.

The connection check, which runs when you save the settings and when you click "Check again", sends one sample request with no customer data, which Google validates without recording.

This service is provided by Google LLC:

* Google APIs Terms of Service: https://developers.google.com/terms
* Google Ads Data Processing Terms: https://business.safety.google/adsprocessorterms/
* Google Privacy Policy: https://policies.google.com/privacy

**5. ChatGPT Ads pixel (browser-side)**

When a ChatGPT Ads Pixel ID is configured, the plugin loads OpenAI's pixel script `oaiq.min.js` from `https://bzrcdn.openai.com` into your visitors' browsers, and the pixel reports events to `https://bzr.openai.com`. Nothing is loaded for OpenAI if the Pixel ID is empty.

The pixel reports page views, product views, adds to cart, checkout starts and purchases. These events carry the page title, the product IDs, names, prices and quantities involved, the cart or order value, the currency, and for purchases an event ID built from the order ID, used for deduplication.

If you turn on "Customer Details in Pixel" (off by default), then with a purchase, and on the cart, checkout and account pages for logged-in customers, the plugin also gives the pixel the customer's billing email address, phone number, first name, last name and customer ID, each SHA-256 hashed before it leaves your server, and their unhashed billing country, state, city and postcode. This is not done for customers with a billing address in the EEA, the UK or Switzerland unless a developer grants consent through a filter.

If automatic advanced matching is switched on for your pixel at OpenAI, OpenAI's script also detects customer details on your pages by itself and sends them hashed; the plugin does not control this. OpenAI's pixel also collects the site address, the visitor's IP address and browser details, and sets two first-party cookies: `__oppref` (the ad click the visit came from) and `__obref` (a random browser reference).

**6. ChatGPT Ads server-side purchases (OpenAI Conversions API)**

This is off until you also enter a Conversions API key. The plugin then sends each paid order from your server to OpenAI's Conversions API at `https://bzr.openai.com`, so the purchase is recorded even when the pixel did not run.

One request is sent per order, about a minute after the order is paid, and only for orders placed through the checkout by visitors the pixel was active for. Orders with a billing address in the EEA, the UK or Switzerland are not sent unless a developer grants consent through a filter.

The data sent with each order is: your Pixel ID, the event ID built from the order ID, the time the order was paid, your site's address, the order value and currency, the sold product IDs, names, prices and quantities, the values of the `__oppref` and `__obref` cookies when present, the customer's billing email address, phone number, first name, last name and customer ID (for customers with an account), each SHA-256 hashed before it leaves your server, and their unhashed billing country, state, city and postcode, IP address and browser user-agent as recorded on the order.

The connection check, which runs when you save the settings and when you click "Check again", sends one sample request with no customer data, which OpenAI validates without recording.

These services are provided by OpenAI. Please review their terms and privacy policy, and make sure your site's own privacy policy and cookie consent notice disclose this tracking to your visitors:

* OpenAI Terms of Use: https://openai.com/policies/terms-of-use/
* OpenAI Privacy Policy: https://openai.com/policies/privacy-policy/

== Changelog ==

= 1.5.1 =
* ChatGPT Ads: new "Customer Details in Pixel" setting, off by default. The pixel only gets customer details when you turn it on

= 1.5.0 =
* ChatGPT Ads: the pixel can send the customer's details with a purchase, so OpenAI can match more orders to ad clicks. Email, phone, names and customer ID are SHA-256 hashed on your server first
* ChatGPT Ads: logged-in customers' details are also given to the pixel on the cart, checkout and account pages, and never on pages that could be cached
* ChatGPT Ads: server-side purchases now include the hashed customer ID
* No customer details go to the pixel for customers in the EEA, the UK or Switzerland. New filters for developers: `halfborg_pixel_openai_user_data_consent` and `halfborg_pixel_openai_user_data`

= 1.4.0 =
* New: ChatGPT Ads. Enter your Pixel ID and the plugin loads OpenAI's pixel and reports page views, product views, adds to cart, checkout starts and purchases
* New: optional server-side purchases for ChatGPT Ads through OpenAI's Conversions API. Each paid order is sent from your server with the same event ID as the pixel's purchase, so it is counted once
* The Conversions API key is checked with OpenAI each time you save, and is never shown again after saving

= 1.3.0 =
* New: optional server-side purchases for Google Ads. Each paid order is also sent from your server through Google's Data Manager API, into the same conversion action as the browser tag, and counted once
* New "Google Ads Purchases" setting to say whether Google Ads counts purchases from its own tag or from a GA4 import, with the matching Primary/Secondary step to take in Google Ads
* Server-side setup is a five-step guide on the settings page: choose the key file instead of pasting it, copy the address to add to Google Ads, paste the conversion action's page address, and the connection is checked each time you save, with plain instructions when Google refuses it
* New "Fill these in from the tag snippet" helper: paste Google's event snippet and the Conversion ID and purchase label are filled in
* New "What is being sent" table on the settings page, and settings that don't apply to your setup are hidden
* Fix: reopening the thank-you page of an old order no longer reports a new purchase to Google or Meta. Only orders created or paid within the last day are reported (developers can change this with the `halfborg_pixel_purchase_max_age` filter)
* The settings page now confirms when settings are saved

= 1.2.2 =
* Google Ads: the purchase conversion can now carry cart data (sold products, Merchant Center ID, feed country and language, discount), so Google Ads reports basket data and which products sold
* New "Merchant Center ID", "Feed Country" and "Feed Language" settings; leave the Merchant Center ID empty to keep the previous behaviour

= 1.2.1 =
* Google Ads: variations now send their own product ID by default, matching feeds that list each variation separately, so sold items match Merchant Center
* Google Ads: a variable product's views send its default (or first in-stock) variation instead of the parent, which isn't in such feeds
* New "Product Variations in Feed" setting for feeds that list only parent products

= 1.2.0 =
* Adds Google Analytics 4 and Google Ads tracking, configured under WooCommerce > Pixel Tracking
* Loads one Google tag near the top of the page head, with Consent Mode defaults for the EEA, UK and Switzerland
* GA4 events across the funnel: view_item_list, select_item, view_item, add_to_cart, remove_from_cart, view_cart, begin_checkout, add_shipping_info, add_payment_info and purchase
* Google Ads purchase conversion with transaction ID, a choice of conversion value and a new-customer flag, plus retail dynamic remarketing with a choice of product ID format to match your Merchant Center feed
* Optional Google Ads enhanced conversions, hashed on the server
* Works with both the classic and the block-based cart, checkout, mini-cart and order confirmation, and with classic and block themes
* Add-to-cart and remove-from-cart are captured from WooCommerce's cart hooks, so every route into the cart is covered, including quantity changes
* The Google purchase events fire once per order, even if the thank-you page is reloaded
* Shop managers and administrators are excluded from Google tracking by default

= 1.1.0 =
* Initial release
* Sends server-side Purchase events to the Facebook Conversions API, plus browser Meta Pixel and Conversions API events fired together with a shared event_id for deduplication
* Server-side + browser ViewContent, AddToCart and InitiateCheckout events, with a REST endpoint so browser-initiated AddToCart events deduplicate against the server event
* Captures the _fbc and _fbp cookies at checkout (reconstructing fbc from an fbclid URL parameter when the cookie is unavailable) and includes them in the payload
* Hashes customer email, phone, name and address fields (SHA-256) before sending, per Facebook Advanced Matching
* Compatible with WooCommerce's High-Performance Order Storage (HPOS)
* Redirects to the settings screen on plugin activation
* Adds a Settings link to the plugin listing on the Plugins screen
* IMPORTANT: disable any other Meta/Facebook pixel (e.g. in Pixel Manager) to avoid duplicate browser events