<?php

namespace RodriguesKaua\RouteSweep;

use Illuminate\Support\Str;

final class Budgets
{
    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private readonly array $config) {}

    /**
     * @return list<string>
     */
    public function violations(Result $result): array
    {
        $limits = $this->limitsFor($result->uri);
        $violations = [];

        if ($result->failed()) {
            $violations[] = trans('route-sweep::messages.responded', ['status' => $result->status]).($result->error !== null ? ' ('.$result->error.')' : '');
        }

        if (isset($limits['time']) && $result->timeMs > $limits['time']) {
            $violations[] = trans('route-sweep::messages.over_time', ['value' => sprintf('%.0f', $result->timeMs), 'limit' => sprintf('%.0f', $limits['time'])]);
        }

        if (isset($limits['queries']) && $result->queries > $limits['queries']) {
            $violations[] = trans('route-sweep::messages.over_queries', ['count' => $result->queries, 'limit' => $limits['queries']]);
        }

        if (isset($limits['repeated']) && $result->repeated > $limits['repeated']) {
            $violations[] = trans('route-sweep::messages.over_repeated', ['count' => $result->repeated, 'limit' => $limits['repeated']]);
        }

        if (isset($limits['size']) && $result->sizeBytes / 1024 > $limits['size']) {
            $violations[] = trans('route-sweep::messages.over_size', ['value' => Format::kb($result->sizeBytes / 1024), 'limit' => sprintf('%.0f', $limits['size'])]);
        }

        return $violations;
    }

    /**
     * @return array{time?: float, queries?: int, repeated?: int, size?: float}
     */
    private function limitsFor(string $uri): array
    {
        $limits = $this->normalise($this->config);

        foreach ((array) ($this->config['routes'] ?? []) as $pattern => $override) {
            if (is_array($override) && Str::is((string) $pattern, $uri)) {
                $limits = $this->normalise($override) + $limits;
            }
        }

        return $limits;
    }

    /**
     * @param  array<mixed>  $source
     * @return array{time?: float, queries?: int, repeated?: int, size?: float}
     */
    private function normalise(array $source): array
    {
        $limits = [];

        if (is_numeric($source['time'] ?? null)) {
            $limits['time'] = (float) $source['time'];
        }

        if (is_numeric($source['queries'] ?? null)) {
            $limits['queries'] = (int) $source['queries'];
        }

        if (is_numeric($source['repeated'] ?? null)) {
            $limits['repeated'] = (int) $source['repeated'];
        }

        if (is_numeric($source['size'] ?? null)) {
            $limits['size'] = (float) $source['size'];
        }

        return $limits;
    }
}
