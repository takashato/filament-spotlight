<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Takashato\FilamentSpotlight\DTOs\ResultGroup;
use Takashato\FilamentSpotlight\Spotlight;
use Takashato\FilamentSpotlight\SpotlightEngine;
use Takashato\FilamentSpotlight\Tests\Fixtures\FakeAsyncSource;
use Takashato\FilamentSpotlight\Tests\Fixtures\FakeSource;

beforeEach(function (): void {
    app(Spotlight::class)->flush();
    config()->set('spotlight.limits.per_source', 5);
    config()->set('spotlight.limits.per_group', 3);
    config()->set('spotlight.limits.expanded', 50);
    config()->set('spotlight.limits.total', 60);
});

it('returns groups keyed by source priority order', function (): void {
    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeSource(key: 'low', priority: 10, items: [['id' => '1', 'title' => 'foo']]));
    $registry->registerSource(new FakeSource(key: 'high', priority: 100, items: [['id' => '2', 'title' => 'foo']]));

    $groups = app(SpotlightEngine::class)->search('foo');
    expect($groups->keys()->all())->toBe(['high', 'low']);
});

it('turns a plain source into one labelled group with collapsed rows and a full total', function (): void {
    config()->set('spotlight.limits.per_group', 2);

    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeSource(key: 'a', label: 'Commands', priority: 100, items: [
        ['id' => '1', 'title' => 'foo'],
        ['id' => '2', 'title' => 'foo'],
        ['id' => '3', 'title' => 'foo'],
        ['id' => '4', 'title' => 'foo'],
    ]));

    $group = app(SpotlightEngine::class)->search('foo')->get('a');

    expect($group)->toBeInstanceOf(ResultGroup::class)
        ->and($group->label)->toBe('Commands')
        ->and($group->results)->toHaveCount(2)
        ->and($group->total)->toBe(4);
});

it('shows rows only for the active group but keeps every total', function (): void {
    $items = array_map(fn (int $i): array => ['id' => (string) $i, 'title' => 'foo'], range(1, 5));
    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeSource(key: 'a', priority: 100, items: $items));
    $registry->registerSource(new FakeSource(key: 'b', priority: 50, items: $items));
    config()->set('spotlight.limits.total', 4);

    $shape = fn (string $active): array => app(SpotlightEngine::class)->search('foo', $active)
        ->map(fn (ResultGroup $g): array => [$g->results->count(), $g->total])
        ->all();

    expect($shape('b'))->toBe(['a' => [0, 5], 'b' => [5, 5]])
        // An unknown key falls back to every group, under the total cap.
        ->and($shape('unknown'))->toBe(['a' => [3, 5], 'b' => [1, 5]]);
});

it('honors global total limit by trimming low-priority groups', function (): void {
    config()->set('spotlight.limits.total', 3);

    $items = fn (string $prefix): array => [
        ['id' => $prefix.'1', 'title' => 'foo'],
        ['id' => $prefix.'2', 'title' => 'foo'],
        ['id' => $prefix.'3', 'title' => 'foo'],
    ];

    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeSource(key: 'high', priority: 100, items: $items('h')));
    $registry->registerSource(new FakeSource(key: 'low', priority: 10, items: $items('l')));

    $groups = app(SpotlightEngine::class)->search('foo');
    expect($groups->get('high')->results)->toHaveCount(3);
    expect($groups->get('low')->results)->toHaveCount(0);
});

it('dedupes by sourceKey + id across results', function (): void {
    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeSource(key: 'a', priority: 100, items: [
        ['id' => '1', 'title' => 'foo'],
        ['id' => '1', 'title' => 'foo'],
        ['id' => '2', 'title' => 'foo'],
    ]));

    $groups = app(SpotlightEngine::class)->search('foo');
    expect($groups->get('a')->results)->toHaveCount(2);
});

it('excludes disabled sources from results', function (): void {
    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeSource(key: 'on', priority: 100, items: [['id' => '1', 'title' => 'foo']]));
    $registry->registerSource(new FakeSource(key: 'off', priority: 200, enabled: false, items: [['id' => '2', 'title' => 'foo']]));

    $groups = app(SpotlightEngine::class)->search('foo');
    expect($groups->keys()->all())->toBe(['on']);
});

it('does not block other sources when one source throws', function (): void {
    Exceptions::fake();
    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeSource(key: 'broken', priority: 200, throws: new RuntimeException('upstream down')));
    $registry->registerSource(new FakeSource(key: 'ok', priority: 100, items: [['id' => '1', 'title' => 'foo']]));

    $groups = app(SpotlightEngine::class)->search('foo');
    expect($groups->get('broken')->failed)->toBeTrue();
    expect($groups->get('ok')->results)->toHaveCount(1);
    Exceptions::assertReportedCount(1);
});

it('resolves async source results via Guzzle promises', function (): void {
    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeAsyncSource(key: 'jira', priority: 200, items: [
        ['id' => 'SS-1', 'title' => 'foo bar'],
    ]));

    $groups = app(SpotlightEngine::class)->search('foo');
    expect($groups->get('jira')->results)->toHaveCount(1);
});

it('returns a failed group when async source rejects', function (): void {
    Exceptions::fake();
    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeAsyncSource(key: 'jira', rejects: true));

    $groups = app(SpotlightEngine::class)->search('foo');
    expect($groups->get('jira')->failed)->toBeTrue();
});

it('empty() composes empty-state results from each source', function (): void {
    $registry = app(Spotlight::class);
    $registry->registerSource(new FakeSource(key: 'a', priority: 100, items: [['id' => '1', 'title' => 'one']]));
    $registry->registerSource(new FakeSource(key: 'b', priority: 50, items: [['id' => '2', 'title' => 'two']]));

    $groups = app(SpotlightEngine::class)->empty();
    expect($groups->keys()->all())->toBe(['a', 'b']);
    expect($groups->get('a')->results)->toHaveCount(1);
    expect($groups->get('b')->results)->toHaveCount(1);
});

it('returns empty collection when registry has no sources', function (): void {
    $groups = app(SpotlightEngine::class)->search('foo');
    expect($groups)->toBeEmpty();
});
