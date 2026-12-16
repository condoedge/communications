<?php

namespace Condoedge\Communications\Notices;

use Condoedge\Communications\EventsHandling\Contracts\AcceptsChannels;
use Condoedge\Communications\EventsHandling\Contracts\CommunicableEvent;
use Condoedge\Communications\EventsHandling\Contracts\DatabaseCommunicableEvent;
use Condoedge\Communications\Models\CommunicationCategory;
use Condoedge\Communications\Models\CommunicationType;
use Condoedge\Communications\Notices\Contracts\AnnouncementAudience;
use Condoedge\Communications\Triggers\ComposedMessageTrigger;
use Kompo\Auth\Facades\UserModel;

/**
 * An admin's announcement: an in-app notice composed by hand (it names its own groups, as
 * ManualTrigger does) and sent to the users the host's AnnouncementAudience finds for a target.
 * The host configures the audience, the send form and the flags written on every row in
 * `kompo-communications.notices.announcements`; SendAnnouncement fires it slice by slice.
 */
class AnnouncementTrigger implements CommunicableEvent, DatabaseCommunicableEvent, ComposedMessageTrigger, AcceptsChannels
{
    public const CHUNK = 2000;

    /**
     * One event covers the audience's user ids in (afterId, upToId]: a keyset slice, so the payload
     * stays small and each user lands in exactly one slice even if the audience changes meanwhile.
     */
    public function __construct(
        protected array $communicationsIds,
        protected array $target,
        protected int $afterId = 0,
        protected ?int $upToId = null,
    ) {
    }

    public static function audience(): AnnouncementAudience
    {
        return app(config('kompo-communications.notices.announcements.audience'));
    }

    public function getSpecificCommunicationsIds(): array
    {
        return $this->communicationsIds;
    }

    public static function getName(): string
    {
        return __('communications.announcement-trigger-name');
    }

    /** Not a campaign: an unsubscribe must not hide a platform announcement. */
    public static function communicationCategory(): CommunicationCategory
    {
        return CommunicationCategory::TRANSACTIONAL;
    }

    public static function acceptsChannel(CommunicationType $channel): bool
    {
        return $channel === CommunicationType::DATABASE;
    }

    public static function validVariablesIds($specificField = null, $context = []): ?array
    {
        return config('kompo-communications.notices.announcements.variables');
    }

    public function getCommunicables(): array
    {
        $userIds = static::audience()->userIds($this->target, $this->afterId, $this->upToId);

        return UserModel::whereIn('id', $userIds)->get()
            ->map(fn ($user) => new AnnouncedRecipient($user))
            ->all();
    }

    public function getParams(): array
    {
        return config('kompo-communications.notices.announcements.params', []) ?: [];
    }

    public static function manuallyForm($communicationGroupId = null, $teamId = null)
    {
        $form = config('kompo-communications.notices.announcements.form');

        return new $form([
            'communication_id' => $communicationGroupId,
            'team_id' => $teamId,
        ]);
    }

    /** No link button: goToButtonAction would switch to the sending team, which recipients cannot access. */
    public static function getValidRoutes(): array
    {
        return [];
    }
}
