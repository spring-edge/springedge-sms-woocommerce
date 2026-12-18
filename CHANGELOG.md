# Changelog

## 0.2.1 (2026-12-17)

Live on WordPress.org.

- Removed OTP login. The plugin no longer logs users in; OTP is used only to verify the phone number on Cash on Delivery orders.

## 0.2.0 (2026-12-14)

- Fixed SpringEdge address; the service URL setting is gone (optional advanced override only).
- Pick your sender header and approved templates from your account; fill the template's variable slots with placeholders.
- Readable error messages; account problems pause sending; rate limits are honoured and never double-send.
- Delivery reports carry the message ID; **Refresh status** pulls the status of messages still awaiting delivery.

## 0.1.0 (2026-11-29)

- First release: order SMS, admin alert, COD verification by OTP, delivery log.
