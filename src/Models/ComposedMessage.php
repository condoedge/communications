<?php

namespace Condoedge\Communications\Models;

use Condoedge\Communications\Triggers\ComposedMessageTrigger;
use Condoedge\Communications\Triggers\ManualTrigger;

/** A message a person wrote: many per team, one-off (`direct_usage`) or reusable. */
class ComposedMessage extends CommunicationTemplateGroup
{
    protected $table = 'communication_template_groups';

    protected static function booted(): void
    {
        static::addGlobalScope('composed', fn ($query) => $query->whereIn('trigger', static::triggers()));
    }

    /** The configured triggers that send composed messages. */
    public static function triggers(): array
    {
        return collect(static::getTriggers())->filter(fn ($trigger) => static::isSentBy($trigger))->values()->all();
    }

    public static function isSentBy(string|object $trigger): bool
    {
        return is_a($trigger, ComposedMessageTrigger::class, true);
    }

    /** A team's own reusable composed messages: the model has no team global scope, so this keeps one team out of another's. */
    public function scopeManualForTeam($query, $teamId, $trigger = ManualTrigger::class)
    {
        return $query->forTrigger($trigger)
            ->where('team_id', $teamId)
            ->where(fn ($q) => $q->whereNull('direct_usage')->orWhere('direct_usage', false));
    }

    /** A one-off message, hidden from the lists and sent once from where it was written. */
    public static function createManualTemp(?int $teamId = null)
    {
        $trigger = ManualTrigger::class;

        $communicationTemplateGroup = new static;
        $communicationTemplateGroup->trigger = $trigger;
        $communicationTemplateGroup->title = $trigger::getName();
        $communicationTemplateGroup->direct_usage = true;
        // Without a team the send records no recipient team pivot, which hides it from every log and
        // stat, and leaves the database channel with no team to write a notification against.
        $communicationTemplateGroup->team_id = $teamId ?: currentTeamId();
        $communicationTemplateGroup->save();

        return $communicationTemplateGroup;
    }
}
