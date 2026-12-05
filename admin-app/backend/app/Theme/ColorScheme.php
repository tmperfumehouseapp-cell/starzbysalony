<?php
/** A color scheme picked in a "color_scheme" setting: prints its id (color-{{ s }}), .id, and .settings.background ... */

declare(strict_types=1);

namespace App\Theme;

final class ColorScheme implements Drop, StringLike
{
    public function __construct(public string $id, public array $settings)
    {
    }

    public function liquid(string $key): mixed
    {
        return match ($key) {
            'id' => $this->id,
            'settings' => $this->settings,
            default => null,
        };
    }

    public function __toString(): string
    {
        return $this->id;
    }
}