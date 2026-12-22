<?php

namespace Condoedge\Communications\Models;

use Condoedge\Communications\Models\Concerns\LeavesOutTestSends;
use Condoedge\Communications\Recipients\EmailGroup;
use Condoedge\Communications\Recipients\RecipientKey;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\EmailCommunicable;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\HasCommunicationTeam;
use Condoedge\Communications\Services\CommunicationHandlers\DeliveryReport;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Condoedge\Utils\Models\Model;
use Kompo\Auth\Models\Teams\PermissionTypeEnum;
use Kompo\Auth\Teams\Contracts\TeamHierarchyInterface;

class CommunicationSending extends Model
{
    use LeavesOutTestSends;

    /** Rows per bulk INSERT / UPDATE: 500 x ~11 columns stays far under MySQL's placeholder cap. */
    protected const INSERT_BATCH = 500;

    protected $casts = [
        'status' => CommunicationSendingStatus::class,
        'sent_at' => 'datetime',
    ];

    // RELATIONSHIPS
    public function communicationTemplate()
    {
        return $this->belongsTo(CommunicationTemplate::class)->withTrashed();
    }

    public function recipients()
    {
        return $this->hasMany(CommunicationSendingRecipient::class, 'communication_sending_id')->withTrashed()->withTestSends();
    }

    /** What the sending was made for, as the host names it: a campaign's envoi, for instance. */
    public function source()
    {
        return $this->morphTo();
    }

    /**
     * Recipient row ids from this instance's write, keyed by the communicable's position in the
     * collection. Position rather than identity: the same person can legitimately appear twice
     * (two audiences unioned), and those entries must keep separate outcomes.
     *
     * @var array<int, int>
     */
    protected array $recipientRowIds = [];

    /** @return array<int, int> */
    public function recipientRowIds(): array
    {
        return $this->recipientRowIds;
    }

    // ACTIONS

    /** The sending already made for this template and key, which the same key handled again continues. */
    public static function madeFor(CommunicationTemplate $communicationTemplate, string $idempotencyKey): ?static
    {
        return static::withTrashed()->withTestSends()
            ->where('idempotency_key', $idempotencyKey)
            ->where('communication_template_id', $communicationTemplate->id)
            ->first();
    }

    /**
     * Pair each of these communicables with the row of this sending that still waits for it, and
     * keep the pairs as this instance's row ids. A communicable without a waiting row gets none.
     *
     * @return array<int, int> row id by the communicable's position in $communicables
     */
    public function claimPendingRows(array|Collection $communicables): array
    {
        $waiting = $this->recipients()->toBase()
            ->where('status', CommunicationSendingRecipientStatus::PENDING->value)
            ->orderBy('position')
            ->get(['id', 'recipient_type', 'recipient_id', 'email'])
            ->groupBy(fn ($row) => implode('|', [$row->recipient_type, $row->recipient_id, $row->email]));

        $this->recipientRowIds = [];

        foreach (collect($communicables)->values() as $position => $communicable) {
            $row = $waiting->get(implode('|', static::identityColumns($communicable)))?->shift();

            if ($row) {
                $this->recipientRowIds[$position] = $row->id;
            }
        }

        return $this->recipientRowIds;
    }

    /** Write one recipient's outcome on its row as it happens, so a send that stops midway knows who it reached. */
    public function recordOutcome(int $position, CommunicationSendingRecipientStatus $status, ?string $error = null): void
    {
        if (!($rowId = $this->recipientRowIds[$position] ?? null)) {
            return;
        }

        try {
            $this->recipients()->whereKey($rowId)->update([
                'status' => $status->value,
                'sent_at' => $status === CommunicationSendingRecipientStatus::SENT ? now() : null,
                'error_message' => $error,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not record a recipient outcome as it happened', [
                'communication_sending_id' => $this->id,
                'exception' => $e,
            ]);
        }
    }

    /** Set the status from every row of the sending, for one that was sent over more than one run. */
    public function deriveStatusFromRows(): void
    {
        $sent = $this->recipients()->whereNotNull('sent_at')->count();
        $failed = $this->recipients()->where('status', CommunicationSendingRecipientStatus::FAILED->value)->count();
        $pending = $this->recipients()->where('status', CommunicationSendingRecipientStatus::PENDING->value)->count();

        $this->status = match (true) {
            $sent > 0 && $failed > 0 => CommunicationSendingStatus::PARTIAL,
            $sent > 0 => CommunicationSendingStatus::SENT,
            $failed > 0 => CommunicationSendingStatus::FAILED,
            $pending > 0 => CommunicationSendingStatus::PENDING,
            default => CommunicationSendingStatus::SKIPPED,
        };

        $this->sent_at = $sent > 0 ? ($this->sent_at ?: now()) : null;
    }

