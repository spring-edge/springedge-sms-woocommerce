<?php

namespace Springedge_Sms\WhatsApp\Transport;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text messages, escaped where the plugin displays them.

interface TransportInterface
{
    /**
     * Sends one HTTP request. Throw an exception on network failure or timeout.
     *
     * @param array<string,string> $headers
     * @return array{status:int, headers:array<string,string>, body:string} header names in lower case
     */
    public function request($method, $url, array $headers, $body, $timeoutMs);
}
