<?php

namespace RodriguesKaua\RouteSweep;

use InvalidArgumentException;

final class Baseline
{
    /**
     * @param  array<string, array{queries: int, repeated: int, time_ms: float}>  $routes
     */
    public function __construct(private readonly array $routes) {}

    public static function load(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("Baseline file [{$path}] does not exist.");
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data) || ! is_array($data['routes'] ?? null)) {
            throw new InvalidArgumentException("Baseline file [{$path}] is not valid.");
        }

        return new self($data['routes']);
    }

    /**
     * @param  list<Result>  $results
     */
    public static function save(string $path, array $results): void
    {
        $routes = [];

        foreach ($results as $result) {
            $routes[$result->key()] = [
                'queries' => $result->queries,
                'repeated' => $result->repeated,
                'time_ms' => $result->timeMs,
            ];
        }

        ksort($routes);

        file_put_contents($path, json_encode(['routes' => $routes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL);
    }

    /**
     * @return array{queries: int, repeated: int, time_ms: float}|null
     */
    public function previous(Result $result): ?array
    {
        return $this->routes[$result->key()] ?? null;
    }

    /**
     * @return list<string>
     */
    public function regressions(Result $result, float $timeTolerance): array
    {
        $before = $this->routes[$result->key()] ?? null;

        if ($before === null) {
            return [];
        }

        $regressions = [];

        if ($result->queries > $before['queries']) {
            $regressions[] = trans_choice('route-sweep::messages.reg_queries', $result->queries, ['before' => $before['queries']]);
        }

        if ($result->repeated > $before['repeated'] && $result->repeated > 1) {
            $regressions[] = trans('route-sweep::messages.reg_repeated', ['count' => $result->repeated, 'before' => $before['repeated']]);
        }

        $allowed = $before['time_ms'] * (1 + $timeTolerance / 100);

        if ($result->timeMs > $allowed && $result->timeMs - $before['time_ms'] > 20) {
            $regressions[] = trans('route-sweep::messages.reg_time', ['value' => sprintf('%.0f', $result->timeMs), 'before' => sprintf('%.0f', $before['time_ms'])]);
        }

        return $regressions;
    }
}
