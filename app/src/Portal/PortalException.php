<?php
declare(strict_types=1);

namespace App\Portal;

use RuntimeException;

final class PortalException extends RuntimeException
{
    public bool $reset = false;

    public static function withReset(string $message): self
    {
        $e = new self($message);
        $e->reset = true;
        return $e;
    }
}
