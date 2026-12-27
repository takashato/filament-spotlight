<?php

declare(strict_types=1);

namespace Takashato\FilamentSpotlight\Sources;

use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use ReflectionMethod;
use Takashato\FilamentSpotlight\Contracts\GroupedSpotlightSource;
use Takashato\FilamentSpotlight\Contracts\RecentsAware;
use Takashato\FilamentSpotlight\Contracts\SpotlightResult;
use Takashato\FilamentSpotlight\DTOs\Handler;
use Takashato\FilamentSpotlight\DTOs\Result;
use Takashato\FilamentSpotlight\DTOs\ResultGroup;
use Takashato\FilamentSpotlight\Support\MatchHighlighter;
use Takashato\FilamentSpotlight\Support\ResourceMetaResolver;
use Takashato\FilamentSpotlight\Support\SearchFailureReporter;
use Throwable;

/**
 * Built-in source: bridges every Filament resource's existing global-search
 * implementation. Permissions are honored via `Resource::canGloballySearch()`
 * which itself runs the resource's `viewAny` policy — no extra layer.
 *
 * Design note: the resources resolver is constructor-injected to keep tests
 * fast and decoupled from a fully booted panel. Defaults to `Filament::getResources()`.
 */
class FilamentResourceSource implements GroupedSpotlightSource, RecentsAware
{
    /** @var (Closure(): iterable<int, class-string<\Filament\Resources\Resource>>) */
    private Closure $resourcesResolver;

    /**
     * Per-instance reflection cache: does the resource override
     * `getGlobalSearchResultActions()`? Keyed by FQCN; class-global so safe to
     * cache across requests within an instance.
     *
     * @var array<class-string<\Filament\Resources\Resource>, bool>
     */
    private array $hasActionsCache = [];

    /**
     * @param  (callable(): iterable<int, class-string<\Filament\Resources\Resource>>)|null  $resourcesResolver
     */
    public function __construct(?callable $resourcesResolver = null)
    {
        $this->resourcesResolver = $resourcesResolver !== null
            ? Closure::fromCallable($resourcesResolver)
            : static fn (): array => Filament::getResources();
    }

    public function key(): string
    {
        return 'resources';
    }

    public function label(): string
    {
        return __('spotlight::sources.resources');
    }

    public function icon(): ?string
    {
        return 'heroicon-o-rectangle-stack';
    }

    public function priority(): int
    {
        return (int) (config('spotlight.sources.'.self::class.'.priority') ?? 100);
    }

    public function isEnabled(): bool
    {
        return (bool) (config('spotlight.sources.'.self::class.'.enabled') ?? true);
    }

    /**
     * Flat list for the base contract. The engine uses `searchGroups()`.
     */
    public function search(string $query, int $limit): Collection
    {
        if (trim($query) === '') {
            return $this->empty($limit);
        }

        return $this->searchGroups($query, $limit, null, $limit)
            ->flatMap(fn (ResultGroup $group): Collection => $group->results)
            ->take($limit)
            ->values();
    }

    public function searchGroups(string $query, int $perGroup, ?string $expandedGroup, int $expandedLimit): Collection
    {
        $needle = trim($query);
        if ($needle === '') {
            return collect();
        }

        return collect($this->searchableResources())
            ->map(function (string $resource) use ($needle, $perGroup, $expandedGroup, $expandedLimit): ?ResultGroup {
                $key = $this->groupKey($resource);

                return $this->searchResource($resource, $needle, $key === $expandedGroup ? $expandedLimit : $perGroup, $expandedLimit);
            })
            ->filter()
            ->values();
    }

