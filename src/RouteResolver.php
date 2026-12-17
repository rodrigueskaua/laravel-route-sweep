<?php

namespace RodriguesKaua\RouteSweep;

use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Reflector;
use Illuminate\Support\Str;

final class RouteResolver
{
    /**
     * @param  list<string>  $except
     * @param  array<string, scalar>  $parameters
     */
    public function __construct(
        private readonly Router $router,
        private readonly string $baseUrl,
        private readonly array $except,
        private readonly array $parameters,
    ) {}

    /**
     * @param  list<string>  $only
     * @param  list<string>  $except
     * @return list<Target>
     */
    public function targets(array $only = [], array $except = []): array
    {
        $except = [...$this->except, ...$except];
        $targets = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || $route->isFallback) {
                continue;
            }

            $uri = $route->uri();

            if ($this->matches($except, $uri) || ($only !== [] && ! $this->matches($only, $uri))) {
                continue;
            }

            $targets[] = $this->target($route);
        }

        usort($targets, fn (Target $a, Target $b) => $a->uri <=> $b->uri);

        return $targets;
    }

    private function target(Route $route): Target
    {
        $uri = $route->uri();
        $name = $route->getName();
        $action = $route->getActionName();
        $values = [];

        foreach ($route->parameterNames() as $parameter) {
            $value = $this->valueFor($route, $parameter);

            if ($value === null) {
                if (in_array($parameter, $route->getOptionalParameterNames(), true)) {
                    continue;
                }

                return new Target($uri, $name, $action, null, trans('route-sweep::messages.needs_value', ['parameter' => $parameter]));
            }

            if ($value instanceof Skip) {
                return new Target($uri, $name, $action, null, $value->reason);
            }

            $values[$parameter] = $value;
        }

        $path = (string) preg_replace_callback(
            '/\{(\w+)\??\}/',
            fn (array $match) => isset($values[$match[1]]) ? rawurlencode((string) $values[$match[1]]) : '',
            $uri
        );

        $host = $route->getDomain();

        $base = $host !== null
            ? $this->scheme().'://'.(string) preg_replace_callback(
                '/\{(\w+)\??\}/',
                fn (array $match) => (string) ($values[$match[1]] ?? $match[1]),
                $host
            )
            : $this->baseUrl;

        return new Target($uri, $name, $action, rtrim($base, '/').'/'.ltrim($path, '/'), null, $route);
    }

    private function valueFor(Route $route, string $parameter): string|int|float|bool|Skip|null
    {
        if (array_key_exists($parameter, $this->parameters)) {
            return $this->parameters[$parameter];
        }

        if (array_key_exists($route->uri().':'.$parameter, $this->parameters)) {
            return $this->parameters[$route->uri().':'.$parameter];
        }

        foreach ($route->signatureParameters(['subClass' => UrlRoutable::class]) as $signature) {
            if ($signature->getName() !== $parameter && Str::snake($signature->getName()) !== $parameter) {
                continue;
            }

            $class = Reflector::getParameterClassName($signature);

            if ($class === null || ! is_subclass_of($class, Model::class)) {
                return null;
            }

            $model = new $class;
            $field = $route->bindingFieldFor($parameter) ?? $model->getRouteKeyName();
            $value = $class::query()->value($field);

            return $value ?? new Skip(trans('route-sweep::messages.no_record', ['model' => $class, 'parameter' => $parameter]));
        }

        return null;
    }

    /**
     * @param  list<string>  $patterns
     */
    private function matches(array $patterns, string $uri): bool
    {
        foreach ($patterns as $pattern) {
            if (Str::is(ltrim($pattern, '/'), $uri)) {
                return true;
            }
        }

        return false;
    }

    private function scheme(): string
    {
        return parse_url($this->baseUrl, PHP_URL_SCHEME) ?: 'http';
    }
}
