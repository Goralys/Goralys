<?php

namespace Goralys\App\Cron\Scheduler;

use DateMalformedStringException;
use DateTimeImmutable;
use Goralys\App\Cron\Data\CronJob;
use Goralys\App\Cron\Scheduler\Data\Date;
use Goralys\App\Cron\Scheduler\Data\JobSchedule;
use Goralys\Shared\Config\GoralysConfig as Config;
use Goralys\Shared\Exception\GoralysRuntimeException;

final class CronScheduler
{
    /** @var int This constant represents the interval between two calls to the scheduler.
     * It is in minutes and should not exeeds 59 minutes.
     */
    private const int TIME_INTERVAL = 5;

    /**
     * Filters the jobs to only run the due ones.
     * @param JobSchedule[] $jobs The registered and scheduled jobs.
     * @param bool $skipCheck A special option to treat all jobs as due, only recommended for dev environements.
     * @return CronJob[] The list of jobs to run.
     * @throws GoralysRuntimeException
     */
    public static function getDue(array $jobs, bool $skipCheck): array
    {
        $f = Config::DIRECTORIES::ASSETS . "cron_scheduler.cache";
        $last = (int) (file_get_contents($f) ?: 0);
        $last = date("n-j-G-i", $last)
                    |> (fn($x) => DateTimeImmutable::createFromFormat("n-j-G-i", $x))
                    |> Date::fromDateTime(...);

        try {
            $w = Date::interval($last, Date::now())
                |> (fn($x) => array_slice($x, 1)); // ignore last, as the scheduler already ran for that date
        } catch (DateMalformedStringException $e) {
            throw new GoralysRuntimeException("Encountered date string format problem: {$e->getMessage()}");
        }

        file_put_contents($f, time());
        return array_map(fn (JobSchedule $js) => $js->job, array_filter(
            $jobs,
            function (JobSchedule $js) use ($w, $skipCheck) {
                $s = $js->getSchedule();

                return array_any($w, fn($t) =>
                in_array($t->month->value, $s->months)
                && in_array($t->day, $s->days)
                && in_array($t->hour, $s->hours)
                && $t->minute === $s->minute)
                || $skipCheck;
            }
        ));
    }
}
