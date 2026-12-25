=== FastSpring for WooCommerce ===
Contributors: Enradia, Built Mighty
Tags: WooCommerce, Payment Gateway
Version: 2.7.2
Requires PHP: 7.4
Requires at least: 4.4
Tested up to: 6.8.1
Contributor: cyberwombat, Built Mighty
Stable tag: trunk
License: MIT
License URI: https://opensource.org/licenses/MIT
Contributors: cyberwombat, Built Mighty
Donate link: https://www.paypal.com/donate/?token=SiMqCFR8nI8ciqqKR8EpxBhGrBTAt6ye5kevdwvLF5MGjGTAO_oN7o-vDlWvRiBrZopSw0&country.x=US&locale.x=US

FastSpring For Woocommerce integrates your FastSpring account with your wordpress site

== Description ==

FastSpring For Woocommerce integrates your [FastSpring[(http://fastspring.com) account with your WordPress site. It provides support for both the hosted and popup version of FastSpring and provides webhook and API support for order validation as well as subscription support.

== Installation ==

View installation instructions [here](https://github.com/cyberwombat/woocommerce-fastspring-payment-gateway/wiki).

== Screenshots ==
 
1. FastSpring admin dashboard.
2. FastSpring payment popup option.

== Upgrade Notice == 

N/A

== Changelog ==
 
= 1.0.2 =
* Pass order ID as FS tag to avoid race conditions experienced with using transaction ID.

= 1.0.3 =
* Adjustement to discount calculation.

= 1.0.4 =
* Removed interim order confirm page - FS lauches right from checkout
* Option to use hosted page or popup

= 1.0.5 =
* Option for hosted storefront.
* Removed interim page - FS launches from checkout directly.

= 1.1.0 =
* Preliminary subscription support.

= 1.1.1 =
* Improved subscription support.

= 1.1.2 =
* Bug fix.

= 1.1.3 =
* Pricing bug fixed and improvements with coupons.

= 1.1.4 =
* Subscription pricing bug fixed.

= 1.1.5 =
* Upgrade FastSpring JavasScript to 0.7.6.

= 1.1.6 =
* Added FS debug functions

= 1.1.7 =
* Update quantity handling for locked behavior

= 1.1.8 =
* Test mode cleanup

= 1.1.9 =
* Better storefront path test handling

= 1.2.0 =
* Checkbox setting issue fix

= 1.2.1 =
* Refactor settings code

= 1.2.2 =
* Fix typo

= 1.2.3 =
* Support for payemnt icons, transaction URL

= 1.2.4 =
* Upgrade FastSpring JavasScript to 0.8.3

= 1.2.5 =
* Fix typo causing subscription activate issues

= 1.3.0 =
* Address functionality which passes discounts from WooCommerce to FastSpring

= 2.0.0 =
* Built Mighty has taken over plugin maintenance. Updated author/contributor details.
* Full compatibility with WooCommerce 9.3.1 and WordPress 6.6.2.
* Feature: Discounts and coupons now sync from WooCommerce to FastSpring, including proportional distribution and display in FastSpring checkout.
* Feature: New settings for temporary order deletion time—customize FastSpring popup session timeout and temp order lifetime.
* Improvement: Popup checkout now supports session timeout with automatic page refresh after expiry.
* Improvement: Better error handling and user feedback during checkout, including multi-message display.
* Improvement: Admin can now use human-readable time formats (e.g., "1h 5m") for temp order deletion in settings.
* Improvement: Improved FastSpring webhook handling—customer address and invoice URL are now attached to orders.
* Patch: Improved nonce handling for guest checkout compatibility.
* Patch: Improved logging and minor performance tweaks.
* Misc: Updated plugin meta, version numbers, and documentation.

= 2.1.0 =
* Fixed JavaScript event binding for the `#place_order` button and improved code consistency in `fastspring-checkout.js`.
* Ensured orders are properly associated with the current logged-in user before updating customer data.
* Cleaned up order creation logic for better readability and maintainability.
* Updated plugin version and compatibility metadata for WordPress and WooCommerce.

= 2.2.0 =
* Added reload_checkout_on_order_received_script to reload checkout after payment completion.
* Improved order ID tracking in WooCommerce session for consistent order management.
* Updated redirect logic for smoother post-payment experience.

= 2.3.0 =
* Improved checkout process reliability by adding an `isCheckoutProcessing` flag to prevent double submissions and duplicate orders.
* Enhanced event handling for the `#place_order` button to support both click and keyboard events, restricting form submission to valid user actions (only on Enter key for keyboard events).

= 2.4.0 =

* Enhanced temporary order handling by persisting applied coupons and discount data in order meta for improved reliability.
* Added static `is_temp_order` method for consistent and reusable temporary order identification.
* Refactored codebase to use `is_temp_order` for all temporary order checks.
* During temporary order creation, applied coupons are now backed up, removed from the cart, and restored after order creation to maintain cart consistency.
* Applied coupons and discount totals are now stored in the `_fs_temp_order_data` meta key, with new `wc_fs_temp_order_data` filter and `wc_fs_update_temp_order_meta` action for extensibility.
* Discounts are now applied to finalized orders using data from temporary order meta, not the current cart, ensuring accuracy.
* Temporary order meta (_fs_temp_order_data) is now deleted when converting to an actual order, preventing stale or orphaned data.

= 2.5.0 =

* Improved the redirect logic in `fastspringPopupCloseHandler` (`assets/js/fastspring-checkout.js`) to check for the existence of `redirect_url` before attempting a redirect, and to construct the URL more robustly using the `URL` API. Throws an error if the redirect URL is missing.
* Wrapped the reload script in an IIFE and fixed the selector logic in `reload_checkout_on_order_received_script` (`includes/class-wc-gateway-fastspring.php`) to only execute when appropriate.
* Ensured the reload script is properly closed and executed by moving the closing parenthesis and semicolon into the script block.

= 2.5.1 =
* Improved nonce verification in `ajax_get_receipt()` by checking for the security field before verifying, preventing errors from malformed payloads.
* Enhanced order data handling in `ajax_get_receipt()` by setting `order_id` to `0` if the order object is not found, avoiding undefined variable issues.
* Added checks before clearing the session in `delete_temp_order()` to ensure the session object exists and supports the required method, preventing runtime errors.

= 2.6.0 =
* Stamp temp orders with `_fs_checkout_started_at` at checkout creation so the cleanup cron can detect in-flight FastSpring sessions (VAL-879).
* Exempt temp orders from `delete_old_temp_orders()` when their FS checkout started within a 7-day window — filterable via `wc_fs_session_exemption_window` — preventing the cron from deleting orders out from under an open FastSpring popup (VAL-879).
* Quarantine FastSpring webhooks whose referenced Woo order no longer exists: persist a summary entry in the `wc_fs_orphan_webhooks` option, dump the full payload to the FastSpring log, and email the site admin (deduped per FS reference per 24h) so silent webhook failures surface immediately (VAL-879).
* Add a dismissible admin notice on `manage_woocommerce` screens that summarizes quarantined orphan webhooks and links to the FastSpring log for manual replay (VAL-879).

= 2.6.1 =
* Strip the `id` attribute WordPress 6.3+ auto-injects on the FastSpring Builder script tag so our `id="fsc-api"` replacement isn't a duplicate. Browsers keep only the first `id`, which was breaking `document.getElementById('fsc-api')` inside FS Builder and preventing the checkout popup from opening (VAL-882).
* Clear `_fs_checkout_started_at` when a temp order converts to a real order so the VAL-879 cron-exemption marker no longer lingers on finalized orders (VAL-882).

= 2.7.0 =
* Confirm every payment with the FastSpring Orders API before an order is marked paid, on both the webhook and the popup-close path. The FastSpring order must be completed, match the gateway's live or test mode, be tagged with the Woo order, and match its currency and amount. A transient failure answers 503 so FastSpring retries; a definitive mismatch leaves the order unpaid, with an order note and an admin email (VAL-924).
* Verify the `X-FS-Signature` HMAC on every webhook with `hash_equals()`, and add a Webhook Signature Check setting. Report only (the default) logs unsigned or invalid webhooks and still processes them; Enforce rejects them with HTTP 401 so FastSpring retries. Results are counted under the setting (VAL-924).
* Ignore webhook events from the other mode (test events on a live site, live events on a test-mode site) before any handler runs (VAL-924).
* Honor the Logging setting, which was never read, and always log warnings and errors (VAL-924).

= 2.7.1 =
* Report a FastSpring API refusal (HTTP 403) as a refused server rather than rejected credentials. The log reason and the admin alert now say to check that the server's IP address is on FastSpring's API allowlist, and the waiting orders complete on FastSpring's next retry (VAL-951).
* Give HTTP 403 its own alert subject, "FastSpring is refusing this server's payment checks (HTTP 403)", with its own 6-hour throttle, so an earlier "payment checks are failing" alert can't hide it. HTTP 401 keeps its credentials wording (VAL-951).
* Include the HTTP status of FastSpring's last API response (`http_code`) in the payment check result (VAL-951).

= 2.7.2 =
* Set the order's billing city, state, postcode and country from the FastSpring order that confirmed the payment, on both the webhook and the popup-close path, before the order completes. A part FastSpring doesn't have keeps the order's own value (VAL-952).
* Remove `add_address_to_order()`, which looked for a webhook field FastSpring doesn't send (VAL-952).

= 2.7.3 =
* Delete old temporary orders in batches. The cleanup queries only unpaid temporary orders (pending, failed or cancelled) that are past both the deletion time and the in-flight window, as IDs, 50 at a time and oldest first. A run stops after 1,000 deletions, 60 seconds, or at 75% of PHP's memory limit, and the next run carries on, so a large backlog no longer exhausts memory. The limits are filterable via `wc_fs_temp_order_cleanup_batch_size`, `wc_fs_temp_order_cleanup_max_per_run` and `wc_fs_temp_order_cleanup_time_limit` (VAL-957).
* Log and skip an order whose deletion fails instead of stopping the run, and log a one-line summary of each run that deletes something, fails or stops early (VAL-957).
* Never delete a processing order, or any order with a paid date, a transaction ID or a FastSpring order ID. `delete_temp_order()` now returns whether it deleted the order (VAL-957).
* Schedule the cleanup once instead of on every request. The `cron` option is left alone unless the event is missing, duplicated or on the wrong interval, and then every copy is replaced by one event in a single write (VAL-957).
* Reschedule the cleanup when a settings save moves the Temp Order Deletion Time across one hour. The check compared the schedule with an interval name that was never registered, and read the settings from before the save (VAL-957).

= 2.7.4 =
* Fix the return from FastSpring for customers whose account is created at checkout. The security token they were given was tied to no login session, so the return was refused: they saw an error after paying and could pay again (VAL-960).
* Fix the return for a payment made on another page, such as PayPal's, when the account is created at checkout. The customer comes back to a new checkout page, and by the time it reloads, WooCommerce has emptied the cart and dropped the order from the session. The order is now found by its FastSpring reference, for the logged-in customer only (VAL-960).
* When a customer checks out for a product they've just paid for and never saw the receipt, send them to that receipt instead of taking a second payment. This happens once per order, so a deliberate second purchase still works. The 24-hour window is filterable via `wc_fs_repeat_payment_window`, and 0 turns the check off (VAL-960).
* Never put a new payment on an order that's already paid, refunded or on hold. A new order is created instead (VAL-960).
* After a payment, the checkout page no longer shows "error processing your order" when the return fails. It says that the payment was received, and it doesn't start another payment. If only the receipt request fails, the customer still gets to the receipt (VAL-960).
* Record a second payment for an already paid order as an order note and email the site admin. Do the same when one customer pays for the same product in two orders within 24 hours. In test mode, only the note is added (VAL-960).
* Complete an order in one request at a time, so that the webhook and the browser's return can't both complete it. A paid order is never set back to pending when the browser's return can't confirm the payment (VAL-960).
