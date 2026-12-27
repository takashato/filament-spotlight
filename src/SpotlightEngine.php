<?php

declare(strict_types=1);

namespace Takashato\FilamentSpotlight;

use Closure;
use Filament\Facades\Filament;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils as PromiseUtils;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Takashato\FilamentSpotlight\Contracts\AsyncSpotlightSource;
use Takashato\FilamentSpotlight\Contracts\GroupedSpotlightSource;
use Takashato\FilamentSpotlight\Contracts\SpotlightResult;
use Takashato\FilamentSpotlight\Contracts\SpotlightSource;
use Takashato\FilamentSpotlight\DTOs\ResultGroup;
use Takashato\FilamentSpotlight\Recents\RecentsContributor;
use Takashato\FilamentSpotlight\Support\SearchFailureReporter;
use Throwable;

/**
 * Search orchestrator. Never writes to the database; a failing search is reported.
 *
 * Returns a `Collection<groupKey, ResultGroup>` in display order. Groups without
 * a match are left out; groups whose search failed are kept and flagged.
 */
class SpotlightEngine
{
    public function __construct(
        protected Container $container,
        protected Spotlight $registry,
    ) {}

    /**
     * @param  string|null  $activeGroup  Show rows of this group only. Other groups keep
     *                                    their totals. An unknown key means every group.
     * @return Collection<string, ResultGroup>
     */
    public function search(string $query, ?string $activeGroup = null): Collection
    {
        $sources = $this->registry->sources();
        $pending = $this->startAsyncSearches($sources, $query);

        $groups = $this->keyByGroup($sources->flatMap(fn (SpotlightSource $source): Collection => match (true) {
            isset($pending[$source->key()]) => $this->searchPlain(
                $source,
                fn (): mixed => $pending[$source->key()]->wait(),
                $activeGroup,
            ),
            $source instanceof GroupedSpotlightSource => $this->searchGrouped($source, $query, $activeGroup),
            default => $this->searchPlain(
                $source,
                fn (): Collection => $source->search($query, $this->expandedLimit()),
                $activeGroup,
            ),
        }));

        $groups = $this->dedupe($groups)
            ->filter(fn (ResultGroup $group): bool => $group->failed || $group->total > 0);

        if ($activeGroup !== null && $groups->has($activeGroup)) {
            return $groups->map(fn (ResultGroup $group): ResultGroup => $group->key === $activeGroup
                ? $group
                : $group->withResults(collect()));
        }

        return $this->applyTotalLimit($groups);
    }

    /**
     * @return Collection<string, ResultGroup>
     */
    public function empty(): Collection
    {
        $limit = $this->perSourceLimit();

        $groups = $this->registry->sources()->map(function (SpotlightSource $source) use ($limit): ResultGroup {
            try {
                $results = $this->coerceCollection($source->empty($limit))->take($limit);
            } catch (Throwable $exception) {
                return $this->failedGroup($source, $exception);
            }

            return new ResultGroup($source->key(), $source->label(), $source->icon(), $results, $results->count());
        });

        $recents = $this->recentsGroup();
        if ($recents !== null) {
            $groups = $groups->prepend(new ResultGroup(
                'recents',
                (string) __('spotlight::recents.title'),
                'heroicon-o-clock',
                $recents,
                $recents->count(),
            ));
        }

        return $this->applyTotalLimit(
            $this->dedupe($this->keyByGroup($groups))
                ->filter(fn (ResultGroup $group): bool => $group->failed || $group->total > 0),
        );
    }

    /**
     * Start remote searches first, so that they run while the other sources work.
     *
     * @param  Collection<int, SpotlightSource>  $sources
     * @return array<string, PromiseInterface>
     */
    protected function startAsyncSearches(Collection $sources, string $query): array
    {
        $promises = [];
        foreach ($sources as $source) {
            if (! $source instanceof AsyncSpotlightSource) {
                continue;
            }
            try {
                $promises[$source->key()] = $source->searchAsync($query, $this->expandedLimit());
            } catch (Throwable $exception) {
                $promises[$source->key()] = Create::rejectionFor($exception);
            }
        }

        // Settling drives every request at once; `wait()` then returns or throws per source.
        PromiseUtils::settle($promises)->wait();

        return $promises;
    }

    /**
     * @return Collection<int, ResultGroup>
     */
    protected function searchGrouped(GroupedSpotlightSource $source, string $query, ?string $activeGroup): Collection
    {
        try {
            return $source->searchGroups($query, $this->perGroupLimit(), $activeGroup, $this->expandedLimit());
        } catch (Throwable $exception) {
            return collect([$this->failedGroup($source, $exception)]);
        }
    }

