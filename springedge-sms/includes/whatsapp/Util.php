<?php

namespace Springedge_Sms\WhatsApp;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text messages, escaped where the plugin displays them.

/** @internal */
final class Util
{
    /** Length in characters (code points); -1 when the text is not valid UTF-8. */
    public static function charLength($s)
    {
        $n = @preg_match_all('/./us', $s);
        return $n === false ? -1 : $n;
    }

    /** An array with string keys (a JSON object), or an empty array. */
    public static function isMap($v)
    {
        if (!is_array($v)) {
            return false;
        }
        return $v === [] || array_keys($v) !== range(0, count($v) - 1);
    }

    public static function isList($v)
    {
        return is_array($v) && ($v === [] || array_keys($v) === range(0, count($v) - 1));
    }

    public static function isBlank($s)
    {
        return preg_match('/^[ \t\n\r\f\v]*$/', $s) === 1;
    }

    public static function toInt($v)
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && is_finite($v)) {
            return (int) $v;
        }
        if (is_string($v) && preg_match('/^-?\d+$/', trim($v))) {
            return (int) trim($v);
        }
        return null;
    }

    public static function str($v)
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || (is_float($v) && is_finite($v))) {
            return self::numberToString($v);
        }
        return null;
    }

    public static function numberToString($v)
    {
        if (is_int($v)) {
            return (string) $v;
        }
        $s = wp_json_encode($v);
        return $s === false ? (string) $v : $s;
    }

    /** Template values: line breaks and tabs become spaces, repeated spaces collapse, ends trimmed. */
    public static function cleanParam($v)
    {
        if (is_int($v) || (is_float($v) && is_finite($v))) {
            return self::numberToString($v);
        }
        if (!is_string($v) || self::charLength($v) < 0) {
            return null;
        }
        $s = preg_replace('/[\r\n\t]+/', ' ', $v);
        $s = preg_replace('/ {2,}/', ' ', $s);
        $s = trim($s, ' ');
        return $s === '' ? null : $s;
    }

    public static function requireText($value, $field, $max, $allowEmpty = false)
    {
        if (!is_string($value)) {
            throw new ValidationException($field . ' must be text');
        }
        $len = self::charLength($value);
        if ($len < 0) {
            throw new ValidationException($field . ' is not valid UTF-8');
        }
        if (!$allowEmpty && self::isBlank($value)) {
            throw new ValidationException($field . ' is empty');
        }
        if ($len > $max) {
            throw new ValidationException($field . ' is longer than ' . $max . ' characters');
        }
        return $value;
    }

    public static function get($arr, $key)
    {
        return (is_array($arr) && array_key_exists($key, $arr)) ? $arr[$key] : null;
    }

    public static function arr($v)
    {
        return is_array($v) ? $v : [];
    }
}
