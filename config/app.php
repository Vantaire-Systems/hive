<?php
declare(strict_types=1);

namespace Hive\POS\Config;

class App
{
    public static array $config = [];

    public static function init(): void
    {
        $envFile = dirname(__DIR__, 2) . '/.env';
        if (file_exists($envFile)) {
            $env = parse_ini_file($envFile);
            self::$config = $env ?: [];
        }
    }

    public static function get(string $key, $default = null): mixed
    {
        return self::$config[$key] ?? getenv($key) ?: $default;
    }

    public static function getJwtSecret(): string
    {
        return self::get('JWT_SECRET', 'change-this-in-production');
    }
}

App::init();
