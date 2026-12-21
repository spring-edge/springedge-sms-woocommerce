<?php

namespace Springedge_Sms\WhatsApp;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text messages, escaped where the plugin displays them.

use Springedge_Sms\WhatsApp\Transport\WordPressTransport;
use Springedge_Sms\WhatsApp\Transport\TransportInterface;

/**
 * SpringEdge WhatsApp API client. Same behaviour as the TypeScript and Python versions.
 *
 *   $wa = new Client(['apiKey' => '...', 'phoneNumberId' => '...', 'wabaId' => '...']);
 *   $r = $wa->sendTemplate('9876543210', 'order_update', 'en', $components, ['idempotencyKey' => 'order-1042-shipped']);
 */
class Client
{
    const VERSION = '0.1.0';
    const DEFAULT_BASE_URL = 'https://web.springedge.com/api/whatsapp/v1';
    const MAX_UPLOAD_BYTES = 10485760;
    const MEDIA_TYPES = ['image', 'document', 'video', 'audio', 'sticker'];
    const UPLOAD_MIME_TYPES = [
        'image/jpeg', 'image/png', 'application/pdf', 'text/plain',
        'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'video/mp4', 'video/3gpp', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr', 'audio/ogg',
    ];
    const TEMPLATE_STATUSES = ['APPROVED', 'PENDING', 'REJECTED', 'PAUSED'];

    /** @var string */
    private $apiKey;
    /** @var string|null */
    private $phoneNumberId;
    /** @var string|null */
    private $wabaId;
    /** @var string */
    private $baseUrl;
    /** @var int */
    private $timeoutMs;
    /** @var int */
    private $maxRetries;
    /** @var TransportInterface */
    private $transport;
    /** @var callable */
    private $sleep;
    /** @var string */
    private $userAgent;

    /**
     * @param array $config apiKey (required), phoneNumberId, wabaId, baseUrl, timeoutMs (30000),
     *                      maxRetries (2, after HTTP 429 only), transport (TransportInterface), sleep (callable(int $ms)), userAgent
     */
    public function __construct(array $config)
    {
        $key = Util::get($config, 'apiKey');
        if (!is_string($key) || trim($key) === '') {
            throw new ValidationException('API key is missing');
        }
        $this->apiKey = trim($key);
        $pn = Util::get($config, 'phoneNumberId');
        $this->phoneNumberId = ($pn !== null && trim((string) $pn) !== '') ? trim((string) $pn) : null;
        $wb = Util::get($config, 'wabaId');
        $this->wabaId = ($wb !== null && trim((string) $wb) !== '') ? trim((string) $wb) : null;
        $base = Util::get($config, 'baseUrl');
        $this->baseUrl = rtrim($base !== null ? (string) $base : self::DEFAULT_BASE_URL, '/');
        if (!preg_match('#^https?://\S+$#', $this->baseUrl)) {
            throw new ValidationException('Base URL must start with https://');
        }
        $this->timeoutMs = (int) (Util::get($config, 'timeoutMs') ?? 30000);
        $this->maxRetries = max(0, (int) (Util::get($config, 'maxRetries') ?? 2));
        $t = Util::get($config, 'transport');
        if ($t !== null && !($t instanceof TransportInterface)) {
            throw new ValidationException('transport must implement TransportInterface');
        }
        $this->transport = $t ?? new WordPressTransport();
        $s = Util::get($config, 'sleep');
        $this->sleep = is_callable($s) ? $s : function ($ms) {
            usleep((int) $ms * 1000); // only after HTTP 429
        };
        $ua = Util::get($config, 'userAgent');
        $this->userAgent = is_string($ua) && $ua !== '' ? $ua : 'springedge-whatsapp-php/' . self::VERSION;
    }

    public function getPhoneNumberId()
    {
        return $this->phoneNumberId;
    }

    public function getWabaId()
    {
        return $this->wabaId;
    }

    // ------------------------------------------------------------------ sending

