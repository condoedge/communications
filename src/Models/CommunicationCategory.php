<?php

namespace Condoedge\Communications\Models;

use Condoedge\Communications\EventsHandling\Contracts\DeclaresItsCategory;

/**
 * What kind of mail a trigger produces, which decides whether an unsubscribe silences it.
 * Anything that declares no category resolves to TRANSACTIONAL, so forgetting to classify a
 * trigger can never swallow an invoice or an activation link.
 */
enum CommunicationCategory: string
{
    use \Condoedge\Utils\Models\Traits\EnumKompo;

    /** Sent because the recipient did something. Never suppressed. */
    case TRANSACTIONAL = 'transactional';

    /** Operational reminders and prompts. Suppressible. */
    case NOTIFICATION = 'notification';

    /** Campaigns, announcements, manual blasts. Suppressible. */
    case MARKETING = 'marketing';

    public function label()
    {
        return match ($this) {
            self::TRANSACTIONAL => __('communications.category-transactional'),
            self::NOTIFICATION => __('communications.category-notification'),
            self::MARKETING => __('communications.category-marketing'),
        };
    }

    /** The host picks which categories an unsubscribe reaches; TRANSACTIONAL never is, whatever the config says. */
    public function isSuppressible(): bool
    {
        $categories = config('kompo-communications.unsubscribe.categories', [self::NOTIFICATION->value, self::MARKETING->value]);

        return $this !== self::TRANSACTIONAL && in_array($this->value, $categories, true);
    }

    /**
     * Whether a recipient may turn this trigger's email off. A trigger overrides the default
     * (anything but TRANSACTIONAL) by declaring a static canBeTakenOff(). $category is the send's own, when known.
     */
    public static function canBeTakenOff(?string $trigger, ?self $category = null): bool
    {
        if ($trigger && method_exists($trigger, 'canBeTakenOff')) {
            return (bool) $trigger::canBeTakenOff();
        }

        return ($category ?? self::forTrigger($trigger)) !== self::TRANSACTIONAL;
    }

    /** The category of one send: the trigger instance's own when it declares one, else its class's. */
    public static function forEvent(object|string|null $trigger): self
    {
        return $trigger instanceof DeclaresItsCategory
            ? $trigger->category()
            : static::forTrigger(is_object($trigger) ? $trigger::class : $trigger);
    }

    /**
     * Probed with method_exists rather than an interface, matching how
     * CommunicationTemplateGroup::getValidCommTypesForTrigger() already probes `acceptsChannel`.
     *
     * @param string|null $trigger trigger FQCN as stored on the template group
     */
    public static function forTrigger(?string $trigger): self
    {
        if (!$trigger || !method_exists($trigger, 'communicationCategory')) {
            return self::TRANSACTIONAL;
        }

        $category = $trigger::communicationCategory();

        return $category instanceof self ? $category : self::TRANSACTIONAL;
    }
}
