<?php
declare(strict_types=1);

namespace KramKit\StoreHealth\Api;

use KramKit\StoreHealth\Model\Scope;

interface ProbeInterface
{
    /** @return list<\KramKit\StoreHealth\Model\Finding> Return an empty list for inapplicable scopes. */
    public function inspect(Scope $scope): array;
}
