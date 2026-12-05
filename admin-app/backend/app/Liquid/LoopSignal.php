<?php

declare(strict_types=1);

namespace App\Liquid;

/** Used inside the engine for {% break %} / {% continue %}. */
final class LoopSignal extends \Exception
{
}