<?php

namespace Condoedge\Communications\Services\Suppression;

use Condoedge\Communications\Models\CommunicationCategory;

/** What one send is: its channel and the trigger behind it. Shared by every rule of that send. */
final class SuppressionContext
{
    public readonly CommunicationCategory $category;

    /**
     * @param class-string $channel channel contract FQCN (e.g. EmailCommunicable::class)
     * @param string|null $trigger trigger FQCN as stored on the template group
     * @param object|null $triggerInstance the event being sent, which may declare the category of this send
     */
    public function __construct(
        public readonly string $channel,
        public readonly ?string $trigger = null,
        ?object $triggerInstance = null,
    ) {
        $this->category = CommunicationCategory::forEvent($triggerInstance ?? $trigger);
    }

    public function canBeTakenOff(): bool
    {
        return CommunicationCategory::canBeTakenOff($this->trigger, $this->category);
    }
}
