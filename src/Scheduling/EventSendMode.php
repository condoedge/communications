<?php

namespace Condoedge\Communications\Scheduling;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** A mode sent by something that happens (an order, a registration…), never planned ahead nor sent by hand. */
abstract class EventSendMode implements SendMode
{
    public function canBeSentByHand(): bool
    {
        return false;
    }

    public function asks(): array
    {
        return [];
    }

    public function defaultTime(): string
    {
        return '09:00';
    }

    public function schedule(Model $communication): Collection
    {
        return collect();
    }
}
