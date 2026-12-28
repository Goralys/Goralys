<?php

return function () {
    require __DIR__ . "/Jobs/cache.php"; // first so that cache updates run before everything else
    require __DIR__ . "/Jobs/rate-limits.php";
    require __DIR__ . "/Jobs/user.php";
    require __DIR__ . "/Jobs/template.php";
};
