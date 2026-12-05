<?php
/**
 * Filters: the {{ value | filter }} functions of the theme language.
 * Every method is f_<name>(Runtime $R, mixed $input, array $args, array $named).
 */

declare(strict_types=1);

namespace App\Theme;

final class Filters
{
    // ------------------------------------------------------------------ helpers

    private static function str(Runtime $R, mixed $v): string
    {
        return $R->s($v);
    }

    private static function n(Runtime $R, mixed $v): int|float
    {
        $x = $R->num($v);
        if ($x === null) {
            return 0;
        }
        return $x;
    }

    /** a media/image object compared with a plain value stands for its src */
    private static function cmp(Runtime $R, mixed $v): mixed
    {
        if ($v instanceof \Closure) {
            $v = $v();
        }
        return is_array($v) && !array_is_list($v) && array_key_exists('src', $v) ? $R->p($v, 'src') : $v;
    }

    private static function arr(Runtime $R, mixed $v): array
    {
        if ($v instanceof \Closure) {
            $v = $v();
        }
        if ($v instanceof PagedList) {
            return $v->items();
        }
        if (is_array($v)) {
            // one object (image, product ...) is a map with string keys: Liquid treats it as a single item, not a list of its values
            if ($v && !array_is_list($v) && array_filter(array_keys($v), 'is_string')) {
                return [$v];
            }
            return $v;
        }
        if ($v === null || $v === '') {
            return [];
        }
        return [$v];
    }

    private static function res(Runtime $R, mixed $v): mixed
    {
        return $v instanceof \Closure ? $v() : $v;
    }

    // ------------------------------------------------------------------ strings

