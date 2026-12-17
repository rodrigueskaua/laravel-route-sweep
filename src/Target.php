<?php

namespace RodriguesKaua\RouteSweep;

use Illuminate\Routing\Route;

final readonly class Target
{
    public function __construct(
        public string $uri,
        public ?string $name,
        public string $action,
        public ?string $url,
        public ?string $skipped = null,
        public ?Route $route = null,
    ) {}
}
