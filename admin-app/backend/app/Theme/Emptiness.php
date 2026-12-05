<?php
/** The word "empty" / "blank" in a template condition (x == empty, x != blank). */

declare(strict_types=1);

namespace App\Theme;

final class Emptiness
{
    private static ?self $e = null;
    private static ?self $b = null;

    private function __construct(public readonly bool $blank)
    {
    }

    public static function empty(): self
    {
        return self::$e ??= new self(false);
    }

    public static function blank(): self
    {
        return self::$b ??= new self(true);
    }

    public function matches(mixed $v): bool
    {
        if ($v instanceof \Closure) {
            $v = $v();
        }
        if ($v instanceof PagedList) {
            return count($v->items()) === 0;
        }
        if (is_string($v)) {
            return $this->blank ? trim($v) === '' : $v === '';
        }
        if (is_array($v)) {
            return count($v) === 0;
        }
        if ($this->blank) {
            return $v === null || $v === false;
        }
        return false;
    }
}
