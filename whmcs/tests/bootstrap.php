<?php

declare(strict_types=1);

namespace {
    define('WHMCS', true);

    $GLOBALS['moduleLog'] = [];

    function logModuleCall($module, $action, $requestString, $responseData, $processedData = '', $replaceVars = [])
    {
        $GLOBALS['moduleLog'][] = [
            'module' => $module,
            'action' => $action,
            'request' => $requestString,
            'response' => $responseData,
            'processed' => $processedData,
            'replace' => $replaceVars,
        ];
    }

    require_once dirname(__DIR__) . '/vendor/autoload.php';
    require_once dirname(__DIR__) . '/modules/servers/arkyaguard/arkyaguard.php';
}

namespace WHMCS\Database {
    final class Capsule
    {
        public static array $tables = [];

        public static array $schemas = [];

        public static function reset(array $tables = []): void
        {
            self::$tables = $tables;
            self::$schemas = [];
        }

        public static function schema(): \ArkyaGuard\Whmcs\Tests\FakeSchema
        {
            return new \ArkyaGuard\Whmcs\Tests\FakeSchema();
        }

        public static function connection(): \ArkyaGuard\Whmcs\Tests\FakeConnection
        {
            return new \ArkyaGuard\Whmcs\Tests\FakeConnection();
        }

        public static function table(string $name): \ArkyaGuard\Whmcs\Tests\FakeQuery
        {
            self::$tables[$name] ??= [];

            return new \ArkyaGuard\Whmcs\Tests\FakeQuery($name);
        }
    }
}

namespace ArkyaGuard\Whmcs\Tests {
    use Arkya\Guard\Transport;
    use WHMCS\Database\Capsule;

    final class FakeSchema
    {
        public function hasTable(string $name): bool
        {
            return array_key_exists($name, Capsule::$schemas);
        }

        public function create(string $name, callable $definition): void
        {
            if ($this->hasTable($name)) {
                throw new \RuntimeException('Table exists: ' . $name);
            }
            $blueprint = new FakeBlueprint();
            $definition($blueprint);
            Capsule::$schemas[$name] = $blueprint->primary;
            Capsule::$tables[$name] ??= [];
        }
    }

    final class FakeBlueprint
    {
        public ?string $primary = null;

        private ?string $column = null;

        public function __call(string $method, array $arguments): self
        {
            if ($method === 'primary') {
                $this->primary = $this->column;
            } elseif (isset($arguments[0]) && is_string($arguments[0]) && !in_array($method, ['default', 'nullable'], true)) {
                $this->column = $arguments[0];
            }

            return $this;
        }
    }

    final class FakeQueryException extends \PDOException
    {
        public function __construct(string $message, string $state, int $driverCode)
        {
            parent::__construct($message);
            $this->code = $state;
            $this->errorInfo = [$state, $driverCode, $message];
        }
    }

    final class FakeConnection
    {
        public static ?\Throwable $failure = null;

        public function transaction(callable $work): mixed
        {
            if (self::$failure !== null) {
                throw self::$failure;
            }

            return $work($this);
        }
    }

    final class FakeQuery
    {
        private array $wheres = [];

        private ?string $order = null;

        public function __construct(private readonly string $table)
        {
        }

        public function where(string $column, mixed $operator, mixed $value = null): self
        {
            if (func_num_args() === 2) {
                $value = $operator;
                $operator = '=';
            }
            $this->wheres[] = [$column, $operator, $value];

            return $this;
        }

        public function whereIn(string $column, array $values): self
        {
            $this->wheres[] = [$column, 'in', $values];

            return $this;
        }

        public function orderBy(string $column): self
        {
            $this->order = $column;

            return $this;
        }

        public function lockForUpdate(): self
        {
            return $this;
        }

        public function get(array $columns = ['*']): array
        {
            $rows = array_values($this->matching());
            if ($this->order !== null) {
                $order = $this->order;
                usort($rows, static fn (array $a, array $b): int => ($a[$order] ?? 0) <=> ($b[$order] ?? 0));
            }

            return array_map(static fn (array $row): object => (object) $row, $rows);
        }

        public function insert(array $values): bool
        {
            $primary = Capsule::$schemas[$this->table] ?? null;
            if ($primary !== null) {
                foreach (Capsule::$tables[$this->table] as $row) {
                    if ((string) ($row[$primary] ?? '') === (string) ($values[$primary] ?? '')) {
                        throw new FakeQueryException('Duplicate entry for key ' . $primary, '23000', 1062);
                    }
                }
            }
            Capsule::$tables[$this->table][] = $values;

            return true;
        }

        public function first(array $columns = ['*']): ?object
        {
            $rows = $this->get();

            return $rows[0] ?? null;
        }

        public function value(string $column): mixed
        {
            $row = $this->first();

            return $row === null ? null : ($row->{$column} ?? null);
        }

        public function update(array $values): int
        {
            $count = 0;
            foreach ($this->matching() as $index => $row) {
                Capsule::$tables[$this->table][$index] = array_merge($row, $values);
                $count++;
            }

            return $count;
        }

        public function insertGetId(array $values): int
        {
            $id = count(Capsule::$tables[$this->table]) + 1;
            Capsule::$tables[$this->table][] = array_merge(['id' => $id], $values);

            return $id;
        }

        public function updateOrInsert(array $attributes, array $values = []): bool
        {
            foreach ($attributes as $column => $value) {
                $this->where($column, $value);
            }
            if ($this->matching() === []) {
                return $this->insert(array_merge($attributes, $values));
            }
            $this->update($values);

            return true;
        }

        private function matching(): array
        {
            $rows = [];
            foreach (Capsule::$tables[$this->table] as $index => $row) {
                foreach ($this->wheres as [$column, $operator, $value]) {
                    $cell = $row[$column] ?? null;
                    $ok = match ($operator) {
                        '=' => (string) $cell === (string) $value,
                        'in' => in_array((string) $cell, array_map('strval', $value), true),
                        default => throw new \LogicException('Unsupported operator ' . $operator),
                    };
                    if (!$ok) {
                        continue 2;
                    }
                }
                $rows[$index] = $row;
            }

            return $rows;
        }
    }

    final class RoutedTransport implements Transport
    {
        public array $requests = [];

        public ?\Closure $limiter = null;

        private array $routes = [];

        public function on(string $method, string $path, int $status, mixed $body = null, array $headers = []): self
        {
            $this->routes[$method . ' ' . $path][] = [
                'status' => $status,
                'headers' => $headers,
                'body' => is_string($body) ? $body : ($body === null ? '' : json_encode($body)),
            ];

            return $this;
        }

        public function calls(string $method, string $path): array
        {
            return array_values(array_filter(
                $this->requests,
                static fn (array $request): bool => $request['method'] === $method && $request['path'] === $path,
            ));
        }

        public function send(string $method, string $url, array $headers, ?string $body): array
        {
            $path = (string) preg_replace('#^.*/v1/guard/#', '', $url);
            $this->requests[] = ['method' => $method, 'path' => $path, 'url' => $url, 'headers' => $headers, 'body' => $body];
            $key = $method . ' ' . $path;
            if ($this->limiter !== null) {
                $limited = ($this->limiter)($method, $path);
                if ($limited !== null) {
                    return $limited;
                }
            }
            if (empty($this->routes[$key])) {
                throw new \LogicException('No response for ' . $key);
            }
            $response = count($this->routes[$key]) > 1 ? array_shift($this->routes[$key]) : $this->routes[$key][0];

            return $response;
        }
    }
}
