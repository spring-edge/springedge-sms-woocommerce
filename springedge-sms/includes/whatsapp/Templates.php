<?php

namespace Springedge_Sms\WhatsApp;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain-text messages, escaped where the plugin displays them.

final class Templates
{
    private static function variablesIn($text)
    {
        if (!is_string($text)) {
            return [];
        }
        preg_match_all('/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/', $text, $m);
        $seen = [];
        foreach ($m[1] as $v) {
            if (!in_array($v, $seen, true)) {
                $seen[] = $v;
            }
        }
        $allNumeric = $seen !== [];
        foreach ($seen as $v) {
            if (!ctype_digit($v)) {
                $allNumeric = false;
            }
        }
        if ($allNumeric) {
            usort($seen, function ($a, $b) {
                return (int) $a - (int) $b;
            });
        }
        return $seen;
    }

    /** What a template needs before it can be sent: header value, body variables, button values. */
    public static function requirements($template)
    {
        if (!is_array($template) || !is_string(Util::get($template, 'name')) || Util::isBlank($template['name'])) {
            throw new ValidationException('Template must have a name');
        }
        $req = [
            'name' => $template['name'],
            'language' => Util::str(Util::get($template, 'language')) ?? '',
            'category' => is_string(Util::get($template, 'category')) ? strtoupper($template['category']) : null,
            'header' => null,
            'body' => ['variables' => [], 'named' => false],
            'buttons' => [],
        ];
        foreach (Util::arr(Util::get($template, 'components')) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $type = strtoupper((string) Util::get($c, 'type'));
            if ($type === 'HEADER') {
                $format = strtoupper((string) (Util::get($c, 'format') ?? 'TEXT'));
                $req['header'] = ['format' => $format, 'variables' => $format === 'TEXT' ? self::variablesIn(Util::get($c, 'text')) : []];
            } elseif ($type === 'BODY') {
                $vars = self::variablesIn(Util::get($c, 'text'));
                $req['body'] = ['variables' => $vars, 'named' => $vars !== [] && !ctype_digit($vars[0])];
            } elseif ($type === 'BUTTONS' && is_array(Util::get($c, 'buttons'))) {
                foreach (array_values($c['buttons']) as $index => $b) {
                    $bt = is_array($b) ? strtoupper((string) Util::get($b, 'type')) : '';
                    $needs = false;
                    if ($bt === 'URL') {
                        $needs = self::variablesIn(Util::get($b, 'url')) !== [];
                    } elseif ($bt === 'COPY_CODE' || $bt === 'OTP') {
                        $needs = true;
                    }
                    $req['buttons'][] = ['index' => $index, 'type' => $bt, 'needsValue' => $needs];
                }
            }
        }
        return $req;
    }

