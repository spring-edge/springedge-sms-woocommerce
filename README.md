# SpringEdge Messaging for WooCommerce

[![Tests](https://github.com/spring-edge/springedge-woocommerce/actions/workflows/ci.yml/badge.svg)](https://github.com/spring-edge/springedge-woocommerce/actions/workflows/ci.yml)
[![WordPress.org](https://img.shields.io/wordpress/plugin/v/springedge-sms?label=wordpress.org)](https://wordpress.org/plugins/springedge-sms/)
[![Latest release](https://img.shields.io/github/v/release/spring-edge/springedge-woocommerce)](https://github.com/spring-edge/springedge-woocommerce/releases/latest)
[![License: GPL v2+](https://img.shields.io/badge/license-GPLv2%2B-blue.svg)](LICENSE)

**SMS and WhatsApp messaging for [WooCommerce](https://woocommerce.com) stores**, through your [SpringEdge](https://www.springedge.com) account. Send order updates by SMS, WhatsApp or both, alert yourself to every new order, and verify Cash on Delivery orders with an OTP, with a delivery log for every message.

**Install it from WordPress.org:** [wordpress.org/plugins/springedge-sms](https://wordpress.org/plugins/springedge-sms/), where the plugin is listed as *SpringEdge Messaging for WooCommerce* (formerly *Spring Edge SMS for WooCommerce*; Plugins > Add New > search "SpringEdge"). This repository is the source code; WordPress.org is where updates are delivered.

## Features

- **Order SMS** for Processing, On hold, Completed, Cancelled, Refunded and Failed, plus **Shipped** when your store has an order status with the slug `shipped`.
- **New-order alert** to an admin phone number.
- **Approved templates from your account:** pick the sender ID (header) and the DLT-approved template for each message from lists loaded from SpringEdge, then fill the template's `{#var#}` blanks with placeholders: `{customer_name}` `{order_id}` `{order_total}` `{order_status}` `{site_name}` `{tracking_url}`.
- **COD verification by OTP** on the classic checkout: the customer verifies the billing phone before a Cash on Delivery order can be placed. 6-digit codes stored only as a hash, 5-minute expiry, 3 attempts, 30-second resend cooldown, hourly limits per phone and per IP address.
- **Delivery log** with the status of every SMS (delivery reports plus a **Refresh status** button), automatic clean-up after a retention period.
- **Credit balance** and **Send test SMS** on the settings page.
- Order SMS go out in the background (Action Scheduler), so checkout is never slowed down. At most one SMS per order per event.
- Hindi and other non-GSM text is sent as Unicode automatically.
- Clear SpringEdge error messages; account problems (wrong key, no credits) pause sending; rate limits are honoured and never double-send.
- Compatible with High-Performance Order Storage (HPOS).
- **WhatsApp (optional, off by default):** send any order message as an approved WhatsApp template through your SpringEdge WhatsApp number, with the same API key. For each message choose **SMS**, **WhatsApp**, **WhatsApp, then SMS if WhatsApp refuses**, or **WhatsApp and SMS**. Template values come from the same placeholders; text, image, video and PDF headers and link or coupon buttons are supported. A WhatsApp message is never sent twice for the same order event, and an SMS is added only when WhatsApp certainly did not send it. WhatsApp messages appear in the delivery log with their status (accepted, sent, delivered, read, failed).

## Requirements

| | |
|---|---|
| WordPress | 6.4 or newer (tested up to 7.2) |
| WooCommerce | 8.0 or newer (tested up to 11.3) |
| PHP | 7.4 or newer |
| SpringEdge | An account with SMS credits, an API key, and in India a DLT-registered sender ID with approved templates linked to your SpringEdge account. [Get a free test account](https://www.springedge.com/signup). For WhatsApp: a WhatsApp number connected in SpringEdge, approved WhatsApp templates, and WhatsApp allowed on the API key |

## Installation

1. In WordPress, open **Plugins > Add New**, search for **SpringEdge** and install **SpringEdge Messaging for WooCommerce**. Or download the zip from the [latest release](https://github.com/spring-edge/springedge-woocommerce/releases/latest) and use **Plugins > Add New > Upload Plugin**.
2. Activate it. WooCommerce must be active.
3. Open **WooCommerce > Settings > Spring Edge SMS**.

## Quick start

1. **Connection:** paste your API key (from [web.springedge.com](https://web.springedge.com), developer section), press **Load headers** and pick your sender ID, set the admin phone, save. The page shows your credit balance.
2. Press **Send test SMS** to check the connection.
3. **Order SMS:** for each status you want, tick **Send this SMS**, choose **Use an approved template**, pick the template and fill each blank with a placeholder or fixed text. Save.
4. **OTP** (optional): tick **Verify COD orders** and pick the OTP template (`{otp}` goes in its code blank).
5. Place a test order and check **Delivery log**.
6. **WhatsApp** (optional): on the **WhatsApp** tab enter the **Phone number ID** and **WABA ID** (SpringEdge panel > WhatsApp > Connections), press **Test WhatsApp connection**, then on each order message set **Send by** and pick a **WhatsApp template**.

The full walkthrough, including DLT tips and a troubleshooting table, is in **[docs/GUIDE.md](docs/GUIDE.md)**.

## Known limitations

- COD verification works on the classic checkout (the `[woocommerce_checkout]` shortcode). The block checkout has no place to enter a code, so COD orders placed there are not verified. Order SMS work on both checkouts.
- In India, SpringEdge only delivers text that matches an approved DLT template. The plugin does not send DLT IDs; SpringEdge links your entity, headers and templates to your account.

## External services and privacy

The plugin talks only to the SpringEdge API (`https://web.springedge.com/api/`, and `https://web.springedge.com/api/whatsapp/v1/` once you set up WhatsApp), and only after you enter an API key. There is no tracking or telemetry. What is sent and when is listed in the "External services" section of [springedge-sms/readme.txt](springedge-sms/readme.txt). The message text and OTP codes are never stored in the delivery log.

## Development

```
springedge-sms/      the plugin (this folder is what gets zipped and uploaded to WordPress.org)
.wordpress-org/      WordPress.org icon and banner
tests/               WordPress + WooCommerce in Docker, a stand-in SpringEdge API and the scenario tests
build.sh             builds dist/springedge-sms-<version>.zip
```

Run the tests (needs Docker; nothing is sent to SpringEdge, all requests go to the stand-in):

```sh
tests/setup.sh       # WordPress on 127.0.0.1:8089, WooCommerce, the plugin, stand-in API on 127.0.0.1:4011
tests/run-tests.sh   # order SMS, OTP, delivery reports, errors, rate limits, uninstall: prints PASS/FAIL per check
tests/phpcs.sh       # WordPress coding standards
```

CI runs PHP lint on 7.4, 8.2 and 8.4, the WordPress coding standards, and the full Docker scenario run on every push.

Releases: bump the version in `springedge-sms/springedge-sms.php` and `readme.txt` (Stable tag), add a changelog entry in both `readme.txt` and [CHANGELOG.md](CHANGELOG.md), run `./build.sh`, then publish to WordPress.org SVN and attach the zip to a GitHub release.

## Support

- Email: [contact@springedge.com](mailto:contact@springedge.com)
- WordPress.org support forum: [wordpress.org/support/plugin/springedge-sms](https://wordpress.org/support/plugin/springedge-sms/)
- Bugs and feature requests: [GitHub issues](https://github.com/spring-edge/springedge-woocommerce/issues)
- Security issues: see [SECURITY.md](SECURITY.md)

## License

[GPLv2 or later](LICENSE) © Spring Edge