    /**
     * Wrap a source without its own groups in a single group.
     *
     * @param  Closure(): mixed  $search
     * @return Collection<int, ResultGroup>
     */
    protected function searchPlain(SpotlightSource $source, Closure $search, ?string $activeGroup): Collection
    {
        $limit = $this->expandedLimit();

        try {
            $hits = $this->coerceCollection($search())->take($limit);
        } catch (Throwable $exception) {
            return collect([$this->failedGroup($source, $exception)]);
        }

        // Duplicates are removed before rows are cut, or the total would be too high.
        $hits = $hits->unique(fn (SpotlightResult $result): string => $this->resultKey($result))->values();

        return collect([new ResultGroup(
            key: $source->key(),
            label: $source->label(),
            icon: $source->icon(),
            results: $hits->take($activeGroup === $source->key() ? $limit : $this->perGroupLimit()),
            total: $hits->count(),
            totalIsCapped: $hits->count() >= $limit,
        )]);
    }

    protected function failedGroup(SpotlightSource $source, Throwable $exception): ResultGroup
    {
        SearchFailureReporter::report($source->key(), $exception);

        return ResultGroup::failed($source->key(), $source->label(), $source->icon());
    }

    /**
     * @param  Collection<int, ResultGroup>  $groups
     * @return Collection<string, ResultGroup>
     */
    protected function keyByGroup(Collection $groups): Collection
    {
        return $groups->mapWithKeys(fn (ResultGroup $group): array => [$group->key => $group]);
    }

    /**
     * @return Collection<int, SpotlightResult>|null
     */
    protected function recentsGroup(): ?Collection
    {
        if (! (bool) (config('spotlight.recents.enabled') ?? true)) {
            return null;
        }

        $userId = $this->resolveAuthUserId();
        if ($userId === null) {
            return null;
        }

        $limit = (int) (config('spotlight.recents.show_in_empty_state') ?? 5);
        if ($limit <= 0) {
            return null;
        }

        try {
            $contributor = $this->container->make(RecentsContributor::class);
            $results = $contributor->contribute($userId, $limit);
        } catch (Throwable) {
            return null;
        }

        return $results->isEmpty() ? null : $results;
    }

    protected function resolveAuthUserId(): ?int
    {
        try {
            if (class_exists(Filament::class)) {
                $id = Filament::auth()->id();
                if (is_int($id) && $id > 0) {
                    return $id;
                }
                if (is_string($id) && ctype_digit($id)) {
                    return (int) $id;
                }
            }
        } catch (Throwable) {
            // fall through to default guard
        }

        try {
            $id = auth()->id();
            if (is_int($id) && $id > 0) {
                return $id;
            }
            if (is_string($id) && ctype_digit($id)) {
                return (int) $id;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * @return Collection<int, SpotlightResult>
     */
    protected function coerceCollection(mixed $value): Collection
    {
        if ($value instanceof Collection) {
            return $value->values()->filter(fn ($r): bool => $r instanceof SpotlightResult)->values();
        }
        if (is_array($value)) {
            return collect($value)->filter(fn ($r): bool => $r instanceof SpotlightResult)->values();
        }

        return collect();
    }

    /**
     * Drop results already shown in an earlier group.
     *
     * @param  Collection<string, ResultGroup>  $groups
     * @return Collection<string, ResultGroup>
     */
    protected function dedupe(Collection $groups): Collection
    {
        $seen = [];

        return $groups->map(function (ResultGroup $group) use (&$seen): ResultGroup {
            $unique = $group->results->filter(function (SpotlightResult $result) use (&$seen): bool {
                $key = $this->resultKey($result);
                if (isset($seen[$key])) {
                    return false;
                }

                return $seen[$key] = true;
            })->values();

            return $group->withResults($unique, $group->total - ($group->results->count() - $unique->count()));
        });
    }

    protected function resultKey(SpotlightResult $result): string
    {
        return $result->sourceKey().'::'.$result->id();
    }

    /**
     * Cap the rows shown across all groups, first groups first. Totals do not change.
     *
     * @param  Collection<string, ResultGroup>  $groups
     * @return Collection<string, ResultGroup>
     */
    protected function applyTotalLimit(Collection $groups): Collection
    {
        $remaining = max(0, $this->totalLimit());

        return $groups->map(function (ResultGroup $group) use (&$remaining): ResultGroup {
            $rows = $group->results->take($remaining);
            $remaining -= $rows->count();

            return $group->withResults($rows);
        });
    }

    protected function perSourceLimit(): int
    {
        return (int) (config('spotlight.limits.per_source') ?? 5);
    }

    protected function perGroupLimit(): int
    {
        return (int) (config('spotlight.limits.per_group') ?? 3);
    }

    protected function expandedLimit(): int
    {
        return (int) (config('spotlight.limits.expanded') ?? 50);
    }

    protected function totalLimit(): int
    {
        return (int) (config('spotlight.limits.total') ?? 60);
    }
}
