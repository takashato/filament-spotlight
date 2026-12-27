<?php

declare(strict_types=1);

namespace Takashato\FilamentSpotlight\DTOs;

use Illuminate\Support\Collection;
use Takashato\FilamentSpotlight\Contracts\SpotlightResult;

/**
 * One labelled block of results in the palette, with the number of hits behind it.
 */
final readonly class ResultGroup
{
    /**
     * @param  Collection<int, SpotlightResult>  $results  Rows to show; may be fewer than `$total`.
     * @param  bool  $totalIsCapped  The search stopped at a limit, so more hits may exist.
     * @param  bool  $failed  The search threw, so an empty group does not mean "no match".
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $icon,
        public Collection $results,
        public int $total,
        public bool $totalIsCapped = false,
        public bool $failed = false,
    ) {}

    public static function failed(string $key, string $label, ?string $icon): self
    {
        return new self($key, $label, $icon, collect(), 0, failed: true);
    }

    /**
     * Number of hits as shown to the user, for example "12" or "50+".
     */
    public function totalLabel(): string
    {
        return $this->total.($this->totalIsCapped ? '+' : '');
    }

    /**
     * @param  Collection<int, SpotlightResult>  $results
     */
    public function withResults(Collection $results, ?int $total = null): self
    {
        return new self(
            $this->key,
            $this->label,
            $this->icon,
            $results,
            $total ?? $this->total,
            $this->totalIsCapped,
            $this->failed,
        );
    }
}
