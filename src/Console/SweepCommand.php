<?php

namespace RodriguesKaua\RouteSweep\Console;

use Illuminate\Auth\AuthManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use RodriguesKaua\RouteSweep\Baseline;
use RodriguesKaua\RouteSweep\Budgets;
use RodriguesKaua\RouteSweep\Format;
use RodriguesKaua\RouteSweep\HtmlReport;
use RodriguesKaua\RouteSweep\QueryCollector;
use RodriguesKaua\RouteSweep\Result;
use RodriguesKaua\RouteSweep\RouteResolver;
use RodriguesKaua\RouteSweep\Sweeper;
use RodriguesKaua\RouteSweep\Target;

class SweepCommand extends Command
{
    protected $signature = 'route:sweep
        {--user= : Id or e-mail of the user to authenticate as}
        {--guard= : Guard to authenticate on}
        {--only=* : Only routes whose URI matches (wildcards allowed)}
        {--except=* : Skip routes whose URI matches}
        {--param=* : Value for a route parameter, as name=value}
        {--url= : Base URL of the requests, instead of app.url}
        {--runs= : Requests sent to each route}
        {--max-time= : Time budget per route, in milliseconds}
        {--max-queries= : Query budget per route}
        {--max-repeated= : How many times the same query may repeat in a route}
        {--max-size= : Response size budget per route, in KB}
        {--baseline= : Fail when a route got worse than this saved run}
        {--tolerance=30 : Time increase accepted against the baseline, in percent}
        {--save-baseline= : Save the result of this run as a baseline}
        {--html= : Write a self-contained HTML report to this path}
        {--open : Open the HTML report in the browser}
        {--json= : Write the results as JSON to this path}
        {--top=25 : Routes shown in the terminal, slowest first (0 for all)}
        {--locale= : Language of the output, for example pt_BR}
        {--force : Run even when the application is in production}';

    protected $description = 'Sweep every GET route: time, queries, repeated queries and size';

    public function handle(
        Kernel $kernel,
        Router $router,
        DatabaseManager $db,
        AuthManager $auth,
        Repository $config,
        QueryCollector $queries,
    ): int {
        $previous = $this->laravel->getLocale();
        $locale = $this->stringOption('locale') ?? $this->nullable($config->get('route-sweep.locale'));

        if ($locale !== null) {
            $this->laravel->setLocale($locale);
        }

        try {
            return $this->perform($kernel, $router, $db, $auth, $config, $queries);
        } finally {
            $this->laravel->setLocale($previous);
        }
    }

