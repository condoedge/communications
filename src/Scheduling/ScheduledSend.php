<?php

namespace Condoedge\Communications\Scheduling;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

final class ScheduledSend
{
    /** @param Model|null $anchor the record the moment was counted from, when a mode counts from several */
    public function __construct(
        public readonly CarbonImmutable $at,
        public readonly ?Model $anchor = null,
    ) {
    }

    /** One planned send per slot: 0 when the mode counts from a single date. */
    public function slot(): int|string
    {
        return $this->anchor?->getKey() ?? 0;
    }
}
