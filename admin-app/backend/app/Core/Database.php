<?php
/**
 * Database: one shared PDO connection with small helper methods.
 * All values go through prepared statements (safe from SQL injection).
 *
 *   Database::all('SELECT * FROM products WHERE status = ?', ['active']);
 *   Database::one('SELECT * FROM products WHERE handle = ?', [$handle]);
 *   Database::value('SELECT COUNT(*) FROM products');
 *   Database::insert('redirects', ['from_path' => '/a', 'to_path' => '/b']);
 */

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                config('db.host', 'localhost'),
                (int) config('db.port', 3306),
                config('db.name', ''),
                config('db.charset', 'utf8mb4')
            );

            // Shared hosting sometimes refuses a connection for a moment (too many at once). Try again a few times.
            $wait = [0, 400000, 1200000, 2500000];     // microseconds before each attempt
            foreach ($wait as $i => $us) {
                if ($us > 0) {
                    usleep($us);
                }
                try {
                    self::$pdo = new PDO($dsn, (string) config('db.user', ''), (string) config('db.pass', ''), [
                        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES   => false,
                    ]);
                    break;
                } catch (\PDOException $e) {
                    $transient = (bool) preg_match('/\[(2002|2006|2013|1040|1226)\]|Too many connections|max_user_connections|gone away/i', $e->getMessage());
                    if (!$transient || $i === count($wait) - 1) {
                        throw $e;
                    }
                }
            }
            self::$pdo->exec("SET time_zone = '+05:30'");
        }
        return self::$pdo;
    }

    private static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /** All rows */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** First row or null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** First column of first row (COUNT, SUM ...) or null */
    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** INSERT/UPDATE/DELETE. Returns affected row count. */
    public static function execute(string $sql, array $params = []): int
    {
        return self::run($sql, $params)->rowCount();
    }

    /** Insert one row from ['column' => value]. Returns new id. */
    public static function insert(string $table, array $data): int
    {
        self::assertIdentifier($table);
        $cols = array_keys($data);
        foreach ($cols as $c) {
            self::assertIdentifier((string) $c);
        }
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            implode(', ', array_map(static fn($c) => "`$c`", $cols)),
            implode(', ', array_fill(0, count($cols), '?'))
        );
        self::run($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    /** Run several statements as one all-or-nothing unit. */
    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function assertIdentifier(string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new \InvalidArgumentException('Invalid table/column name: ' . $name);
        }
    }
}