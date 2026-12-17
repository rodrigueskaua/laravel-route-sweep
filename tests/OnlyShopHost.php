<?php

namespace RodriguesKaua\RouteSweep\Tests;

use Closure;
use Illuminate\Http\Request;

class OnlyShopHost
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort_unless($request->getHost() === 'shop.example.test', 404);

        return $next($request);
    }
}
