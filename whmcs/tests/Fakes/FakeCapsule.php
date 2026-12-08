<?php

/**
 * Just enough of WHMCS's Capsule (Laravel's query builder) and localAPI() to run WhmcsCatalogStore against tables in
 * memory: where, whereIn, whereNotIn, orderBy, get, first, value, exists, pluck, max, insert, insertGetId, update and
 * delete (both answering the rows changed, as Laravel does), updateOrInsert, and a schema that knows columns, defaults
 * and unique keys. Loaded only by the tests that need it.
 */

declare(strict_types=1);

namespace WHMCS\Database {

    use Clouduxe\BillingModules\Whmcs\Tests\Fakes\FakeConnection;
    use Clouduxe\BillingModules\Whmcs\Tests\Fakes\FakeDb;
    use Clouduxe\BillingModules\Whmcs\Tests\Fakes\FakeQuery;
    use Clouduxe\BillingModules\Whmcs\Tests\Fakes\FakeSchema;

    if (!class_exists(Capsule::class, false)) {
        final class Capsule
        {
            public static function table(string $name): FakeQuery
            {
                return new FakeQuery(FakeDb::$current, $name);
            }

            public static function schema(): FakeSchema
            {
                return new FakeSchema(FakeDb::$current);
            }

            public static function connection(): FakeConnection
            {
                return new FakeConnection(FakeDb::$current);
            }
        }
    }
}

namespace {

    use Clouduxe\BillingModules\Whmcs\Tests\Fakes\FakeDb;

    if (!function_exists('localAPI')) {
        function localAPI(string $command, array $params = []): array
        {
            $handler = FakeDb::$current->api;
            return $handler === null ? ['result' => 'error', 'message' => 'no local API here'] : $handler($command, $params);
        }
    }
}

namespace Clouduxe\BillingModules\Whmcs\Tests\Fakes {

    final class FakeDb
    {
        public static FakeDb $current;

        /** @var array<string, list<array<string, mixed>>> */
        public array $rows = [];
        /** @var array<string, list<string>> */
        public array $columns = [];
        /** @var array<string, array<string, mixed>> */
        public array $defaults = [];
        /** @var array<string, list<list<string>>> */
        public array $unique = [];
        /** @var array<string, int> */
        public array $nextId = [];
        /** @var \Closure(string, array): array|null */
        public ?\Closure $api = null;
        /** @var array<string, string> table => the engine its create asked for */
        public array $engines = [];
        public string $databaseName = 'whmcs';

        public function table(string $name, array $columns, array $defaults = []): void
        {
            $this->columns[$name] = $columns;
            $this->defaults[$name] = $defaults;
            $this->rows[$name] ??= [];
        }

        /** @return array<string, mixed>|null */
        public function find(string $table, int $id): ?array
        {
            foreach ($this->rows[$table] ?? [] as $r) {
                if ((int) ($r['id'] ?? 0) === $id) {
                    return $r;
                }
            }
            return null;
        }
    }

    /** Laravel's connection()->transaction(): the closure's writes are undone when it throws, and the error passed on. */
    final class FakeConnection
    {
        public function __construct(private readonly FakeDb $db)
        {
        }

        public function getDatabaseName(): string
        {
            return $this->db->databaseName;
        }

        public function transaction(\Closure $work): mixed
        {
            $rows = $this->db->rows;
            $nextId = $this->db->nextId;
            try {
                return $work();
            } catch (\Throwable $e) {
                $this->db->rows = $rows;
                $this->db->nextId = $nextId;
                throw $e;
            }
        }
    }

    final class FakeCollection implements \IteratorAggregate
    {
        public function __construct(private readonly array $items)
        {
        }

        public function all(): array
        {
            return $this->items;
        }

        public function getIterator(): \ArrayIterator
        {
            return new \ArrayIterator($this->items);
        }
    }

    final class FakeQuery
    {
        /** @var list<\Closure(array): bool> */
        private array $wheres = [];
        /** @var list<array{string, string}> */
        private array $orders = [];

        public function __construct(private readonly FakeDb $db, private readonly string $table)
        {
        }

