<?php

namespace Condoedge\Communications\Tests\Unit\Scheduling;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Condoedge\Communications\Models\CommunicationCategory;
use Condoedge\Communications\Scheduling\DatedSendMode;
use Condoedge\Communications\Scheduling\EventSendMode;
use Condoedge\Communications\Scheduling\ScheduledSend;
use Condoedge\Communications\Scheduling\SendMoment;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;

class SendModeBasesTest extends TestCase
{
    public function test_a_dated_mode_plans_one_send_at_the_time_of_the_communication(): void
    {
        $sends = $this->threeDaysBeforeTheEnd()->schedule($this->communication(['end' => '2026-12-10', 'time_to_send' => '18:30:00']));

        $this->assertCount(1, $sends);
        $this->assertSame('2026-12-07 18:30', $sends->sole()->at->format('Y-m-d H:i'));
        $this->assertSame(0, $sends->sole()->slot());
    }

    public function test_a_dated_mode_without_a_time_goes_out_at_its_default_time(): void
    {
        $send = $this->threeDaysBeforeTheEnd()->schedule($this->communication(['end' => '2026-12-10']))->sole();

        $this->assertSame('2026-12-07 09:00', $send->at->format('Y-m-d H:i'));
    }

    public function test_a_dated_mode_without_its_date_plans_nothing(): void
    {
        $this->assertCount(0, $this->threeDaysBeforeTheEnd()->schedule($this->communication([])));
    }

    public function test_a_dated_mode_is_sent_by_hand_and_asks_a_time(): void
    {
        $mode = $this->threeDaysBeforeTheEnd();

        $this->assertTrue($mode->canBeSentByHand());
        $this->assertContains('time_to_send', $mode->asks());
    }

    public function test_an_event_mode_plans_nothing_and_is_not_sent_by_hand(): void
    {
        $mode = new class extends EventSendMode {
            public function key(): int { return 2; }
            public function label(?Model $subject = null): string { return 'after a purchase'; }
            public function category(): CommunicationCategory { return CommunicationCategory::TRANSACTIONAL; }
        };

        $this->assertCount(0, $mode->schedule($this->communication(['end' => '2026-12-10'])));
        $this->assertFalse($mode->canBeSentByHand());
        $this->assertSame([], $mode->asks());
    }

    public function test_a_send_counted_from_a_record_takes_its_key_as_slot(): void
    {
        $date = $this->communication([])->forceFill(['id' => 42]);

        $this->assertSame(42, (new ScheduledSend(CarbonImmutable::now(), $date))->slot());
    }

    protected function threeDaysBeforeTheEnd(): DatedSendMode
    {
        return new class extends DatedSendMode {
            public function key(): int { return 1; }
            public function label(?Model $subject = null): string { return 'before the end'; }
            public function category(): CommunicationCategory { return CommunicationCategory::MARKETING; }

            protected function anchor(Model $communication): ?CarbonInterface
            {
                return $communication->end ? CarbonImmutable::parse($communication->end) : null;
            }

            protected function moment(Model $communication): SendMoment
            {
                return SendMoment::daysBefore(3, $this->timeOf($communication));
            }

            protected function timeOf(Model $communication): string
            {
                return $communication->time_to_send ?: $this->defaultTime();
            }
        };
    }

    protected function communication(array $attributes): Model
    {
        return (new class extends Model {})->forceFill($attributes);
    }
}
