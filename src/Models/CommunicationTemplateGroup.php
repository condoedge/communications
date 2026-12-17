<?php

namespace Condoedge\Communications\Models;

use Condoedge\Utils\Models\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Kompo\Auth\Contracts\Security\HasPermissionKey;

class CommunicationTemplateGroup extends Model implements HasPermissionKey
{
    use \Kompo\Auth\Models\Teams\BelongsToTeamTrait;

    /** The skip reason of a send whose group has no channel it can go out on (drafts only, channels off). */
    public const SKIP_NO_SENDABLE_CHANNEL = 'no-sendable-channel';

    /** Both kinds of messages share the permission of the base. */
    public function getPermissionKey(): string
    {
        return 'CommunicationTemplateGroup';
    }

    // RELATIONSHIPS
    public function communicationTemplates()
    {
        return $this->hasMany(CommunicationTemplate::class, 'template_group_id');
    }

    // CALCULATED FIELDS
    public static function getTriggers()
    {
        return config('kompo-communications.triggers');
    }

    public function findCommunicationTemplate($type)
    {
        return $this->communicationTemplates()->where('type', $type)->first();
    }

    public static function triggerName(?string $trigger): string
    {
        if ($trigger && class_exists($trigger) && method_exists($trigger, 'getName')) {
            try {
                return $trigger::getName() ?: '—';
            } catch (\Throwable $e) {
                return '—';
            }
        }

        return '—';
    }

    // SCOPES
    public function scopeForTrigger($query, $trigger)
    {
        return $query->where('trigger', $trigger);
    }

    public function scopeHasValid($query)
    {
        return $query->whereHas('communicationTemplates', fn($q) => $q->isValid());
    }

    public function scopeVoids($query)
    {
        return $query->doesntHave('communicationTemplates');
    }
    
    // ACTIONS
    /** Whether at least one channel reached someone (SENT or PARTIAL); false when the send went to nobody. */
    public function notify(array|Collection $communicables, $type = null, $params = []): bool
    {
        $communications = $this->sendableTemplates($type);

        if ($communications->isEmpty()) {
            Log::warning('Communication group has no sendable channel', [
                'template_group_id' => $this->id,
                'trigger' => $this->trigger,
                'type' => $type,
            ]);

            return false;
        }

        // A channel that throws here sent nothing; the others still go out.
        $delivered = 0;
        $lastError = null;

        foreach ($communications as $communication) {
            try {
                $sending = $communication->notify($communicables, $params);

                // The handler swallows per-recipient failures, so only the recorded status says whether it reached someone.
                if ($sending && in_array($sending->status, [CommunicationSendingStatus::SENT, CommunicationSendingStatus::PARTIAL], true)) {
                    $delivered++;
                }
            } catch (\Throwable $e) {
                $lastError = $e;

                Log::error('Communication channel failed before sending', [
                    'communication_id' => $communication->id,
                    'channel' => $communication->type?->value,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Rethrow for a queue retry only when no channel delivered: a retry would otherwise send twice.
        if ($lastError && $delivered === 0) {
            throw $lastError;
        }

        return $delivered > 0;
    }

    /** The templates that would go out: not drafts, on a channel the trigger is sent on. */
    public function sendableTemplates($type = null): Collection
    {
        return $this->communicationTemplates()
            ->when($type, fn($q) => $q->where('type', $type))
            ->whereIn('type', static::getValidCommTypesForTrigger($this->trigger))
            ->isValid()
            ->get();
    }

    /** @return int[] the channels $trigger is sent on: switched on, configured, and accepted by the trigger when it says. */
    public static function getValidCommTypesForTrigger(string $trigger): array
    {
        return collect(CommunicationType::cases())
            ->reject(fn($t) => !$t->sendable())
            ->filter(fn($t) => $t->acceptedBy($trigger))
            ->map(fn($t) => $t->value)
            ->values()
            ->all();
    }

    public static function deleteOldVoids()
    {
        return self::voids()->whereDate('created_at', '<', now()->subDay())
            ->delete();
    }

    /**
     * Copies this group's templates to another group, each with its notification sidecar.
     *
     * @param int[] $exceptTypes channel values left out
     */
    public function copyTemplatesTo(self $group, array $exceptTypes = []): void
    {
        foreach ($this->communicationTemplates as $template) {
            if (in_array($template->type?->value, $exceptTypes, true)) {
                continue;
            }

            $templateClone = $template->replicate();
            $templateClone->template_group_id = $group->id;
            $templateClone->save();

            NotificationTemplate::where('communication_id', $template->id)->get()
                ->each(function ($notificationTemplate) use ($templateClone) {
                    $notificationClone = $notificationTemplate->replicate();
                    $notificationClone->communication_id = $templateClone->id;
                    $notificationClone->save();
                });
        }
    }

    public function deletable()
    {
        // System baseline (team_id NULL) is never deletable by a team admin.
        return $this->team_id && $this->team_id == currentTeamId();
    }

    public function delete()
    {
        $this->communicationTemplates->each->delete();

        return parent::delete();
    }

    // ELEMENTS
    /** One pill per channel, in its colour, or red with a hint while that channel is a draft. */
    public function channelPills()
    {
        $templates = $this->communicationTemplates;

        if ($templates->isEmpty()) {
            return _Html('—')->class('text-gray-400');
        }

        return _Flex(
            $templates->map(fn ($template) => _Pill($template->type->labelKey())
                ->class('text-xs font-medium')
                ->class($template->is_draft ? 'bg-red-100 text-red-700' : $template->type->color())
                ->when($template->is_draft, fn ($pill) => $pill->balloon('communications.complete-all-info'))),
        )->class('gap-1 flex-wrap');
    }
}