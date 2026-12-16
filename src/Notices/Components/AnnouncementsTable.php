<?php

namespace Condoedge\Communications\Notices\Components;

use Condoedge\Communications\Components\CommunicationManualList;
use Condoedge\Communications\Models\CommunicationTemplateGroup;
use Condoedge\Communications\Models\NotificationTemplate;
use Condoedge\Communications\Notices\AnnouncementTrigger;
use Illuminate\Support\Facades\DB;
use Kompo\Auth\Facades\NotificationModel;

/**
 * The admin's announcements: the manual list pointed at AnnouncementTrigger, so composing, editing
 * and sending (through the host's configured form) are the list's own. One channel, so that cell
 * gives way to "closed / sent". A sent announcement can still be deleted, which takes it back from
 * everyone who has not closed it.
 */
class AnnouncementsTable extends CommunicationManualList
{
    protected $trigger = AnnouncementTrigger::class;
    protected $helpText = 'communications.announcements-help';
    protected $createLabel = 'communications.create-announcement';

    public function headers()
    {
        return [
            _Th('communications.name'),
            _Th('communications.last-sent'),
            _Th('communications.announcement-closed'),
            _Th()->class('w-12'),
        ];
    }

    public function render($group)
    {
        return _TableRow(
            _Html($group->title)->class('font-medium'),
            _Html(communicationDateTime($this->lastSent($group), __('communications.never'))),
            $this->closedCell($group),
            $this->actionsCell($group),
        );
    }

    public function deleteManual($id)
    {
        $group = $this->authorizedGroup($id);

        DB::transaction(function () use ($group) {
            // Unread copies only, and first: the rows are reached through the group's templates.
            $this->noticesOf($group)->unread()->delete();

            $group->delete();
        });
    }

    protected function closedCell(CommunicationTemplateGroup $group)
    {
        $sent = $this->noticesOf($group)->count();

        if (!$sent) {
            return _Html('—')->class('text-gray-400');
        }

        return _Html($this->noticesOf($group)->whereNotNull('seen_at')->count() . ' / ' . $sent);
    }

    protected function deletable(CommunicationTemplateGroup $group): bool
    {
        return true;
    }

    /** Every row the group wrote, whoever received it: the admin counts and takes back across users. */
    protected function noticesOf(CommunicationTemplateGroup $group)
    {
        return NotificationModel::asSystemOperation()
            ->whereIn('notification_template_id', NotificationTemplate::forCommunicationGroup($group->id)->select('id'));
    }

    protected function newGroupTitle(): string
    {
        return __('communications.new-announcement');
    }
}
