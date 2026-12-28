<?php

namespace Goralys\App\Cron\Scheduler\Data;

use DateMalformedStringException;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Goralys\App\Cron\Scheduler\Data\Enums\Month;

/**
 * This class is used to more easily handle the scheduler's constraints.
 */
final readonly class Date
{
    public function __construct(
        public Month $month,
        public int $day,
        public int $hour,
        public int $minute
    ) {
    }

    public static function fromDateTime(DateTimeInterface $dt): self
    {
        return new self(
            Month::from((int) $dt->format('n')),
            (int) $dt->format('j'),
            (int) $dt->format('G'),
            (int) $dt->format('i'),
        );
    }

    public function toDateTime(): DateTime
    {
        $y = (int) date("Y");
        return new DateTime()
                ->setDate($y, $this->month->value, $this->day)
                ->setTime($this->hour, $this->minute);
    }

    /**
     * Returns the current date using a strictly typed {@see Date} object.
     * @return self
     */
    public static function now(): self
    {
        return self::fromDateTime(new DateTimeImmutable());
    }

    /**
     * Returns the set of all dates in a given interval (inclusive). (precision: 1 minute)
     * The order of the lower and upper bounds must be respected.
     * @param Date $a The lower bound.
     * @param Date $b The upper bound.
     * @return array All the dates inbetween.
     * @throws DateMalformedStringException
     */
    public static function interval(Date $a, Date $b): array
    {
        $i = [];
        $end = $b->toDateTime();
        if ($end < $a->toDateTime()) {
            $end->modify("+1 year");
        }

        for ($t = $a->toDateTime(); $t <= $end; $t->modify("+1 minute")) {
            $i[] = self::fromDateTime($t);
        }

        return $i;
    }
}
