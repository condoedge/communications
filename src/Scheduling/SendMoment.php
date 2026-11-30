<?php

namespace Condoedge\Communications\Scheduling;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Condoedge\Communications\Reminders\ReminderOffset;

/** When a message goes out: some days before or after a date, at a time of day. */
final class SendMoment
{
    private function __construct(
        public readonly ReminderOffset $offset,
        public readonly string $time,
    ) {
    }

    public static function onTheDay(string $time): self
    {
        return new self(ReminderOffset::onTheDay(), static::hoursAndMinutes($time));
    }

    public static function daysBefore(int $days, string $time): self
    {
        return new self($days > 0 ? ReminderOffset::before($days) : ReminderOffset::onTheDay(), static::hoursAndMinutes($time));
    }

    public static function daysAfter(int $days, string $time): self
    {
        return new self($days > 0 ? ReminderOffset::after($days) : ReminderOffset::onTheDay(), static::hoursAndMinutes($time));
    }

    public function from(CarbonInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)
            ->startOfDay()
            ->subDays($this->offset->signedDays())
            ->setTimeFromTimeString($this->time);
    }

    private static function hoursAndMinutes(string $time): string
    {
        if (!preg_match('/^(\d{2}:\d{2})(:\d{2})?$/', $time, $match)) {
            throw new \InvalidArgumentException("A send time is HH:MM, got '{$time}'.");
        }

        return $match[1];
    }
}
