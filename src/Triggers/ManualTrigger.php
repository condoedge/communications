<?php

namespace Condoedge\Communications\Triggers;

use Condoedge\Communications\Audiences\Audience;
use Condoedge\Communications\Audiences\AudienceContext;
use Condoedge\Communications\Audiences\Audiences;
use Condoedge\Communications\Audiences\ModelAudience;
use Condoedge\Communications\EventsHandling\Contracts\CommunicableEvent;
use Condoedge\Communications\EventsHandling\Contracts\DatabaseCommunicableEvent;
use Condoedge\Communications\Models\CommunicationCategory;

class ManualTrigger implements CommunicableEvent, DatabaseCommunicableEvent, ComposedMessageTrigger
{
    /** What a send queued by the previous release carries in place of the audience and the people picked. */
    protected $communicablesIds;
    protected $communicableModel;

    /** @param array|string $picked the ids of the people picked, or 'all' for everyone the audience returns */
    public function __construct(
        protected $communicationsIds,
        protected int|string $audienceKey,
        protected array|string $picked = 'all',
    ) {
    }

    public function __wakeup(): void
    {
        if (!isset($this->audienceKey)) {
            $this->audienceKey = $this->communicableModel;
            $this->picked = $this->communicablesIds;
        }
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

    /** Keyed by the model of the audience in $context['audience'], else generic. */
    public static function validVariablesIds($specificField = null, $context = []): ?array
    {
        if (isset($context['audience'])) {
            return config('kompo-communications.manual-trigger.valid-variables.' . static::audience($context['audience'])->recipientModel(), null);
        }

        return config('kompo-communications.manual-trigger.valid-variables.generic', null);
    }

    function getCommunicables(): array
    {
        $ids = $this->picked === 'all' ? null : (array) $this->picked;

        return static::audience($this->audienceKey)->recipients(new AudienceContext(filters: ['ids' => $ids]))->all();
    }

    /** A model class in place of a registered key is the argument of the previous release, wrapped as its audience. */
    public static function audience(int|string $key): Audience
    {
        $registered = array_key_exists($key, config('kompo-communications.audiences', []));

        return !$registered && is_string($key) && class_exists($key)
            ? new ModelAudience($key, $key, $key)
            : Audiences::for($key);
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