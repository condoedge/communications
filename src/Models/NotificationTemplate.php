<?php

namespace Condoedge\Communications\Models;

use Condoedge\Communications\Facades\ContentReplacer;
use Condoedge\Communications\Facades\ContextEnhancer;
use Condoedge\Communications\Services\CommunicationHandlers\AbstractCommunicationHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

use Kompo\Auth\Facades\NotificationModel;
use Kompo\Auth\Models\Monitoring\NotificationTypeEnum;

class NotificationTemplate extends Model
{
    use \Kompo\Database\HasTranslations;

    use \Illuminate\Database\Eloquent\SoftDeletes;

    public function communication()
    {
        return $this->belongsTo(CommunicationTemplate::class)->withTrashed();
    }

    protected $translatable = [
        'custom_button_text',
    ];

    /**
     * Cols: custom_button_text, custom_button_href, has_reminder_button, custom_button_handler, variant, is_dismissible
     * Custom button handler is for custom actions like opening a modal, it should be a string linked to an static handler method.
     * Variant is a key of `kompo-communications.notices.variants`, drawn by the host's card.
     */

    public function scopeForCommunication($query, $communicationId)
    {
        return $query->where('communication_id', $communicationId);
    }

    /** Every template a group has had, removed channels included: the rows they wrote stay the group's. */
    public function scopeForCommunicationGroup($query, $groupId)
    {
        return $query->withTrashed()->whereIn(
            'communication_id',
            CommunicationTemplate::withTrashed()->where('template_group_id', $groupId)->select('id'),
        );
    }

    /**
     * A notification row is written per (recipient, targeted team) pair, so a recipient belonging to
     * none of the targeted teams gets nothing. The keys of the recipients actually written are
     * returned so the caller can tell delivery apart from a silent no-op.
     *
     * @param \Condoedge\Communications\Services\CommunicationHandlers\Contracts\DatabaseCommunicable[] $communicables
     * @param mixed $params
     * @return int[] keys of $communicables that got at least one notification
     */
    public function sendNotification(array $communicables, $params = []): array
    {
        $notifications = [];
        $delivered = [];

        $userIdsNotificated = [];

        if (empty($params['teams_ids'])) {
            Log::warning('Database notification has no target team; nothing will be written', [
                'notification_template_id' => $this->id,
                'trigger' => $params['trigger'] ?? null,
            ]);

            return [];
        }

        // We have a tool now when we list notifications that we show for all the user teams so i set a new config to avoid duplicating for the same user if he has multiple teams.
        $justOnePerUser = config('kompo-communications.database_notification_just_one_per_user', true);

        foreach ($communicables as $position => $communicable) {
            // $params stays by value: enhancing it back into a shared variable would carry the first
            // recipient's derived context into every later one, and explicit context outranks
            // derived values, so the stale data would win.
            AbstractCommunicationHandler::withRecipientLocale($communicable, function () use ($communicable, $params, $position, &$notifications, &$delivered, &$userIdsNotificated, $justOnePerUser) {
                // notifications.user_id is NOT NULL with an FK, and a recipient can legitimately
                // have no user account. One such row would fail the whole bulk insert and take
                // every valid recipient's notification down with it.
                if (!$communicable->getUserId()) {
                    return;
                }

                foreach ($params['teams_ids'] ?? [] as $teamId) {
                    if (!$teamId || !$communicable->hasTeam($teamId) || ($justOnePerUser && isset($userIdsNotificated[$communicable->getUserId()]))) {
                        continue;
                    }

                    // setContext() replaces the whole context, so it has to come first — the other
                    // order throws the communicable away and the recipient enhancer never runs.
                    $recipientParams = ContextEnhancer::setContext($params)->setCommunicable($communicable)->getEnhancedContext();

                    ContentReplacer::injectContext($recipientParams);

                    $notifications[] = [
                        'notifier_id' => auth()->id(),
                        'type' => NotificationTypeEnum::CUSTOM,
                        'trigger' => $recipientParams['trigger'] ?? null,
                        'user_id' => $communicable->getUserId(),
                        'team_id' => $teamId,
                        'notification_template_id' => $this->id,
                        // TODO We need to see if this is needed in this new version
                        'about_id' => $recipientParams['about_id'] ?? null,
                        'about_type' => $recipientParams['about_type'] ?? null,
                        'custom_message' => ContentReplacer::setText($this->communication->content)->replace(CommunicationType::DATABASE),
                        'custom_button_text' => ContentReplacer::setText($this->custom_button_text)->replace(CommunicationType::DATABASE),
                        'custom_button_href' => ContentReplacer::setText($this->custom_button_href)->replace(CommunicationType::DATABASE),
                        'has_reminder_button' => $this->has_reminder_button,
                        'custom_button_handler' => $this->custom_button_handler,
                        'variant' => $this->variant,
                        // Null on a template saved before the column existed: such a notice could always be closed.
                        'is_dismissible' => $this->is_dismissible ?? 1,

                        'is_banner_type' => $recipientParams['is_banner_type'] ?? false,
                        'is_modal' => $recipientParams['is_modal'] ?? false,
                        'is_system_message' => $recipientParams['is_system_message'] ?? false,
                    ];

                    $delivered[$position] = true;
                    $userIdsNotificated[$communicable->getUserId()] = true;
                }
            });
        }

        // Chunked: MySQL caps a prepared statement at 65,535 placeholders, which a broadcast to a
        // few thousand recipients (x 18 columns) overruns in a single insert.
        // Through the host's bound model: a host may keep its notices in a table of its own.
        foreach (array_chunk($notifications, 1000) as $chunk) {
            NotificationModel::insert($chunk);
        }

        return array_keys($delivered);
    }
}