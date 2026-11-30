<?php

namespace Condoedge\Communications\Audiences;

use Illuminate\Support\Collection;
use Kompo\Auth\Facades\TeamModel;

/** Everyone of one model who can receive communications, or the ones the sender picked. */
class ModelAudience implements Audience
{
    public function __construct(
        protected int|string $key,
        protected string $model,
        protected string $labelKey,
    ) {
    }

    public function key(): int|string
    {
        return $this->key;
    }

    public function label(): string
    {
        return __($this->labelKey);
    }

    public function recipientModel(): string
    {
        return $this->model;
    }

    /** Offered to a send about a team, as the manual send is; a send about another record has its own audiences. */
    public function offeredFor(AudienceContext $context): bool
    {
        return $context->subject !== null && is_a($context->subject, TeamModel::getClass());
    }

    /** filters['ids']: the people picked, an empty list picking nobody; none means everyone. */
    public function recipients(AudienceContext $context): Collection
    {
        $ids = $context->filters['ids'] ?? null;

        return $ids === null
            ? $this->model::validForCommunication()->get()
            : $this->model::whereIn('id', $ids)->get();
    }
}