    public static function createOneForCommunicationTemplate(CommunicationTemplate $communicationTemplate, array|Collection $communicables, array $params = [])
    {
        $communicables = collect($communicables)->values();
        $paramsTeamId = $params['team_id'] ?? null;
        $communicationTeams = $params['communication_teams'] ?? [];

        // The sending and its recipient rows are one unit: a half-written set would leave rows that
        // no delivery outcome can ever resolve, stranding the send as PENDING forever.
        return DB::transaction(function () use ($communicationTemplate, $communicables, $params, $paramsTeamId, $communicationTeams) {
            $communicationSending = new static;
            $communicationSending->communication_template_id = $communicationTemplate->id;
            $communicationSending->status = CommunicationSendingStatus::PENDING;
            $communicationSending->team_id = $paramsTeamId;
            $communicationSending->trigger = $communicationTemplate->group?->trigger;
            $communicationSending->channel = $communicationTemplate->type?->value;
            $communicationSending->recipients_count = $communicables->count();
            $communicationSending->idempotency_key = $params['idempotency_key'] ?? null;
            $communicationSending->source()->associate(($params['source'] ?? null) instanceof EloquentModel ? $params['source'] : null);
            $communicationSending->is_test = empty($params['test']) ? 0 : 1;
            $communicationSending->save();

            $communicationSending->writeRecipientRows($communicables, $communicationTeams, $paramsTeamId);

            return $communicationSending;
        });
    }

    /**
     * The sending of a trigger that went to nobody (no message, a paused one, no sendable channel): no template and no
     * channel, each recipient SKIPPED with $reason. Having no channel, it closes nothing IsSendingSource::notSentFor() reads.
     */
    public static function createSkipped(string $trigger, Collection $communicables, string $reason, array $params = []): static
    {
        return DB::transaction(function () use ($trigger, $communicables, $reason, $params) {
            $communicationSending = new static;
            $communicationSending->status = CommunicationSendingStatus::SKIPPED;
            $communicationSending->team_id = $params['team_id'] ?? null;
            $communicationSending->trigger = $trigger;
            $communicationSending->recipients_count = $communicables->count();
            $communicationSending->source()->associate(($params['source'] ?? null) instanceof EloquentModel ? $params['source'] : null);
            $communicationSending->is_test = empty($params['test']) ? 0 : 1;
            $communicationSending->save();

            $communicationSending->writeRecipientRows(
                $communicables->values(),
                $params['communication_teams'] ?? [],
                $communicationSending->team_id,
                CommunicationSendingRecipientStatus::SKIPPED,
                $reason,
            );

            return $communicationSending;
        });
    }

    /**
     * One recipient row per communicable, plus a team pivot row per team the send is recorded against
     * (the recipient's own declared teams when it implements HasCommunicationTeam, otherwise the
     * communication's teams). A send relevant to several teams is therefore counted once but appears
     * in each of them.
     *
     * Bulk-inserted in batches: a row-by-row save kept the enclosing transaction — and the FK locks
     * it takes on the teams rows — open for two round trips per recipient, minutes on a broadcast.
     * A bulk insert returns no ids, so rows carry their position and are matched back through it.
     *
     * @param int[] $communicationTeams
     */
    protected function writeRecipientRows(
        Collection $communicables,
        array $communicationTeams,
        ?int $templateTeamId,
        CommunicationSendingRecipientStatus $status = CommunicationSendingRecipientStatus::PENDING,
        ?string $error = null,
    ): void {
        $audit = $this->bulkAuditColumns();
        $teamsByPosition = [];

        foreach ($communicables->chunk(static::INSERT_BATCH) as $batch) {
            $rows = [];

            foreach ($batch as $position => $communicable) {
                $identity = static::unwrapRecipient($communicable);

                $rows[] = $audit + [
                    'communication_sending_id' => $this->id,
                    'position' => $position,
                    'status' => $status->value,
                    'error_message' => $error,
                    'is_test' => $this->is_test,
                    'name' => secureCallCb(fn () => (string) $communicable->label()) ?: null,
                ] + static::identityColumns($communicable);

                $teamsByPosition[$position] = $this->teamsForRecipient($identity, $communicationTeams, $templateTeamId);
            }

            CommunicationSendingRecipient::insert($rows);
        }

        $this->recipientRowIds = $this->recipients()->pluck('id', 'position')->all();

        $pivot = [];

        foreach ($teamsByPosition as $position => $teamIds) {
            foreach ($teamIds as $teamId) {
                $pivot[] = ['communication_sending_recipient_id' => $this->recipientRowIds[$position], 'team_id' => $teamId];
            }
        }

        foreach (array_chunk($pivot, static::INSERT_BATCH) as $batch) {
            DB::table('communication_sending_recipient_teams')->insert($batch);
        }
    }