        public function where(string $column, mixed $op, mixed $value = null): self
        {
            if (func_num_args() === 2) {
                $value = $op;
                $op = '=';
            }
            $this->wheres[] = static function (array $r) use ($column, $op, $value): bool {
                $v = $r[$column] ?? null;
                return match ($op) {
                    '=' => (string) $v === (string) $value,
                    '>' => (float) $v > (float) $value,
                    'like' => preg_match(self::likePattern((string) $value), (string) $v) === 1,
                    default => throw new \LogicException('operator ' . $op),
                };
            };
            return $this;
        }

        public function whereIn(string $column, array $values): self
        {
            $values = array_map('strval', $values);
            $this->wheres[] = static fn (array $r): bool => in_array((string) ($r[$column] ?? ''), $values, true);
            return $this;
        }

        public function whereNotIn(string $column, array $values): self
        {
            $values = array_map('strval', $values);
            $this->wheres[] = static fn (array $r): bool => !in_array((string) ($r[$column] ?? ''), $values, true);
            return $this;
        }

        public function orderBy(string $column, string $direction = 'asc'): self
        {
            $this->orders[] = [$column, strtolower($direction)];
            return $this;
        }

        public function get(array $columns = ['*']): FakeCollection
        {
            return new FakeCollection(array_map(static fn (array $r): object => (object) $r, $this->matching()));
        }

        public function first(array $columns = ['*']): ?object
        {
            $rows = $this->matching();
            return $rows === [] ? null : (object) $rows[0];
        }

        public function value(string $column): mixed
        {
            $rows = $this->matching();
            return $rows === [] ? null : ($rows[0][$column] ?? null);
        }

        public function exists(): bool
        {
            return $this->matching() !== [];
        }

        public function pluck(string $column): FakeCollection
        {
            return new FakeCollection(array_map(static fn (array $r): mixed => $r[$column] ?? null, $this->matching()));
        }

        public function max(string $column): mixed
        {
            $values = array_map(static fn (array $r): mixed => $r[$column] ?? null, $this->matching());
            return $values === [] ? null : max($values);
        }

        public function insert(array $row): bool
        {
            $this->insertGetId($row);
            return true;
        }

        public function insertGetId(array $row): int
        {
            if (!isset($this->db->columns[$this->table])) {
                throw new \RuntimeException('no table ' . $this->table);
            }
            foreach (array_keys($row) as $c) {
                if (!in_array($c, $this->db->columns[$this->table], true)) {
                    throw new \RuntimeException('no column ' . $this->table . '.' . $c);
                }
            }
            $row += $this->db->defaults[$this->table];
            if (in_array('id', $this->db->columns[$this->table], true) && !isset($row['id'])) {
                $row['id'] = $this->db->nextId[$this->table] = ($this->db->nextId[$this->table] ?? 0) + 1;
            }
            foreach ($this->db->unique[$this->table] ?? [] as $key) {
                foreach ($this->db->rows[$this->table] as $r) {
                    $same = true;
                    foreach ($key as $c) {
                        $same = $same && (string) ($r[$c] ?? '') === (string) ($row[$c] ?? '');
                    }
                    if ($same) {
                        throw new \RuntimeException('Duplicate entry for key ' . implode(',', $key));
                    }
                }
            }
            $this->db->rows[$this->table][] = $row;
            return (int) ($row['id'] ?? 0);
        }

        public function update(array $values): int
        {
            $n = 0;
            foreach ($this->db->rows[$this->table] as $i => $r) {
                if ($this->matches($r)) {
                    foreach (array_keys($values) as $c) {
                        if (!in_array($c, $this->db->columns[$this->table], true)) {
                            throw new \RuntimeException('no column ' . $this->table . '.' . $c);
                        }
                    }
                    $this->db->rows[$this->table][$i] = array_replace($r, $values);
                    $n++;
                }
            }
            return $n;
        }

        public function delete(): int
        {
            $kept = [];
            $n = 0;
            foreach ($this->db->rows[$this->table] as $r) {
                if ($this->matches($r)) {
                    $n++;
                } else {
                    $kept[] = $r;
                }
            }
            $this->db->rows[$this->table] = $kept;
            return $n;
        }

