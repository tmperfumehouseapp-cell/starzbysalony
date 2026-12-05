<?php
/** The filters a template may use ({{ value | filter: arg }}). Nothing else can be called from a template. */

declare(strict_types=1);

namespace App\Liquid;

final class Filters
{
    /** @return array<string,callable> */
    public static function all(Liquid $l): array
    {
        $t   = static fn(mixed $v): string => $l->toText($v);
        $num = static function (mixed $v): int|float {
            if ($v instanceof SafeString) {
                $v = $v->value;
            }
            if (is_int($v) || is_float($v)) {
                return $v;
            }
            return is_string($v) && is_numeric($v) ? $v + 0 : 0;
        };
        $arr = static fn(mixed $v): array => is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v]);
        $key = static fn(mixed $row, string $k): mixed => is_array($row) ? ($row[$k] ?? null) : null;
        $grp = static function (float $n, int $dec): string {      // Indian grouping: 12,34,567
            $s = number_format(abs($n), $dec, '.', '');
            [$i, $d] = array_pad(explode('.', $s), 2, '');
            $last = substr($i, -3);
            $rest = substr($i, 0, -3);
            if ($rest !== '') {
                $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
                $last = $rest . ',' . $last;
            }
            return ($n < 0 ? '-' : '') . $last . ($d !== '' ? '.' . $d : '');
        };

        return [
            // ---- text
            'escape'      => fn($v) => new SafeString(htmlspecialchars($t($v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')),
            'escape_once' => fn($v) => new SafeString(htmlspecialchars($t($v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false)),
            'raw'         => fn($v) => new SafeString($t($v)),
            'upcase'      => fn($v) => mb_strtoupper($t($v)),
            'downcase'    => fn($v) => mb_strtolower($t($v)),
            'capitalize'  => fn($v) => mb_strtoupper(mb_substr($t($v), 0, 1)) . mb_strtolower(mb_substr($t($v), 1)),
            'strip'       => fn($v) => trim($t($v)),
            'lstrip'      => fn($v) => ltrim($t($v)),
            'rstrip'      => fn($v) => rtrim($t($v)),
            'strip_html'  => fn($v) => trim(html_entity_decode(strip_tags(preg_replace('#<(script|style)[\s\S]*?</\1>#i', '', $t($v)) ?? ''), ENT_QUOTES, 'UTF-8')),
            'strip_newlines' => fn($v) => str_replace(["\r\n", "\n", "\r"], '', $t($v)),
            'newline_to_br'  => fn($v) => new SafeString(nl2br(htmlspecialchars($t($v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false)),
            'truncate'    => function ($v, $n = 50, $end = '...') use ($t): string {
                $s = $t($v);
                $n = max(0, (int) $n);
                if (mb_strlen($s) <= $n) {
                    return $s;
                }
                return mb_substr($s, 0, max(0, $n - mb_strlen((string) $end))) . $end;
            },
            'truncatewords' => function ($v, $n = 15, $end = '...') use ($t): string {
                $w = preg_split('/\s+/u', trim($t($v)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                return count($w) <= (int) $n ? implode(' ', $w) : implode(' ', array_slice($w, 0, max(0, (int) $n))) . $end;
            },
            'append'      => fn($v, $x = '') => $t($v) . $t($x),
            'prepend'     => fn($v, $x = '') => $t($x) . $t($v),
            'replace'     => fn($v, $a = '', $b = '') => $t($a) === '' ? $t($v) : str_replace($t($a), $t($b), $t($v)),
            'replace_first' => function ($v, $a = '', $b = '') use ($t): string {
                $s = $t($v);
                $p = $t($a) === '' ? false : strpos($s, $t($a));
                return $p === false ? $s : substr_replace($s, $t($b), $p, strlen($t($a)));
            },
            'remove'      => fn($v, $a = '') => $t($a) === '' ? $t($v) : str_replace($t($a), '', $t($v)),
            'url_encode'  => fn($v) => rawurlencode($t($v)),
            'handleize'   => fn($v) => trim((string) preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($t($v))), '-'),
            'pluralize'   => fn($v, $one = '', $many = '') => $num($v) == 1 ? $one : $many,
            'json'        => fn($v) => new SafeString((string) json_encode(self::plain($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR)),
            'default'     => function ($v, $d = '', $opts = null) use ($t) {
                $empty = $v === null || $v === false || $t($v) === '' || $v === [];
                return $empty ? $d : $v;
            },
            // ---- numbers
            'plus'        => fn($v, $x = 0) => $num($v) + $num($x),
            'minus'       => fn($v, $x = 0) => $num($v) - $num($x),
            'times'       => fn($v, $x = 1) => $num($v) * $num($x),
            'divided_by'  => function ($v, $x = 1) use ($num) {
                $d = $num($x);
                if ($d == 0) {
                    throw new \RuntimeException('divided by 0');
                }
                $a = $num($v);
                return is_int($a) && is_int($d) ? intdiv($a, $d) : $a / $d;
            },
            'modulo'      => fn($v, $x = 1) => $num($x) == 0 ? 0 : fmod((float) $num($v), (float) $num($x)),
            'round'       => fn($v, $d = 0) => (int) $d > 0 ? round((float) $num($v), (int) $d) : (int) round((float) $num($v)),
            'floor'       => fn($v) => (int) floor((float) $num($v)),
            'ceil'        => fn($v) => (int) ceil((float) $num($v)),
            'abs'         => fn($v) => abs($num($v)),
            'at_least'    => fn($v, $x = 0) => max($num($v), $num($x)),
            'at_most'     => fn($v, $x = 0) => min($num($v), $num($x)),
            // ---- money (prices are stored in rupees)
            'money'       => function ($v) use ($num, $grp): string {
                $n = (float) $num($v);
                return '₹' . $grp($n, floor($n) == $n ? 0 : 2);
            },
            'money_without_currency' => fn($v) => $grp((float) $num($v), 2),
            'money_with_currency'    => function ($v) use ($num, $grp): string {
                $n = (float) $num($v);
                return '₹' . $grp($n, floor($n) == $n ? 0 : 2) . ' INR';
            },
            // ---- lists
            'size'        => fn($v) => is_array($v) ? count($v) : mb_strlen($t($v)),
            'first'       => fn($v) => is_array($v) ? ($v[array_key_first($v)] ?? null) : null,
            'last'        => fn($v) => is_array($v) && $v ? $v[array_key_last($v)] : null,
            'join'        => fn($v, $g = ' ') => implode($t($g), array_map(fn($x) => $t($x), $arr($v))),
            'split'       => fn($v, $g = ' ') => $t($g) === '' ? mb_str_split($t($v)) : explode($t($g), $t($v)),
            'reverse'     => fn($v) => array_reverse($arr($v)),
            'sort'        => function ($v, $k = null) use ($arr, $key, $t): array {
                $a = array_values($arr($v));
                usort($a, fn($x, $y) => $k === null ? $t($x) <=> $t($y) : ($key($x, (string) $k) <=> $key($y, (string) $k)));
                return $a;
            },
            'sort_natural' => function ($v, $k = null) use ($arr, $key, $t): array {
                $a = array_values($arr($v));
                usort($a, fn($x, $y) => strnatcasecmp($k === null ? $t($x) : $t($key($x, (string) $k)), $k === null ? $t($y) : $t($key($y, (string) $k))));
                return $a;
            },
            'map'         => fn($v, $k = '') => array_map(fn($r) => $key($r, (string) $k), array_values($arr($v))),
            'where'       => fn($v, $k = '', $val = null) => array_values(array_filter($arr($v), fn($r) => $val === null ? (bool) $key($r, (string) $k) : $key($r, (string) $k) == $val)),
            'uniq'        => fn($v) => array_values(array_unique($arr($v), SORT_REGULAR)),
            'compact'     => fn($v) => array_values(array_filter($arr($v), fn($x) => $x !== null)),
            'concat'      => fn($v, $x = []) => array_merge(array_values($arr($v)), array_values($arr($x))),
            'slice'       => function ($v, $from = 0, $len = 1) use ($t) {
                if (is_array($v)) {
                    return array_slice($v, (int) $from, (int) $len);
                }
                return mb_substr($t($v), (int) $from, (int) $len);
            },
            // ---- dates
            'date'        => function ($v, $fmt = '%d %b %Y') use ($t): string {
                $s = $v instanceof SafeString ? $v->value : $v;
                $ts = $s === 'now' || $s === 'today' ? time() : (is_numeric($s) ? (int) $s : strtotime((string) $s));
                if ($ts === false || $ts === null) {
                    return '';
                }
                $map = ['%a' => 'D', '%A' => 'l', '%b' => 'M', '%B' => 'F', '%d' => 'd', '%e' => 'j', '%-d' => 'j', '%H' => 'H', '%I' => 'h', '%-I' => 'g', '%j' => 'z',
                        '%m' => 'm', '%-m' => 'n', '%M' => 'i', '%p' => 'A', '%S' => 's', '%y' => 'y', '%Y' => 'Y', '%Z' => 'T', '%z' => 'O', '%%' => '%'];
                $out = '';
                $f = (string) $fmt;
                for ($i = 0, $n = strlen($f); $i < $n; $i++) {
                    if ($f[$i] === '%' && $i + 1 < $n) {
                        $tok = $f[$i + 1] === '-' && $i + 2 < $n ? '%-' . $f[$i + 2] : '%' . $f[$i + 1];
                        if (isset($map[$tok])) {
                            $out .= $tok === '%%' ? '%' : date($map[$tok], $ts);
                            $i += strlen($tok) - 1;
                            continue;
                        }
                    }
                    $out .= $f[$i];
                }
                return $out;
            },
            // ---- pictures and files
            'image_url'   => function ($v, $opts = null) use ($l, $key): string {
                $w = is_array($opts) ? (int) ($opts['width'] ?? 0) : 0;
                $src = is_array($v) ? (string) ($v['src'] ?? $v['full'] ?? '') : (string) ($v instanceof SafeString ? $v->value : $v);
                if ($src === '') {
                    return '';
                }
                if ($src[0] === '/' && !str_starts_with($src, '//')) {
                    if ($w > 0 && $w <= 480 && str_ends_with($src, '.webp') && !str_ends_with($src, '-480.webp')) {
                        return preg_replace('/\.webp$/', '-480.webp', $src) ?? $src;
                    }
                    return $src;
                }
                if (preg_match('#^https://cdn\.shopify\.com/#', $src) && $w > 0) {
                    return $src . (str_contains($src, '?') ? '&' : '?') . 'width=' . $w;
                }
                return preg_match('#^https://#', $src) ? $src : '';
            },
            'asset_url'   => function ($v) use ($l, $t): string {
                $f = $t($v);
                $fn = $l->env['asset_url'] ?? null;
                return is_callable($fn) ? (string) $fn($f) : '/theme-assets/' . rawurlencode($f);
            },
            'stylesheet_tag' => fn($v) => new SafeString('<link rel="stylesheet" href="' . htmlspecialchars($t($v), ENT_QUOTES, 'UTF-8') . '">'),
            'script_tag'     => fn($v) => new SafeString('<script src="' . htmlspecialchars($t($v), ENT_QUOTES, 'UTF-8') . '" defer></script>'),
        ];
    }

    /** Turn engine values into plain PHP data for json. */
    private static function plain(mixed $v, int $d = 0): mixed
    {
        if ($d > 8) {
            return null;
        }
        if ($v instanceof SafeString) {
            return $v->value;
        }
        if ($v instanceof \Closure || $v instanceof Drop || $v instanceof EmptyValue) {
            return null;
        }
        if (is_array($v)) {
            return array_map(fn($x) => self::plain($x, $d + 1), $v);
        }
        return is_scalar($v) || $v === null ? $v : null;
    }
}