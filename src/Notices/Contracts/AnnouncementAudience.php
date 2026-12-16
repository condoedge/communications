<?php

namespace Condoedge\Communications\Notices\Contracts;

/**
 * Who an announcement reaches, bound at `kompo-communications.notices.announcements.audience`.
 * The target is whatever the host's send form built (roles, teams, people…); the package only
 * carries it from the form to here, so its shape is the host's to define.
 */
interface AnnouncementAudience
{
    /**
     * The user ids the target reaches, each once, in ascending order, within (afterId, upToId]:
     * SendAnnouncement cuts them into slices by those bounds.
     *
     * @return int[]
     */
    public function userIds(array $target, int $afterId = 0, ?int $upToId = null): array;
}
