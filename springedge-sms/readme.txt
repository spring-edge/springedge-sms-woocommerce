=== Spring Edge SMS for WooCommerce ===
Contributors: springedge
Tags: sms, woocommerce, otp, order notifications, cod
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 0.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Order SMS and COD order verification by OTP for WooCommerce through your Spring Edge SMS account, with a delivery log.

== Description ==

Spring Edge SMS for WooCommerce connects your store to your own Spring Edge SMS account (bring your own API key).

Features:

* Order SMS for Processing, On hold, Completed, Cancelled, Refunded and Failed, plus Shipped when your store has a custom order status with the slug "shipped".
* New-order alert SMS to an admin phone number.
* Each message has its own text with placeholders `{customer_name}`, `{order_id}`, `{order_total}`, `{order_status}`, `{site_name}` and `{tracking_url}`. In India the text must match a DLT-approved template exactly; only the variable parts may change.
* Unicode messages are detected automatically.
* COD order verification: on the classic checkout the customer must verify their billing phone with an OTP before a Cash on Delivery order can be placed.
* OTP rules: 6 digits, stored only as a hash, valid for 5 minutes, 3 attempts, 30 second resend cooldown, hourly send limits per phone number and per IP address.
* Delivery log: every SMS is logged and the delivery status is updated from the Spring Edge delivery report. Entries are deleted after a retention period (30 days by default).
* Credit balance and a "Send test SMS" button on the settings page.
* Order SMS are sent in the background (Action Scheduler) so checkout is never slowed down.
* Compatible with High-Performance Order Storage (HPOS).

You need a Spring Edge account, an API key and (in India) a DLT-registered sender ID and approved templates linked to your Spring Edge account. You can get a free test account at https://www.springedge.com/signup.

Limitations:

* COD verification works on the classic checkout (the `[woocommerce_checkout]` shortcode). The block checkout has no place to enter a code, so COD orders placed there are not verified.

== External services ==

This plugin connects to the Spring Edge SMS service (https://web.springedge.com/api/) to send the SMS you configure, to read your credit balance, to list your sender headers and approved templates, and to read the delivery status of messages. It is the only external service the plugin contacts, and it contacts it only after you enter your API key. The plugin has no tracking or telemetry.

What is sent and when:

* When an enabled order SMS fires (an order changes to a status you enabled, or a new order is placed and the admin alert is on): the recipient phone number (the customer's billing phone, or the admin phone), the message text, which can include the customer's name, order number, order total, order status, the site name and a tracking link, your API key, your sender ID, and a log reference and a delivery report URL on your site so Spring Edge can report the delivery status.
* When a customer asks for an OTP to verify a COD order: their phone number and a message containing the one-time code, plus the items above.
* When you press "Send test SMS": the phone number and message you typed.
* When you open the settings page with a saved key, or press "Check balance", "Load headers", "Load templates" or "Refresh status": your API key (and the sender name or a message id) to read your balance, headers, templates or delivery status.

Endpoints used (all `POST` to https://web.springedge.com/api/):

* `web/send` sends one SMS.
* `status/credit` returns your credit balance.
* `status/message` returns the delivery status of one message.
* `web/get_headers` lists your sender headers.
* `web/get_templates` lists the approved templates of one header.

Spring Edge handles the data it receives under its own terms of use (https://www.springedge.com/terms-of-use) and privacy policy (https://www.springedge.com/privacy-policy).

Delivery log data (time, phone number, event type, order number, status and the API response text) is stored in your own site's database in the table `{prefix}springedge_sms_log`. The message text and OTP codes are not stored in the log. Entries are deleted after the retention period you set (default 30 days) and when the plugin is uninstalled.

Delivery reports: Spring Edge calls a URL on your site, `/wp-json/springedge-sms/v1/dlr/{secret}`, with the message label, message id, recipient and status. The secret is generated when the plugin is activated and shown on the settings page.

== Privacy ==

The plugin adds suggested text to your privacy policy (Settings > Privacy). In short: the customer's billing phone number and the message content are shared with Spring Edge to deliver the SMS; a delivery log with the phone number, event type, order number and status is kept on your site for the retention period you set; OTP codes are stored only as a hash in a temporary record that expires after 5 minutes.

== Installation ==

1. Upload the `springedge-sms` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New > Upload.
2. Activate it. WooCommerce must be active.
3. Go to WooCommerce > Settings > Spring Edge SMS, enter the API key and press "Load headers" to pick your sender ID.
4. Send a test SMS, then enable the messages you want under "Order SMS" and "OTP" and pick an approved template for each.
5. In India, give Spring Edge your DLT entity, sender ID and templates once. Each message text you enable must match an approved template; the plugin does not send DLT IDs.

== Frequently Asked Questions ==

= Where do I get an account? =

Get a free test account at https://www.springedge.com/signup.

= Why was no SMS sent for my order? =

Open the order: a private order note says if the SMS was sent, skipped (missing or invalid phone) or failed. The Delivery log shows the response from Spring Edge.

= Does it work with the block checkout? =

Order SMS work with both checkouts. COD verification by OTP works on the classic checkout only.

= Is an SMS sent more than once per order? =

No. Each order gets at most one SMS per event.

== Changelog ==

= 0.2.1 =
* Removed OTP login. The plugin no longer logs users in; OTP is used only to verify the phone number on Cash on Delivery orders.

= 0.2.0 =
* Fixed Spring Edge address; the service URL setting is gone (optional advanced override only).
* Pick your sender header and approved templates from your account; fill the template's variable slots with placeholders.
* Readable error messages; account problems pause sending; rate limits are honoured and never double-send.
* Delivery reports carry the message id; "Refresh status" pulls the status of messages still awaiting delivery.

= 0.1.0 =
* First release.

== Upgrade Notice ==

= 0.2.1 =
OTP login has been removed. COD verification and order SMS are unchanged.

= 0.2.0 =
The service URL setting is no longer needed. Re-check your sender ID and message templates after updating.

= 0.1.0 =
First release.
