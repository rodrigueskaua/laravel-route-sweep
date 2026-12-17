<?php

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;

return [

    'runs' => (int) env('ROUTE_SWEEP_RUNS', 3),

    'guard' => env('ROUTE_SWEEP_GUARD'),

    'locale' => env('ROUTE_SWEEP_LOCALE'),

    'headers' => [
        'Accept' => 'application/json',
    ],

    'except' => [
        '_ignition/*',
        '_debugbar/*',
        'telescope/*',
        'horizon/*',
        'pulse/*',
        'livewire/*',
        'sanctum/*',
        'storage/*',
        'broadcasting/*',
        'up',
    ],

    'without_middleware' => [
        'throttle',
        ThrottleRequests::class,
        ThrottleRequestsWithRedis::class,
    ],

    'parameters' => [],

    'rollback' => true,

    'repeated_threshold' => 3,

    'budgets' => [
        'time' => null,
        'queries' => null,
        'repeated' => null,
        'size' => null,
        'routes' => [],
    ],

];
