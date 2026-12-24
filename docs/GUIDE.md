# SpringEdge Messaging for WooCommerce: setup guide

This guide takes you from a fresh install to working order SMS, optional WhatsApp order messages and COD verification in about 15 minutes.

## 1. Before you start

You need:

- A **SpringEdge account** with SMS credits. [Get a free test account](https://www.springedge.com/signup).
- Your **API key**: log in to [web.springedge.com](https://web.springedge.com) and open the developer section.
- In India: a **DLT-registered sender ID** (header) and **approved DLT templates**, linked to your SpringEdge account. SpringEdge only delivers text that matches one of your approved templates. The plugin does not send DLT IDs; SpringEdge already knows them from your account.
- WordPress 6.4+, WooCommerce 8.0+, PHP 7.4+.

## 2. Install

1. **Plugins > Add New**, search **SpringEdge**, install **SpringEdge Messaging for WooCommerce**, activate.
2. Open **WooCommerce > Settings > Spring Edge SMS**. The tab has four sections: **Connection**, **Order SMS**, **OTP** and **Delivery log**.

## 3. Connection

| Field | What to enter |
|---|---|
| API key | Your SpringEdge API key |
| Sender ID | Press **Load headers** and pick your approved header from the list, or type it |
| Default country code | `91` for India. Added to 10-digit phone numbers |
| Admin phone | The number that receives the new-order alert |
| Log retention (days) | How long delivery log rows are kept (default 30; 0 keeps them forever) |
| Advanced: address override | Leave empty |

Save. The page now shows your **credit balance**. Type your own number under **Send test SMS** and press the button: the SMS should arrive within seconds.

## 4. Order SMS

Each order status has its own message:

| Message | Sent when |
|---|---|
| Processing, On hold, Completed, Cancelled, Refunded, Failed | The order changes to that status |
| Shipped | The order changes to a status with the slug `shipped` (add one with any order status or shipping plugin) |
| New order alert (admin) | A new order is placed; goes to the admin phone |

For each message you want:

1. Tick **Send this SMS**.
2. Choose **Use an approved template**. Press **Load templates** if the list is empty.
3. Pick the template. One input appears for each `{#var#}` blank. Fill each with a placeholder or fixed text:

| Placeholder | Becomes |
|---|---|
| `{customer_name}` | Billing first and last name |
| `{order_id}` | Order number |
| `{order_total}` | Total, for example `INR 1299.00` |
| `{order_status}` | Status name |
| `{site_name}` | Your site title |
| `{tracking_url}` | Tracking link (from Shipment Tracking or the `_tracking_url` order field) |

4. Save. The **Message** box shows the exact text that will be sent.

You can also type the text yourself instead of choosing a template. It must then match an approved template exactly (only the variable parts may differ); the page warns you when it matches none of your templates.

The SMS goes to the order's **billing phone**. Each order gets at most one SMS per event, sent in the background a few seconds after the status change.

## 5. WhatsApp order messages (optional)

SMS keeps working exactly as before until you choose WhatsApp for a message.

**Before you start:** a WhatsApp number connected in your SpringEdge panel, at least one **approved** WhatsApp template (created and approved in the SpringEdge panel), and WhatsApp allowed on your API key.

**WhatsApp tab** (WooCommerce > Settings > Spring Edge SMS > WhatsApp):

| Field | What to enter |
|---|---|
| Phone number ID | From the SpringEdge panel: WhatsApp > Connections |
| WABA ID | WhatsApp Business Account ID, same place |

Save, then press **Test WhatsApp connection**. It sends nothing and shows the connected number, its name and its quality rating. **Load approved templates** refreshes the template lists.

**For each order message** (Order SMS tab):

1. **Send by**: **SMS** (default), **WhatsApp**, **WhatsApp, then SMS if WhatsApp refuses**, or **WhatsApp and SMS**.
2. **WhatsApp template**: pick an approved template.
3. **WhatsApp values**: one line per template variable, in order, using the same placeholders as the SMS (for example `{customer_name}` then `{order_id}`). For named variables write `first_name = {customer_name}`.
4. **WhatsApp header**: only for templates with a header: the text for a text header, or a public https link for an image, video or PDF header.
5. **WhatsApp button values**: only for buttons that take a value (a link that ends in a variable, a coupon code): one per line, in button order, for example `{order_id}`. One line fills every such button.

How sending works:

- Each order event sends at most one WhatsApp message: a retry uses the same Idempotency-Key, so SpringEdge never sends or charges it twice.
- **WhatsApp, then SMS** sends the SMS only when WhatsApp certainly did not send (for example the number is not on WhatsApp, or the template was refused). If SpringEdge gives no clear answer, nothing more is sent: check the delivery log.
- WhatsApp templates can be sent at any time (no 24-hour window applies to templates).
- The **Delivery log** shows WhatsApp messages with their status: accepted, sent, delivered, read or failed. **Refresh status** updates them.

## 6. COD verification by OTP (optional)

Stops fake Cash on Delivery orders: the customer must confirm the billing phone with a code before a COD order can be placed.

1. Open **OTP**, tick **Verify COD orders**.
2. Pick the OTP template and put `{otp}` in its code blank (`{site_name}` is also available). Save.
3. On the checkout, when the customer selects Cash on Delivery, a **Send code to my phone** box appears below the billing details.

Rules: 6-digit code, valid 5 minutes, 3 attempts, one resend every 30 seconds, hourly limits per phone and per IP address. The code is stored only as a hash.

This works on the **classic checkout** (a page with the `[woocommerce_checkout]` shortcode). The block checkout has no place for the code box, so COD orders placed there are not verified; the OTP section warns you when your checkout page uses the block. To switch, edit the Checkout page and replace the Checkout block with the shortcode `[woocommerce_checkout]`.

## 7. Delivery log

**Delivery log** lists every SMS: time, phone, event, order, status and SpringEdge's reply. Statuses:

| Status | Meaning |
|---|---|
| `AWAITED-DLR` | Accepted by SpringEdge, waiting for the operator's delivery report |
| `DELIVRD` | Delivered to the phone |
| `UNDELIV`, `FAILED`, `EXPIRED`, `REJECTD` | Not delivered |
| `DNDNUMB` | Number is on the DND list (promotional headers only) |
| `INVLD-NUM` | Invalid number |
| `failed` | SpringEdge refused the request; the reply column says why |

Statuses update from SpringEdge's delivery reports. If a row stays `AWAITED-DLR`, press **Refresh status** to fetch the latest status from SpringEdge.

Each order also gets a private **order note** saying whether the SMS was sent, skipped (missing or invalid phone) or failed.

## 8. Troubleshooting

| Problem | Fix |
|---|---|
| "Invalid API Key" | Copy the key again from web.springedge.com. Sending pauses for 10 minutes after an account error; saving a new key lifts the pause |
| "Invalid Sender ID" | Use **Load headers** and pick a header from your account |
| "Invalid Template Match" | The text differs from your approved template. Choose **Use an approved template** instead of typing |
| "Insufficent Funds" or "Inactive Account" | Add credits in your SpringEdge account |
| "Promo Time Exceeded" | Promotional headers can only send between 9 AM and 9 PM |
| No SMS for an order | Open the order: the order note says why. Check that the message is enabled and the billing phone is filled in |
| SMS late by a minute or more | Order SMS use Action Scheduler, which runs on site traffic or WP-Cron. On a quiet site, set up a real cron job for `wp-cron.php` |
| COD orders go through without a code | Your checkout uses the block checkout; see section 6 |
| "WhatsApp is not set up" | Fill in the API key, Phone number ID and WABA ID on the WhatsApp tab and save |
| "The key works, but this Phone number ID is not in this WhatsApp account" | Copy both IDs again from the SpringEdge panel (WhatsApp > Connections) |
| "No approved WhatsApp template is chosen for this message" | Pick a WhatsApp template for that message, or set **Send by** back to SMS |
| WhatsApp message failed: 131047 or "24-hour window" | Only templates can be sent outside the 24-hour window; the plugin always sends templates, so check the template is approved |
| WhatsApp message failed: 131026 | The number is not on WhatsApp. Use **WhatsApp, then SMS** so these customers get an SMS |

## 9. Privacy

The customer's phone number and the message are sent to SpringEdge to deliver the SMS. The plugin adds suggested text to your privacy policy (**Settings > Privacy**). The delivery log never stores the message text or OTP codes and is deleted after the retention period and when you uninstall the plugin.

## Support

[contact@springedge.com](mailto:contact@springedge.com) · [WordPress.org forum](https://wordpress.org/support/plugin/springedge-sms/) · [GitHub issues](https://github.com/spring-edge/springedge-woocommerce/issues)