    private function perform(
        Kernel $kernel,
        Router $router,
        DatabaseManager $db,
        AuthManager $auth,
        Repository $config,
        QueryCollector $queries,
    ): int {
        if ($this->laravel->isProduction() && ! $this->option('force')) {
            $this->components->error(trans('route-sweep::messages.production_refused'));

            return self::FAILURE;
        }

        $config->set('session.driver', 'array');

        $guard = $this->stringOption('guard') ?? $this->nullable($config->get('route-sweep.guard'));
        $user = $this->resolveUser($auth, $guard);

        if ($this->option('user') !== null && $user === null) {
            return self::FAILURE;
        }

        $baseline = null;

        if (($path = $this->stringOption('baseline')) !== null) {
            try {
                $baseline = Baseline::load($path);
            } catch (InvalidArgumentException) {
                $this->components->error(trans('route-sweep::messages.baseline_unreadable', ['path' => $path]));

                return self::FAILURE;
            }
        }

        $resolver = new RouteResolver(
            $router,
            $this->stringOption('url') ?? (string) $config->get('app.url', 'http://localhost'),
            array_values(array_map('strval', (array) $config->get('route-sweep.except', []))),
            $this->parameters($config),
        );

        $targets = $resolver->targets($this->listOption('only'), $this->listOption('except'));

        $sweeper = new Sweeper(
            $kernel,
            $router,
            $db,
            $auth,
            $queries,
            array_map('strval', (array) $config->get('route-sweep.headers', [])),
            array_values(array_map('strval', (array) $config->get('route-sweep.without_middleware', []))),
            (int) $config->get('route-sweep.repeated_threshold', 3),
            (bool) $config->get('route-sweep.rollback', true),
        );

        $runs = (int) ($this->option('runs') ?: $config->get('route-sweep.runs', 3));
        $results = [];
        $skipped = [];

        $sweepable = count(array_filter($targets, fn (Target $target) => $target->skipped === null));

        $this->components->info($user !== null
            ? trans_choice('route-sweep::messages.sweeping_as', $sweepable, ['user' => $this->describe($user)])
            : trans_choice('route-sweep::messages.sweeping_guest', $sweepable));

        $bar = $this->output->isDecorated() ? $this->output->createProgressBar(count($targets)) : null;
        $bar?->setFormat(' %current%/%max% [%bar%] %message%');
        $bar?->setMessage('');

        foreach ($targets as $target) {
            $bar?->setMessage($target->uri);
            $bar?->advance();

            if ($target->skipped !== null) {
                $skipped[] = $target;

                continue;
            }

            $result = $sweeper->sweep($target, $user, $guard, $runs);

            if (in_array($result->status, [401, 403], true)) {
                $skipped[] = new Target($target->uri, $target->name, $target->action, $target->url, trans('route-sweep::messages.forbidden', ['status' => $result->status]), $target->route);

                continue;
            }

            $results[] = $result;
        }

        if ($bar !== null) {
            $bar->finish();
            $this->newLine(2);
        }

        usort($results, fn (Result $a, Result $b) => $b->timeMs <=> $a->timeMs);

        $this->render($results, $skipped);

        if (($path = $this->stringOption('save-baseline')) !== null) {
            Baseline::save($path, $results);
            $this->components->info(trans('route-sweep::messages.baseline_saved', ['path' => $path]));
        }

        if (($path = $this->stringOption('json')) !== null) {
            file_put_contents($path, json_encode(array_map(fn (Result $r) => $r->toArray(), $results), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
        }

        $problems = $this->problems($results, $config, $baseline);

        if (($path = $this->stringOption('html')) !== null) {
            file_put_contents($path, (new HtmlReport)->render($results, $skipped, $problems, [
                'app' => (string) $config->get('app.name', 'Laravel'),
                'user' => $user ? $this->describe($user) : null,
                'runs' => $runs,
                'generated_at' => date('Y-m-d H:i'),
                'locale' => str_replace('_', '-', $this->laravel->getLocale()),
                'threshold' => (int) $config->get('route-sweep.repeated_threshold', 3),
                'budget_time' => is_numeric($this->budgets($config)['time'] ?? null) ? (float) $this->budgets($config)['time'] : null,
            ], $this->previousValues($results, $baseline)));
            $this->components->info(trans('route-sweep::messages.html_written', ['path' => $path]));

            if ($this->option('open')) {
                $this->open($path);
            }
        }

        return $this->conclude($problems);
    }

    /**
     * @param  list<Result>  $results
     * @param  list<Target>  $skipped
     */
    private function render(array $results, array $skipped): void
    {
        $limit = (int) $this->option('top');
        $shown = $limit > 0 ? array_slice($results, 0, $limit) : $results;

        $this->table(
            array_map(fn (string $key) => trans('route-sweep::messages.col_'.$key), ['route', 'status', 'time', 'queries', 'repeated', 'size']),
            array_map(fn (Result $r) => [
                $r->uri,
                $r->failed() ? "<fg=red>{$r->status}</>" : ($r->status >= 400 ? "<fg=yellow>{$r->status}</>" : (string) $r->status),
                $this->colourTime($r->timeMs),
                (string) $r->queries,
                $r->repeated > 0 ? "<fg=yellow>{$r->repeated}x</>" : '-',
                $this->size($r->sizeBytes),
            ], $shown)
        );

        $this->summary($results);

        if (count($results) > count($shown)) {
            $this->line('  <fg=gray>'.trans_choice('route-sweep::messages.more_routes', count($results) - count($shown)).'</>');
        }

        if ($skipped !== []) {
            $this->line('  <fg=gray>'.trans_choice('route-sweep::messages.skipped_routes', count($skipped)).'</>');

            if ($this->output->isVerbose()) {
                foreach ($skipped as $target) {
                    $this->line("    {$target->uri}: {$target->skipped}");
                }
            }
        }
    }

    /**
     * @param  list<Result>  $results
     */
    private function summary(array $results): void
    {
        if ($results === []) {
            return;
        }

        $times = array_map(fn (Result $r) => $r->timeMs, $results);
        sort($times);

        $repeated = count(array_filter($results, fn (Result $r) => $r->repeated > 0));
        $errors = count(array_filter($results, fn (Result $r) => $r->failed()));

        $parts = [
            trans_choice('route-sweep::messages.sum_routes', count($results)),
            trans('route-sweep::messages.sum_median', ['value' => $this->formatMs($times[intdiv(count($times), 2)])]),
            trans('route-sweep::messages.sum_p95', ['value' => $this->formatMs($times[min(count($times) - 1, (int) floor(count($times) * 0.95))])]),
            trans_choice('route-sweep::messages.sum_queries', array_sum(array_map(fn (Result $r) => $r->queries, $results))),
        ];

        if ($repeated > 0) {
            $parts[] = trans_choice('route-sweep::messages.sum_repeated', $repeated);
        }

        if ($errors > 0) {
            $parts[] = trans_choice('route-sweep::messages.sum_errors', $errors);
        }

        $this->line('  '.implode(' · ', $parts));
    }

    /**
     * @param  list<Result>  $results
     * @return array<string, array{queries: int, repeated: int, time_ms: float}>
     */
    private function previousValues(array $results, ?Baseline $baseline): array
    {
        $previous = [];

        foreach ($results as $result) {
            if ($baseline !== null && ($before = $baseline->previous($result)) !== null) {
                $previous[$result->uri] = $before;
            }
        }

        return $previous;
    }

    private function open(string $path): void
    {
        $command = match (PHP_OS_FAMILY) {
            'Darwin' => 'open',
            'Windows' => 'start ""',
            default => 'xdg-open',
        };

        exec($command.' '.escapeshellarg($path).' > /dev/null 2>&1');
    }

    /**
     * @return array<string, mixed>
     */
    private function budgets(Repository $config): array
    {
        $budgets = (array) $config->get('route-sweep.budgets', []);

        foreach (['time' => 'max-time', 'queries' => 'max-queries', 'repeated' => 'max-repeated', 'size' => 'max-size'] as $key => $option) {
            if (is_numeric($this->option($option))) {
                $budgets[$key] = $this->option($option);
            }
        }

        return $budgets;
    }

    /**
     * @param  list<Result>  $results
     * @return list<array{route: string, reasons: list<string>}>
     */
    private function problems(array $results, Repository $config, ?Baseline $baseline): array
    {
        $budgets = $this->budgets($config);

        $checker = new Budgets($budgets);
        $tolerance = (float) $this->option('tolerance');
        $problems = [];

        foreach ($results as $result) {
            $reasons = $checker->violations($result);

            if ($baseline !== null) {
                $reasons = [...$reasons, ...$baseline->regressions($result, $tolerance)];
            }

            if ($reasons !== []) {
                $problems[] = ['route' => $result->uri, 'reasons' => $reasons];
            }
        }

        return $problems;
    }

    /**
     * @param  list<array{route: string, reasons: list<string>}>  $problems
     */
    private function conclude(array $problems): int
    {
        if ($problems === []) {
            $this->components->info(trans('route-sweep::messages.no_problems'));

            return self::SUCCESS;
        }

        $this->components->error(trans_choice('route-sweep::messages.needs_attention', count($problems)));

        foreach ($problems as $problem) {
            $this->line("  <fg=red>{$problem['route']}</>");

            foreach ($problem['reasons'] as $reason) {
                $this->line("    - {$reason}");
            }
        }

        return self::FAILURE;
    }

    private function resolveUser(AuthManager $auth, ?string $guard): ?Authenticatable
    {
        $identifier = $this->stringOption('user');

        if ($identifier === null) {
            return null;
        }

        $provider = $this->userProvider($auth, $guard);

        if ($provider === null) {
            $this->components->error(trans('route-sweep::messages.no_provider'));

            return null;
        }

        $user = str_contains($identifier, '@')
            ? $provider->retrieveByCredentials(['email' => $identifier])
            : $provider->retrieveById($identifier);

        if ($user === null) {
            $this->components->error(trans('route-sweep::messages.no_user', ['identifier' => $identifier]));
        }

        return $user;
    }

    private function userProvider(AuthManager $auth, ?string $guard): ?UserProvider
    {
        $name = config('auth.guards.'.($guard ?? $auth->getDefaultDriver()).'.provider')
            ?? config('auth.guards.'.$auth->getDefaultDriver().'.provider')
            ?? 'users';

        return is_string($name) ? $auth->createUserProvider($name) : null;
    }

    private function describe(Authenticatable $user): string
    {
        $label = $user instanceof Model && isset($user->email) ? (string) $user->email : (string) $user->getAuthIdentifier();

        return $label;
    }

    /**
     * @return array<string, scalar>
     */
    private function parameters(Repository $config): array
    {
        $parameters = array_filter((array) $config->get('route-sweep.parameters', []), 'is_scalar');

        foreach ($this->listOption('param') as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $parameters[$name] = $value;
        }

        return $parameters;
    }

    /**
     * @return list<string>
     */
    private function listOption(string $name): array
    {
        return array_values(array_map('strval', (array) $this->option($name)));
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function nullable(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function colourTime(float $ms): string
    {
        $text = $this->formatMs($ms);

        return match (true) {
            $ms >= 1000 => "<fg=red>{$text}</>",
            $ms >= 200 => "<fg=yellow>{$text}</>",
            default => $text,
        };
    }

    private function formatMs(float $ms): string
    {
        return Format::ms($ms);
    }

    private function size(int $bytes): string
    {
        return Format::size($bytes);
    }
}