    /**
     * Sends any message payload in Meta's format. messaging_product is added and "to" is cleaned.
     * @param array $options idempotencyKey, reference, replyTo
     * @return array{messageId:string, waId:?string, input:?string, messageStatus:?string}
     */
    public function send(array $payload, array $options = [])
    {
        $pnid = $this->needPhoneNumberId();
        $body = $payload;
        $body['messaging_product'] = 'whatsapp';
        $body['to'] = Phone::normalize(Util::get($payload, 'to'));
        $idem = $this->applyOptions($body, $options);
        $res = $this->request('POST', '/' . rawurlencode($pnid) . '/messages', ['json' => $body, 'idempotencyKey' => $idem]);
        $json = json_decode($res['body'], true);
        $msg = is_array($json) && is_array(Util::get($json, 'messages')) && is_array(Util::get($json['messages'], 0)) ? $json['messages'][0] : null;
        $id = $msg !== null ? Util::str(Util::get($msg, 'id')) : null;
        if ($msg === null || $id === null || $id === '') {
            throw new WhatsAppException('The reply had no message ID: the message may or may not have been sent', 'unknown', null, $res['status']);
        }
        $contact = is_array(Util::get($json, 'contacts')) && is_array(Util::get($json['contacts'], 0)) ? $json['contacts'][0] : [];
        return [
            'messageId' => $id,
            'waId' => Util::str(Util::get($contact, 'wa_id')),
            'input' => Util::str(Util::get($contact, 'input')),
            'messageStatus' => Util::str(Util::get($msg, 'message_status')),
        ];
    }

    public function sendTemplate($to, $name, $language, array $components = [], array $options = [])
    {
        Util::requireText($name, 'Template name', 512);
        Util::requireText($language, 'Template language', 20);
        $template = ['name' => trim($name), 'language' => ['code' => trim($language)]];
        if ($components) {
            $template['components'] = array_values($components);
        }
        return $this->send(['to' => $to, 'type' => 'template', 'template' => $template], $options);
    }

    /** Builds the components from plain values (see Templates::build) and sends. */
    public function sendTemplateWithValues($to, array $template, array $values, array $options = [])
    {
        $status = Util::get($template, 'status');
        if ($status !== null && strtoupper((string) $status) !== 'APPROVED') {
            throw new ValidationException('Template "' . Util::get($template, 'name') . '" is ' . $status . ', not APPROVED');
        }
        Phone::normalize($to);
        $components = Templates::build($template, $values);
        return $this->sendTemplate($to, (string) $template['name'], (string) (Util::get($template, 'language') ?? ''), $components, $options);
    }

    /** Free text. Only within 24 hours of the customer's last message. @param array $options previewUrl + send options */
    public function sendText($to, $body, array $options = [])
    {
        Util::requireText($body, 'Text', 4096);
        $text = ['body' => $body];
        if (array_key_exists('previewUrl', $options) && $options['previewUrl'] !== null) {
            $text['preview_url'] = (bool) $options['previewUrl'];
        }
        return $this->send(['to' => $to, 'type' => 'text', 'text' => $text], $options);
    }

    /** @param array $media link or id, caption, filename (documents) */
    public function sendMedia($to, $type, array $media, array $options = [])
    {
        if (!in_array($type, self::MEDIA_TYPES, true)) {
            throw new ValidationException('Media type must be one of ' . implode(', ', self::MEDIA_TYPES));
        }
        $hasLink = Util::get($media, 'link') !== null;
        $hasId = Util::get($media, 'id') !== null;
        if ($hasLink === $hasId) {
            throw new ValidationException('Give exactly one of link or id');
        }
        $out = [];
        if ($hasLink) {
            if (!is_string($media['link']) || !preg_match('#^https://\S+$#i', $media['link'])) {
                throw new ValidationException('Media link must be a public https:// address');
            }
            $out['link'] = $media['link'];
        } else {
            if ($type === 'sticker') {
                throw new ValidationException('Send stickers by link');
            }
            $id = Util::str($media['id']);
            if ($id === null || Util::isBlank($id)) {
                throw new ValidationException('Media id is empty');
            }
            $out['id'] = $id;
        }
        if (Util::get($media, 'filename') !== null) {
            if ($type !== 'document') {
                throw new ValidationException('filename is only for documents');
            }
            $out['filename'] = Util::requireText($media['filename'], 'filename', 240);
        }
        if (Util::get($media, 'caption') !== null) {
            if ($type === 'audio' || $type === 'sticker') {
                throw new ValidationException("A caption can't be sent with " . $type);
            }
            $out['caption'] = Util::requireText($media['caption'], 'Caption', 1024);
        }
        return $this->send(['to' => $to, 'type' => $type, $type => $out], $options);
    }

