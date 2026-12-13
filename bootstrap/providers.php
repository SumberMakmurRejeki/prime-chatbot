<?php

use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\TestingDatabaseServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    TestingDatabaseServiceProvider::class,
];
