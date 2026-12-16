<?php

namespace Condoedge\Communications\EventsHandling\Contracts;

use Condoedge\Communications\Models\CommunicationType;

/**
 * A trigger whose message goes out on some channels only. The editor offers, and the dispatch sends, only the
 * channels it accepts; a trigger without this interface accepts every channel. Read through
 * CommunicationType::acceptedBy(). Not ChannelAware, which asks one recipient what it can receive.
 */
interface AcceptsChannels
{
    public static function acceptsChannel(CommunicationType $channel): bool;
}
