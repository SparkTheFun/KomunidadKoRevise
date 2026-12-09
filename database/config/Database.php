<?php

declare(strict_types=1);

final class Database
{
    private static ?PDO $connection = null;

    public static function env(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        $envFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '.env';
        if (is_readable($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                    continue;
                }

                [$name, $value] = explode('=', $line, 2);
                if (trim($name) === $key) {
                    $value = trim($value);
                    if (strlen($value) >= 2) {
                        $first = $value[0];
                        $last = $value[strlen($value) - 1];
                        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                            $value = substr($value, 1, -1);
                        }
                    }
                    return $value;
                }
            }
        }

        return $default;
    }

    public static function connection(): PDO
    {
        if (self::$connection instanceof PDO) {
            return self::$connection;
        }

        $driver = self::env('DB_CONNECTION', 'pgsql');
        if ($driver !== 'pgsql') {
            throw new RuntimeException('Only PostgreSQL connections are supported.');
        }

        // Keep DATABASE_URL as the deployment-standard name, while accepting
        // Neon's local env-pull names for developer checkouts.
        $databaseUrl = self::env('DATABASE_URL') ?: self::env('NEON_DATABASE_URL');
        if ($databaseUrl !== null && $databaseUrl !== '') {
            $parts = parse_url($databaseUrl);
            if (
                $parts === false
                || !in_array($parts['scheme'] ?? '', ['postgres', 'postgresql'], true)
                || empty($parts['host'])
                || empty($parts['path'])
                || !isset($parts['user'], $parts['pass'])
            ) {
                throw new RuntimeException('DATABASE_URL must be a valid PostgreSQL connection URL.');
            }

            parse_str($parts['query'] ?? '', $query);
            $sslMode = $query['sslmode'] ?? 'require';
            if (!in_array($sslMode, ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full'], true)) {
                throw new RuntimeException('DATABASE_URL contains an unsupported sslmode.');
            }

            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
                $parts['host'],
                $parts['port'] ?? '5432',
                ltrim($parts['path'], '/'),
                $sslMode
            );
            if (isset($query['channel_binding'])) {
                if (!in_array($query['channel_binding'], ['disable', 'prefer', 'require'], true)) {
                    throw new RuntimeException('DATABASE_URL contains an unsupported channel_binding mode.');
                }
                $dsn .= ';channel_binding=' . $query['channel_binding'];
            }
            $username = rawurldecode($parts['user']);
            $password = rawurldecode($parts['pass']);
        } else {
            $host = self::env('DB_HOST', '127.0.0.1');
            $port = self::env('DB_PORT', '5432');
            $database = self::env('DB_DATABASE', 'komunidadko');
            $username = self::env('DB_USERNAME', 'postgres');
            $password = self::env('DB_PASSWORD');
            if ($password === null || $password === '') {
                throw new RuntimeException('DB_PASSWORD is not configured.');
            }

            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $host,
                $port,
                $database
            );
        }

        self::$connection = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return self::$connection;
    }

    public static function test(): array
    {
        $pdo = self::connection();
        $version = $pdo->query('SELECT version() AS version')->fetchColumn();
        $tableCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = current_schema() AND table_type = 'BASE TABLE'"
        )->fetchColumn();
        $moduleCount = (int) $pdo->query('SELECT COUNT(*) FROM hoa_modules')->fetchColumn();

        return [
            'connected' => true,
            'database' => $pdo->query('SELECT current_database()')->fetchColumn(),
            'postgres_version' => $version,
            'table_count' => $tableCount,
            'module_count' => $moduleCount,
        ];
    }
}
