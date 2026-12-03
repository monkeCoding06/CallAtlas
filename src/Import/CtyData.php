<?php

declare(strict_types=1);

namespace CallAtlas\Import;

final class CtyData
{
    /**
     * @param string $version release date from the =VERyyyymmdd marker
     * @param list<array<string, mixed>> $entities parsed lines, each with its prefix and exact-call rules
     * @param int $duplicatesIgnored entries skipped because an earlier line already listed them
     */
    public function __construct(
        public readonly string $version,
        public readonly array $entities,
        public readonly int $duplicatesIgnored,
    ) {
    }
}
