<?php
/** A problem the user should see (wrong password, missing field ...). Message is shown as is. */

declare(strict_types=1);

namespace App\Api;

final class ApiException extends \RuntimeException
{
    public function __construct(string $message, private readonly int $status = 400)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
