<?php

namespace Springedge_Sms\WhatsApp;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text messages, escaped where the plugin displays them.

final class Webhook
{
    const MEDIA_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];
    const RANK = ['accepted' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3, 'failed' => 4];

    /** Checks the X-Hub-Signature-256 header against the raw request body (exactly as received, before parsing). */
    public static function verifySignature($rawBody, $signatureHeader, $secret)
    {
        if (!is_string($secret) || $secret === '' || !is_string($signatureHeader) || !is_string($rawBody)) {
            return false;
        }
        $header = trim($signatureHeader);
        if (strtolower(substr($header, 0, 7)) !== 'sha256=') {
            return false;
        }
        $given = strtolower(substr($header, 7));
        if (!preg_match('/^[0-9a-f]{64}$/', $given)) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $rawBody, $secret), $given);
    }

    private static function s($v)
    {
        return Util::str($v);
    }

    private static function num($v)
    {
        return (is_int($v) || (is_float($v) && is_finite($v))) ? $v : null;
    }

    public static function normalizeErrors($v)
    {
        $out = [];
        foreach (Util::arr($v) as $e) {
            if (!is_array($e)) {
                continue;
            }
            $out[] = [
                'code' => Util::toInt(Util::get($e, 'code')),
                'title' => self::s(Util::get($e, 'title')),
                'message' => self::s(Util::get($e, 'message')),
                'details' => self::s(Util::get(Util::get($e, 'error_data'), 'details')),
            ];
        }
        return $out;
    }

    /**
     * Turns a webhook body (raw JSON string or decoded array) into a flat list of events.
     * Each event is an array with 'kind' => 'status' or 'message'; 'raw' holds the original part.
     */
    public static function parse($raw)
    {
        if (is_string($raw)) {
            $probe = json_decode($raw);
            if (!is_object($probe)) {
                throw new ValidationException(json_last_error() === JSON_ERROR_NONE ? 'Webhook body is not a JSON object' : 'Webhook body is not valid JSON');
            }
            $payload = json_decode($raw, true);
            if (!is_array($payload)) {
                $payload = [];
            }
        } elseif (is_array($raw) && !(Util::isList($raw) && $raw !== [])) {
            $payload = $raw;
        } else {
            throw new ValidationException('Webhook body is not a JSON object');
        }
        $events = [];
        if (Util::get($payload, 'object') !== 'whatsapp_business_account' || !is_array(Util::get($payload, 'entry'))) {
            return $events;
        }
        foreach ($payload['entry'] as $entry) {
            if (!is_array($entry) || !is_array(Util::get($entry, 'changes'))) {
                continue;
            }
            $wabaId = self::s(Util::get($entry, 'id'));
            foreach ($entry['changes'] as $change) {
                if (!is_array($change) || Util::get($change, 'field') !== 'messages' || !is_array(Util::get($change, 'value'))) {
                    continue;
                }
                $value = $change['value'];
                $meta = Util::arr(Util::get($value, 'metadata'));
                $base = [
                    'phoneNumberId' => self::s(Util::get($meta, 'phone_number_id')),
                    'wabaId' => $wabaId,
                    'displayPhoneNumber' => self::s(Util::get($meta, 'display_phone_number')),
                ];
                foreach (Util::arr(Util::get($value, 'statuses')) as $st) {
                    if (!is_array($st)) {
                        continue;
                    }
                    $pricing = Util::arr(Util::get($st, 'pricing'));
                    $events[] = array_merge([
                        'kind' => 'status',
                        'messageId' => self::s(Util::get($st, 'id')),
                        'status' => self::s(Util::get($st, 'status')),
                        'timestamp' => Util::toInt(Util::get($st, 'timestamp')),
                        'recipient' => self::s(Util::get($st, 'recipient_id')),
                        'reference' => self::s(Util::get($st, 'biz_opaque_callback_data')),
                        'category' => self::s(Util::get($pricing, 'category')),
                        'billable' => is_bool(Util::get($pricing, 'billable')) ? $pricing['billable'] : null,
                        'errors' => self::normalizeErrors(Util::get($st, 'errors')),
                    ], $base, ['raw' => $st]);
                }
                $contacts = Util::arr(Util::get($value, 'contacts'));
                foreach (Util::arr(Util::get($value, 'messages')) as $m) {
                    if (!is_array($m)) {
                        continue;
                    }
                    $type = self::s(Util::get($m, 'type'));
                    $from = self::s(Util::get($m, 'from'));
                    $name = null;
                    foreach ($contacts as $c) {
                        if (is_array($c) && self::s(Util::get($c, 'wa_id')) === $from) {
                            $name = self::s(Util::get(Util::get($c, 'profile'), 'name'));
                            break;
                        }
                    }
                    $ev = [
                        'kind' => 'message',
                        'messageId' => self::s(Util::get($m, 'id')),
                        'from' => $from,
                        'name' => $name,
                        'timestamp' => Util::toInt(Util::get($m, 'timestamp')),
                        'type' => $type,
                        'text' => null,
                        'button' => null,
                        'media' => null,
                        'location' => null,
                        'reaction' => null,
                        'contextMessageId' => self::s(Util::get(Util::get($m, 'context'), 'id')),
                    ];
                    if ($type === 'text') {
                        $ev['text'] = self::s(Util::get(Util::get($m, 'text'), 'body'));
                    } elseif ($type !== null && in_array($type, self::MEDIA_TYPES, true)) {
                        $md = Util::arr(Util::get($m, $type));
                        $ev['media'] = [
                            'id' => self::s(Util::get($md, 'id')),
                            'mimeType' => self::s(Util::get($md, 'mime_type')),
                            'sha256' => self::s(Util::get($md, 'sha256')),
                            'caption' => self::s(Util::get($md, 'caption')),
                            'filename' => self::s(Util::get($md, 'filename')),
                        ];
                    } elseif ($type === 'button') {
                        $b = Util::arr(Util::get($m, 'button'));
                        $p = self::s(Util::get($b, 'payload'));
                        $t = self::s(Util::get($b, 'text'));
                        $ev['button'] = ['id' => $p ?? $t, 'title' => $t ?? $p];
                    } elseif ($type === 'interactive') {
                        $it = Util::arr(Util::get($m, 'interactive'));
                        $reply = is_array(Util::get($it, 'button_reply')) ? $it['button_reply']
                            : (is_array(Util::get($it, 'list_reply')) ? $it['list_reply'] : null);
                        if ($reply !== null) {
                            $ev['button'] = ['id' => self::s(Util::get($reply, 'id')), 'title' => self::s(Util::get($reply, 'title'))];
                        }
                    } elseif ($type === 'location') {
                        $l = Util::arr(Util::get($m, 'location'));
                        $ev['location'] = [
                            'latitude' => self::num(Util::get($l, 'latitude')),
                            'longitude' => self::num(Util::get($l, 'longitude')),
                            'name' => self::s(Util::get($l, 'name')),
                            'address' => self::s(Util::get($l, 'address')),
                        ];
                    } elseif ($type === 'reaction') {
                        $r = Util::arr(Util::get($m, 'reaction'));
                        $ev['reaction'] = ['messageId' => self::s(Util::get($r, 'message_id')), 'emoji' => self::s(Util::get($r, 'emoji'))];
                    }
                    $events[] = array_merge($ev, $base, ['raw' => $m]);
                }
            }
        }
        return $events;
    }

    /** Verifies the signature, then parses. Throws ValidationException when the signature is wrong. */
    public static function handle($rawBody, $signatureHeader, $secret)
    {
        if (!self::verifySignature($rawBody, $signatureHeader, $secret)) {
            throw new ValidationException('Webhook signature does not match');
        }
        return self::parse($rawBody);
    }

    /** Status updates can arrive twice or out of order: apply one only if it moves the message forward. */
    public static function shouldApplyStatus($current, $incoming)
    {
        if (!is_string($incoming) || !array_key_exists(strtolower($incoming), self::RANK)) {
            return false;
        }
        $cur = (is_string($current) && array_key_exists(strtolower($current), self::RANK)) ? self::RANK[strtolower($current)] : 0;
        return self::RANK[strtolower($incoming)] > $cur;
    }

    /** "<message id>:<status>" for statuses, the message id for messages. */
    public static function eventKey(array $event)
    {
        return $event['kind'] === 'status' ? $event['messageId'] . ':' . $event['status'] : (string) $event['messageId'];
    }
}
