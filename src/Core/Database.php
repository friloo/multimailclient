<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * Schlanker PDO-Wrapper. Tabellennamen werden als "#__name" geschrieben und
 * erhalten automatisch das konfigurierte Präfix (wichtig auf Sharehosting mit
 * nur einer Datenbank).
 */
final class Database
{
    private static ?Database $instance = null;

    public function __construct(private PDO $pdo, private string $prefix = '')
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        // Verschlüsselte Felder (Vault) beim Lesen automatisch entschlüsseln
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [Statement::class]);
    }

    public static function connect(array $cfg): self
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'] ?? 'localhost',
            (int) ($cfg['port'] ?? 3306),
            $cfg['name'] ?? ''
        );
        $pdo = new PDO($dsn, (string) ($cfg['user'] ?? ''), (string) ($cfg['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
        return new self($pdo, (string) ($cfg['prefix'] ?? ''));
    }

    public static function get(): self
    {
        if (self::$instance === null) {
            self::$instance = self::connect((array) Config::get('db', []));
        }
        return self::$instance;
    }

    public static function setInstance(?self $db): void
    {
        self::$instance = $db;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public function sql(string $sql): string
    {
        return str_replace('#__', $this->prefix, $sql);
    }

    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    public function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($this->sql($sql));
        foreach ($params as $k => $v) {
            $key = is_int($k) ? $k + 1 : (str_starts_with((string) $k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($key, is_bool($v) ? (int) $v : $v, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    public function exec(string $sql): void
    {
        $this->pdo->exec($this->sql($sql));
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->query($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function insert(string $table, array $data): int
    {
        $data = Vault::sealData($table, $data);
        $cols = array_keys($data);
        $sql = 'INSERT INTO #__' . $table . ' (' . implode(', ', array_map(fn ($c) => $this->quoteIdent($c), $cols))
            . ') VALUES (' . implode(', ', array_map(fn ($c) => ':' . $c, $cols)) . ')';
        $this->query($sql, $data);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $data = Vault::sealData($table, $data);
        $sets = [];
        $params = [];
        foreach ($data as $col => $val) {
            $sets[] = $this->quoteIdent($col) . ' = :set_' . $col;
            $params['set_' . $col] = $val;
        }
        $sql = 'UPDATE #__' . $table . ' SET ' . implode(', ', $sets) . ' WHERE ' . $where;
        return $this->query($sql, array_merge($params, $whereParams))->rowCount();
    }

    public function delete(string $table, string $where, array $params = []): int
    {
        return $this->query('DELETE FROM #__' . $table . ' WHERE ' . $where, $params)->rowCount();
    }

    /** Platzhalter-Liste für IN (...) erzeugen: liefert [sqlFragment, params]. */
    public function in(array $values, string $prefix = 'in'): array
    {
        $values = array_values($values);
        if (!$values) {
            return ['(NULL)', []];
        }
        $names = [];
        $params = [];
        foreach ($values as $i => $v) {
            $names[] = ':' . $prefix . $i;
            $params[$prefix . $i] = $v;
        }
        return ['(' . implode(', ', $names) . ')', $params];
    }

    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn($this);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function quoteIdent(string $col): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/i', $col)) {
            throw new \InvalidArgumentException('Ungültiger Spaltenname');
        }
        return $this->driver() === 'mysql' ? "`{$col}`" : "\"{$col}\"";
    }
}
