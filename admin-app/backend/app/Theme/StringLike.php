<?php
/** Marker for objects that print as a string and compare equal to it, such as `template` ("product" == template). */

declare(strict_types=1);

namespace App\Theme;

interface StringLike extends \Stringable
{
}
