<?php

namespace Condoedge\Communications\Services\Preview;

use Condoedge\Communications\EventsHandling\Contracts\CommunicableEvent;
use Condoedge\Communications\EventsHandling\Contracts\TeamScopedCommunicableEvent;
use Condoedge\Communications\EventsHandling\TriggerContext;
use Condoedge\Communications\Models\CommunicationTemplateGroup;
use Condoedge\Communications\Models\ComposedMessage;
use Condoedge\Communications\Models\CommunicationType;
use Condoedge\Communications\Services\TemplateResolution\EffectiveTemplateResolverContract;

/**
 * Builds a recipient's message the way the listener would send it, without sending or recording it:
 * the group the event names, else the one resolved for its team (the first one, for a broadcast),
 * rendered by the channel's handler with the same params.
 */
class CommunicationPreviewService implements CommunicationPreviewServiceContract
{
    public function __construct(
        protected EffectiveTemplateResolverContract $resolver,
    ) {
    }

    public function previewOf(CommunicableEvent $event, CommunicationType $channel = CommunicationType::EMAIL, $communicable = null): ?CommunicationPreview
    {
        $communicable ??= collect($event->getCommunicables())->first();

        [$group, $teamParams] = $this->groupOf($event);

        $template = $group?->findCommunicationTemplate($channel);

        if (!$communicable || !$template) {
            return null;
        }

        $handler = $channel->handler($template);
        $interface = $handler->communicableInterface();

        if (!$communicable instanceof $interface) {
            return null;
        }

        $params = TriggerContext::for($event, $group, $teamParams);

        return $this->render(fn () => $handler->preview($communicable, $params));
    }

    /** Where a host adds what its layouts need around building a message. */
    protected function render(callable $build): ?CommunicationPreview
    {
        return $build();
    }

    /**
     * The group the listener would send for the event, and the team params it stamps when the
     * sending team is the event's rather than the group's own.
     *
     * @return array{0: ?CommunicationTemplateGroup, 1: array}
     */
    protected function groupOf(CommunicableEvent $event): array
    {
        if (ComposedMessage::isSentBy($event)) {
            $group = ComposedMessage::forTrigger($event::class)->hasValid()
                ->whereIn('id', $event->getSpecificCommunicationsIds())
                ->first();

            return [$group, []];
        }

        $teams = $event instanceof TeamScopedCommunicableEvent
            ? collect($event->getCommunicationTeams())->map(fn ($id) => (int) $id)->filter()->unique()->values()->all()
            : [];

        $resolution = $this->resolver->resolve($event::class, $teams[0] ?? 0);

        return [
            $resolution->isSendable() ? $resolution->group : null,
            ['team_id' => $teams[0] ?? null, 'communication_teams' => $teams, 'teams_ids' => $teams],
        ];
    }
}
