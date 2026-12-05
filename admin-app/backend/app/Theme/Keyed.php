<?php
/** collections['handle'], linklists['main-menu'], products['x'] ...: looks the thing up only when a template asks for it. */

declare(strict_types=1);

namespace App\Theme;

final class Keyed implements Drop
{
    private array $seen = [];

    /** @param \Closure(string):mixed $load  @param array<string,mixed> $extra named extras such as 'all' or 'size' */
    public function __construct(private \Closure $load, private array $extra = [])
    {
    }

    public function liquid(string $key): mixed
    {
        if (array_key_exists($key, $this->extra)) {
            $v = $this->extra[$key];
            return $v instanceof \Closure ? $v() : $v;
        }
        if (!array_key_exists($key, $this->seen)) {
            $this->seen[$key] = ($this->load)($key);
        }
        return $this->seen[$key];
    }
}
