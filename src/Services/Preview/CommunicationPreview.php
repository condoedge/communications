<?php

namespace Condoedge\Communications\Services\Preview;

/** One recipient's message as its channel would deliver it, built and not sent. A channel without a subject or HTML leaves them null. */
class CommunicationPreview
{
    public function __construct(
        public readonly ?string $subject,
        public readonly ?string $html,
        public readonly string $text,
    ) {
    }
}
