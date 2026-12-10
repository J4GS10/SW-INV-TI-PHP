<?php

declare(strict_types=1);

namespace App\Http;

/**
 * On the action that creates a master record: before it runs, App\Http\DuplicateGuardListener looks for the
 * same one deactivated or for very similar names.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class ChecksDuplicates
{
    /** @param string $kind one of the App\Duplicates\DuplicateCheck constants */
    public function __construct(public string $kind)
    {
    }
}