    /**
     * Search one resource. Returns null when nothing matches.
     *
     * @param  class-string<\Filament\Resources\Resource>  $resource
     */
    protected function searchResource(string $resource, string $needle, int $rows, int $maxTotal): ?ResultGroup
    {
        $key = $this->groupKey($resource);
        $label = ResourceMetaResolver::label($resource);
        $icon = ResourceMetaResolver::icon($resource) ?? $this->icon();

        try {
            /** @var Collection<int, GlobalSearchResult> $hits */
            $hits = $resource::getGlobalSearchResults($needle);
            $searchLimit = $resource::getGlobalSearchResultsLimit();

            $openable = $hits->filter(fn (GlobalSearchResult $hit): bool => $hit->url !== '')->values();
            if ($openable->isEmpty()) {
                return null;
            }

            // Only the rows to show are mapped; the other hits just count.
            $results = $openable
                ->take($rows)
                ->map(fn (GlobalSearchResult $hit): SpotlightResult => $this->mapResult($hit, $resource, $needle));
        } catch (Throwable $exception) {
            SearchFailureReporter::report($key, $exception);

            return ResultGroup::failed($key, $label, $icon);
        }

        return new ResultGroup(
            key: $key,
            label: $label,
            icon: $icon,
            results: $results,
            total: min($openable->count(), $maxTotal),
            totalIsCapped: $hits->count() >= $searchLimit || $openable->count() > $maxTotal,
        );
    }

    /**
     * The key reaches the browser, so it must not contain the class name.
     *
     * @param  class-string<\Filament\Resources\Resource>  $resource
     */
    protected function groupKey(string $resource): string
    {
        return $this->key().':'.substr(sha1($resource), 0, 12);
    }

