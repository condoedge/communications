<?php

namespace Condoedge\Communications\Audiences;

use Illuminate\Database\Eloquent\Model;

final class AudienceContext
{
    /**
     * @param Model|null $subject what the send is about (a campaign, a team)
     * @param Model|null $occasion the send itself, when the host keeps one
     * @param array $filters narrowing the sender chose, read by the audiences that know it
     */
    public function __construct(
        public readonly ?Model $subject = null,
        public readonly ?Model $occasion = null,
        public readonly array $filters = [],
    ) {
    }
}