    /** Up to 3 reply buttons: [['id' => .., 'title' => ..]]. @param array $options header, footer + send options */
    public function sendButtons($to, $body, array $buttons, array $options = [])
    {
        Util::requireText($body, 'Text', 1024);
        if (!Util::isList($buttons) || count($buttons) < 1 || count($buttons) > 3) {
            throw new ValidationException('Give 1 to 3 buttons');
        }
        $ids = [];
        $titles = [];
        $list = [];
        foreach ($buttons as $i => $b) {
            if (!is_array($b)) {
                throw new ValidationException('Button ' . ($i + 1) . ' must be [id, title]');
            }
            $id = Util::requireText(Util::get($b, 'id'), 'Button ' . ($i + 1) . ' id', 256);
            $title = Util::requireText(Util::get($b, 'title'), 'Button ' . ($i + 1) . ' title', 20);
            if (in_array($id, $ids, true)) {
                throw new ValidationException('Button id "' . $id . '" is used twice');
            }
            if (in_array($title, $titles, true)) {
                throw new ValidationException('Button title "' . $title . '" is used twice');
            }
            $ids[] = $id;
            $titles[] = $title;
            $list[] = ['type' => 'reply', 'reply' => ['id' => $id, 'title' => $title]];
        }
        $interactive = ['type' => 'button', 'body' => ['text' => $body], 'action' => ['buttons' => $list]];
        $this->headerFooter($interactive, $options);
        return $this->send(['to' => $to, 'type' => 'interactive', 'interactive' => $interactive], $options);
    }

    /** A list menu: up to 10 rows in all. $sections = [['title' => .., 'rows' => [['id', 'title', 'description']]]] */
    public function sendList($to, $body, $buttonLabel, array $sections, array $options = [])
    {
        Util::requireText($body, 'Text', 4096);
        Util::requireText($buttonLabel, 'List button label', 20);
        if (!Util::isList($sections) || count($sections) < 1 || count($sections) > 10) {
            throw new ValidationException('Give 1 to 10 sections');
        }
        $ids = [];
        $total = 0;
        $out = [];
        foreach ($sections as $si => $sec) {
            $rows = Util::get($sec, 'rows');
            if (!Util::isList($rows) || $rows === []) {
                throw new ValidationException('Section ' . ($si + 1) . ' needs rows');
            }
            $section = [];
            if (Util::get($sec, 'title') !== null) {
                $section['title'] = Util::requireText($sec['title'], 'Section ' . ($si + 1) . ' title', 24);
            } elseif (count($sections) > 1) {
                throw new ValidationException('Every section needs a title when there is more than one');
            }
            $section['rows'] = [];
            foreach ($rows as $ri => $r) {
                $total++;
                if (!is_array($r)) {
                    throw new ValidationException('Row ' . ($ri + 1) . ' must be [id, title]');
                }
                $id = Util::requireText(Util::get($r, 'id'), 'Row ' . ($ri + 1) . ' id', 200);
                if (in_array($id, $ids, true)) {
                    throw new ValidationException('Row id "' . $id . '" is used twice');
                }
                $ids[] = $id;
                $row = ['id' => $id, 'title' => Util::requireText(Util::get($r, 'title'), 'Row ' . ($ri + 1) . ' title', 24)];
                if (Util::get($r, 'description') !== null) {
                    $row['description'] = Util::requireText($r['description'], 'Row ' . ($ri + 1) . ' description', 72);
                }
                $section['rows'][] = $row;
            }
            $out[] = $section;
        }
        if ($total > 10) {
            throw new ValidationException('A list can have at most 10 rows in all');
        }
        $interactive = ['type' => 'list', 'body' => ['text' => $body], 'action' => ['button' => $buttonLabel, 'sections' => $out]];
        $this->headerFooter($interactive, $options);
        return $this->send(['to' => $to, 'type' => 'interactive', 'interactive' => $interactive], $options);
    }

