<?php

namespace Condoedge\Communications\Services\Preview;

use Condoedge\Communications\EventsHandling\Contracts\CommunicableEvent;
use Condoedge\Communications\Models\CommunicationType;

interface CommunicationPreviewServiceContract
{
    /**
     * The message $communicable, else the event's first recipient, would get on $channel, built and
     * not sent. Null when the event has no template for that channel or the channel would not reach them.
     */
    public function previewOf(CommunicableEvent $event, CommunicationType $channel = CommunicationType::EMAIL, $communicable = null): ?CommunicationPreview;
}
