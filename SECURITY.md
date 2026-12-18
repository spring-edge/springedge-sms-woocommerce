# Security

Please report security problems privately to **contact@springedge.com**, not in a public issue. We reply within a few working days.

How the plugin handles your data:

- The API key is stored in the WordPress options table and only sent to `https://web.springedge.com/api/` over HTTPS, as a POST field, so it never appears in a URL or web server log.
- Settings and admin AJAX actions check the `manage_woocommerce` capability and a nonce.
- OTP codes are stored only as an HMAC-SHA256 hash in a transient that expires after 5 minutes, with attempt, resend and hourly limits per phone and per IP address. The plugin never logs anyone in.
- The delivery report URL contains a random secret generated at activation; reports must also match the recipient of the logged message.
- The delivery log keeps time, phone number, event, order number, status and the API response, never the message text or OTP. It is deleted after the retention period and on uninstall.
