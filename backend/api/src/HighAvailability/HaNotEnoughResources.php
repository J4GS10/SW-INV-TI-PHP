<?php

declare(strict_types=1);

namespace App\HighAvailability;

/** The server's memory does not fit the requested number of copies. */
final class HaNotEnoughResources extends \RuntimeException
{
    public function __construct(public readonly int $maxCopies)
    {
        parent::__construct("At most {$maxCopies} copies fit in this server.");
    }
}
