# Laravel Route Sweep

[![Latest Version on Packagist](https://img.shields.io/packagist/v/rodrigueskaua/laravel-route-sweep.svg?style=flat-square)](https://packagist.org/packages/rodrigueskaua/laravel-route-sweep)
[![Tests](https://img.shields.io/github/actions/workflow/status/rodrigueskaua/laravel-route-sweep/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/rodrigueskaua/laravel-route-sweep/actions/workflows/run-tests.yml)
[![License](https://img.shields.io/packagist/l/rodrigueskaua/laravel-route-sweep.svg?style=flat-square)](LICENSE.md)

See which routes of your Laravel app are slow, run too many queries or fail, without waiting for real traffic.

```bash
php artisan route:sweep --user=1 --html=sweep.html
```

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="art/report-dark.png">
  <img src="art/report-light.png" alt="HTML report with the time, queries, repeated queries and size of each route">
</picture>

A sweep here means one pass over every route of the app. The command sends a request to every `GET` route inside the same process, as the user you choose, and measures what happened: time, number of queries, queries that repeat (the usual sign of an N+1), response size and memory. It prints a table, can write a self-contained HTML report, and can fail a CI job when a route goes over a budget.

## Why

Telescope, Debugbar, Clockwork and Pulse show what your app did on the requests it received. That is the right tool for most investigations, but a route nobody opened yet shows nothing, and a slow route is only noticed when someone suffers it.

This package goes the other way: it makes the requests itself, one route at a time, so a whole app can be checked in a minute and the same check can run on every pull request.

Other tools cover parts of this. [`beyondcode/laravel-query-detector`](https://github.com/beyondcode/laravel-query-detector) finds N+1 queries on the requests you make yourself, and [`laravel-query-budget`](https://github.com/yagnang-vyas/laravel-query-budget) lets you assert query counts in a test or a middleware. They are good choices when you know which routes to watch. I did not find one that visits every route by itself and puts the result in one report, so I wrote this one.

## Requirements

| Package | PHP | Laravel |
|---|---|---|
| 1.x | 8.2+ | 12.x, 13.x |

## Installation

```bash
composer require rodrigueskaua/laravel-route-sweep --dev
```

The service provider is discovered automatically. To change the defaults, publish the config:

```bash
php artisan vendor:publish --tag=route-sweep-config
```

## Usage

```bash
php artisan route:sweep
```

```
 INFO  Sweeping 8 routes without a user.

+----------------------+--------+--------+---------+----------+---------+
| Route                | Status | Time   | Queries | Repeated | Size    |
+----------------------+--------+--------+---------+----------+---------+
| dashboard            | 200    | 128 ms | 3       | -        | 1.1 KB  |
| export/{month}       | 200    | 16 ms  | 1       | -        | 1.2 MB  |
| customers            | 200    | 2 ms   | 41      | 40x      | 1.4 KB  |
| reports/legacy       | 500    | 0 ms   | 1       | -        | 0.0 KB  |
+----------------------+--------+--------+---------+----------+---------+

 ERROR  2 routes need attention:

  customers
    - 41 queries is over the 15 budget
  reports/legacy
    - responded 500 (DivisionByZeroError: Division by zero)
```

The HTML report opens on one sentence (how many routes need attention), the list of those routes with the reason for each, and a plot with one point per route (time against queries), where the routes that need attention are named. Below comes the table with every route. Select a route, in the table or on the plot, to see its details in a panel on the right: the queries that repeated and the file and line that ran them, the exception of a `5xx`, and the time spent in the database. `/` focuses the filter, the arrow keys move between routes and `Esc` closes the panel. The theme follows your system, and a button switches between system, light and dark. With `--baseline`, it also shows how many queries each route gained or lost since that audit.

### Options

| Option | What it does |
|---|---|
| `--user=` | Id or e-mail of the user to authenticate as. Without it, routes run as a guest. |
| `--guard=` | Guard to authenticate on, for example `sanctum`. |
| `--only=` / `--except=` | Routes to include or skip. Wildcards work and the option can be repeated. |
| `--param=name=value` | Value for a route parameter. Can be repeated. |
| `--runs=` | Requests sent to each route. The time shown is the median. |
| `--max-time=` `--max-queries=` `--max-repeated=` `--max-size=` | Budgets. A route over any of them fails the command. |
| `--baseline=` `--save-baseline=` | Compare with a saved run, or save this one. |
| `--html=` `--json=` | Write the HTML report or the raw results. |
| `--open` | Open the HTML report in the browser when it is ready. |
| `--top=` | Rows printed in the terminal, slowest first. `0` prints all. |
| `--url=` | Base URL of the requests, instead of `app.url`. Needed when routes are bound to a domain. |
| `--locale=` | Language of the terminal output and the report: `en` or `pt_BR`. Defaults to `ROUTE_SWEEP_LOCALE`, then the app locale. |
| `-v` | Also lists the routes that were skipped and why. |

### Languages

English and Brazilian Portuguese ship with the package. To change a wording or add a language, publish the files and edit them:

```bash
php artisan vendor:publish --tag=route-sweep-lang
```

### Route parameters

A parameter is filled in this order:

1. A value from `--param` or from `parameters` in the config. Use `name` for every route, or `uri:name` for one route.
2. For a route model binding, the first record of that model.
3. Otherwise the route is skipped, and `-v` tells you which parameter it needed.

### Budgets

Set budgets in `config/route-sweep.php`, with an override for the routes that deserve a different limit:

```php
'budgets' => [
    'time' => 300,        // ms
    'queries' => 25,
    'repeated' => 5,      // the same query running this many times
    'size' => 512,        // KB
    'routes' => [
        'reports/*' => ['time' => 2000],
    ],
],
```

A route that answers with a `5xx` always counts as a failure.

### Use it in CI

Time depends on the machine, but the number of queries does not. A baseline fails the build only when a route got worse than it was, so you do not have to fix everything before starting:

```bash
php artisan route:sweep --user=1 --save-baseline=route-sweep.json   # once, committed
php artisan route:sweep --user=1 --baseline=route-sweep.json         # on every pull request
```

A route fails when it runs more queries than the baseline, repeats a query more times, or becomes slower than the accepted `--tolerance` (30% by default, and at least 20 ms).

```yaml
- run: php artisan migrate --seed
- run: php artisan route:sweep --user=1 --baseline=route-sweep.json --html=sweep.html
- uses: actions/upload-artifact@v4
  if: always()
  with:
    path: sweep.html
```

## How it works

- Routes come from the router, so it works with closures, controllers, route groups and domains.
- Each request goes through the HTTP kernel with the middleware of the route, except the throttle middleware (configurable), so repeated requests are not answered with `429`.
- The first request of each route gives the number of queries, the repeated queries and the memory. The time is the median of all requests, and the report also shows the time of the first one.
- A query counts as repeated when the same SQL runs `repeated_threshold` times or more (3 by default). The report points to the first file in your application that ran it.
- A `5xx` shows the exception that caused it, taken from the log event that Laravel fires.
- The HTML report is one file: scripts, styles and fonts are inside it, so it opens offline and under a strict Content-Security-Policy. It was checked with axe-core in both themes.
- Requests are sent with `Accept: application/json`, so protected routes answer `401` instead of redirecting. Change it in `headers`. A route that answers `401` or `403` is not available to this user, so it is listed as skipped (see `-v`) and left out of the numbers.

### Authentication

`--user` takes the id or the e-mail of a user from the provider of the guard in use. The package puts that user on the guard with `setUser()` and sends the requests through the normal HTTP kernel, so your middleware, policies and gates run as they would for that user.

```bash
php artisan route:sweep --user=1                       # default guard
php artisan route:sweep --user=ana@example.com --guard=sanctum
```

- Session guards and Sanctum are covered by the tests. Sanctum token abilities (`abilities:`, `ability:`) pass, because the user gets a token with every ability.
- Any guard that accepts `setUser()` should work the same way. Passport scopes get the same treatment when `Laravel\Passport\TransientToken` exists, but that path is not tested.
- A route that answers `401` or `403` is not available to that user. It is listed as skipped and left out of the numbers.
- Authentication that reads something from the request itself, such as a signed header or an API key checked by a custom middleware, is not simulated. Add the header in `headers` in the config.

### Multi-tenant apps

The command runs against whatever tenant is active, and it builds the URLs from `app.url`, or from `--url` when you pass it. With `stancl/tenancy`, run it inside the tenant and give the tenant domain:

```bash
php artisan tenants:run route:sweep --tenants=acme \
    --option="user=1" --option="guard=sanctum" --option="url=https://acme.example.test"
```

### Rate limiting

Throttle middleware is turned off while it runs, so the requests are not blocked. It is found by name (`throttle`, `ThrottleRequests`). If your app limits requests with a middleware of its own, add its class to `without_middleware` in the config.

## Things to know

- **Run it against a local or staging copy.** A `GET` route should not change anything, but some do (an export that dispatches a job, for example). Each request runs inside a database transaction that is rolled back, but that cannot undo a job already queued, a file written or an e-mail sent. For that reason the command refuses to run in `production` unless you pass `--force`.
- Only the default database connection is rolled back.
- It runs in one process, without a web server or a network, so absolute times are lower than what a user sees. Use them to compare routes with each other and with a previous run, not as a promise.
- Repeated queries are a hint, not a verdict. Some of them are intended.
- It does not replace a profiler. It tells you where to look.

## Testing

```bash
composer test
composer analyse
composer format
```

`php art/demo.php` runs the command against a small demo app and writes the report used above.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## Credits

- [Kauã Rodrigues](https://github.com/rodrigueskaua)
- The report embeds [Figtree](https://github.com/erikdkennedy/figtree) under the SIL Open Font License, and the license is in `resources/fonts`. Code uses the system monospace font.

## License

The MIT License (MIT). See [License File](LICENSE.md).
