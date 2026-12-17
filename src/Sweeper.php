<?php

namespace RodriguesKaua\RouteSweep;

use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class Sweeper
{
    /**
     * @param  array<string, string>  $headers
     * @param  list<string>  $withoutMiddleware
     */
    public function __construct(
        private readonly Kernel $kernel,
        private readonly Router $router,
        private readonly DatabaseManager $db,
        private readonly AuthManager $auth,
        private readonly QueryCollector $queries,
        private readonly array $headers,
        private readonly array $withoutMiddleware,
        private readonly int $repeatedThreshold,
        private readonly bool $rollback,
    ) {}

    public function sweep(Target $target, ?Authenticatable $user, ?string $guard, int $runs): Result
    {
        $this->excludeMiddleware($target->route);

        $times = [];
        $first = null;

        for ($run = 0; $run < max(1, $runs); $run++) {
            $sample = $this->probe((string) $target->url, $user, $guard, $run === 0);
            $times[] = $sample['ms'];
            $first ??= $sample;
        }

        sort($times);
        $median = $times[intdiv(count($times), 2)];

        return new Result(
            uri: $target->uri,
            name: $target->name,
            action: $target->action,
            status: $first['status'],
            timeMs: round($median, 1),
            coldMs: round($first['ms'], 1),
            queries: $first['queries'],
            dbMs: round($first['db'], 1),
            repeated: $first['repeated'],
            repeatedQueries: $first['repeatedQueries'],
            sizeBytes: $first['size'],
            memoryMb: round($first['memory'] / 1048576, 1),
            error: $first['error'],
        );
    }

    /**
     * @return array{status: int, ms: float, queries: int, db: float, repeated: int, repeatedQueries: list<array{sql: string, count: int, ms: float, origin: ?string}>, size: int, memory: int, error: ?string}
     */
    private function probe(string $url, ?Authenticatable $user, ?string $guard, bool $measureQueries): array
    {
        $request = Request::create($url, 'GET');

        foreach ($this->headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        if ($user !== null) {
            $this->auth->shouldUse($guard ?? $this->auth->getDefaultDriver());
            $this->auth->guard($guard)->setUser($user);
            $this->allowEveryAbility($user);
        }

        if ($this->rollback) {
            $this->db->beginTransaction();
        }

        $error = null;
        $status = 500;
        $size = 0;

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $measureQueries ? $this->queries->start() : $this->queries->stop();
        $start = hrtime(true);

        try {
            $response = $this->kernel->handle($request);
            $status = $response->getStatusCode();

            if (! $response instanceof BinaryFileResponse && ! $response instanceof StreamedResponse) {
                $content = (string) $response->getContent();
                $size = strlen($content);

                if ($status >= 500) {
                    $error = $this->queries->exception() ?? $this->describeFailure($content);
                }
            }
        } catch (Throwable $exception) {
            $error = $exception::class.': '.$exception->getMessage();
        }

        $ms = (hrtime(true) - $start) / 1e6;
        $this->queries->stop();
        $memory = max(0, memory_get_peak_usage() - $before);

        if ($this->rollback) {
            while ($this->db->transactionLevel() > 0) {
                $this->db->rollBack();
            }
        }

        return [
            'status' => $status,
            'ms' => $ms,
            'queries' => $this->queries->total(),
            'db' => $this->queries->ms(),
            'repeated' => $measureQueries ? ($this->queries->repeated($this->repeatedThreshold)[0]['count'] ?? 0) : 0,
            'repeatedQueries' => $measureQueries ? $this->queries->repeated($this->repeatedThreshold) : [],
            'size' => $size,
            'memory' => $memory,
            'error' => $error,
        ];
    }

    private function describeFailure(string $content): ?string
    {
        $body = json_decode($content, true);

        if (! is_array($body) || ! is_string($body['message'] ?? null) || $body['message'] === '') {
            return null;
        }

        $exception = is_string($body['exception'] ?? null) ? $body['exception'].': ' : '';
        $where = is_string($body['file'] ?? null) ? ' ('.basename($body['file']).':'.(is_int($body['line'] ?? null) ? $body['line'] : 0).')' : '';

        return $exception.$body['message'].$where;
    }

    private function excludeMiddleware(?Route $route): void
    {
        if ($route === null || $this->withoutMiddleware === []) {
            return;
        }

        $aliases = $this->router->getMiddleware();
        $unwanted = array_map(fn (string $name) => $aliases[$name] ?? $name, $this->withoutMiddleware);
        $excluded = [];

        foreach ($route->gatherMiddleware() as $name) {
            if (! is_string($name)) {
                continue;
            }

            $resolved = (array) MiddlewareNameResolver::resolve($name, $aliases, $this->router->getMiddlewareGroups());

            foreach ($resolved as $middleware) {
                if (! is_string($middleware)) {
                    continue;
                }

                $class = Str::before($middleware, ':');

                foreach ($unwanted as $target) {
                    if (is_a($class, $target, true)) {
                        $excluded[] = $middleware;
                    }
                }
            }
        }

        if ($excluded !== []) {
            $route->withoutMiddleware($excluded);
        }
    }

    private function allowEveryAbility(Authenticatable $user): void
    {
        if (! method_exists($user, 'withAccessToken')) {
            return;
        }

        foreach (['Laravel\\Sanctum\\TransientToken', 'Laravel\\Passport\\TransientToken'] as $token) {
            if (class_exists($token)) {
                $user->withAccessToken(new $token);

                return;
            }
        }
    }
}
