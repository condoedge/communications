<?php

namespace Condoedge\Communications\Models;

use Condoedge\Communications\Triggers\ManualTrigger;
use Condoedge\Utils\Models\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Kompo\Auth\Contracts\Security\HasPermissionKey;

class CommunicationTemplateGroup extends Model implements HasPermissionKey
{
    use \Kompo\Auth\Models\Teams\BelongsToTeamTrait;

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

    /** A team's own reusable composed messages: the model has no team global scope, so this keeps one team out of another's. */
    public function scopeManualForTeam($query, $teamId, $trigger = ManualTrigger::class)
    {
        return $query->forTrigger($trigger)
            ->where('team_id', $teamId)
            ->where(fn ($q) => $q->whereNull('direct_usage')->orWhere('direct_usage', false));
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
    public function notify(array|Collection $communicables, $type = null, $params = []) 
    {
        $communications = $this->communicationTemplates()
            ->when($type, fn($q) => $q->where('type', $type))
            ->whereIn('type', $this->getValidCommTypesForTrigger($this->trigger))
            ->isValid()
            ->get();

        if ($communications->isEmpty()) {
            Log::warning('Communication group has no sendable channel', [
                'template_group_id' => $this->id,
                'trigger' => $this->trigger,
                'type' => $type,
            ]);

            return;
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
    }

    protected function getValidCommTypesForTrigger(string $trigger): array
    {
        return collect(CommunicationType::cases())
            ->reject(fn($t) => !$t->sendable())
            ->filter(fn($t) => !method_exists($trigger, 'acceptsChannel') || $trigger::acceptsChannel($t))
            ->map(fn($t) => $t->value)
            ->all();
    }

    public static function deleteOldVoids()
    {
        return self::voids()->whereDate('created_at', '<', now()->subDay())
            ->delete();
    }

    public static function createManualTemp(?int $teamId = null)
    {
        return ComposedMessage::createManualTemp($teamId);
    }

    public static function createForTrigger(string $trigger, ?int $teamId = null)
    {
        return TemplateMessage::createForTrigger($trigger, $teamId);
    }

    public function copyForTeam(int $teamId): self
    {
        return TemplateMessage::findOrFail($this->getKey())->copyForTeam($teamId);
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