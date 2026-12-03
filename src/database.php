<?php
declare(strict_types=1);

function database_config(): array
{
    // Render can inject the database's internal connection URL as DATABASE_URL.
    // This avoids manually copying the database password into the API service.
    $databaseUrl = getenv('DATABASE_URL');
    if ($databaseUrl !== false && trim($databaseUrl) !== '') {
        $parts = parse_url(trim($databaseUrl));
        if (!is_array($parts) || empty($parts['host']) || empty($parts['path']) ||
            !isset($parts['user']) || !isset($parts['pass'])) {
            throw new RuntimeException('DATABASE_URL is not a valid PostgreSQL connection URL.');
        }

        return [
            'DB_HOST' => $parts['host'],
            'DB_PORT' => (string)($parts['port'] ?? 5432),
            'DB_NAME' => ltrim($parts['path'], '/'),
            'DB_USER' => rawurldecode($parts['user']),
            'DB_PASSWORD' => rawurldecode($parts['pass']),
        ];
    }

    $required = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];
    $config = [];
    foreach ($required as $key) {
        $value = getenv($key);
        if ($value === false || $value === '') {
            throw new RuntimeException("Missing required environment variable: {$key} (or set DATABASE_URL).");
        }
        $config[$key] = $value;
    }
    return $config;
}
