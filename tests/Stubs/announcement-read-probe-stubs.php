<?php

declare(strict_types=1);

/** Deterministic persistence fixture; tests execute the real repository. */
final class AnnouncementReadProbeDb
{
    public string $last_error = '';
    public mixed $last_result = [];
    public mixed $rows = [];
    public bool $readable = true;
    public int $queries = 0;
    public string $sql = '';
    public array $parameters = [];

    public function prepare(string $sql, mixed ...$values): string
    {
        $this->parameters = $values;
        return $sql;
    }

    public function query(string $sql): int|false
    {
        $this->queries++;
        $this->sql = $sql;
        if (!$this->readable) {
            return false;
        }
        $this->last_result = $this->rows;
        return is_array($this->rows) ? count($this->rows) : 1;
    }

    public function get_row(?string $sql = null): ?object
    {
        if ($sql !== null) { $this->query($sql); }
        return $this->last_result[0] ?? null;
    }

    public function get_results(?string $sql = null): array
    {
        if ($sql !== null) { $this->query($sql); }
        return $this->last_result;
    }

    /** Mirrors the old convenience reader discarding query failure. */
    public function get_col(?string $sql = null): array|false
    {
        if ($sql !== null && $this->query($sql) === false) { return false; }
        return is_array($this->last_result)
            ? array_map(static fn (mixed $row): mixed => is_object($row) ? ($row->ID ?? null) : null, $this->last_result)
            : false;
    }
}
