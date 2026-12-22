<?php

namespace Condoedge\Communications\Components;

use Condoedge\Communications\Models\CommunicationSending;
use Condoedge\Communications\Models\CommunicationSendingRecipientStatus;
use Condoedge\Communications\Models\CommunicationTemplateGroup;
use Condoedge\Communications\Models\CommunicationType;
use Condoedge\Utils\Kompo\Common\Form;

/**
 * Read-only drill-down for one send (header + its recipients). Reached from a Send-log row.
 */
class CommunicationSendingModal extends Form
{
    public $class = 'p-6 max-w-2xl w-screen';

    public $model = CommunicationSending::class;

    public function created()
    {
        abort_unless($this->model->visibleToUser(auth()->user()), 403);

        $this->sending = $this->model;
        $this->sending->load('recipients');
    }

    public function render()
    {
        return _Rows(
            _TitleMini(CommunicationTemplateGroup::triggerName($this->sending->trigger)),
            _FlexBetween(
                $this->headerStat('communications.channel', CommunicationType::labelFor($this->sending->channel)),
                $this->headerStat('communications.sent-at', communicationDateTime($this->sending->sent_at, __('communications.never'))),
                $this->headerStat('communications.number-of-ways', (string) $this->sending->recipients->count()),
            )->class('gap-4 mb-4 flex-wrap mt-2'),
            _Html('communications.recipient')->class('text-xs text-gray-500 font-semibold mb-1'),
            _Rows(
                $this->sending->recipients->map(fn ($recipient) => _FlexBetween(
                    _Rows(
                        _Html($recipient->name ?: '—')->class('font-medium'),
                        _Html($recipient->email ?: '—')->class('text-sm text-gray-500'),
                    ),
                    $this->statusPill($recipient->status, $recipient->error_message),
                )->class('border-b py-2')),
            )->class('overflow-y-auto')->style('max-height: 75vh'),
        );
    }

    protected function headerStat(string $labelKey, string $value)
    {
        return _Rows(
            _Html($labelKey)->class('text-xs text-gray-500'),
            _Html($value)->class('font-semibold'),
        );
    }

    protected function statusPill(?CommunicationSendingRecipientStatus $status, $errorMessage = null)
    {
        return _Rows(
            $status ? $status->statusPill() : _Html('—')->class('text-gray-400'),
            _Html($errorMessage)->class('text-xs text-gray-600 mt-1'),
        );
    }
}