    public function sendLinkButton($to, $body, $displayText, $url, array $options = [])
    {
        Util::requireText($body, 'Text', 1024);
        Util::requireText($displayText, 'Button text', 20);
        if (!is_string($url) || !preg_match('#^https?://\S+$#i', $url)) {
            throw new ValidationException('Button link must start with https://');
        }
        $interactive = ['type' => 'cta_url', 'body' => ['text' => $body],
            'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => $displayText, 'url' => $url]]];
        $this->headerFooter($interactive, $options);
        return $this->send(['to' => $to, 'type' => 'interactive', 'interactive' => $interactive], $options);
    }

    /** @param array $location latitude, longitude, name, address */
    public function sendLocation($to, array $location, array $options = [])
    {
        $lat = Util::get($location, 'latitude');
        $lon = Util::get($location, 'longitude');
        if (!(is_int($lat) || is_float($lat)) || !is_finite($lat) || $lat < -90 || $lat > 90) {
            throw new ValidationException('Latitude must be between -90 and 90');
        }
        if (!(is_int($lon) || is_float($lon)) || !is_finite($lon) || $lon < -180 || $lon > 180) {
            throw new ValidationException('Longitude must be between -180 and 180');
        }
        $loc = ['latitude' => $lat, 'longitude' => $lon];
        if (Util::get($location, 'name') !== null) {
            $loc['name'] = Util::requireText($location['name'], 'Location name', 1000);
        }
        if (Util::get($location, 'address') !== null) {
            $loc['address'] = Util::requireText($location['address'], 'Location address', 1000);
        }
        return $this->send(['to' => $to, 'type' => 'location', 'location' => $loc], $options);
    }

    public function sendContacts($to, array $contacts, array $options = [])
    {
        if (!Util::isList($contacts) || $contacts === []) {
            throw new ValidationException('Give at least one contact');
        }
        foreach ($contacts as $i => $c) {
            $fn = Util::get(Util::get($c, 'name'), 'formatted_name');
            if (!is_string($fn) || Util::isBlank($fn)) {
                throw new ValidationException('Contact ' . ($i + 1) . ' needs name.formatted_name');
            }
        }
        return $this->send(['to' => $to, 'type' => 'contacts', 'contacts' => $contacts], $options);
    }

    /** React to a customer's message; an empty emoji removes the reaction. */
    public function sendReaction($to, $messageId, $emoji, array $options = [])
    {
        Util::requireText($messageId, 'Message id', 512);
        Util::requireText($emoji, 'Emoji', 10, true);
        return $this->send(['to' => $to, 'type' => 'reaction', 'reaction' => ['message_id' => $messageId, 'emoji' => $emoji]], $options);
    }

    /** Blue ticks on a customer's message (and those before it). */
    public function markRead($messageId)
    {
        $pnid = $this->needPhoneNumberId();
        Util::requireText($messageId, 'Message id', 512);
        $res = $this->request('POST', '/' . rawurlencode($pnid) . '/messages',
            ['json' => ['messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $messageId]]);
        $json = json_decode($res['body'], true);
        return is_array($json) && Util::get($json, 'success') === true;
    }

    // ------------------------------------------------------------------ files

    /** Upload a file (up to 10 MB, given as a string of bytes) and get an id to use in messages for 30 days. */
    public function uploadMedia($data, $filename, $mimeType)
    {
        $pnid = $this->needPhoneNumberId();
        if (!is_string($data) || $data === '') {
            throw new ValidationException('The file is empty');
        }
        if (strlen($data) > self::MAX_UPLOAD_BYTES) {
            throw new ValidationException('Files can be up to 10 MB');
        }
        Util::requireText($filename, 'File name', 240);
        if (preg_match('/["\r\n\\\\]/', $filename)) {
            throw new ValidationException('File name has a character that is not allowed (" \\ or a line break)');
        }
        $mime = is_string($mimeType) ? strtolower(trim(explode(';', $mimeType)[0])) : '';
        if (!in_array($mime, self::UPLOAD_MIME_TYPES, true)) {
            throw new ValidationException('File type "' . $mimeType . '" can\'t be uploaded (stickers go by link)');
        }
        $boundary = '----SpringEdgeWhatsApp' . bin2hex(random_bytes(16));
        $body = '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="messaging_product"' . "\r\n\r\nwhatsapp\r\n"
            . '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="type"' . "\r\n\r\n" . $mime . "\r\n"
            . '--' . $boundary . "\r\n" . 'Content-Disposition: form-data; name="file"; filename="' . $filename . '"' . "\r\n"
            . 'Content-Type: ' . $mime . "\r\n\r\n" . $data . "\r\n"
            . '--' . $boundary . "--\r\n";
        $res = $this->request('POST', '/' . rawurlencode($pnid) . '/media',
            ['body' => $body, 'contentType' => 'multipart/form-data; boundary=' . $boundary]);
        $json = json_decode($res['body'], true);
        $id = is_array($json) ? Util::str(Util::get($json, 'id')) : null;
        if ($id === null || $id === '') {
            throw new WhatsAppException('The upload reply had no file id', 'unknown', null, $res['status']);
        }
        return $id;
    }

    /** @return array{id:string, url:?string, mimeType:?string, sha256:?string, fileSize:?int} */
    public function getMedia($mediaId)
    {
        Util::requireText($mediaId, 'Media id', 256);
        $res = $this->request('GET', '/' . rawurlencode($mediaId));
        $o = json_decode($res['body'], true);
        $o = is_array($o) ? $o : [];
        return [
            'id' => Util::str(Util::get($o, 'id')) ?? $mediaId,
            'url' => Util::str(Util::get($o, 'url')),
            'mimeType' => Util::str(Util::get($o, 'mime_type')),
            'sha256' => Util::str(Util::get($o, 'sha256')),
            'fileSize' => Util::toInt(Util::get($o, 'file_size')),
        ];
    }

    /** Download a file a customer sent (kept 90 days). Returns the bytes as a string. */
    public function downloadMedia($mediaId)
    {
        Util::requireText($mediaId, 'Media id', 256);
        $res = $this->request('GET', '/media/' . rawurlencode($mediaId), ['accept' => '*/*']);
        return $res['body'];
    }

    // ------------------------------------------------------------------ lookups

    public function getStatus($messageId)
    {
        Util::requireText($messageId, 'Message id', 512);
        $res = $this->request('GET', '/messages/' . rawurlencode($messageId));
        $o = json_decode($res['body'], true);
        $o = is_array($o) ? $o : [];
        return [
            'messageId' => Util::str(Util::get($o, 'id')) ?? $messageId,
            'status' => Util::str(Util::get($o, 'status')),
            'timestamp' => Util::toInt(Util::get($o, 'timestamp')),
            'recipient' => Util::str(Util::get($o, 'recipient_id')),
            'reference' => Util::str(Util::get($o, 'biz_opaque_callback_data')),
            'category' => Util::str(Util::get(Util::get($o, 'pricing'), 'category')),
            'errors' => Webhook::normalizeErrors(Util::get($o, 'errors')),
        ];
    }

    /** @param array $filters name, status (APPROVED, PENDING, REJECTED, PAUSED) */
    public function listTemplates(array $filters = [])
    {
        $waba = $this->needWabaId();
        $q = [];
        if (Util::get($filters, 'name') !== null) {
            $q[] = 'name=' . rawurlencode(Util::requireText($filters['name'], 'Template name', 512));
        }
        if (Util::get($filters, 'status') !== null) {
            $st = strtoupper((string) $filters['status']);
            if (!in_array($st, self::TEMPLATE_STATUSES, true)) {
                throw new ValidationException('Template status must be one of ' . implode(', ', self::TEMPLATE_STATUSES));
            }
            $q[] = 'status=' . $st;
        }
        $res = $this->request('GET', '/' . rawurlencode($waba) . '/message_templates' . ($q ? '?' . implode('&', $q) : ''));
        return $this->dataList($res);
    }

    public function listNumbers()
    {
        $waba = $this->needWabaId();
        return $this->dataList($this->request('GET', '/' . rawurlencode($waba) . '/phone_numbers'));
    }

    /** Checks the key and IDs without sending anything. */
    public function testConnection()
    {
        $numbers = $this->listNumbers();
        $match = null;
        if ($this->phoneNumberId !== null) {
            foreach ($numbers as $n) {
                if (Util::str(Util::get($n, 'id')) === $this->phoneNumberId) {
                    $match = $n;
                    break;
                }
            }
        }
        return [
            'ok' => $this->phoneNumberId !== null ? $match !== null : count($numbers) > 0,
            'phoneNumberFound' => $match !== null,
            'displayPhoneNumber' => $match ? Util::str(Util::get($match, 'display_phone_number')) : null,
            'verifiedName' => $match ? Util::str(Util::get($match, 'verified_name')) : null,
            'qualityRating' => $match ? Util::str(Util::get($match, 'quality_rating')) : null,
            'numbers' => count($numbers),
        ];
    }

    // ------------------------------------------------------------------ internals

    private function dataList(array $res)
    {
        $j = json_decode($res['body'], true);
        if (!is_array($j) || !Util::isList(Util::get($j, 'data'))) {
            throw new WhatsAppException('Unexpected reply: no data list', 'unknown', null, $res['status']);
        }
        return array_values(array_filter($j['data'], 'is_array'));
    }

    private function needPhoneNumberId()
    {
        if ($this->phoneNumberId === null) {
            throw new ValidationException('Phone number ID is not set');
        }
        return $this->phoneNumberId;
    }

    private function needWabaId()
    {
        if ($this->wabaId === null) {
            throw new ValidationException('WhatsApp Business Account ID (WABA ID) is not set');
        }
        return $this->wabaId;
    }

    private function headerFooter(array &$interactive, array $options)
    {
        if (Util::get($options, 'header') !== null) {
            $interactive['header'] = ['type' => 'text', 'text' => Util::requireText($options['header'], 'Header', 60)];
        }
        if (Util::get($options, 'footer') !== null) {
            $interactive['footer'] = ['text' => Util::requireText($options['footer'], 'Footer', 60)];
        }
    }

    private function applyOptions(array &$body, array $options)
    {
        $ref = Util::get($options, 'reference');
        if ($ref !== null) {
            $len = is_string($ref) ? Util::charLength($ref) : -1;
            if ($len < 1 || $len > 512) {
                throw new ValidationException('Reference must be 1 to 512 characters');
            }
            $body['biz_opaque_callback_data'] = $ref;
        }
        $reply = Util::get($options, 'replyTo');
        if ($reply !== null) {
            $body['context'] = ['message_id' => Util::requireText($reply, 'replyTo', 512)];
        }
        $idem = Util::get($options, 'idempotencyKey');
        if ($idem !== null) {
            if (!is_string($idem) || !preg_match('/^[\x21-\x7E]{1,100}$/D', $idem)) {
                throw new ValidationException('Idempotency key must be 1 to 100 printable characters without spaces');
            }
            return $idem;
        }
        return null;
    }

    private static function errorFromResponse($status, array $headers, $body)
    {
        $json = json_decode($body, true);
        $code = null;
        $details = null;
        $message = 'HTTP ' . $status;
        if (is_array($json) && is_array(Util::get($json, 'error'))) {
            $e = $json['error'];
            $code = Util::toInt(Util::get($e, 'code'));
            $message = Util::str(Util::get($e, 'message')) ?? $message;
            $details = Util::str(Util::get(Util::get($e, 'error_data'), 'details')) ?? Util::str(Util::get($e, 'message'));
        } else {
            $text = trim((string) $body);
            $details = $text === '' ? null : (function_exists('mb_substr') ? mb_substr($text, 0, 500) : substr($text, 0, 500));
        }
        if ($status === 429) {
            $kind = 'retry';
        } elseif ($status === 409 || $status >= 500 || $code === 131000) {
            $kind = 'unknown';
        } elseif ($status >= 400) {
            $kind = 'refused';
        } else {
            $kind = 'unknown';
        }
        return new WhatsAppException($details ?? $message, $kind, $code, $status, $details, self::retryAfter($headers));
    }

    private static function retryAfter(array $headers)
    {
        $v = Util::get($headers, 'retry-after');
        return (is_string($v) && preg_match('/^\d+$/', trim($v))) ? (int) trim($v) : null;
    }

    private function request($method, $path, array $opts = [])
    {
        $headers = ['apikey' => $this->apiKey, 'accept' => Util::get($opts, 'accept') ?? 'application/json', 'user-agent' => $this->userAgent];
        $body = null;
        if (array_key_exists('json', $opts)) {
            $body = wp_json_encode($opts['json'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($body === false) {
                throw new ValidationException('Message could not be turned into JSON: ' . json_last_error_msg());
            }
            $headers['content-type'] = 'application/json';
        } elseif (array_key_exists('body', $opts)) {
            $body = $opts['body'];
            $headers['content-type'] = Util::get($opts, 'contentType') ?? 'application/octet-stream';
        }
        if (Util::get($opts, 'idempotencyKey') !== null) {
            $headers['idempotency-key'] = $opts['idempotencyKey'];
        }
        $url = $this->baseUrl . $path;
        for ($attempt = 0;; $attempt++) {
            try {
                $res = $this->transport->request($method, $url, $headers, $body, $this->timeoutMs);
            } catch (\Throwable $e) {
                throw new WhatsAppException('No answer from SpringEdge (' . $e->getMessage() . '): the message may or may not have been sent',
                    'unknown', null, null, $e->getMessage());
            }
            $status = (int) $res['status'];
            $rh = [];
            foreach (Util::arr(Util::get($res, 'headers')) as $k => $v) {
                $rh[strtolower((string) $k)] = (string) $v;
            }
            if ($status === 429 && $attempt < $this->maxRetries) {
                $wait = min(60, max(1, self::retryAfter($rh) ?? 1));
                call_user_func($this->sleep, $wait * 1000);
                continue;
            }
            if ($status >= 200 && $status < 300) {
                return ['status' => $status, 'headers' => $rh, 'body' => (string) $res['body']];
            }
            throw self::errorFromResponse($status, $rh, (string) $res['body']);
        }
    }
}
