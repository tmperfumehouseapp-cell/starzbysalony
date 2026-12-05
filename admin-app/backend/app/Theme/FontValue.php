<?php
/** A font setting like "fredoka_n4": .family .fallback_families .weight .style .system? .src */

declare(strict_types=1);

namespace App\Theme;

final class FontValue implements Drop, \Stringable
{
    public string $family;
    public int $weight;
    public string $style;
    public string $fallback;

    private const KNOWN = [
        'fredoka' => ['Fredoka', 'sans-serif'], 'assistant' => ['Assistant', 'sans-serif'], 'poppins' => ['Poppins', 'sans-serif'],
        'inter' => ['Inter', 'sans-serif'], 'montserrat' => ['Montserrat', 'sans-serif'], 'roboto' => ['Roboto', 'sans-serif'],
        'open_sans' => ['Open Sans', 'sans-serif'], 'lato' => ['Lato', 'sans-serif'], 'playfair_display' => ['Playfair Display', 'serif'],
    ];

    public function __construct(public string $handle, private string $srcBase = '/cdn/fonts/')
    {
        $name = $handle;
        $w = 400;
        $st = 'normal';
        if (preg_match('/^(.*)_([ni])(\d)$/', $handle, $m)) {
            $name = $m[1];
            $st = $m[2] === 'i' ? 'italic' : 'normal';
            $w = (int) $m[3] * 100;
        }
        $k = self::KNOWN[$name] ?? [ucwords(str_replace('_', ' ', $name)), 'sans-serif'];
        $this->family = $k[0];
        $this->fallback = $k[1];
        $this->weight = $w;
        $this->style = $st;
    }

    public function modify(string $prop, string $value): self
    {
        $f = clone $this;
        if ($prop === 'weight') {
            $f->weight = match ($value) {
                'bold' => min(900, $this->weight + 300),
                'lighter' => max(100, $this->weight - 300),
                'normal' => 400,
                default => (int) $value ?: $this->weight,
            };
        } elseif ($prop === 'style') {
            $f->style = $value === 'italic' ? 'italic' : 'normal';
        }
        $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $f->family) ?? '');
        $f->handle = $slug . '_' . ($f->style === 'italic' ? 'i' : 'n') . (int) round($f->weight / 100);
        return $f;
    }

    public function liquid(string $key): mixed
    {
        switch ($key) {
            case 'family':
                return $this->family;
            case 'fallback_families':
                return $this->fallback;
            case 'weight':
                return $this->weight;
            case 'style':
                return $this->style;
            case 'system?':
                return false;
            case 'src':
                return $this->srcBase . $this->handle . '.woff2';
            case 'baseline_ratio':
                return 0.5;
        }
        return null;
    }

    public function __toString(): string
    {
        return $this->handle;
    }
}
