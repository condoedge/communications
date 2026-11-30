<?php

namespace Condoedge\Communications\Services\TemplateSeeding;

use Condoedge\Communications\Models\CommunicationTemplateGroup;
use Condoedge\Communications\Models\CommunicationType;
use Condoedge\Communications\Models\ComposedMessage;
use Condoedge\Communications\Models\TemplateMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TemplateSeedingService implements TemplateSeedingServiceContract
{
    public function getMissingTriggers(): Collection
    {
        return collect(CommunicationTemplateGroup::getTriggers())
            ->reject(fn ($trigger) => ComposedMessage::isSentBy($trigger) || $this->baselineExists($trigger))
            ->values();
    }

    public function seedAll(): Collection
    {
        return $this->getMissingTriggers()
            ->map(fn ($trigger) => $this->seedForTrigger($trigger))
            ->filter()
            ->values();
    }

    public function seedChannelIntoExistingGroups(CommunicationType $type): Collection
    {
        return TemplateMessage::whereIn('trigger', CommunicationTemplateGroup::getTriggers())
            ->whereDoesntHave('communicationTemplates', fn ($q) => $q->withTrashed()->where('type', $type->value))
            ->get()
            ->filter(fn (TemplateMessage $group) => DB::transaction(function () use ($group, $type) {
                if (!$group->seedChannelFromStub($type)) {
                    return false;
                }

                // A DATABASE template added later gets its trigger's default button, like a fresh seed.
                if ($type === CommunicationType::DATABASE) {
                    $this->applyDatabaseDefaults($group);
                }

                return true;
            }))
            ->values();
    }

    public function seedForTrigger(string $trigger): ?CommunicationTemplateGroup
    {
        // Only the default row counts: a team's own copy must not make the trigger look seeded.
        return DB::transaction(function () use ($trigger) {
            if ($this->baselineExists($trigger, lock: true)) {
                return null;
            }

            $group = TemplateMessage::createForTrigger($trigger);

            if ($group) {
                $this->applyDatabaseDefaults($group);
            }

            return $group;
        });
    }

    /** What a freshly seeded DATABASE template needs beyond its stub: the trigger's default button. */
    protected function applyDatabaseDefaults(CommunicationTemplateGroup $group): void
    {
        if (!$this->applyDefaultButtonHandler($group, $group->trigger)) {
            $this->applyDefaultButtonLabelAndAction($group, $group->trigger);
        }
    }

    /** A disabled default row still counts, so re-seeding never revives one an admin turned off. */
    protected function baselineExists(string $trigger, bool $lock = false): bool
    {
        return TemplateMessage::where('trigger', $trigger)
            ->whereNull('team_id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->exists();
    }

    /** A trigger that restricts its button handlers gets the first non-default one pre-selected. */
    protected function applyDefaultButtonHandler(CommunicationTemplateGroup $group, string $trigger): bool
    {
        if (!method_exists($trigger, 'validNotificationButtonHandlers')) {
            return false;
        }

        $allowed = $trigger::validNotificationButtonHandlers([]);
        if (!is_array($allowed) || empty($allowed)) {
            return false;
        }

        $defaultHandler = config(
            'kompo-auth.notifications.default_notification_button_handler',
            \Kompo\Auth\Models\Monitoring\DefaultNotificationButtonHandler::class
        );

        $picked = collect($allowed)->first(fn ($h) => $h !== $defaultHandler);

        if (!$picked) {
            return false;
        }

        $dbTemplate = $group->communicationTemplates()
            ->where('type', \Condoedge\Communications\Models\CommunicationType::DATABASE->value)
            ->first();

        if (!$dbTemplate) {
            return false;
        }

        \Condoedge\Communications\Models\NotificationTemplate::where('communication_id', $dbTemplate->id)
            ->update(['custom_button_handler' => $picked]);

        return true;
    }

    protected function applyDefaultButtonLabelAndAction(CommunicationTemplateGroup $group, string $trigger): bool
    {
        $labelAndAction = $this->getDefaultButtonLabelAndAction($trigger);
        if (empty($labelAndAction)) {
            return false;
        }

        $dbTemplate = $group->communicationTemplates()
            ->where('type', \Condoedge\Communications\Models\CommunicationType::DATABASE->value)
            ->first();

        if (!$dbTemplate) {
            return false;
        }

        \Condoedge\Communications\Models\NotificationTemplate::where('communication_id', $dbTemplate->id)
            ->update([
                'custom_button_text' => is_array($labelAndAction['label']) ? json_encode($labelAndAction['label']) : $labelAndAction['label'],
                'custom_button_href' => $labelAndAction['href'],
            ]);

        return true;
    }

    protected function getDefaultButtonLabelAndAction(string $trigger): array
    {
        if (!method_exists($trigger, 'defaultNotificationButtonLabelAndAction')) {
            return [];
        }

        $result = $trigger::defaultNotificationButtonLabelAndAction([]);
        if (!is_array($result) || !isset($result['label'], $result['href'])) {
            return [];
        }

        return $result;
    }
}