    /**
     * Builds the "components" list for a template from plain values and checks that every value the
     * template needs is there (and nothing extra), so the send cannot fail with 131008, 132000 or 132012.
     *
     * @param array $values ['body' => [...] or ['name' => value], 'header' => [...], 'buttons' => [index => value]]
     */
    public static function build($template, $values)
    {
        $req = self::requirements($template);
        $vals = is_array($values) ? $values : [];
        $problems = [];
        $out = [];

        // Header
        $hv = Util::get($vals, 'header');
        if ($req['header'] === null) {
            if ($hv !== null) {
                $problems[] = 'this template has no header';
            }
        } elseif ($req['header']['format'] === 'TEXT') {
            if ($req['header']['variables'] === []) {
                if ($hv !== null) {
                    $problems[] = "this template's header has no variable";
                }
            } elseif (!Util::isMap($hv) || array_key_exists('link', $hv) || array_key_exists('id', $hv)) {
                $problems[] = 'header needs [text]';
            } else {
                $t = Util::cleanParam(Util::get($hv, 'text'));
                if ($t === null) {
                    $problems[] = 'header text is missing';
                } else {
                    $out[] = ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => $t]]];
                }
            }
        } elseif (in_array($req['header']['format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            $kind = strtolower($req['header']['format']);
            if (!Util::isMap($hv) || $hv === []) {
                $problems[] = 'header needs a ' . $kind . ': link or id';
            } else {
                $hasLink = Util::get($hv, 'link') !== null;
                $hasId = Util::get($hv, 'id') !== null;
                $media = [];
                if ($hasLink === $hasId) {
                    $problems[] = 'header needs exactly one of link or id';
                } elseif ($hasLink) {
                    if (!is_string($hv['link']) || !preg_match('#^https://\S+$#i', $hv['link'])) {
                        $problems[] = 'header link must be a public https:// address';
                    } else {
                        $media['link'] = $hv['link'];
                    }
                } else {
                    $id = Util::str($hv['id']);
                    if ($id === null || Util::isBlank($id)) {
                        $problems[] = 'header id is empty';
                    } else {
                        $media['id'] = $id;
                    }
                }
                if (array_key_exists('text', $hv)) {
                    $problems[] = 'header is a ' . $kind . ', not text';
                }
                if (Util::get($hv, 'filename') !== null) {
                    if ($kind !== 'document') {
                        $problems[] = 'filename is only for a document header';
                    } elseif (!is_string($hv['filename']) || Util::isBlank($hv['filename'])) {
                        $problems[] = 'filename is empty';
                    } else {
                        $media['filename'] = $hv['filename'];
                    }
                }
                $out[] = ['type' => 'header', 'parameters' => [['type' => $kind, $kind => $media]]];
            }
        } elseif ($req['header']['format'] === 'LOCATION') {
            $loc = Util::get($hv, 'location');
            if (!Util::isMap($loc) || !is_numeric(Util::get($loc, 'latitude')) || !is_numeric(Util::get($loc, 'longitude'))
                || is_string($loc['latitude']) || is_string($loc['longitude'])) {
                $problems[] = 'header needs [location => [latitude, longitude]]';
            } else {
                $out[] = ['type' => 'header', 'parameters' => [['type' => 'location', 'location' => $loc]]];
            }
        } else {
            $problems[] = 'header format ' . $req['header']['format'] . ' is not supported';
        }

        // Body
        $bv = Util::get($vals, 'body');
        $vars = $req['body']['variables'];
        $firstBodyValue = null;
        if ($vars === []) {
            if ($bv !== null && $bv !== []) {
                $problems[] = "this template's body has no variables";
            }
        } else {
            $ordered = null;
            if ($req['body']['named']) {
                if (!Util::isMap($bv) || $bv === []) {
                    $problems[] = 'body needs named values: ' . implode(', ', $vars);
                } else {
                    foreach (array_keys($bv) as $k) {
                        if (!in_array((string) $k, $vars, true)) {
                            $problems[] = 'body has no variable "' . $k . '"';
                        }
                    }
                    $ordered = [];
                    foreach ($vars as $k) {
                        $ordered[] = Util::get($bv, $k);
                    }
                }
            } elseif (Util::isList($bv) && $bv !== []) {
                if (count($bv) !== count($vars)) {
                    $problems[] = 'body needs ' . count($vars) . ' values, got ' . count($bv);
                } else {
                    $ordered = $bv;
                }
            } elseif (Util::isMap($bv) && $bv !== []) {
                $keys = array_map('strval', array_keys($bv));
                sort($keys);
                $want = $vars;
                sort($want);
                if ($keys !== $want) {
                    $problems[] = 'body needs values for {{' . implode('}}, {{', $vars) . '}}';
                } else {
                    $ordered = [];
                    foreach ($vars as $k) {
                        $ordered[] = $bv[$k];
                    }
                }
            } else {
                $problems[] = 'body needs ' . count($vars) . ' values';
            }
            if ($ordered !== null) {
                $params = [];
                foreach (array_values($ordered) as $i => $v) {
                    $t = Util::cleanParam($v);
                    if ($t === null) {
                        $problems[] = 'body value {{' . $vars[$i] . '}} is missing or empty';
                    } else {
                        if ($i === 0) {
                            $firstBodyValue = $t;
                        }
                        $p = ['type' => 'text'];
                        if ($req['body']['named']) {
                            $p['parameter_name'] = $vars[$i];
                        }
                        $p['text'] = $t;
                        $params[] = $p;
                    }
                }
                if (count($params) === count($vars)) {
                    $out[] = ['type' => 'body', 'parameters' => $params];
                }
            }
        }

        // Buttons
        $given = [];
        $bvals = Util::get($vals, 'buttons');
        if ($bvals !== null) {
            if (!is_array($bvals)) {
                $problems[] = 'buttons must be an array by place';
            } else {
                foreach ($bvals as $k => $x) {
                    if (!is_int($k) && !ctype_digit((string) $k)) {
                        $problems[] = 'button key "' . $k . '" must be the button\'s place, from 0';
                    } elseif ($x !== null) {
                        $given[(int) $k] = $x;
                    }
                }
            }
        }
        foreach (array_keys($given) as $idx) {
            $found = null;
            foreach ($req['buttons'] as $b) {
                if ($b['index'] === $idx) {
                    $found = $b;
                }
            }
            if ($found === null || !$found['needsValue']) {
                $problems[] = 'button ' . $idx . ' takes no value';
            }
        }
        foreach ($req['buttons'] as $b) {
            if (!$b['needsValue']) {
                continue;
            }
            $raw = array_key_exists($b['index'], $given) ? $given[$b['index']] : null;
            if ($raw === null && $req['category'] === 'AUTHENTICATION' && count($vars) === 1) {
                $raw = $firstBodyValue;
            }
            $t = Util::cleanParam($raw);
            if ($t === null) {
                $problems[] = 'button ' . $b['index'] . ' needs a value';
                continue;
            }
            if ($b['type'] === 'COPY_CODE') {
                $out[] = ['type' => 'button', 'sub_type' => 'copy_code', 'index' => (string) $b['index'],
                    'parameters' => [['type' => 'coupon_code', 'coupon_code' => $t]]];
            } else {
                $out[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $b['index'],
                    'parameters' => [['type' => 'text', 'text' => $t]]];
            }
        }

        if ($problems) {
            throw new ValidationException('Template "' . $req['name'] . '": ' . implode('; ', $problems));
        }
        return $out;
    }
}
