<?php

namespace Condoedge\Communications\Scheduling;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** A mode that goes out once, at a moment counted from one date, at the hour timeOf() gives. */
abstract class DatedSendMode implements SendMode
{
    abstract protected function anchor(Model $communication): ?CarbonInterface;

    abstract protected function moment(Model $communication): SendMoment;

    /** The hour it goes out, as HH:MM. */
    abstract protected function timeOf(Model $communication): string;

    public function canBeSentByHand(): bool
    {
        return true;
    }

    public function asks(): array
    {
        return ['time_to_send'];
    }

    public function defaultTime(): string
    {
        return '09:00';
    }

    public function schedule(Model $communication): Collection
    {
        $anchor = $this->anchor($communication);

        return $anchor ? collect([new ScheduledSend($this->moment($communication)->from($anchor))]) : collect();
    }
}
