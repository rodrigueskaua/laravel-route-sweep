<?php

namespace RodriguesKaua\RouteSweep;

final readonly class Skip
{
    public function __construct(public string $reason) {}
}