    public function empty(int $limit): Collection
    {
        $resources = $this->searchableResources();

        return collect($resources)
            ->filter(fn (string $r): bool => ResourceMetaResolver::hasNavigationLabel($r))
            ->take($limit)
            ->map(fn (string $r): SpotlightResult => $this->resourceShortcutResult($r))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function validateRecent(string $resultId, array $payload): ?SpotlightResult
    {
        $resource = $payload['resource'] ?? null;
        if (! is_string($resource) || ! class_exists($resource) || ! is_subclass_of($resource, Resource::class)) {
            return null;
        }

        $kind = $payload['kind'] ?? null;
        if ($kind === 'shortcut') {
            try {
                if (! $resource::canGloballySearch()) {
                    return null;
                }
            } catch (Throwable) {
                return null;
            }

            return $this->resourceShortcutResult($resource);
        }

        $record = $this->resolveRecord($payload);
        if (! $record instanceof Model) {
            return null;
        }

        try {
            $url = $resource::getUrl('view', ['record' => $record]);
        } catch (Throwable) {
            $url = null;
        }

        if (! is_string($url) || $url === '') {
            try {
                $url = $resource::getUrl('edit', ['record' => $record]);
            } catch (Throwable) {
                $url = null;
            }
        }

        if (! is_string($url) || $url === '') {
            return null;
        }

        $title = isset($payload['title']) && is_string($payload['title']) && $payload['title'] !== ''
            ? $payload['title']
            : ResourceMetaResolver::label($resource);

        return new Result(
            id: $resultId,
            title: htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            sourceKey: $this->key(),
            handler: Handler::url($url),
            subtitle: null,
            icon: ResourceMetaResolver::icon($resource) ?? $this->icon(),
            badge: ResourceMetaResolver::label($resource),
            payload: $payload,
        );
    }

    /**
     * Resolve the Filament action list for a focused result row.
     *
     * Pure server-side resolution: returns fresh `Action` instances each call.
     * Never persisted, never serialized to the client. Authorization mirrors
     * `validateRecent()` — same record-rebind + view permission gate.
     *
     * Action `name` collisions across records would clash inside Filament's
     * action registry (which keys by name), so each action is renamed to
     * `spotlight::{$resultId}::{$originalName}` before return.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, Action>
     */
    public function resolveActionsFor(string $resultId, array $payload): array
    {
        if (! (bool) (config('spotlight.sources.'.self::class.'.actions.enabled') ?? true)) {
            return [];
        }

        if (($payload['kind'] ?? null) !== 'record') {
            return [];
        }

        $resource = $payload['resource'] ?? null;
        if (! is_string($resource) || ! is_subclass_of($resource, Resource::class)) {
            return [];
        }

        $record = $this->resolveRecord($payload);
        if (! $record instanceof Model) {
            return [];
        }

        try {
            /** @var array<int, mixed> $rawActions */
            $rawActions = $resource::getGlobalSearchResultActions($record);
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rawActions as $action) {
            try {
                if (! $action instanceof Action) {
                    continue;
                }

                if (! $action->hasRecord()) {
                    $action->record($record);
                }

                if (! $action->isVisible()) {
                    continue;
                }

                $original = $action->getName();
                if (! is_string($original) || $original === '') {
                    continue;
                }

                $action->name("spotlight::{$resultId}::{$original}");

                // Render as a borderless link-style button so submenu actions
                // sit flush in the palette instead of as bordered buttons.
                $action->link();

                $out[] = $action;
            } catch (Throwable) {
                // drop the offending action; never break the whole submenu.
                continue;
            }
        }

        return $out;
    }

    /**
     * Resource-class validation, route binding, and view-permission check —
     * shared between `validateRecent()` and `resolveActionsFor()`. Returns
     * `null` on any failure so callers can short-circuit cleanly.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function resolveRecord(array $payload): ?Model
    {
        $resource = $payload['resource'] ?? null;
        if (! is_string($resource) || ! class_exists($resource) || ! is_subclass_of($resource, Resource::class)) {
            return null;
        }

        $key = $payload['key'] ?? null;
        if (! is_string($key) && ! is_int($key)) {
            return null;
        }

        try {
            $record = $resource::resolveRecordRouteBinding((string) $key);
        } catch (Throwable) {
            return null;
        }

        if (! $record instanceof Model) {
            return null;
        }

        if (! $this->canViewRecord($resource, $record)) {
            return null;
        }

        return $record;
    }

    /**
     * @param  class-string<\Filament\Resources\Resource>  $resource
     */
    protected function canViewRecord(string $resource, Model $record): bool
    {
        try {
            if (method_exists($resource, 'canView')) {
                return (bool) $resource::canView($record);
            }
        } catch (Throwable) {
            return false;
        }

        try {
            return Gate::allows('view', $record);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Does the resource override `getGlobalSearchResultActions()`? Used to
     * suppress the Tab affordance on rows whose resource leaves the default
     * empty-array implementation in place. Reflection is cached per instance.
     *
     * Filament's base `Resource` pulls the method in via the `HasGlobalSearch`
     * trait. Trait methods report the using class as their declaring class, so
     * a subclass that does NOT override will resolve `getDeclaringClass()` to
     * `Resource::class`. Anything else is a deliberate override.
     *
     * @param  class-string<\Filament\Resources\Resource>  $resource
     */
    protected function resourceHasActions(string $resource): bool
    {
        if (array_key_exists($resource, $this->hasActionsCache)) {
            return $this->hasActionsCache[$resource];
        }

        if (! (bool) (config('spotlight.sources.'.self::class.'.actions.enabled') ?? true)) {
            return $this->hasActionsCache[$resource] = false;
        }

        $reflection = new ReflectionMethod($resource, 'getGlobalSearchResultActions');
        $declaringClass = $reflection->getDeclaringClass()->getName();

        return $this->hasActionsCache[$resource] = $declaringClass !== Resource::class;
    }

    /**
     * Resources the user may search, in the order of Filament's own global search:
     * `getGlobalSearchSort()`, where an unset value counts as 0.
     *
     * @return array<int, class-string<\Filament\Resources\Resource>>
     */
    protected function searchableResources(): array
    {
        try {
            $all = ($this->resourcesResolver)();
        } catch (Throwable) {
            return [];
        }

        $list = [];
        foreach ($all as $resource) {
            if (! is_string($resource) || ! is_subclass_of($resource, Resource::class)) {
                continue;
            }
            try {
                if ($resource::canGloballySearch()) {
                    $list[] = $resource;
                }
            } catch (Throwable) {
                // skip resources that throw during permission check
            }
        }

        usort($list, fn (string $a, string $b): int => ($a::getGlobalSearchSort() ?? 0) <=> ($b::getGlobalSearchSort() ?? 0));

        return $list;
    }

    /**
     * @param  class-string<\Filament\Resources\Resource>  $resource
     */
    protected function mapResult(GlobalSearchResult $gsr, string $resource, string $query): SpotlightResult
    {
        $url = $gsr->url;

        $titleString = $gsr->title instanceof Htmlable
            ? strip_tags($gsr->title->toHtml())
            : (string) $gsr->title;

        $detailsParts = [];
        foreach ($gsr->details as $detail) {
            if (is_scalar($detail)) {
                $detailsParts[] = (string) $detail;
            }
        }
        $subtitle = $detailsParts !== [] ? implode(' · ', $detailsParts) : null;

        $recordKey = $this->extractRecordKey($gsr, $url);
        $id = 'resources:'.sha1($resource.'|'.$titleString.'|'.$url);

        $payload = [
            'kind' => 'record',
            'resource' => $resource,
            'title' => $titleString,
        ];
        if ($recordKey !== null) {
            $payload['key'] = $recordKey;
        }
        if ($this->resourceHasActions($resource)) {
            $payload['has_actions'] = true;
        }

        return new Result(
            id: $id,
            title: MatchHighlighter::highlight($titleString, $query),
            sourceKey: $this->key(),
            handler: Handler::url($url),
            subtitle: $subtitle,
            icon: ResourceMetaResolver::icon($resource),
            payload: $payload,
        );
    }

    /**
     * Extract a record key for a search hit. Filament's `getGlobalSearchResults`
     * binds the originating record onto each result action, which is the only
     * authoritative source — URL shapes are customisable per resource (e.g.
     * `/users/{record}/edit/account`) and can't be parsed reliably.
     *
     * Falls back to URL parsing when the result has no actions to inspect.
     */
    protected function extractRecordKey(GlobalSearchResult $gsr, string $url): ?string
    {
        foreach ($gsr->actions as $action) {
            try {
                if (! $action->hasRecord()) {
                    continue;
                }
                $record = $action->getRecord();
                if (! $record instanceof Model) {
                    continue;
                }
                $key = $record->getRouteKey();
                if (is_string($key) || is_int($key)) {
                    return (string) $key;
                }
            } catch (Throwable) {
                // Try the next action; never break key resolution on one bad action.
                continue;
            }
        }

        return $this->extractRecordKeyFromUrl($url);
    }

    /**
     * Best-effort fallback when no action carries the record. Walks the URL
     * looking for a trailing `edit`/`view`/`create` marker; the segment
     * immediately before it is the record key (matches Filament's
     * `/resource/{key}/edit[/sub-page]` URL convention). Falls back to the
     * last path segment when no marker is present.
     */
    protected function extractRecordKeyFromUrl(string $url): ?string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }
        $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
        if ($segments === []) {
            return null;
        }

        foreach (['edit', 'view', 'create'] as $marker) {
            $index = array_search($marker, $segments, true);
            if ($index !== false && $index >= 1) {
                $candidate = $segments[$index - 1];

                return $candidate !== '' ? $candidate : null;
            }
        }

        $tail = end($segments);

        return is_string($tail) && $tail !== '' ? $tail : null;
    }

    /**
     * @param  class-string<\Filament\Resources\Resource>  $resource
     */
    protected function resourceShortcutResult(string $resource): SpotlightResult
    {
        $label = ResourceMetaResolver::label($resource);
        $url = ResourceMetaResolver::url($resource);

        return new Result(
            id: 'resources:shortcut:'.sha1($resource),
            title: htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            sourceKey: $this->key(),
            handler: Handler::url($url ?? '#'),
            subtitle: null,
            icon: ResourceMetaResolver::icon($resource) ?? $this->icon(),
            payload: [
                'kind' => 'shortcut',
                'resource' => $resource,
            ],
        );
    }
}