    public static function f_append(Runtime $R, mixed $in, array $a, array $n): string { return $R->s($in) . $R->s($a[0] ?? ''); }
    public static function f_prepend(Runtime $R, mixed $in, array $a, array $n): string { return $R->s($a[0] ?? '') . $R->s($in); }
    public static function f_downcase(Runtime $R, mixed $in, array $a, array $n): string { return mb_strtolower($R->s($in)); }
    public static function f_upcase(Runtime $R, mixed $in, array $a, array $n): string { return mb_strtoupper($R->s($in)); }
    public static function f_capitalize(Runtime $R, mixed $in, array $a, array $n): string { $s = $R->s($in); return $s === '' ? '' : mb_strtoupper(mb_substr($s, 0, 1)) . mb_strtolower(mb_substr($s, 1)); }
    public static function f_strip(Runtime $R, mixed $in, array $a, array $n): string { return trim($R->s($in)); }
    public static function f_lstrip(Runtime $R, mixed $in, array $a, array $n): string { return ltrim($R->s($in)); }
    public static function f_rstrip(Runtime $R, mixed $in, array $a, array $n): string { return rtrim($R->s($in)); }
    public static function f_strip_newlines(Runtime $R, mixed $in, array $a, array $n): string { return str_replace(["\r\n", "\n", "\r"], '', $R->s($in)); }
    public static function f_newline_to_br(Runtime $R, mixed $in, array $a, array $n): string { return preg_replace('/\r\n|\n|\r/', "<br />\n", $R->s($in)) ?? ''; }
    public static function f_strip_html(Runtime $R, mixed $in, array $a, array $n): string
    {
        $s = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $R->s($in)) ?? '';
        $s = preg_replace('/<!--.*?-->/s', '', $s) ?? '';
        return preg_replace('/<[^>]*>/', '', $s) ?? '';
    }
    /** HTML produced by the tag filters; Shopify treats it as html-safe, so `escape` leaves it alone */
    private static array $safe = [];
    public static function safe(string $h): string
    {
        if ($h !== '' && count(self::$safe) < 50000) {
            self::$safe[$h] = true;
        }
        return $h;
    }
    public static function f_escape(Runtime $R, mixed $in, array $a, array $n): string
    {
        $s = $R->s($in);
        return isset(self::$safe[$s]) ? $s : htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }
    public static function f_h(Runtime $R, mixed $in, array $a, array $n): string { return self::f_escape($R, $in, $a, $n); }
    public static function f_escape_once(Runtime $R, mixed $in, array $a, array $n): string
    {
        $s = $R->s($in);
        return isset(self::$safe[$s]) ? $s : htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    }
    public static function f_url_encode(Runtime $R, mixed $in, array $a, array $n): string { return urlencode($R->s($in)); }
    public static function f_url_decode(Runtime $R, mixed $in, array $a, array $n): string { return urldecode($R->s($in)); }
    public static function f_url_param_escape(Runtime $R, mixed $in, array $a, array $n): string { return rawurlencode($R->s($in)); }
    public static function f_base64_encode(Runtime $R, mixed $in, array $a, array $n): string { return base64_encode($R->s($in)); }
    public static function f_base64_decode(Runtime $R, mixed $in, array $a, array $n): string { return (string) base64_decode($R->s($in)); }
    public static function f_md5(Runtime $R, mixed $in, array $a, array $n): string { return md5($R->s($in)); }
    public static function f_sha1(Runtime $R, mixed $in, array $a, array $n): string { return sha1($R->s($in)); }
    public static function f_sha256(Runtime $R, mixed $in, array $a, array $n): string { return hash('sha256', $R->s($in)); }
    public static function f_hmac_sha256(Runtime $R, mixed $in, array $a, array $n): string { return hash_hmac('sha256', $R->s($in), $R->s($a[0] ?? '')); }
    public static function f_replace(Runtime $R, mixed $in, array $a, array $n): string { $f = $R->s($a[0] ?? ''); return $f === '' ? $R->s($in) : str_replace($f, $R->s($a[1] ?? ''), $R->s($in)); }
    public static function f_replace_first(Runtime $R, mixed $in, array $a, array $n): string
    {
        $s = $R->s($in);
        $f = $R->s($a[0] ?? '');
        $p = $f === '' ? false : strpos($s, $f);
        return $p === false ? $s : substr($s, 0, $p) . $R->s($a[1] ?? '') . substr($s, $p + strlen($f));
    }
    public static function f_replace_last(Runtime $R, mixed $in, array $a, array $n): string
    {
        $s = $R->s($in);
        $f = $R->s($a[0] ?? '');
        $p = $f === '' ? false : strrpos($s, $f);
        return $p === false ? $s : substr($s, 0, $p) . $R->s($a[1] ?? '') . substr($s, $p + strlen($f));
    }
    public static function f_remove(Runtime $R, mixed $in, array $a, array $n): string { $f = $R->s($a[0] ?? ''); return $f === '' ? $R->s($in) : str_replace($f, '', $R->s($in)); }
    public static function f_remove_first(Runtime $R, mixed $in, array $a, array $n): string { return self::f_replace_first($R, $in, [$a[0] ?? '', ''], $n); }
    public static function f_remove_last(Runtime $R, mixed $in, array $a, array $n): string { return self::f_replace_last($R, $in, [$a[0] ?? '', ''], $n); }
    public static function f_truncate(Runtime $R, mixed $in, array $a, array $n): string
    {
        $s = $R->s($in);
        $len = (int) ($a[0] ?? 50);
        $ell = array_key_exists(1, $a) ? $R->s($a[1]) : '...';
        if (mb_strlen($s) <= $len) {
            return $s;
        }
        return mb_substr($s, 0, max(0, $len - mb_strlen($ell))) . $ell;
    }
    public static function f_truncatewords(Runtime $R, mixed $in, array $a, array $n): string
    {
        $s = $R->s($in);
        $cnt = max(1, (int) ($a[0] ?? 15));
        $ell = array_key_exists(1, $a) ? $R->s($a[1]) : '...';
        $words = preg_split('/\s+/', trim($s)) ?: [];
        return count($words) <= $cnt ? $s : implode(' ', array_slice($words, 0, $cnt)) . $ell;
    }
    public static function f_split(Runtime $R, mixed $in, array $a, array $n): array
    {
        $s = $R->s($in);
        $d = $R->s($a[0] ?? '');
        if ($s === '') {
            return [];
        }
        $parts = $d === '' ? (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: []) : explode($d, $s);
        while ($parts && end($parts) === '') {
            array_pop($parts);
        }
        return $parts;
    }
    public static function f_slice(Runtime $R, mixed $in, array $a, array $n): mixed
    {
        $from = (int) ($a[0] ?? 0);
        $len = array_key_exists(1, $a) ? (int) $a[1] : 1;
        if (is_array($in)) {
            $in = array_values($in);
            return array_slice($in, $from < 0 ? count($in) + $from : $from, $len);
        }
        $s = $R->s($in);
        $l = mb_strlen($s);
        if ($from < 0) {
            $from += $l;
        }
        return $from < 0 || $from > $l ? '' : mb_substr($s, $from, $len);
    }
    public static function f_handleize(Runtime $R, mixed $in, array $a, array $n): string
    {
        $s = mb_strtolower(trim($R->s($in)));
        $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s) ?? '';
        return trim($s, '-');
    }
    public static function f_handle(Runtime $R, mixed $in, array $a, array $n): string { return self::f_handleize($R, $in, $a, $n); }
    public static function f_camelcase(Runtime $R, mixed $in, array $a, array $n): string { return str_replace(' ', '', ucwords(preg_replace('/[^A-Za-z0-9]+/', ' ', $R->s($in)) ?? '')); }
    public static function f_pluralize(Runtime $R, mixed $in, array $a, array $n): string { return $R->num($in) === 1 ? $R->s($a[0] ?? '') : $R->s($a[1] ?? ''); }
    public static function f_json(Runtime $R, mixed $in, array $a, array $n): string
    {
        $v = self::plain($R, $in, 0);
        $j = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        // like Shopify: </ is escaped so the value can sit inside <script>
        return str_replace(['</', '<!--'], ['<\\/', '<\\!--'], $j === false ? 'null' : $j);
    }

    /** turn lazy values into plain data for JSON */
    public static function plain(Runtime $R, mixed $v, int $depth): mixed
    {
        if ($depth > 6) {
            return null;
        }
        if ($v instanceof \Closure) {
            $v = $v();
        }
        if ($v instanceof PagedList) {
            $v = $v->items();
        }
        if ($v instanceof Emptiness) {
            return '';
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[$k] = self::plain($R, $x, $depth + 1);
            }
            return $out;
        }
        if ($v instanceof \Stringable) {
            return (string) $v;
        }
        return is_object($v) ? null : $v;
    }

    // ------------------------------------------------------------------ lists

    public static function f_size(Runtime $R, mixed $in, array $a, array $n): int
    {
        $in = self::res($R, $in);
        if ($in instanceof PagedList) {
            return count($in->items());
        }
        return is_array($in) ? count($in) : (is_string($in) ? mb_strlen($in) : 0);
    }
    public static function f_first(Runtime $R, mixed $in, array $a, array $n): mixed { return $R->p($in, 'first'); }
    public static function f_last(Runtime $R, mixed $in, array $a, array $n): mixed { return $R->p($in, 'last'); }
    public static function f_join(Runtime $R, mixed $in, array $a, array $n): string
    {
        $d = array_key_exists(0, $a) ? $R->s($a[0]) : ' ';
        return implode($d, array_map(fn($x) => $R->s($x), self::arr($R, $in)));
    }
    public static function f_reverse(Runtime $R, mixed $in, array $a, array $n): array { return array_reverse(array_values(self::arr($R, $in))); }
    public static function f_compact(Runtime $R, mixed $in, array $a, array $n): array
    {
        $arr = self::arr($R, $in);
        if (isset($a[0])) {
            $k = $R->s($a[0]);
            return array_values(array_filter($arr, fn($x) => $R->p($x, $k) !== null));
        }
        return array_values(array_filter($arr, fn($x) => $x !== null));
    }
    public static function f_uniq(Runtime $R, mixed $in, array $a, array $n): array
    {
        $seen = [];
        $out = [];
        foreach (self::arr($R, $in) as $x) {
            $key = isset($a[0]) ? json_encode($R->p($x, $R->s($a[0]))) : json_encode(self::plain($R, $x, 5));
            if (!isset($seen[$key])) {
                $seen[$key] = 1;
                $out[] = $x;
            }
        }
        return $out;
    }
    public static function f_concat(Runtime $R, mixed $in, array $a, array $n): array { return array_merge(array_values(self::arr($R, $in)), array_values(self::arr($R, $a[0] ?? []))); }
    public static function f_map(Runtime $R, mixed $in, array $a, array $n): array
    {
        $k = $R->s($a[0] ?? '');
        return array_map(fn($x) => $R->p($x, $k), array_values(self::arr($R, $in)));
    }
    public static function f_where(Runtime $R, mixed $in, array $a, array $n): array
    {
        $k = $R->s($a[0] ?? '');
        $out = [];
        foreach (self::arr($R, $in) as $x) {
            $v = $R->p($x, $k);
            if (array_key_exists(1, $a) ? $R->eq($v, self::cmp($R, $a[1])) : $R->truthy($v)) {
                $out[] = $x;
            }
        }
        return $out;
    }
    public static function f_reject(Runtime $R, mixed $in, array $a, array $n): array
    {
        $k = $R->s($a[0] ?? '');
        $out = [];
        foreach (self::arr($R, $in) as $x) {
            $v = $R->p($x, $k);
            if (!(array_key_exists(1, $a) ? $R->eq($v, self::cmp($R, $a[1])) : $R->truthy($v))) {
                $out[] = $x;
            }
        }
        return $out;
    }
    public static function f_find(Runtime $R, mixed $in, array $a, array $n): mixed
    {
        $k = $R->s($a[0] ?? '');
        foreach (self::arr($R, $in) as $x) {
            $v = $R->p($x, $k);
            if (array_key_exists(1, $a) ? $R->eq($v, $a[1]) : $R->truthy($v)) {
                return $x;
            }
        }
        return null;
    }
    public static function f_find_index(Runtime $R, mixed $in, array $a, array $n): ?int
    {
        $k = $R->s($a[0] ?? '');
        foreach (array_values(self::arr($R, $in)) as $i => $x) {
            $v = $R->p($x, $k);
            if (array_key_exists(1, $a) ? $R->eq($v, $a[1]) : $R->truthy($v)) {
                return $i;
            }
        }
        return null;
    }
    public static function f_has(Runtime $R, mixed $in, array $a, array $n): bool { return self::f_find_index($R, $in, $a, $n) !== null; }
    public static function f_sort(Runtime $R, mixed $in, array $a, array $n): array
    {
        $arr = array_values(self::arr($R, $in));
        $k = isset($a[0]) ? $R->s($a[0]) : null;
        usort($arr, function ($x, $y) use ($R, $k) {
            $u = $k === null ? $x : $R->p($x, $k);
            $v = $k === null ? $y : $R->p($y, $k);
            $nu = $R->num($u);
            $nv = $R->num($v);
            return ($nu !== null && $nv !== null) ? $nu <=> $nv : strcmp($R->s($u), $R->s($v));
        });
        return $arr;
    }
    public static function f_sort_natural(Runtime $R, mixed $in, array $a, array $n): array
    {
        $arr = array_values(self::arr($R, $in));
        $k = isset($a[0]) ? $R->s($a[0]) : null;
        usort($arr, fn($x, $y) => strcasecmp($R->s($k === null ? $x : $R->p($x, $k)), $R->s($k === null ? $y : $R->p($y, $k))));
        return $arr;
    }
    public static function f_sum(Runtime $R, mixed $in, array $a, array $n): int|float
    {
        $t = 0;
        foreach (self::arr($R, $in) as $x) {
            $t += self::n($R, isset($a[0]) ? $R->p($x, $R->s($a[0])) : $x);
        }
        return $t;
    }
    public static function f_default(Runtime $R, mixed $in, array $a, array $n): mixed
    {
        $in = self::res($R, $in);
        $allowFalse = !empty($n['allow_false']);
        $empty = $in === null || ($in === false && !$allowFalse) || $in === '' || (is_array($in) && !$in) || ($in instanceof PagedList && !$in->items());
        return $empty ? ($a[0] ?? null) : $in;
    }

    // ------------------------------------------------------------------ math

    private static function arith(Runtime $R, mixed $x, mixed $y, string $op): int|float
    {
        $a = self::n($R, $x);
        $b = self::n($R, $y);
        $float = (is_float($a) || is_float($b) || (is_string($x) && str_contains($x, '.')) || (is_string($y) && str_contains($y, '.')));
        $a = $float ? (float) $a : $a;
        $b = $float ? (float) $b : $b;
        switch ($op) {
            case '+':
                return $a + $b;
            case '-':
                return $a - $b;
            case '*':
                return $a * $b;
            case '/':
                if ($b == 0) {
                    return 0;
                }
                return $float ? $a / $b : intdiv((int) $a, (int) $b) - (((int) $a % (int) $b !== 0 && (((int) $a < 0) xor ((int) $b < 0))) ? 1 : 0);
            case '%':
                if ($b == 0) {
                    return 0;
                }
                return $float ? fmod((float) $a, (float) $b) : (int) $a - (int) $b * (int) floor((int) $a / (int) $b);
        }
        return 0;
    }
    public static function f_plus(Runtime $R, mixed $in, array $a, array $n): int|float { return self::arith($R, $in, $a[0] ?? 0, '+'); }
    public static function f_minus(Runtime $R, mixed $in, array $a, array $n): int|float { return self::arith($R, $in, $a[0] ?? 0, '-'); }
    public static function f_times(Runtime $R, mixed $in, array $a, array $n): int|float { return self::arith($R, $in, $a[0] ?? 0, '*'); }
    public static function f_divided_by(Runtime $R, mixed $in, array $a, array $n): int|float { return self::arith($R, $in, $a[0] ?? 1, '/'); }
    public static function f_modulo(Runtime $R, mixed $in, array $a, array $n): int|float { return self::arith($R, $in, $a[0] ?? 1, '%'); }
    public static function f_abs(Runtime $R, mixed $in, array $a, array $n): int|float { return abs(self::n($R, $in)); }
    public static function f_ceil(Runtime $R, mixed $in, array $a, array $n): int { return (int) ceil((float) self::n($R, $in)); }
    public static function f_floor(Runtime $R, mixed $in, array $a, array $n): int { return (int) floor((float) self::n($R, $in)); }
    public static function f_round(Runtime $R, mixed $in, array $a, array $n): int|float
    {
        $d = (int) ($a[0] ?? 0);
        $v = round((float) self::n($R, $in), $d);
        return $d > 0 ? $v : (int) $v;
    }
    public static function f_at_least(Runtime $R, mixed $in, array $a, array $n): int|float { return max(self::n($R, $in), self::n($R, $a[0] ?? 0)); }
    public static function f_at_most(Runtime $R, mixed $in, array $a, array $n): int|float { return min(self::n($R, $in), self::n($R, $a[0] ?? 0)); }

    // ------------------------------------------------------------------ date

    public static function f_date(Runtime $R, mixed $in, array $a, array $n): string
    {
        $v = self::res($R, $in);
        if ($v === 'now' || $v === 'today') {
            $ts = time();
        } elseif (is_int($v) || (is_string($v) && ctype_digit($v))) {
            $ts = (int) $v;
        } else {
            $ts = strtotime($R->s($v));
            if ($ts === false) {
                return $R->s($v);
            }
        }
        $fmt = $R->s($a[0] ?? '%B %d, %Y');
        $map = ['%a' => 'D', '%A' => 'l', '%b' => 'M', '%B' => 'F', '%d' => 'd', '%e' => 'j', '%H' => 'H', '%I' => 'h', '%j' => 'z', '%m' => 'm', '%M' => 'i', '%p' => 'A', '%S' => 's', '%y' => 'y', '%Y' => 'Y', '%Z' => 'T', '%z' => 'O', '%s' => 'U', '%-d' => 'j', '%-m' => 'n', '%l' => 'g', '%%' => '%'];
        $out = '';
        $len = strlen($fmt);
        for ($i = 0; $i < $len; $i++) {
            if ($fmt[$i] === '%' && $i + 1 < $len) {
                $two = substr($fmt, $i, 2);
                $three = substr($fmt, $i, 3);
                if (isset($map[$three])) {
                    $out .= $three === '%%' ? '%' : date($map[$three], $ts);
                    $i += 2;
                } elseif (isset($map[$two])) {
                    $out .= $two === '%%' ? '%' : date($map[$two], $ts);
                    $i += 1;
                } else {
                    $out .= $fmt[$i];
                }
            } else {
                $out .= $fmt[$i];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ money

    private static function fmtAmount(float $amount, string $style = 'amount'): string
    {
        $neg = $amount < 0;
        $amount = abs($amount);
        $whole = (int) floor($amount + 1e-9);
        $dec = (int) round(($amount - $whole) * 100);
        if ($dec >= 100) {
            $whole++;
            $dec = 0;
        }
        $d2 = str_pad((string) $dec, 2, '0', STR_PAD_LEFT);
        $w = (string) $whole;
        switch ($style) {
            case 'amount_no_decimals':
                $out = number_format((float) ($whole + ($dec >= 50 ? 1 : 0)), 0, '.', ',');
                break;
            case 'amount_no_decimals_with_comma_separator':
                $out = number_format((float) ($whole + ($dec >= 50 ? 1 : 0)), 0, '', '.');
                break;
            case 'amount_with_comma_separator':
                $out = number_format((float) $whole, 0, '', '.') . ',' . $d2;
                break;
            case 'amount_with_space_separator':
                $out = number_format((float) $whole, 0, '', ' ') . ',' . $d2;
                break;
            case 'amount_with_apostrophe_separator':
                $out = number_format((float) $whole, 0, '', "'") . '.' . $d2;
                break;
            default:
                $out = number_format((float) $whole, 0, '.', ',') . '.' . $d2;
        }
        return ($neg ? '-' : '') . $out;
    }

    private static function money(Runtime $R, mixed $in, string $fmtKey, ?string $trim = null): string
    {
        $cents = $R->num(self::res($R, $in));
        if ($cents === null) {
            $cents = 0;
        }
        $fmt = (string) ($R->env[$fmtKey] ?? 'Rs. {{amount}}');
        $amount = $cents / 100;
        $out = preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', function ($m) use ($amount) {
            return self::fmtAmount($amount, $m[1]);
        }, $fmt) ?? '';
        if ($trim === 'zeros') {
            $out = preg_replace('/([.,])00(?!\d)/', '', $out) ?? $out;
        }
        return $out;
    }
    public static function f_money(Runtime $R, mixed $in, array $a, array $n): string { return self::money($R, $in, 'money_format'); }
    public static function f_money_with_currency(Runtime $R, mixed $in, array $a, array $n): string { return self::money($R, $in, 'money_with_currency_format'); }
    public static function f_money_without_currency(Runtime $R, mixed $in, array $a, array $n): string
    {
        $cents = $R->num(self::res($R, $in)) ?? 0;
        return self::fmtAmount($cents / 100, 'amount');
    }
    public static function f_money_without_trailing_zeros(Runtime $R, mixed $in, array $a, array $n): string { return self::money($R, $in, 'money_format', 'zeros'); }

    // ------------------------------------------------------------------ theme / assets

    public static function f_t(Runtime $R, mixed $in, array $a, array $n): string
    {
        $key = $R->s($in);
        $vars = [];
        foreach ($n as $k => $v) {
            $vars[$k] = $v;
        }
        return $R->t($key, $vars);
    }
    public static function f_asset_url(Runtime $R, mixed $in, array $a, array $n): string { return ($R->env['asset_url'])($R->s($in)); }
    public static function f_file_url(Runtime $R, mixed $in, array $a, array $n): string { return ($R->env['file_url'])($R->s($in)); }
    public static function f_shopify_asset_url(Runtime $R, mixed $in, array $a, array $n): string { return '/cdn/shopifycloud/' . ltrim($R->s($in), '/'); }
    public static function f_asset_img_url(Runtime $R, mixed $in, array $a, array $n): string { return ($R->env['asset_url'])($R->s($in)); }
    public static function f_inline_asset_content(Runtime $R, mixed $in, array $a, array $n): string
    {
        $f = $R->s($in);
        $c = $R->files->read('assets/' . $f);
        return $c ?? '';
    }
    public static function f_stylesheet_tag(Runtime $R, mixed $in, array $a, array $n): string
    {
        $media = isset($n['media']) ? ' media="' . htmlspecialchars($R->s($n['media']), ENT_QUOTES) . '"' : ' media="all"';
        return self::safe('<link href="' . htmlspecialchars($R->s($in), ENT_QUOTES) . '" rel="stylesheet" type="text/css"' . $media . '>');
    }
    public static function f_script_tag(Runtime $R, mixed $in, array $a, array $n): string { return self::safe('<script src="' . htmlspecialchars($R->s($in), ENT_QUOTES) . '"></script>'); }
    public static function f_preload_tag(Runtime $R, mixed $in, array $a, array $n): string
    {
        return self::safe('<link rel="preload" href="' . htmlspecialchars($R->s($in), ENT_QUOTES) . '" as="' . htmlspecialchars($R->s($n['as'] ?? ($a[0] ?? 'image')), ENT_QUOTES) . '">');
    }
    public static function f_link_to(Runtime $R, mixed $in, array $a, array $n): string { return '<a href="' . htmlspecialchars($R->s($a[0] ?? ''), ENT_QUOTES) . '">' . $R->s($in) . '</a>'; }
    public static function f_time_tag(Runtime $R, mixed $in, array $a, array $n): string
    {
        $fmt = $R->s($a[0] ?? ($n['format'] ?? '%B %d, %Y'));
        $ts = is_numeric($in) ? (int) $in : strtotime($R->s($in));
        return self::safe('<time datetime="' . gmdate('Y-m-d\TH:i:s\Z', (int) $ts) . '">' . self::f_date($R, $in, [$fmt], []) . '</time>');
    }
    public static function f_weight_with_unit(Runtime $R, mixed $in, array $a, array $n): string
    {
        $g = (float) self::n($R, $in);
        return $g >= 1000 ? rtrim(rtrim(number_format($g / 1000, 2, '.', ''), '0'), '.') . ' kg' : rtrim(rtrim(number_format($g, 2, '.', ''), '0'), '.') . ' g';
    }
    public static function f_placeholder_svg_tag(Runtime $R, mixed $in, array $a, array $n): string
    {
        $cls = $R->s($a[0] ?? ($n['class'] ?? ''));
        return self::safe('<svg class="' . htmlspecialchars($cls, ENT_QUOTES) . '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 525.5 525.5"><path d="M375.5 345.2c0-.1 0-.1 0 0 0-.1 0-.1 0 0-1.1-2.9-2.3-5.5-3.4-7.8-1.4-4.7-2.4-13.8-.5-19.8 3.4-10.6 3.6-40.6 1.2-54.5-2.3-14-12.3-29.8-18.5-36.9-5.3-6.2-12.8-14.9-15.4-17.9 8.6-5.6 13.3-13.3 14-23 0-.3 0-.6.1-.8.4-4.1-.6-9.9-3.9-13.5-2.1-2.3-4.8-3.5-8-3.5h-54.9c-.8-7.1-3-13-5.2-17.5-6.8-13.9-12.5-16.5-21.2-16.5h-.5c-8.7 0-14.4 2.5-21.2 16.5-2.2 4.5-4.4 10.4-5.2 17.5h-48.5c-3.2 0-5.9 1.2-8 3.5-3.2 3.6-4.3 9.3-3.9 13.5 0 .2 0 .5.1.8.7 9.8 5.4 17.4 14 23-2.6 3-10.1 11.7-15.4 17.9-6.1 7.2-16.1 22.9-18.5 36.9-2.2 13.3-1.2 43.7 1.2 54.5 1.3 5.7 1.4 15.1-.5 19.8-1.2 2.3-2.3 4.9-3.4 7.8v.1c-1.1 2.9-2.4 5.9-3.4 9.6-1 3.4-1.1 6.7-.3 9.3 1.2 4.1 4.3 6.8 8.6 7.6l.2.1h.1c.3.1.7.1 1 .2 1.2.2 2.3.3 3.5.3h200.5c1.2 0 2.4-.1 3.5-.3.4-.1.7-.1 1.1-.2h.1l.2-.1c4.3-.8 7.4-3.5 8.6-7.6.8-2.6.7-5.9-.3-9.3-1-3.7-2.3-6.7-3.4-9.6z" fill="currentColor"/></svg>');
    }
    public static function f_structured_data(Runtime $R, mixed $in, array $a, array $n): string
    {
        return json_encode(self::plain($R, $in, 3), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'null';
    }
    public static function f_payment_type_svg_tag(Runtime $R, mixed $in, array $a, array $n): string
    {
        $t = htmlspecialchars($R->s($in), ENT_QUOTES);
        return self::safe('<svg class="icon icon--full-color" xmlns="http://www.w3.org/2000/svg" role="img" width="38" height="24" aria-labelledby="pi-' . $t . '" viewBox="0 0 38 24"><title id="pi-' . $t . '">' . $t . '</title><rect width="38" height="24" rx="3" fill="#fff" stroke="#000" stroke-opacity=".07"/></svg>');
    }

    // ------------------------------------------------------------------ images

    /** the URL for an image, with ?width= etc. when it is a Shopify CDN image */
    public static function f_image_url(Runtime $R, mixed $in, array $a, array $n): string
    {
        $img = self::res($R, $in);
        $src = is_array($img) ? $R->s($R->p($img, 'src')) : $R->s($img);
        if ($src === '') {
            return '';
        }
        return ($R->env['image_url'])($src, $n);
    }
    public static function f_img_url(Runtime $R, mixed $in, array $a, array $n): string
    {
        $size = $R->s($a[0] ?? ($n['size'] ?? ''));
        $w = null;
        if (preg_match('/^(\d+)x/', $size, $m)) {
            $w = (int) $m[1];
        } elseif (preg_match('/^x(\d+)/', $size, $m)) {
            $n['height'] = (int) $m[1];
        }
        if ($w) {
            $n['width'] = $w;
        }
        return self::f_image_url($R, $in, [], $n);
    }
    public static function f_image_tag(Runtime $R, mixed $in, array $a, array $n): string
    {
        $in = self::res($R, $in);
        if ($in === null || $in === '') {
            return '';
        }
        $src = is_array($in) ? $R->s($R->p($in, 'src')) : $R->s($in);
        if ($src === '' || $src === '/') {
            return '';
        }
        $ow = is_array($in) ? (int) $R->p($in, 'width') : 0;
        $oh = is_array($in) ? (int) $R->p($in, 'height') : 0;
        $alt = $n['alt'] ?? (is_array($in) ? $R->p($in, 'alt') : '');
        $width = isset($n['width']) ? (int) $n['width'] : null;
        $height = isset($n['height']) ? (int) $n['height'] : null;
        $urlOpts = [];
        if ($width) {
            $urlOpts['width'] = $width;
        }
        if ($height) {
            $urlOpts['height'] = $height;
        }
        if (isset($n['crop'])) {
            $urlOpts['crop'] = $n['crop'];
        }
        $imageUrl = $R->env['image_url'];
        // an already-sized URL (image_url: width: 144 | image_tag) is re-sized from its base, never stacked
        $srcBase = preg_replace('/([?&])(width|height)=\d+(&|$)/', '$1', $src);
        $srcBase = rtrim($srcBase, '?&');
        $attrs = [];
        $attrs['src'] = $imageUrl($src, $urlOpts + (!$width && !$height && ($ow > 0 && $ow > 5760) ? ['width' => 5760] : []));
        $widths = [];
        if (isset($n['widths'])) {
            $widths = array_map('intval', array_filter(array_map('trim', explode(',', $R->s($n['widths'])))));
        } else {
            foreach ([165, 360, 535, 750, 1070, 1500] as $w) {
                if ($ow === 0 || $w <= $ow) {
                    $widths[] = $w;
                }
            }
            if ($ow > 0 && ($ow < 165 || !in_array($ow, $widths, true)) && $ow <= 1500 && !$width) {
                $widths[] = $ow;
            }
            sort($widths);
        }
        if (!$width && !$height && $widths) {
            $set = [];
            foreach ($widths as $w) {
                $set[] = $imageUrl($srcBase, ['width' => $w] + (isset($n['crop']) ? ['crop' => $n['crop']] : [])) . ' ' . $w . 'w';
            }
            $attrs['srcset'] = implode(', ', $set);
        }
        $attrs['alt'] = $alt === null ? '' : $R->s($alt);
        $loading = $n['loading'] ?? 'lazy';
        if ($loading !== false && $loading !== null) {
            $attrs['loading'] = $R->s($loading);
        }
        if ($ow && $oh) {
            if ($width && !$height) {
                $attrs['width'] = (string) $width;
                $attrs['height'] = (string) (int) round($width * $oh / $ow);
            } elseif ($height && !$width) {
                $attrs['width'] = (string) (int) round($height * $ow / $oh);
                $attrs['height'] = (string) $height;
            } elseif ($width && $height) {
                $attrs['width'] = (string) $width;
                $attrs['height'] = (string) $height;
            } else {
                $attrs['width'] = (string) $ow;
                $attrs['height'] = (string) $oh;
            }
        }
        foreach ($n as $k => $v) {
            if (in_array($k, ['width', 'height', 'crop', 'widths', 'alt', 'loading', 'preload'], true) || $v === null || $v === false) {
                continue;
            }
            $attrs[str_replace('_', '-', $k)] = $R->s($v);
        }
        $order = ['src', 'alt', 'srcset', 'width', 'height', 'loading'];
        $html = '<img';
        $done = [];
        foreach ($order as $k) {
            if (isset($attrs[$k])) {
                $html .= ' ' . $k . '="' . htmlspecialchars($attrs[$k], ENT_QUOTES) . '"';
                $done[$k] = true;
            }
        }
        foreach ($attrs as $k => $v) {
            if (!isset($done[$k])) {
                $html .= ' ' . $k . '="' . htmlspecialchars($v, ENT_QUOTES) . '"';
            }
        }
        return self::safe($html . '>');
    }
    public static function f_video_tag(Runtime $R, mixed $in, array $a, array $n): string
    {
        $v = self::res($R, $in);
        $html = '<video';
        foreach ($n as $k => $val) {
            if ($val === false || $val === null) {
                continue;
            }
            $html .= $val === true ? ' ' . $k : ' ' . $k . '="' . htmlspecialchars($R->s($val), ENT_QUOTES) . '"';
        }
        $html .= '>';
        foreach ((array) $R->p($v, 'sources') as $s) {
            $html .= '<source src="' . htmlspecialchars($R->s($R->p($s, 'url')), ENT_QUOTES) . '" type="' . htmlspecialchars($R->s($R->p($s, 'mime_type')), ENT_QUOTES) . '">';
        }
        return self::safe($html . '<img src="' . htmlspecialchars($R->s($R->p($v, 'preview_image') ? $R->p($R->p($v, 'preview_image'), 'src') : ''), ENT_QUOTES) . '" alt=""></video>');
    }
    public static function f_external_video_url(Runtime $R, mixed $in, array $a, array $n): string
    {
        $v = self::res($R, $in);
        $id = $R->s($R->p($v, 'external_id'));
        $host = $R->s($R->p($v, 'host'));
        $q = [];
        foreach ($n as $k => $val) {
            $q[$k] = is_bool($val) ? ($val ? '1' : '0') : $R->s($val);
        }
        return ($host === 'vimeo' ? 'https://player.vimeo.com/video/' : 'https://www.youtube.com/embed/') . $id . ($q ? '?' . http_build_query($q) : '');
    }
    public static function f_external_video_tag(Runtime $R, mixed $in, array $a, array $n): string
    {
        return self::safe('<iframe src="' . htmlspecialchars(self::f_external_video_url($R, $in, [], []), ENT_QUOTES) . '" allow="autoplay; encrypted-media" allowfullscreen frameborder="0"></iframe>');
    }
    public static function f_model_viewer_tag(Runtime $R, mixed $in, array $a, array $n): string { return ''; }

    // ------------------------------------------------------------------ fonts and colors

    public static function f_font_face(Runtime $R, mixed $in, array $a, array $n): string
    {
        $f = self::res($R, $in);
        if (!($f instanceof FontValue)) {
            return '';
        }
        $display = $R->s($n['font_display'] ?? 'swap');
        $css = '';
        $src = $R->s($R->p($f, 'src'));
        if ($src === '') {
            return '';
        }
        $css .= "@font-face {\n  font-family: " . $R->s($R->p($f, 'family')) . ";\n  font-weight: " . $R->s($R->p($f, 'weight')) . ";\n  font-style: " . $R->s($R->p($f, 'style')) . ";\n  src: url(" . $src . ") format(\"woff2\");\n  font-display: " . $display . ";\n}\n";
        return $css;
    }
    public static function f_font_url(Runtime $R, mixed $in, array $a, array $n): string
    {
        $f = self::res($R, $in);
        return $f instanceof FontValue ? (string) $f->liquid('src') : '';
    }
    public static function f_font_modify(Runtime $R, mixed $in, array $a, array $n): mixed
    {
        $f = self::res($R, $in);
        return $f instanceof FontValue ? $f->modify($R->s($a[0] ?? ''), $R->s($a[1] ?? '')) : $f;
    }

    /** @return array{0:int,1:int,2:int,3:float} */
    private static function rgba(string $c): array
    {
        $c = trim($c);
        if (preg_match('/^#([0-9a-f]{3,8})$/i', $c, $m)) {
            $h = $m[1];
            if (strlen($h) === 3 || strlen($h) === 4) {
                $h = preg_replace('/(.)/', '$1$1', $h);
            }
            $a = strlen($h) === 8 ? hexdec(substr($h, 6, 2)) / 255 : 1.0;
            return [(int) hexdec(substr($h, 0, 2)), (int) hexdec(substr($h, 2, 2)), (int) hexdec(substr($h, 4, 2)), $a];
        }
        if (preg_match('/^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)(?:\s*,\s*([\d.]+))?\s*\)$/i', $c, $m)) {
            return [(int) $m[1], (int) $m[2], (int) $m[3], isset($m[4]) ? (float) $m[4] : 1.0];
        }
        return [0, 0, 0, 1.0];
    }
    private static function hsl(array $rgb): array
    {
        [$r, $g, $b] = [$rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255];
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) {
            return [0.0, 0.0, $l];
        }
        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
        if ($max === $r) {
            $h = ($g - $b) / $d + ($g < $b ? 6 : 0);
        } elseif ($max === $g) {
            $h = ($b - $r) / $d + 2;
        } else {
            $h = ($r - $g) / $d + 4;
        }
        return [$h * 60, $s, $l];
    }
    private static function fromHsl(float $h, float $s, float $l, float $a): string
    {
        $h = fmod($h + 360, 360) / 360;
        if ($s == 0) {
            $r = $g = $b = $l;
        } else {
            $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
            $p = 2 * $l - $q;
            $f = function ($t) use ($p, $q) {
                if ($t < 0) {
                    $t += 1;
                }
                if ($t > 1) {
                    $t -= 1;
                }
                if ($t < 1 / 6) {
                    return $p + ($q - $p) * 6 * $t;
                }
                if ($t < 1 / 2) {
                    return $q;
                }
                if ($t < 2 / 3) {
                    return $p + ($q - $p) * (2 / 3 - $t) * 6;
                }
                return $p;
            };
            $r = $f($h + 1 / 3);
            $g = $f($h);
            $b = $f($h - 1 / 3);
        }
        return self::out([(int) round($r * 255), (int) round($g * 255), (int) round($b * 255), $a]);
    }
    private static function out(array $c): string
    {
        [$r, $g, $b, $a] = $c;
        $r = max(0, min(255, $r));
        $g = max(0, min(255, $g));
        $b = max(0, min(255, $b));
        if ($a >= 0.9995) {
            return sprintf('#%02x%02x%02x', $r, $g, $b);
        }
        return 'rgba(' . $r . ', ' . $g . ', ' . $b . ', ' . rtrim(rtrim(number_format($a, 2, '.', ''), '0'), '.') . ')';
    }
    public static function f_color_to_rgb(Runtime $R, mixed $in, array $a, array $n): string
    {
        $c = self::rgba($R->s($in));
        return $c[3] < 0.9995 ? 'rgba(' . $c[0] . ', ' . $c[1] . ', ' . $c[2] . ', ' . rtrim(rtrim(number_format($c[3], 2, '.', ''), '0'), '.') . ')' : 'rgb(' . $c[0] . ', ' . $c[1] . ', ' . $c[2] . ')';
    }
    public static function f_color_to_hex(Runtime $R, mixed $in, array $a, array $n): string
    {
        $c = self::rgba($R->s($in));
        return sprintf('#%02x%02x%02x', $c[0], $c[1], $c[2]);
    }
    public static function f_color_to_hsl(Runtime $R, mixed $in, array $a, array $n): string
    {
        [$h, $s, $l] = self::hsl(self::rgba($R->s($in)));
        return 'hsl(' . round($h) . ', ' . round($s * 100) . '%, ' . round($l * 100) . '%)';
    }
    public static function f_color_brightness(Runtime $R, mixed $in, array $a, array $n): float
    {
        $c = self::rgba($R->s($in));
        return round(($c[0] * 299 + $c[1] * 587 + $c[2] * 114) / 1000, 1);
    }
    public static function f_color_lighten(Runtime $R, mixed $in, array $a, array $n): string
    {
        $c = self::rgba($R->s($in));
        [$h, $s, $l] = self::hsl($c);
        return self::fromHsl($h, $s, min(1, $l + (float) self::n($R, $a[0] ?? 0) / 100), $c[3]);
    }
    public static function f_color_darken(Runtime $R, mixed $in, array $a, array $n): string
    {
        $c = self::rgba($R->s($in));
        [$h, $s, $l] = self::hsl($c);
        return self::fromHsl($h, $s, max(0, $l - (float) self::n($R, $a[0] ?? 0) / 100), $c[3]);
    }
    public static function f_color_saturate(Runtime $R, mixed $in, array $a, array $n): string
    {
        $c = self::rgba($R->s($in));
        [$h, $s, $l] = self::hsl($c);
        return self::fromHsl($h, min(1, $s + (float) self::n($R, $a[0] ?? 0) / 100), $l, $c[3]);
    }
    public static function f_color_desaturate(Runtime $R, mixed $in, array $a, array $n): string
    {
        $c = self::rgba($R->s($in));
        [$h, $s, $l] = self::hsl($c);
        return self::fromHsl($h, max(0, $s - (float) self::n($R, $a[0] ?? 0) / 100), $l, $c[3]);
    }
    public static function f_color_mix(Runtime $R, mixed $in, array $a, array $n): string
    {
        $c1 = self::rgba($R->s($in));
        $c2 = self::rgba($R->s($a[0] ?? ''));
        $w = (float) self::n($R, $a[1] ?? 50) / 100;
        return self::out([(int) round($c1[0] * (1 - $w) + $c2[0] * $w), (int) round($c1[1] * (1 - $w) + $c2[1] * $w), (int) round($c1[2] * (1 - $w) + $c2[2] * $w), $c1[3] * (1 - $w) + $c2[3] * $w]);
    }
    public static function f_color_modify(Runtime $R, mixed $in, array $a, array $n): string
    {
        $c = self::rgba($R->s($in));
        $prop = $R->s($a[0] ?? '');
        $val = self::n($R, $a[1] ?? 0);
        [$h, $s, $l] = self::hsl($c);
        switch ($prop) {
            case 'alpha':
                return self::out([$c[0], $c[1], $c[2], (float) $val]);
            case 'red':
                return self::out([(int) $val, $c[1], $c[2], $c[3]]);
            case 'green':
                return self::out([$c[0], (int) $val, $c[2], $c[3]]);
            case 'blue':
                return self::out([$c[0], $c[1], (int) $val, $c[3]]);
            case 'hue':
                return self::fromHsl((float) $val, $s, $l, $c[3]);
            case 'saturation':
                return self::fromHsl($h, (float) $val / 100, $l, $c[3]);
            case 'lightness':
                return self::fromHsl($h, $s, (float) $val / 100, $c[3]);
        }
        return $R->s($in);
    }
    public static function f_color_contrast(Runtime $R, mixed $in, array $a, array $n): float
    {
        $lum = function (array $c): float {
            $f = fn($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]);
        };
        $l1 = $lum(self::rgba($R->s($in)));
        $l2 = $lum(self::rgba($R->s($a[0] ?? '')));
        return round((max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05), 1);
    }
    public static function f_color_difference(Runtime $R, mixed $in, array $a, array $n): float
    {
        $c1 = self::rgba($R->s($in));
        $c2 = self::rgba($R->s($a[0] ?? ''));
        return round((max($c1[0], $c2[0]) - min($c1[0], $c2[0])) + (max($c1[1], $c2[1]) - min($c1[1], $c2[1])) + (max($c1[2], $c2[2]) - min($c1[2], $c2[2])), 0);
    }

    // ------------------------------------------------------------------ store specific

    public static function f_default_pagination(Runtime $R, mixed $in, array $a, array $n): string
    {
        $p = self::res($R, $in);
        if (!is_array($p)) {
            return '';
        }
        $html = '<span class="pagination">';
        if (!empty($p['previous'])) {
            $html .= '<span class="prev"><a href="' . htmlspecialchars($p['previous']['url'], ENT_QUOTES) . '" title="">' . $p['previous']['title'] . '</a></span> ';
        }
        foreach ($p['parts'] as $part) {
            if ($part['is_link']) {
                $html .= '<span class="page"><a href="' . htmlspecialchars($part['url'], ENT_QUOTES) . '" title="">' . $part['title'] . '</a></span> ';
            } elseif ($part['title'] === (string) $p['current_page']) {
                $html .= '<span class="page current">' . $part['title'] . '</span> ';
            } else {
                $html .= '<span class="deco">' . $part['title'] . '</span> ';
            }
        }
        if (!empty($p['next'])) {
            $html .= '<span class="next"><a href="' . htmlspecialchars($p['next']['url'], ENT_QUOTES) . '" title="">' . $p['next']['title'] . '</a></span>';
        }
        return $html . '</span>';
    }
    public static function f_line_items_for(Runtime $R, mixed $in, array $a, array $n): array
    {
        $cart = $R->glob('cart');
        $out = [];
        foreach ((array) $R->p($cart, 'items') as $it) {
            if ($R->eq($R->p($R->p($it, 'product'), 'id'), $R->p($in, 'id')) || $R->eq($R->p($it, 'variant_id'), $R->p($in, 'id'))) {
                $out[] = $it;
            }
        }
        return $out;
    }
    public static function f_item_count_for_variant(Runtime $R, mixed $in, array $a, array $n): int
    {
        $cart = $R->glob('cart');
        $t = 0;
        foreach ((array) $R->p($cart, 'items') as $it) {
            if ($R->eq($R->p($it, 'variant_id'), $in)) {
                $t += (int) $R->p($it, 'quantity');
            }
        }
        return $t;
    }
    public static function f_unit_price_with_measurement(Runtime $R, mixed $in, array $a, array $n): string { return ''; }
    public static function f_payment_button(Runtime $R, mixed $in, array $a, array $n): string { return ''; }
    public static function f_payment_terms(Runtime $R, mixed $in, array $a, array $n): string { return ''; }
    public static function f_login_button(Runtime $R, mixed $in, array $a, array $n): string { return ''; }
    public static function f_format_address(Runtime $R, mixed $in, array $a, array $n): string { return ''; }
    public static function f_customer_login_link(Runtime $R, mixed $in, array $a, array $n): string { return '<a href="/account/login" id="customer_login_link">' . $R->s($in) . '</a>'; }
}