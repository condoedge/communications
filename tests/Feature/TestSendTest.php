<?php

namespace Condoedge\Communications\Tests\Feature;

use Condoedge\Communications\Models\CommunicationSending;
use Condoedge\Communications\Models\CommunicationSendingRecipient;
use Condoedge\Communications\Models\CommunicationTemplate;
use Condoedge\Communications\Models\CommunicationType;
use Condoedge\Communications\Services\CommunicationHandlers\Contracts\EmailCommunicable;
use Condoedge\Communications\Services\CommunicationHandlers\Layout\DefaultLayoutEmailCommunicable;
use Condoedge\Communications\Tests\TestCase;
use Illuminate\Support\Facades\Mail;

/**
 * A send marked `test` is delivered and logged as a test, which readers leave out unless they ask.
 */
class TestSendTest extends TestCase
{
    protected function template(): CommunicationTemplate
    {
        $template = new CommunicationTemplate;
        $template->type = CommunicationType::EMAIL;
        $template->subject = json_encode(['en' => 'Test probe']);
        $template->content = json_encode(['en' => '<p>Test probe</p>']);
        $template->save();

        return $template;
    }

    public function test_a_test_send_is_mailed_and_logged_as_a_test(): void
    {
        Mail::fake();

        $sendings = CommunicationSending::count();
        $rows = CommunicationSendingRecipient::count();

        $sending = $this->template()->notify(collect([new TestProbeRecipient('tester@example.test')]), ['test' => true]);

        Mail::assertSent(DefaultLayoutEmailCommunicable::class, fn ($mailable) => $mailable->hasTo('tester@example.test'));
        $this->assertSame($sendings, CommunicationSending::count());
        $this->assertSame($rows, CommunicationSendingRecipient::count());
        $this->assertSame(1, (int) CommunicationSending::withTestSends()->whereKey($sending->id)->sole()->is_test);
        $this->assertSame([1], $sending->recipients()->pluck('is_test')->map(fn ($flag) => (int) $flag)->all());
    }

    public function test_a_send_without_the_marker_is_not_a_test(): void
    {
        Mail::fake();

        $sending = $this->template()->notify(collect([new TestProbeRecipient('someone@example.test')]));

        $this->assertSame(1, CommunicationSendingRecipient::where('communication_sending_id', $sending->id)->count());
    }
}

class TestProbeRecipient implements EmailCommunicable
{
    public function __construct(private string $email)
    {
    }

    public function getEmail()
    {
        return $this->email;
    }

    public function getContextKey()
    {
        return 'test_probe';
    }

    public function label()
    {
        return 'Test probe';
    }

    public function scopeValidForCommunication($query)
    {
        throw new \LogicException('not queryable');
    }

    public function scopeSearch($query, $search)
    {
        throw new \LogicException('not queryable');
    }
}
