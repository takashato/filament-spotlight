<?php

declare(strict_types=1);

namespace Takashato\FilamentSpotlight\Contracts;

use Illuminate\Support\Collection;
use Takashato\FilamentSpotlight\DTOs\ResultGroup;

/**
 * Optional contract for a source that spans several result types and returns one
 * group per type, so that no type can push another one out of the results.
 */
interface GroupedSpotlightSource extends SpotlightSource
{
    /**
     * Group keys MUST be unique across sources; prefix them with `key()`.
     * Omit types without a match and types the current user cannot access.
     *
     * @param  int  $perGroup  Rows to return for each group.
     * @param  string|null  $expandedGroup  Client-supplied key of the group to expand; ignore unknown keys.
     * @param  int  $expandedLimit  Rows to return for the expanded group.
     * @return Collection<int, ResultGroup>
     */
    public function searchGroups(string $query, int $perGroup, ?string $expandedGroup, int $expandedLimit): Collection;
}
