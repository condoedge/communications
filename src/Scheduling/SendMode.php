<?php

namespace Condoedge\Communications\Scheduling;

use Condoedge\Communications\Models\CommunicationCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** A choice of when a communication goes out, or of what sends it, offered to whoever writes it. */
interface SendMode
{
    /** The value stored for this mode on the communication. */
    public function key(): int|string;

    /** $subject is what the communication belongs to, when the wording depends on it. */
    public function label(?Model $subject = null): string;

    /** Sent by a person or a scheduled run; false when something that happens sends it. */
    public function canBeSentByHand(): bool;

    public function category(): CommunicationCategory;

    /** @return list<string> the communication's fields this mode needs, in the order a form shows them */
    public function asks(): array;

    public function defaultTime(): string;

    /** @return Collection<int, ScheduledSend> the sends planned ahead; empty when nothing is */
    public function schedule(Model $communication): Collection;
}
