<?php
/** A template value looked up by name: collections['handle'], all_products['handle'], shop.metafields.custom.key ... */

declare(strict_types=1);

namespace App\Store;

use App\Liquid\Drop;

final class KeyedDrop implements Drop
{
    /** @var \Closure(string):mixed */
    private \Closure $fn;

    public function __construct(callable $fn)
    {
        $this->fn = \Closure::fromCallable($fn);
    }

    public function liquidGet(string $key): mixed
    {
        return ($this->fn)($key);
    }
}