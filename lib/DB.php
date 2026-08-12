<?php
/**
 * Prompturgy — SQLite connection (singleton) with sane pragmas.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class DB
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        if (!is_dir(PC_DATA)) {
            mkdir(PC_DATA, 0770, true);
        }

        $pdo = new PDO('sqlite:' . PC_DB_FILE, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 15,
        ]);

        // WAL keeps the UI responsive while a long LLM write commits.
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 15000');
        $pdo->exec('PRAGMA temp_store = MEMORY');

        self::$pdo = $pdo;
        Schema::migrate($pdo);

        return $pdo;
    }

    /** @param array<string|int,mixed> $args */
    public static function run(string $sql, array $args = []): PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return $st;
    }

    /** @param array<string|int,mixed> $args @return array<int,array<string,mixed>> */
    public static function all(string $sql, array $args = []): array
    {
        /** @var array<int,array<string,mixed>> $r */
        $r = self::run($sql, $args)->fetchAll();
        return $r;
    }

    /** @param array<string|int,mixed> $args @return array<string,mixed>|null */
    public static function one(string $sql, array $args = []): ?array
    {
        $r = self::run($sql, $args)->fetch();
        return is_array($r) ? $r : null;
    }

    /** @param array<string|int,mixed> $args */
    public static function val(string $sql, array $args = [], mixed $default = null): mixed
    {
        $r = self::run($sql, $args)->fetch(PDO::FETCH_NUM);
        return is_array($r) ? $r[0] : $default;
    }

    /** @param array<string,mixed> $data */
    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (:'
            . implode(',:', $cols) . ')';
        self::run($sql, $data);
        return (int) self::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(string $table, array $data, string $where, array $args = []): int
    {
        $sets = [];
        foreach (array_keys($data) as $c) {
            $sets[] = $c . ' = :' . $c;
        }
        $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE ' . $where;
        return self::run($sql, array_merge($data, $args))->rowCount();
    }

    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn($pdo);
        }
        $pdo->beginTransaction();
        try {
            $out = $fn($pdo);
            $pdo->commit();
            return $out;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function hasFts5(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                self::pdo()->exec('CREATE VIRTUAL TABLE IF NOT EXISTS _fts_probe USING fts5(x)');
                self::pdo()->exec('DROP TABLE IF EXISTS _fts_probe');
                $has = true;
            } catch (Throwable) {
                $has = false;
            }
        }
        return $has;
    }
}
