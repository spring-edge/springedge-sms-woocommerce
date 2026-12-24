# Changelog

## 0.3.2 (2026-12-22)

Live on WordPress.org.

- Renamed to SpringEdge Messaging for WooCommerce, as it now sends WhatsApp as well as SMS. Name, tags and short description only: same settings, same plugin folder and slug (`springedge-sms`).

## 0.3.1 (2026-12-20)

- WhatsApp: templates with more than one button can now have a different value for each button (one per line, in button order). A single line still fills every button, as in 0.3.0.

## 0.3.0 (2026-12-18)

- New: WhatsApp for order messages through the SpringEdge WhatsApp API (same API key). Off by default: every message keeps sending SMS until you choose WhatsApp for it.
- New: WhatsApp tab with Phone number ID, WABA ID, "Test WhatsApp connection" (sends nothing) and "Load approved templates".
- New: per message "Send by" (SMS, WhatsApp, WhatsApp then SMS, both), WhatsApp template, values from placeholders, header and button values.
- New: WhatsApp messages in the delivery log with their status (accepted, sent, delivered, read, failed), refreshed with "Refresh status".
- Safe sending: one Idempotency-Key per order event, so a retry is never sent or charged twice; when SpringEdge gives no clear answer the message is not resent and no SMS is added.

## 0.2.1 (2026-12-17)

- Removed OTP login. The plugin no longer logs users in; OTP is used only to verify the phone number on Cash on Delivery orders.

## 0.2.0 (2026-12-14)

- Fixed SpringEdge address; the service URL setting is gone (optional advanced override only).
- Pick your sender header and approved templates from your account; fill the template's variable slots with placeholders.
- Readable error messages; account problems pause sending; rate limits are honoured and never double-send.
- Delivery reports carry the message ID; **Refresh status** pulls the status of messages still awaiting delivery.

## 0.1.0 (2026-11-29)

- First release: order SMS, admin alert, COD verification by OTP, delivery log.
