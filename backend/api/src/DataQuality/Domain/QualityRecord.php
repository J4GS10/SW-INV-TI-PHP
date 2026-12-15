<?php

declare(strict_types=1);

namespace App\DataQuality\Domain;

/** A registered name that is compared with the others of its group (the models of one brand, the components of one type…). */
final readonly class QualityRecord
{
    /** @param array{0: string, 1: string, 2: string}|null $person first name, first surname and second surname */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $detail,
        public bool $active,
        public string $group = '',
        public ?int $type = null,
        public ?array $person = null,
    ) {
    }
}
