<?php

namespace Condoedge\Communications\Audiences;

use Illuminate\Support\Collection;

/** A rule someone picks from a list, which returns the people a send goes to. */
interface Audience
{
    /** What the host stores for this choice. */
    public function key(): int|string;

    public function label(): string;

    /** Every person it returns is this model; the editor offers the variables this model fills. */
    public function recipientModel(): string;

    public function offeredFor(AudienceContext $context): bool;

    /** @return Collection<int, \Illuminate\Database\Eloquent\Model> Communicables, before any suppression */
    public function recipients(AudienceContext $context): Collection;
}