    /**
     * Who a recipient row is for: the model behind the communicable and the address logged for it.
     *
     * @return array{recipient_type: ?string, recipient_id: mixed, email: ?string}
     */
    protected static function identityColumns($communicable): array
    {
        $identity = static::unwrapRecipient($communicable);

        return [
            // getMorphClass(): the host's morph map alias, never the class name.
            'recipient_type' => $identity instanceof EloquentModel ? $identity->getMorphClass() : null,
            'recipient_id' => $identity instanceof EloquentModel ? $identity->getKey() : null,
            'email' => secureCallCb(fn () => static::loggedAddressFor($communicable)),
        ];
    }

    protected static function loggedAddressFor($communicable): ?string
    {
        if (!$communicable instanceof EmailCommunicable) {
            return null;
        }

        if (!EmailGroup::isGroup($communicable)) {
            return $communicable->getEmail();
        }

        return static::joinWithinColumn(EmailGroup::addressesOf($communicable));
    }

    /** @param string[] $addresses */
    protected static function joinWithinColumn(array $addresses, int $limit = 255): ?string
    {
        if ($addresses === []) {
            return null;
        }

        $joined = implode(', ', $addresses);

        if (mb_strlen($joined) <= $limit) {
            return $joined;
        }

        $kept = [];
        $length = 0;

        foreach ($addresses as $address) {
            $suffix = ' (+' . (count($addresses) - count($kept)) . ' more)';
            $candidate = $length + ($kept === [] ? 0 : 2) + mb_strlen($address);

            if ($candidate + mb_strlen($suffix) > $limit) {
                break;
            }

            $kept[] = $address;
            $length = $candidate;
        }

        return ($kept === [] ? '' : implode(', ', $kept) . ' ')
            . '(+' . (count($addresses) - count($kept)) . ' more)';
    }

    /**
     * What HasAddedModifiedByTrait and the timestamps would have written on save(), which a bulk
     * insert skips: the acting user only when a user is logged in, null otherwise (a queued send, a payment phone).
     */
    protected function bulkAuditColumns(): array
    {
        $actor = auth()->user();
        $userClass = static::userClass();
        $userId = $actor instanceof $userClass ? ($actor->getKey() ?? config('kompo-auth.default-added-by-modified-by')) : null;
        $now = now();

        return ['added_by' => $userId, 'modified_by' => $userId, 'created_at' => $now, 'updated_at' => $now];
    }

    /**
     * Stamp each recipient row with what actually happened to it, then derive the sending's own
     * status from those outcomes. A send where some recipients got through and others did not is
     * PARTIAL — reporting it as either SENT or FAILED misleads in both directions.
     */
    public function applyDeliveryReport(DeliveryReport $report): void
    {
        if ($report->isEmpty()) {
            // The handler reported nothing at all. Leave the rows PENDING rather than inventing an
            // outcome — an unresolved send is a bug worth seeing, not one worth hiding as SENT.
            return;
        }

        $sentAt = now();

        // Grouped so a 5000-recipient send is a couple of UPDATEs instead of 5000; each group batched
        // so a broadcast's id list never passes MySQL's 65,535-placeholder cap.
        foreach ($this->groupRowIdsByOutcome($report) as $group) {
            foreach (array_chunk($group['ids'], static::INSERT_BATCH) as $ids) {
                $this->recipients()->whereIn('id', $ids)->update([
                    'status' => $group['status']->value,
                    'sent_at' => $group['status'] === CommunicationSendingRecipientStatus::SENT ? $sentAt : null,
                    'error_message' => $group['error'],
                ]);
            }
        }

        $sent = $report->countOf(CommunicationSendingRecipientStatus::SENT);
        $failed = $report->countOf(CommunicationSendingRecipientStatus::FAILED);

        $this->status = match (true) {
            $sent > 0 && $failed > 0 => CommunicationSendingStatus::PARTIAL,
            $sent > 0 => CommunicationSendingStatus::SENT,
            $failed > 0 => CommunicationSendingStatus::FAILED,
            // Nobody was reachable on this channel: no message went out, but nothing broke either.
            default => CommunicationSendingStatus::SKIPPED,
        };

        $this->sent_at = $sent > 0 ? $sentAt : null;
    }

