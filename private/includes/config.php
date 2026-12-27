<?php
declare(strict_types=1);

if (!defined('VITACITY_CONFIG_BOOTSTRAPPED')) {
    define('VITACITY_CONFIG_BOOTSTRAPPED', true);

    /**
     * Lightweight environment loader so the app does not depend on a package.
     */
    function vitacityLoadEnvFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            $separator = strpos($trimmed, '=');
            if ($separator === false) {
                continue;
            }

            $key = trim(substr($trimmed, 0, $separator));
            $value = trim(substr($trimmed, $separator + 1));
            if ($key === '') {
                continue;
            }

            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            if (getenv($key) === false) {
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }

    function vitacityProjectRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    vitacityLoadEnvFile(vitacityProjectRoot() . DIRECTORY_SEPARATOR . '.env');
    vitacityLoadEnvFile(vitacityProjectRoot() . DIRECTORY_SEPARATOR . '.env.local');
}

function vitacityConfig(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        return $default;
    }

    return $value;
}

function vitacityAppEnv(): string
{
    return strtolower((string) vitacityConfig('APP_ENV', 'production'));
}

function vitacityIsProduction(): bool
{
    return vitacityAppEnv() === 'production';
}

function vitacityAppBasePath(): string
{
    $configured = trim((string) vitacityConfig('APP_BASE_PATH', '/VITACITY'));
    if ($configured === '') {
        return '/';
    }

    $normalized = '/' . trim(str_replace('\\', '/', $configured), '/');
    return $normalized === '/' ? '/' : $normalized;
}

function vitacityAppUrl(): string
{
    $configured = trim((string) vitacityConfig('APP_URL', ''));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    return $scheme . '://' . $host . (vitacityAppBasePath() === '/' ? '' : vitacityAppBasePath());
}

function vitacityRuntimeRoot(): string
{
    $configured = trim((string) vitacityConfig('APP_RUNTIME_DIR', ''));
    if ($configured !== '') {
        return rtrim($configured, '\\/');
    }

    return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'vitacity';
}

function vitacityRuntimePath(string $suffix = ''): string
{
    $base = vitacityRuntimeRoot();
    if ($suffix === '') {
        return $base;
    }

    return $base . DIRECTORY_SEPARATOR . trim($suffix, '\\/');
}
