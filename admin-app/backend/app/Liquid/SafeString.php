<?php
/** Text that is already safe to print as HTML (the engine will not escape it again). */

declare(strict_types=1);

namespace App\Liquid;

final class SafeString implements \Stringable
{
    public function __construct(public readonly string $value)
    {
    }

    public function __toString(): string
    {
        return $this->value;
    }
}