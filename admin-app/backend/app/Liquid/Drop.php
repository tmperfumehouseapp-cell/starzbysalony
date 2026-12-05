<?php
/** Something a template can read from by name (for data that is loaded only when the page really uses it). */

declare(strict_types=1);

namespace App\Liquid;

interface Drop
{
    /** Value for {{ thing.key }}; null when there is no such key. */
    public function liquidGet(string $key): mixed;
}