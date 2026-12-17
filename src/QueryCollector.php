<?php

namespace RodriguesKaua\RouteSweep;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Throwable;

final class QueryCollector
{
    private bool $recording = false;

    /** @var array<string, array{count: int, ms: float, origin: ?string}> */
    private array $signatures = [];

    private ?string $exception = null;

    private int $total = 0;

    private float $ms = 0.0;

    public function __construct(private readonly string $basePath, private readonly string $packagePath) {}

    public function start(): void
    {
        $this->recording = true;
        $this->signatures = [];
        $this->exception = null;
        $this->total = 0;
        $this->ms = 0.0;
    }

    public function stop(): void
    {
        $this->recording = false;
    }

    public function record(QueryExecuted $query): void
    {
        if (! $this->recording) {
            return;
        }

        $this->total++;
        $this->ms += $query->time;

        $signature = $query->sql;

        if (! isset($this->signatures[$signature])) {
            $this->signatures[$signature] = ['count' => 0, 'ms' => 0.0, 'origin' => $this->origin()];
        }

        $this->signatures[$signature]['count']++;
        $this->signatures[$signature]['ms'] += $query->time;
    }

    public function recordLog(MessageLogged $log): void
    {
        $exception = $log->context['exception'] ?? null;

        if ($this->recording && $exception instanceof Throwable && $this->exception === null) {
            $this->exception = $exception::class.': '.$exception->getMessage().' ('.basename($exception->getFile()).':'.$exception->getLine().')';
        }
    }

    public function exception(): ?string
    {
        return $this->exception;
    }

    public function total(): int
    {
        return $this->total;
    }

    public function ms(): float
    {
        return $this->ms;
    }

    /**
     * @return list<array{sql: string, count: int, ms: float, origin: ?string}>
     */
    public function repeated(int $threshold): array
    {
        $repeated = [];

        foreach ($this->signatures as $sql => $data) {
            if ($data['count'] >= $threshold) {
                $repeated[] = ['sql' => $sql] + $data;
            }
        }

        usort($repeated, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return array_slice($repeated, 0, 5);
    }

    private function origin(): ?string
    {
        $vendor = DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR;

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60) as $frame) {
            $file = $frame['file'] ?? null;

            if ($file === null || str_contains($file, $vendor) || str_starts_with($file, $this->packagePath)) {
                continue;
            }

            $path = $this->relative($file);

            return $path.':'.($frame['line'] ?? 0);
        }

        return null;
    }

    private function relative(string $file): string
    {
        foreach ([$this->basePath, (string) getcwd()] as $root) {
            if ($root !== '' && str_starts_with($file, $root.DIRECTORY_SEPARATOR)) {
                return substr($file, strlen($root) + 1);
            }
        }

        return $file;
    }
}