    /**
     * Collapse per-recipient outcomes into one bucket per (status, error) pair.
     *
     * @return array<array{status: CommunicationSendingRecipientStatus, error: ?string, ids: int[]}>
     */
    protected function groupRowIdsByOutcome(DeliveryReport $report): array
    {
        $groups = [];

        foreach ($report->outcomes() as $position => $outcome) {
            $rowId = $this->recipientRowIds[$position] ?? null;

            if (!$rowId) {
                continue;
            }

            $bucket = $outcome['status']->value . '|' . $outcome['error'];

            $groups[$bucket] ??= ['status' => $outcome['status'], 'error' => $outcome['error'], 'ids' => []];
            $groups[$bucket]['ids'][] = $rowId;
        }

        return array_values($groups);
    }

    /**
     * The send died before any per-recipient outcome could be reported (the handler threw as a
     * whole, or bookkeeping failed). Nothing is known to have been delivered, except on a keyed
     * sending, whose rows already hold the outcomes recorded one by one: only its pending rows fail.
     */
    public function markAllRecipientsFailed(?string $error = null): void
    {
        $this->recipients()
            ->when($this->idempotency_key, fn ($q) => $q->where('status', CommunicationSendingRecipientStatus::PENDING->value))
            ->update([
            'status' => CommunicationSendingRecipientStatus::FAILED->value,
            // Cleared explicitly: an earlier partial apply may already have stamped some rows, and
            // the stats count sent_at rather than status, so a leftover timestamp reads as delivered.
            'sent_at' => null,
            'error_message' => $error === null ? null : mb_substr($error, 0, 1000),
        ]);

        $this->status = CommunicationSendingStatus::FAILED;
    }

    // HELPERS

    /**
     * Who may open this sending's log: an admin, or a manager of a team at or above one it reached.
     * Keyed only by the sending, so it holds however the component is booted.
     */
    public function visibleToUser($user): bool
    {
        if (!$user) {
            return false;
        }

        $basis = $this->recipientTeamIds()
            ->flatMap(fn ($teamId) => app(TeamHierarchyInterface::class)->getAncestorTeamIds((int) $teamId))
            ->unique()->values()->all();

        return $user->hasPermission('Communication', PermissionTypeEnum::WRITE, $basis);
    }

    /** Distinct team ids this sending is recorded against (its recipients' team pivot). */
    public function recipientTeamIds(): Collection
    {
        return DB::table('communication_sending_recipient_teams as t')
            ->join('communication_sending_recipients as r', 'r.id', '=', 't.communication_sending_recipient_id')
            ->where('r.communication_sending_id', $this->id)
            ->distinct()->pluck('t.team_id');
    }

    /**
     * The teams one recipient is recorded against: its own declaration wins (the "each recipient in a
     * different team" case), else the communication's teams, else the sending's template team.
     *
     * @param int[] $communicationTeams
     * @return int[]
     */
    protected function teamsForRecipient($identity, array $communicationTeams, ?int $templateTeamId): array
    {
        // Each source is tried in turn and only a non-empty result wins. A recipient that implements
        // HasCommunicationTeam but declares no team must still fall back to the communication's
        // teams, otherwise it lands with no pivot row and disappears from every log and stat.
        $own = $identity instanceof HasCommunicationTeam ? $identity->getCommunicationTeamIds() : [];

        $teams = $this->normalizeTeamIds($own)
            ?: ($this->normalizeTeamIds($communicationTeams)
                ?: $this->normalizeTeamIds([$templateTeamId]));

        if (!$teams) {
            Log::warning('Communication recipient recorded with no team attribution', [
                'communication_sending_id' => $this->id,
                'recipient' => $identity instanceof EloquentModel ? get_class($identity) . ':' . $identity->getKey() : null,
            ]);
        }

        return $teams;
    }

    /** @return int[] */
    protected function normalizeTeamIds(array $teamIds): array
    {
        return collect($teamIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
    }

    protected static function unwrapRecipient($communicable)
    {
        // RecipientOverride wraps the real recipient; unwrap it so the morph points at the underlying model, not the send-time decorator.
        return RecipientKey::unwrap($communicable);
    }

    // ELEMENTS
    public function statusPill()
    {
        return _Pill($this->status->label())->class($this->status->classes())->class('text-white');
    }
}
