<?php

namespace RodriguesKaua\RouteSweep;

final readonly class Result
{
    /**
     * @param  list<array{sql: string, count: int, ms: float, origin: ?string}>  $repeatedQueries
     */
    public function __construct(
        public string $uri,
        public ?string $name,
        public string $action,
        public int $status,
        public float $timeMs,
        public float $coldMs,
        public int $queries,
        public float $dbMs,
        public int $repeated,
        public array $repeatedQueries,
        public int $sizeBytes,
        public float $memoryMb,
        public ?string $error = null,
    ) {}

    public function key(): string
    {
        return 'GET '.$this->uri;
    }

    public function failed(): bool
    {
        return $this->status >= 500;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'uri' => $this->uri,
            'name' => $this->name,
            'action' => $this->action,
            'status' => $this->status,
            'time_ms' => $this->timeMs,
            'cold_ms' => $this->coldMs,
            'queries' => $this->queries,
            'db_ms' => $this->dbMs,
            'repeated' => $this->repeated,
            'repeated_queries' => $this->repeatedQueries,
            'size_bytes' => $this->sizeBytes,
            'memory_mb' => $this->memoryMb,
            'error' => $this->error,
        ];
    }
}
