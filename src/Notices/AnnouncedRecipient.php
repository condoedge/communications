<?php

namespace Condoedge\Communications\Notices;

use Condoedge\Communications\Recipients\RecipientOverride;
use Illuminate\Contracts\Translation\HasLocalePreference;

/**
 * An announcement is written under the SENDING team, which its recipients rarely belong to, so
 * the stock hasTeam() gate in NotificationTemplate::sendNotification() would write nothing for them.
 *
 * Extends RecipientOverride so RecipientKey::unwrap() still resolves the send-log identity.
 */
class AnnouncedRecipient extends RecipientOverride
{
    public function hasTeam($teamId)
    {
        return true;
    }

    /** The recipient's own language: RecipientOverride alone would write every row in the sender's. */
    public function preferredLocale()
    {
        return parent::preferredLocale()
            ?? ($this->inner instanceof HasLocalePreference ? $this->inner->preferredLocale() : null);
    }
}
