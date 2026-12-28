<?php

use Goralys\App\Cron\Cron;
use Goralys\Kernel\GoralysKernel;

Cron::job('purge-rate-limits', fn(GoralysKernel $kernel) => $kernel->rateLimiter->purge(3600 * 24))
    ->schedule()
    ->daily()
    ->at(00, 30);
