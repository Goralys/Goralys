<?php

namespace Goralys\App\Cron\Options;

use Goralys\App\Context\Context;
use Goralys\Kernel\GoralysKernel;

final readonly class RunOption implements Interfaces\OptionInterface
{
    public const string NAME = "run";

    public function __construct(string ...$params)
    {
    }

    public function handle(string $school, GoralysKernel $kernel, callable $next): void
    {
        $next($kernel);
    }

    /**
     * Sets the jobs to run only once.
     * @return void
     */
    public function before(): void
    {
        Context::$CURRENT->jobs->runOnce = true;
    }

    /**
     * Returns a preconfigured set of params and the name of the option (db) to connect to the database before running
     * the job.
     * @return string[] The preconfigured name and param to connect to the databse.
     */
    public static function once(): array
    {
        return [self::NAME];
    }

    /**
     * Resets the "run once" flag after the job is finished.
     * @return void
     */
    public function post(): void
    {
        Context::$CURRENT->jobs->runOnce = false;
    }
}
