<?php
/** {{ template }} prints "product.originals"; template.name, .suffix, .directory are the parts. */

declare(strict_types=1);

namespace App\Theme;

final class Template implements Drop, StringLike
{
    public function __construct(public string $name, public ?string $suffix = null)
    {
    }

    public function liquid(string $key): mixed
    {
        return match ($key) {
            'name' => $this->name,
            'suffix' => $this->suffix,
            'directory' => null,
            default => null,
        };
    }

    public function __toString(): string
    {
        return $this->name . ($this->suffix !== null && $this->suffix !== '' ? '.' . $this->suffix : '');
    }
}
