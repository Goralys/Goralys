<?php

namespace Goralys\App\Cron\Options\Interfaces;

use Goralys\Kernel\GoralysKernel;

interface OptionInterface
{
    /**
     * @param string ...$params The configurable parameters of the option (if applicable)
     */
    public function __construct(string ...$params);

    /**
     * The option's logic to run before the job.
     * @param string $school The code of the school that the job is currently running for.
     * @param GoralysKernel $kernel The kernel used to centralze the helpers.
     * @param callable $next The next option to run.
     * @return void
     */
    public function handle(string $school, GoralysKernel $kernel, callable $next): void;

    /**
     * Runs when the option is resolved inside the job dispatcher.
     * @return void
     */
    public function before(): void;

    /**
     * Runs after the job is finished.
     * @return void
     */
    public function post(): void;
}
