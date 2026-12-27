# Upgrade Guide

## v1.0.0

`SpotlightSource`, `SpotlightResult`, `Result`, and `Handler` did not change. Custom sources work without edits.

- **Engine return type.** `SpotlightEngine::search()` and `empty()` return `Collection<string, ResultGroup>`, not `Collection<string, Collection<int, SpotlightResult>>`. Read the rows from `$group->results` and the number of hits from `$group->total`. Groups without a match are left out.
- **Engine arguments.** The second argument of `search()` is now `?string $activeGroup`, and `empty()` takes no argument. Set the row caps in `config/spotlight.php`.
- **One group per resource.** `FilamentResourceSource` returns one group per Filament resource, keyed `resources:<hash>`. Groups follow `Resource::getGlobalSearchSort()`, as in Filament's own global search.
- **Limits.** New `limits.per_group` (3) and `limits.expanded` (50). `limits.total` rises from 20 to 60. `limits.per_source` now applies only to the blank query. A published config needs the new keys only to change the defaults.
- **More hits asked from a source.** `search()` and `searchAsync()` receive `limits.expanded` as `$limit`, not `limits.per_source`, so that the palette can show totals.
- **Failures are visible.** A source that throws gives a group with `failed: true`, and the exception is reported at most once in 5 minutes per group.
- **Removed helper.** `ResourceMetaResolver::model()` is gone; nothing used it. Call `Resource::getModel()`.
- **Published views.** Views published with `spotlight-views` must be published again.

## v0.1.0

First public release. No upgrade steps required.

Future versions will document migration steps here. Each major release will list:

- Breaking changes to the `SpotlightSource` / `SpotlightResult` / `Handler` contracts
- New migrations and the order to run them
- Configuration keys renamed or removed
- Any required code changes in `AppPanelProvider`
