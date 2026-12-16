<?php

namespace Condoedge\Communications\Triggers;

use Condoedge\Communications\Audiences\AudienceContext;
use Condoedge\Communications\Audiences\Audiences;
use Condoedge\Communications\EventsHandling\Contracts\AcceptsChannels;
use Condoedge\Communications\EventsHandling\Contracts\CommunicableEvent;
use Condoedge\Communications\EventsHandling\Contracts\DatabaseCommunicableEvent;
use Condoedge\Communications\Models\CommunicationCategory;
use Condoedge\Communications\Models\CommunicationType;

class ManualTrigger implements CommunicableEvent, DatabaseCommunicableEvent, ComposedMessageTrigger, AcceptsChannels
{
    /** @param array|string $picked the ids of the people picked, or 'all' for everyone the audience returns */
    public function __construct(
        protected $communicationsIds,
        protected int|string $audienceKey,
        protected array|string $picked = 'all',
    ) {
    }

    public function getSpecificCommunicationsIds(): array
    {
        return $this->communicationsIds;
    }

    public static function getName(): string
    {
        return __('communications.manual-trigger');
    }

    /**
     * An admin-composed send to a chosen audience — the shape unsubscribe exists for, and the one
     * most likely to be a blast. The cost is real and deliberate: an admin cannot reach an
     * unsubscribed member this way, and must use a direct channel instead.
     */
    public static function communicationCategory(): CommunicationCategory
    {
        return CommunicationCategory::MARKETING;
    }

    /** The host's `manual-trigger.channels` (CommunicationType cases); every channel when it lists none. */
    public static function acceptsChannel(CommunicationType $channel): bool
    {
        $channels = config('kompo-communications.manual-trigger.channels');

        return $channels === null || in_array($channel, $channels, true);
    }

    /** Keyed by the model of the audience in $context['audience'], else generic. */
    public static function validVariablesIds($specificField = null, $context = []): ?array
    {
        if (isset($context['audience'])) {
            return config('kompo-communications.manual-trigger.valid-variables.' . Audiences::for($context['audience'])->recipientModel(), null);
        }

        return config('kompo-communications.manual-trigger.valid-variables.generic', null);
    }

    function getCommunicables(): array
    {
        $ids = $this->picked === 'all' ? null : (array) $this->picked;

        return Audiences::for($this->audienceKey)->recipients(new AudienceContext(filters: ['ids' => $ids]))->all();
    }

    function getParams(): array
    {
        return [];
    }

    static function manuallyForm($communicationGroupId = null, $teamId = null)
    {
        return new GenericManualTriggerForm([
            'communication_id' => $communicationGroupId,
            'team_id' => $teamId,
        ]);
    }

    public static function getValidRoutes(): array
    {
        return collect(config('kompo-communications.manual-trigger.valid-routes', []))->map(function ($route) {
            return route($route);
        })->all();
    }
}