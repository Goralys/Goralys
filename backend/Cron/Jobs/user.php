<?php

use Goralys\App\Cron\Cron;
use Goralys\App\Cron\Options\DbOption;
use Goralys\App\User\Data\UsernameTable;
use Goralys\Kernel\GoralysKernel;

Cron::job("sync-usernames", function (GoralysKernel $kernel) {
    UsernameTable::forceCacheUse();
    $kernel->users->syncUsernames();
})
    ->option(...DbOption::connect())
    ->schedule()
    ->weekly()
    ->at(0, 30);
