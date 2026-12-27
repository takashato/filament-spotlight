<?php

declare(strict_types=1);

namespace Takashato\FilamentSpotlight\Support;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Reports a failing search group without flooding the log: search runs on every
 * keystroke, so one outage would otherwise be reported hundreds of times.
 */
final class SearchFailureReporter
{
    private const int THROTTLE_SECONDS = 300;

    public static function report(string $groupKey, Throwable $exception): void
    {
        try {
            $shouldReport = Cache::add('spotlight:search-failure:'.$groupKey, true, self::THROTTLE_SECONDS);
        } catch (Throwable) {
            // A broken cache store must not hide the search failure.
            $shouldReport = true;
        }

        if ($shouldReport) {
            report($exception);
        }
    }
}
