<?php

namespace Springedge_Sms\WhatsApp;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text messages, escaped where the plugin displays them.

final class Idempotency
{
    /**
     * Builds an Idempotency-Key from parts: Idempotency::key('woo', 1042, 'completed') -> "woo-1042-completed".
     * Characters outside A-Z a-z 0-9 . _ : - become "_". Keys over 100 characters are shortened with a hash.
     */
    public static function key(...$parts)
    {
        $clean = [];
        foreach ($parts as $p) {
            $s = preg_replace('/[^A-Za-z0-9._:-]/', '_', is_string($p) ? $p : Util::numberToString($p));
            if ($s === '') {
                throw new ValidationException('Idempotency key needs non-empty parts');
            }
            $clean[] = $s;
        }
        if (!$clean) {
            throw new ValidationException('Idempotency key needs at least one part');
        }
        $joined = implode('-', $clean);
        if (strlen($joined) <= 100) {
            return $joined;
        }
        return substr($joined, 0, 91) . '-' . hash('fnv1a32', $joined);
    }
}