        public function updateOrInsert(array $where, array $values): bool
        {
            $q = new self($this->db, $this->table);
            foreach ($where as $c => $v) {
                $q->where($c, $v);
            }
            if ($q->exists()) {
                $q->update($values);
            } else {
                $q->insert($where + $values);
            }
            return true;
        }

        /** @return list<array<string, mixed>> */
        private function matching(): array
        {
            $rows = array_values(array_filter($this->db->rows[$this->table] ?? [], fn (array $r): bool => $this->matches($r)));
            foreach (array_reverse($this->orders) as [$column, $dir]) {
                usort($rows, static fn (array $a, array $b): int => ($dir === 'desc' ? -1 : 1) * (($a[$column] ?? null) <=> ($b[$column] ?? null)));
            }
            return $rows;
        }

        private function matches(array $r): bool
        {
            foreach ($this->wheres as $w) {
                if (!$w($r)) {
                    return false;
                }
            }
            return true;
        }

        private static function likePattern(string $like): string
        {
            $out = '';
            $len = strlen($like);
            for ($i = 0; $i < $len; $i++) {
                $ch = $like[$i];
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= preg_quote($like[++$i], '/');
                } elseif ($ch === '%') {
                    $out .= '.*';
                } elseif ($ch === '_') {
                    $out .= '.';
                } else {
                    $out .= preg_quote($ch, '/');
                }
            }
            return '/\A' . $out . '\z/s';
        }
    }

    final class FakeSchema
    {
        public function __construct(private readonly FakeDb $db)
        {
        }

        public function hasTable(string $name): bool
        {
            return isset($this->db->columns[$name]);
        }

        public function create(string $name, \Closure $define): void
        {
            $bp = new FakeBlueprint();
            $define($bp);
            $columns = [];
            $defaults = [];
            foreach ($bp->columns as $c) {
                $columns[] = $c->name;
                if ($c->hasDefault) {
                    $defaults[$c->name] = $c->default;
                }
                if ($c->unique) {
                    $bp->unique[] = [$c->name];
                }
            }
            $this->db->table($name, $columns, $defaults);
            $this->db->unique[$name] = $bp->unique;
            $this->db->engines[$name] = $bp->engine;
        }

        /** @return list<string> */
        public function getColumnListing(string $name): array
        {
            return $this->db->columns[$name] ?? [];
        }

        public function hasColumn(string $name, string $column): bool
        {
            return in_array($column, $this->db->columns[$name] ?? [], true);
        }

        /** Adds the columns $define declares to an existing table, as Laravel's Schema::table() does. */
        public function table(string $name, \Closure $define): void
        {
            $bp = new FakeBlueprint();
            $define($bp);
            foreach ($bp->columns as $c) {
                $this->db->columns[$name][] = $c->name;
                if ($c->hasDefault) {
                    $this->db->defaults[$name][$c->name] = $c->default;
                }
            }
        }
    }

    final class FakeBlueprint
    {
        /** Laravel's $table->engine: the storage engine asked for, '' for the server's default. */
        public string $engine = '';
        /** @var list<FakeColumn> */
        public array $columns = [];
        /** @var list<list<string>> */
        public array $unique = [];

        public function unique(array $columns): void
        {
            $this->unique[] = $columns;
        }

        public function __call(string $type, array $args): FakeColumn
        {
            $c = new FakeColumn((string) $args[0]);
            if ($type === 'increments') {
                $c->unique = true;
            }
            $this->columns[] = $c;
            return $c;
        }
    }

    final class FakeColumn
    {
        public bool $hasDefault = false;
        public mixed $default = null;
        public bool $unique = false;

        public function __construct(public readonly string $name)
        {
        }

        public function default(mixed $v): self
        {
            $this->hasDefault = true;
            $this->default = $v;
            return $this;
        }

        public function unique(): self
        {
            $this->unique = true;
            return $this;
        }

        public function nullable(): self
        {
            return $this;
        }

        public function primary(): self
        {
            $this->unique = true;
            return $this;
        }
    }
}
