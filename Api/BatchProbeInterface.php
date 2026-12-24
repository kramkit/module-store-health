<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Api;

interface BatchProbeInterface extends ProbeInterface
{
    /** @param list<\KramKit\StoreHealth\Model\Scope> $scopes
     * @return array<int, list<\KramKit\StoreHealth\Model\Finding>> Findings keyed by nonzero store ID.
     */
    public function inspectMany(array $scopes): array;
}
