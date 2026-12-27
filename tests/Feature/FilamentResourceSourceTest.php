<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Exceptions;
use Takashato\FilamentSpotlight\DTOs\ResultGroup;
use Takashato\FilamentSpotlight\Sources\FilamentResourceSource;
use Takashato\FilamentSpotlight\Tests\Fixtures\FakeFilamentResource;

beforeEach(function (): void {
    FakeFilamentResource::reset();
    FakeFilamentResource::$rows = [
        ['title' => 'Shipment SHP-001', 'url' => '/shipments/1', 'details' => ['Order #123']],
        ['title' => 'Shipment SHP-002', 'url' => '/shipments/2'],
    ];
});

it('returns mapped results from a searchable resource', function (): void {
    $source = new FilamentResourceSource(
        resourcesResolver: fn (): array => [FakeFilamentResource::class],
    );

    $results = $source->search('shipment', 5);

    expect($results)->toHaveCount(2);

    $first = $results->first();
    expect($first->title())->toContain('<mark>Shipment</mark>');
    expect($first->sourceKey())->toBe('resources');
    expect($first->handler())->toMatchArray(['type' => 'url', 'url' => '/shipments/1']);
    expect($first->subtitle())->toBe('Order #123');
    expect($first->badge())->toBeNull();
});

it('returns empty when query is blank', function (): void {
    $source = new FilamentResourceSource(
        resourcesResolver: fn (): array => [FakeFilamentResource::class],
    );

    $results = $source->search('   ', 5);

    // Empty state shows resource shortcut(s)
    expect($results->first()->id())->toStartWith('resources:shortcut:');
});

it('skips resources without searchable permission', function (): void {
    FakeFilamentResource::$canSearch = false;

    $source = new FilamentResourceSource(
        resourcesResolver: fn (): array => [FakeFilamentResource::class],
    );

    $results = $source->search('shipment', 5);
    expect($results)->toHaveCount(0);
});

it('returns top resources with navigation labels in empty state', function (): void {
    $source = new FilamentResourceSource(
        resourcesResolver: fn (): array => [FakeFilamentResource::class],
    );

    $results = $source->empty(5);

    expect($results)->toHaveCount(1);
    expect($results->first()->title())->toBe('Fake');
    expect($results->first()->id())->toStartWith('resources:shortcut:');
});

it('honors per-resource sub-limit when many resources are searchable', function (): void {
    FakeFilamentResource::$rows = array_map(
        fn (int $i): array => ['title' => "Shipment SHP-$i", 'url' => "/shipments/$i"],
        range(1, 10),
    );

    $source = new FilamentResourceSource(
        resourcesResolver: fn (): array => [FakeFilamentResource::class],
    );

    $results = $source->search('shipment', 4);

    // sub_limit = floor(4 / 1) = 4 — capped per-resource
    expect($results->count())->toBeLessThanOrEqual(4);
});

it('extracts record key from custom edit-page urls like /users/{key}/edit/account', function (): void {
    FakeFilamentResource::$rows = [
        ['title' => 'Alice', 'url' => '/users/42/edit/account'],
    ];

    $source = new FilamentResourceSource(
        resourcesResolver: fn (): array => [FakeFilamentResource::class],
    );

    $payload = $source->search('alice', 5)->first()->payload();
    expect($payload['key'] ?? null)->toBe('42');
});

it('prefers record key from action-bound record over url parsing', function (): void {
    // URL contains nested page slug; the only reliable source is the action's record.
    FakeFilamentResource::$rows = [
        ['title' => 'Alice', 'url' => '/users/99/edit/profile'],
    ];
    FakeFilamentResource::$actionsResolver = fn (Model $r): array => [
        Action::make('impersonate')->record(
            tap(new class extends Model
            {
                protected $table = 'fake_users';

                public $timestamps = false;

                public function getRouteKey(): mixed
                {
                    return $this->getAttribute('id');
                }
            }, fn ($m) => $m->forceFill(['id' => 99]))
        ),
    ];

    $source = new FilamentResourceSource(
        resourcesResolver: fn (): array => [FakeFilamentResource::class],
    );

    $payload = $source->search('alice', 5)->first()->payload();
    expect($payload['key'] ?? null)->toBe('99');
});

