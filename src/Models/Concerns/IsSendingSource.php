<?php

namespace Condoedge\Communications\Models\Concerns;

use Condoedge\Communications\Models\CommunicationSending;
use Condoedge\Communications\Models\CommunicationSendingStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A model the sendings name as their source (`source_type` / `source_id`): what went out about it, and whether a
 * trigger already did. Test sends are left out by CommunicationSending's own scope.
 */
trait IsSendingSource
{
    public function communicationSendings(): MorphMany
    {
        return $this->morphMany(CommunicationSending::class, 'source');
    }

    /**
     * Those $trigger has not gone out about yet: nothing sent or in progress, and a channel that failed without being
     * skipped since. A skip closes only its own channel, so a skipped SMS never blocks retrying a failed email; a skip
     * with no channel (the trigger had nothing to send, CommunicationSending::createSkipped()) closes nothing.
     */
    public function scopeNotSentFor(Builder $query, string $trigger): Builder
    {
        $skippedChannels = CommunicationSending::query()->select('channel')->where('trigger', $trigger)
            ->where('status', CommunicationSendingStatus::SKIPPED->value)->whereNotNull('channel')
            ->where('source_type', $query->getModel()->getMorphClass())
            ->whereColumn('source_id', $query->getModel()->getQualifiedKeyName());

        return $query
            ->whereDoesntHave('communicationSendings', fn ($sendings) => $sendings->where('trigger', $trigger)
                ->where(fn ($status) => $status->whereNull('status')->orWhereNotIn('status', [CommunicationSendingStatus::FAILED->value, CommunicationSendingStatus::SKIPPED->value])))
            ->where(fn ($open) => $open
                ->whereDoesntHave('communicationSendings', fn ($sendings) => $sendings->where('trigger', $trigger)
                    ->where('status', CommunicationSendingStatus::SKIPPED->value)->whereNotNull('channel'))
                ->orWhereHas('communicationSendings', fn ($failed) => $failed->where('trigger', $trigger)
                    ->where('status', CommunicationSendingStatus::FAILED->value)->whereNotIn('channel', $skippedChannels)));
    }
}
