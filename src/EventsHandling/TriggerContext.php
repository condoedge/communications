<?php

namespace Condoedge\Communications\EventsHandling;

use Condoedge\Communications\EventsHandling\Contracts\CommunicableEvent;
use Condoedge\Communications\Facades\ContextEnhancer;
use Condoedge\Communications\Models\CommunicationTemplateGroup;

/** The params a group's templates are rendered with for an event: the event's own, then where it was raised. */
class TriggerContext
{
    public static function for(CommunicableEvent $event, CommunicationTemplateGroup $group, array $extra = []): array
    {
        $teams = array_values(array_filter([$group->team_id]));

        return ContextEnhancer::setContext(array_merge($event->getParams(), [
            'trigger' => $event::class,
            'trigger_instance' => $event,
            'team_id' => $group->team_id,
            'communication_teams' => $teams,
            'teams_ids' => $teams,
        ], $extra))->getEnhancedContext();
    }
}
