<?php

declare(strict_types=1);

namespace App\Duplicates\Domain;

/** Why a new record should not be created as it is, and what the person can do instead. */
final readonly class DuplicateFound
{
    /** The same record exists but is deactivated: it cannot be created again, only reactivated. */
    public const string INACTIVE = 'INACTIVE_DUPLICATE';
    /** It looks like others: it can be created once the person confirms it is a different one. */
    public const string SIMILAR = 'SIMILAR_NAME_EXISTS';

    /**
     * @param list<array{name: string, active: bool}>                           $matches
     * @param array{url: string, data: array<string, true>, record: ?string}|null $reactivate the edit that brings it back
     *                                                                                        and, if that edit answers with another shape, where to read the record
     */
    public function __construct(
        public string $code,
        public string $table,
        public string $name,
        public array $matches,
        public ?array $reactivate = null,
    ) {
    }
}
