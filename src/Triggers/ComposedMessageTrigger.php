<?php

namespace Condoedge\Communications\Triggers;

/** A trigger that sends messages a person wrote, named by id, instead of its event's template message. */
interface ComposedMessageTrigger
{
    /** @return int[] */
    public function getSpecificCommunicationsIds(): array;
}
