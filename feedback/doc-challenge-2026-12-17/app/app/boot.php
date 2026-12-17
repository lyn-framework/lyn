<?php

declare(strict_types=1);

use Lyn\Auth;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Migrator;

$root = dirname(__DIR__);
Env::load($root . '/.env');

$dsn = (string) Env::get('DB_DSN', 'sqlite:' . $root . '/database/app.sqlite');
if (str_starts_with($dsn, 'sqlite:') && !str_starts_with($dsn, 'sqlite:/') && $dsn !== 'sqlite::memory:') {
    $dsn = 'sqlite:' . $root . '/' . substr($dsn, 7);
}

if (!Db::hasConnection()) {
    Db::connect($dsn);
    (new Migrator($root . '/database/migrations'))->migrate();
}

Auth::configure(
    table: 'users',
    loginRedirect: '/login',
    secret: (string) Env::get('APP_KEY', ''),
);
Auth::defineGate('admin', static fn (array $user): bool => ($user['role'] ?? '') === 'admin');

\Lyn\Live\Live::channel('notes', fn (?array $user): bool => true);
\Lyn\Live\Live::channel('ticker', fn (): bool => true);
