<?php

/**
 * A `$wpdb` for the Unit suite, which has no database: it records every call a service makes and
 * answers reads from queues a test fills.
 *
 * prepare() substitutes its arguments the way wpdb does for these placeholders (%d as an integer,
 * %s quoted), so a test can compare the finished query text. A read with nothing queued answers
 * null, as wpdb does for no row.
 */

declare(strict_types=1);

final class RecordingWpdb
{
    public string $prefix = 'wp_';

    public string $posts = 'wp_posts';

    public string $postmeta = 'wp_postmeta';

    /** @var list<array<int, mixed>> every call, as [method, ...arguments] */
    public array $calls = [];

    /** @var list<mixed> what get_var() answers, in order */
    public array $vars = [];

    /** @var list<mixed> what get_row() answers, in order */
    public array $rows = [];

    /** @var list<mixed> what get_results() answers, in order */
    public array $results = [];

    /** @var ?Closure(string, mixed): mixed answers every read from the method and query, in place of the queues */
    public ?Closure $answer = null;

    public function prepare(string $query, mixed ...$args): string
    {
        $i = 0;

        return (string) preg_replace_callback(
            '/%[ds]/',
            static function (array $m) use (&$i, $args): string {
                $arg = $args[$i++];

                return $m[0] === '%d' ? (string) (int) $arg : "'".addslashes((string) $arg)."'";
            },
            $query
        );
    }

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARSET=utf8mb4';
    }

    public function get_var(mixed $query): mixed
    {
        $this->calls[] = ['get_var', $query];

        return $this->answer ? ($this->answer)('get_var', $query) : array_shift($this->vars);
    }

    public function get_row(mixed $query, mixed $output = null): mixed
    {
        $this->calls[] = ['get_row', $query, $output];

        return $this->answer ? ($this->answer)('get_row', $query) : array_shift($this->rows);
    }

    public function get_results(mixed $query, mixed $output = null): mixed
    {
        $this->calls[] = ['get_results', $query, $output];

        return $this->answer ? ($this->answer)('get_results', $query) : array_shift($this->results);
    }

    public function query(mixed $query): int
    {
        $this->calls[] = ['query', $query];

        return 1;
    }

    /**
     * @param  array<mixed>  $data
     */
    public function insert(string $table, array $data): int
    {
        $this->calls[] = ['insert', $table, $data];

        return 1;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<mixed>  $where
     */
    public function update(string $table, array $data, array $where): int
    {
        $this->calls[] = ['update', $table, $data, $where];

        return 1;
    }

    /**
     * @param  array<mixed>  $where
     */
    public function delete(string $table, array $where): int
    {
        $this->calls[] = ['delete', $table, $where];

        return 1;
    }

    /** @return list<array<int, mixed>> the recorded calls of one method */
    public function of(string $method): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === $method));
    }
}
