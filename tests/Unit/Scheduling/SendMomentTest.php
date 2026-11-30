<?php

namespace Condoedge\Communications\Tests\Unit\Scheduling;

use Carbon\CarbonImmutable;
use Condoedge\Communications\Scheduling\SendMoment;
use PHPUnit\Framework\TestCase;

class SendMomentTest extends TestCase
{
    public function test_days_before_a_date_at_a_time(): void
    {
        $at = SendMoment::daysBefore(3, '18:30')->from(CarbonImmutable::parse('2026-12-10 00:00'));

        $this->assertSame('2026-12-07 18:30', $at->format('Y-m-d H:i'));
    }

    public function test_days_after_a_date_at_a_time(): void
    {
        $at = SendMoment::daysAfter(2, '09:00')->from(CarbonImmutable::parse('2026-12-10 15:45'));

        $this->assertSame('2026-12-12 09:00', $at->format('Y-m-d H:i'));
    }

    public function test_zero_days_is_the_day_itself(): void
    {
        $this->assertSame('2026-12-10 07:00', SendMoment::daysBefore(0, '07:00')->from(CarbonImmutable::parse('2026-12-10'))->format('Y-m-d H:i'));
        $this->assertSame('2026-12-10 07:00', SendMoment::daysAfter(0, '07:00')->from(CarbonImmutable::parse('2026-12-10'))->format('Y-m-d H:i'));
    }

    public function test_a_time_that_is_not_hours_and_minutes_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SendMoment::onTheDay('9h');
    }

    public function test_seconds_in_a_stored_time_are_accepted(): void
    {
        $this->assertSame('2026-12-10 09:15', SendMoment::onTheDay('09:15:00')->from(CarbonImmutable::parse('2026-12-10'))->format('Y-m-d H:i'));
    }
}