/**
 * Declare a searchable resource with its own label, sort, rows, and failure.
 *
 * @param  array<int, array{title: string, url: string}>  $rows
 * @return class-string<FakeFilamentResource>
 */
function searchableResource(string $label, ?int $sort = null, array $rows = [], bool $canSearch = true, ?Throwable $throws = null): string
{
    static $sequence = 0;
    $class = 'GroupedFakeResource'.(++$sequence);

    // Late static binding needs one real class per resource.
    eval("class {$class} extends \\Takashato\\FilamentSpotlight\\Tests\\Fixtures\\FakeFilamentResource {
        public static bool \$canSearch = true;
        public static array \$rows = [];
        public static ?string \$navigationLabel = null;
        public static ?\\Throwable \$searchThrows = null;
        protected static ?int \$globalSearchSort = null;
    }");

    $class::$canSearch = $canSearch;
    $class::$rows = $rows;
    $class::$navigationLabel = $label;
    $class::$searchThrows = $throws;
    $class::globalSearchSort($sort);

    return $class;
}

/**
 * @return array<int, array{title: string, url: string}>
 */
function matchingRows(int $count, string $prefix = 'match'): array
{
    return array_map(
        fn (int $i): array => ['title' => "{$prefix} {$i}", 'url' => "/{$prefix}/{$i}/edit"],
        range(1, $count),
    );
}

it('gives every matching resource a group ordered by global search sort', function (): void {
    $resources = [
        searchableResource('Unsorted A', null, matchingRows(1)),
        searchableResource('Late', 5, matchingRows(1)),
        searchableResource('Unsorted B', null, matchingRows(1)),
        searchableResource('Second', -40, matchingRows(1)),
        searchableResource('First', -50, matchingRows(1)),
        searchableResource('Third', -10, matchingRows(1)),
        searchableResource('No match', -99),
    ];
    $source = new FilamentResourceSource(fn (): array => $resources);

    $groups = $source->searchGroups('match', 3, null, 50);

    expect($groups->pluck('label')->all())
        ->toBe(['First', 'Second', 'Third', 'Unsorted A', 'Unsorted B', 'Late']);
});

it('limits collapsed rows but keeps the full total, and expands the active group', function (): void {
    $resource = searchableResource('Shipment', rows: matchingRows(5));
    $source = new FilamentResourceSource(fn (): array => [$resource]);

    $collapsed = $source->searchGroups('match', 3, null, 50)->first();
    $expanded = $source->searchGroups('match', 3, $collapsed->key, 50)->first();

    expect($collapsed->results)->toHaveCount(3)
        ->and($collapsed->total)->toBe(5)
        ->and($collapsed->totalIsCapped)->toBeFalse()
        ->and($expanded->results)->toHaveCount(5);
});

it('marks the total as capped when the resource stops at its own limit', function (): void {
    $resource = searchableResource('Shipment', rows: matchingRows(50));
    $source = new FilamentResourceSource(fn (): array => [$resource]);

    $group = $source->searchGroups('match', 3, null, 50)->first();

    expect($group->total)->toBe(50)->and($group->totalIsCapped)->toBeTrue();
});

it('returns a failed group for a throwing resource, keeps the others, and reports it once', function (): void {
    Exceptions::fake();
    $resources = [
        searchableResource('Broken', throws: new RuntimeException('search is down')),
        searchableResource('Working', rows: matchingRows(1)),
    ];
    $source = new FilamentResourceSource(fn (): array => $resources);

    $source->searchGroups('match', 3, null, 50);
    $groups = $source->searchGroups('match', 3, null, 50);

    expect($groups->map(fn (ResultGroup $g): array => [$g->label, $g->failed, $g->results->count()])->all())
        ->toBe([['Broken', true, 0], ['Working', false, 1]]);
    Exceptions::assertReportedCount(1);
});

it('never returns a group for a resource the user cannot search, even when it is requested', function (): void {
    $resource = searchableResource('Secret', rows: matchingRows(5));
    $source = new FilamentResourceSource(fn (): array => [$resource]);
    $key = $source->searchGroups('match', 3, null, 50)->first()->key;

    $resource::$canSearch = false;

    expect($source->searchGroups('match', 3, $key, 50))->toBeEmpty();
});
