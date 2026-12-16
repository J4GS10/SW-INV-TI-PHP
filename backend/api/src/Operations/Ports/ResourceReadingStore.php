<?php

declare(strict_types=1);

namespace App\Operations\Ports;

use App\Operations\ResourceReading;

/** Where the worker leaves its last reading for the API to show. */
interface ResourceReadingStore
{
    public function save(ResourceReading $reading): void;

    public function last(): ?ResourceReading;
}
