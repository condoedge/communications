<?php

namespace Condoedge\Communications\Services\CommunicationHandlers;

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\SmsCommunicable;
use Condoedge\Communications\Services\CommunicationHandlers\AbstractCommunicationHandler;
use Condoedge\Communications\Services\CommunicationHandlers\Layout\DefaultLayoutSmsCommunicable;
use Condoedge\Communications\Services\Preview\CommunicationPreview;
use Condoedge\Communications\Services\Sms\SmsMessage;
use Condoedge\Communications\Services\Sms\SmsSenderContract;

/**
 * SMS channel. What the message says is the layout's business (DefaultLayoutSmsCommunicable, or the
 * `layout` param); a host that binds SmsSenderContract delivers it itself.
 */
class SmsCommunicationHandler extends AbstractCommunicationHandler
{
    public function communicableInterface()
    {
        return SmsCommunicable::class;
    }

    // FORM

    /** A text message is its plain text alone: no subject and no formatting toolbar. */
    public function formInputs($trigger = null, $context = [])
    {
        $attrs = $this->communication->getAttributes();

        return [
            _EnhancedEditor('communications.content')->name('content', false)->default(json_decode($attrs['content'] ?? '{}'))
                ->withoutTopBar()
                ->filterVarsToThisIds($this->editorVariableIds($trigger, $context)),
        ];
    }

    protected function requiredAttributes()
    {
        return ['content'];
    }

    // NOTIFICATION

    /**
     * @param SmsCommunicable[] $communicables
     * @param mixed $params
     * @return void
     */
    public function notifyCommunicables(array $communicables, $params = [])
    {
        $layout = $this->layoutFrom($params, DefaultLayoutSmsCommunicable::class);
        $sender = app()->bound(SmsSenderContract::class) ? app(SmsSenderContract::class) : null;

        $this->sendEach($communicables, function ($communicable, $position) use ($layout, $params, $sender) {
            $phone = $communicable->getPhone();

            if (!$phone) {
                return 'no-phone-number';
            }

            $perRecipientParams = $this->paramsFor($communicable, $params);

            if (isset($this->recipientRowIds[$position])) {
                $perRecipientParams['communication_sending_recipient_id'] = $this->recipientRowIds[$position];
            }

            $notification = new $layout($this->communication, $perRecipientParams);

            if ($sender) {
                $sender->send(new SmsMessage((string) $phone, static::contentOf($notification), $perRecipientParams));

                return null;
            }

            if ($locale = self::recipientLocale($communicable)) {
                $notification = $notification->locale($locale);
            }

            Notification::route('vonage', $phone)->notify($notification);

            return null;
        });
    }

    /** The text this recipient would get, in their language; null when the send would skip them. */
    public function preview($communicable, array $params): ?CommunicationPreview
    {
        if (!$communicable->getPhone() || $this->suppressionReasonFor($communicable)) {
            return null;
        }

        $layout = $this->layoutFrom($params, DefaultLayoutSmsCommunicable::class);

        return self::withRecipientLocale($communicable, fn () => new CommunicationPreview(
            null,
            null,
            static::contentOf(new $layout($this->communication, $this->paramsFor($communicable, $params))),
        ));
    }

    protected static function contentOf($notification): string
    {
        return method_exists($notification, 'content')
            ? $notification->content()
            : (string) $notification->toVonage(new AnonymousNotifiable)->content;
    }
}
