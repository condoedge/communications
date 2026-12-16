<?php

namespace Condoedge\Communications\Notices;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Resolves an announcement's audience and fans it out as one AnnouncementTrigger per CHUNK, off the
 * request: a platform-wide audience is too slow to resolve and dispatch while the admin waits.
 * The host's send form dispatches it with the composed group and the target it built.
 */
class SendAnnouncement implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    // A retry after some slices went out would send those recipients the announcement twice.
    public int $tries = 1;

    public function __construct(
        public int $communicationGroupId,
        public array $target,
    ) {
    }

    /**
     * Only the slice bounds travel: each event resolves its own (afterId, upToId] range again. The
     * last bound is the last id seen now, so an account created after the send gets nothing.
     */
    public function handle(): void
    {
        $afterId = 0;

        foreach (array_chunk(AnnouncementTrigger::audience()->userIds($this->target), AnnouncementTrigger::CHUNK) as $chunk) {
            $upToId = end($chunk);

            event(new AnnouncementTrigger([$this->communicationGroupId], $this->target, $afterId, $upToId));

            $afterId = $upToId;
        }
    }
}
