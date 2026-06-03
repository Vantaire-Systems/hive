<?php
declare(strict_types=1);
namespace Hive\POS\Config;
use PDO;
use PDOException;

class Database {
    private static ?PDO $connection = null;

    private static function parseEnv(): array
    {
        $env = [];
        $file = dirname(__DIR__, 3) . '/.env';
        if (file_exists($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') continue;
                $pos = strpos($line, '=');
                if ($pos === false) continue;
                $key = trim(substr($line, 0, $pos));
                $val = trim(substr($line, $pos + 1));
                $env[$key] = $val;
            }
        }
        return $env;
    }

    public static function getConnection(): PDO
    {
        if (self::$connection === null) {
            $env = self::parseEnv();
            $dsn = $env['DB_DSN'] ?? getenv('DB_DSN') ?: 'pgsql:host=localhost;dbname=hive_main';
            $user = $env['DB_USER'] ?? getenv('DB_USER') ?: 'greentrellis';
            $pass = $env['DB_PASS'] ?? getenv('DB_PASS') ?: 'greentrellis';
            try {
                self::$connection = new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (PDOException $e) {
                http_response_code(500);
                header('Content-Type: application/json');
                echo json_encode(['error' => 'Database: ' . $e->getMessage()]);
                exit(1);
            }
        }
        return self::$connection;
    }

    public static function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function fetch(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row ?: null;
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    public static function insert(string $table, array $data): string
    {
        $columns = implode(', ', array_keys($data));
        $placeholders = implode(', ', array_map(fn($k) => ':' . $k, array_keys($data)));
        $sql = 'INSERT INTO "' . $table . '" (' . $columns . ') VALUES (' . $placeholders . ') RETURNING id';
        $stmt = self::query($sql, $data);
        return $stmt->fetchColumn();
    }
}
