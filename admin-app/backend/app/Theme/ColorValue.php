<?php
/** A colour setting: prints as #rrggbb, and offers .red .green .blue .alpha .rgb .rgba .hue .saturation .lightness */

declare(strict_types=1);

namespace App\Theme;

final class ColorValue implements Drop, \Stringable
{
    public int $r = 0;
    public int $g = 0;
    public int $b = 0;
    public float $a = 1.0;

    public function __construct(private string $raw)
    {
        $c = trim($raw);
        if (preg_match('/^#([0-9a-f]{3,8})$/i', $c, $m)) {
            $h = $m[1];
            if (strlen($h) <= 4) {
                $h = preg_replace('/(.)/', '$1$1', $h);
            }
            $this->r = (int) hexdec(substr($h, 0, 2));
            $this->g = (int) hexdec(substr($h, 2, 2));
            $this->b = (int) hexdec(substr($h, 4, 2));
            $this->a = strlen($h) === 8 ? round(hexdec(substr($h, 6, 2)) / 255, 2) : 1.0;
        } elseif (preg_match('/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,\/]+([\d.]+))?\s*\)$/i', $c, $m)) {
            [$this->r, $this->g, $this->b] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $this->a = isset($m[4]) ? (float) $m[4] : 1.0;
        }
    }

    public static function is(mixed $v): bool
    {
        return is_string($v) && preg_match('/^(#[0-9a-f]{3,8}|rgba?\([^)]*\))$/i', trim($v)) === 1;
    }

    public function liquid(string $key): mixed
    {
        switch ($key) {
            case 'red':
                return $this->r;
            case 'green':
                return $this->g;
            case 'blue':
                return $this->b;
            case 'alpha':
                return $this->a;
            case 'rgb':
                return $this->r . ' ' . $this->g . ' ' . $this->b;
            case 'rgba':
                return $this->r . ' ' . $this->g . ' ' . $this->b . ' / ' . number_format($this->a, 1, '.', '');
            case 'hue':
            case 'saturation':
            case 'lightness':
                $r = $this->r / 255;
                $g = $this->g / 255;
                $b = $this->b / 255;
                $max = max($r, $g, $b);
                $min = min($r, $g, $b);
                $l = ($max + $min) / 2;
                $h = 0.0;
                $s = 0.0;
                if ($max !== $min) {
                    $d = $max - $min;
                    $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
                    $h = match (true) {
                        $max === $r => ($g - $b) / $d + ($g < $b ? 6 : 0),
                        $max === $g => ($b - $r) / $d + 2,
                        default => ($r - $g) / $d + 4,
                    } * 60;
                }
                return $key === 'hue' ? (int) round($h) : ($key === 'saturation' ? round($s * 100, 1) : round($l * 100, 1));
        }
        return null;
    }

    public function __toString(): string
    {
        if ($this->a < 0.9995) {
            return 'rgba(' . $this->r . ', ' . $this->g . ', ' . $this->b . ', ' . rtrim(rtrim(number_format($this->a, 2, '.', ''), '0'), '.') . ')';
        }
        return sprintf('#%02x%02x%02x', $this->r, $this->g, $this->b);
    }
}