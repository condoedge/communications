<?php

namespace Condoedge\Communications\EventsHandling\Contracts;

use Condoedge\Communications\Models\CommunicationCategory;

/** A trigger whose sends differ in kind decides the category of each one. */
interface DeclaresItsCategory
{
    public function category(): CommunicationCategory;
}
