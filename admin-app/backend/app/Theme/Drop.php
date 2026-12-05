<?php
/** An object whose properties the theme reads with {{ thing.property }}. */

declare(strict_types=1);

namespace App\Theme;

interface Drop
{
    public function liquid(string $key): mixed;
}
