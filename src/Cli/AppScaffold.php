<?php

declare(strict_types=1);

namespace Lyn\Cli;

use RuntimeException;

/**
 * Full-stack Lyn application & migration scaffolding (`lyn new` and `lyn make:migration`).
 */
final class AppScaffold
{
    /**
     * Scaffolds a ready-to-run full-stack Lyn app with .env, SQLite DB, migrations,
     * Auth, Validation, SecurityHeaders, Pages, and Lyn Studio.
     *
     * @return list<string> created relative file paths
     */
    public static function createApp(string $targetDir): array
    {
        $targetDir = rtrim($targetDir, '/\\');
        if (is_dir($targetDir) && count(scandir($targetDir) ?: []) > 2) {
            throw new RuntimeException("Directory '{$targetDir}' already exists and is not empty.");
        }

        $appKey = bin2hex(random_bytes(32));
        $files = [
            '.env' => "APP_NAME=\"Lyn App\"\nAPP_ENV=local\nAPP_DEBUG=true\nAPP_KEY={$appKey}\nDB_DSN=sqlite:database/app.sqlite\n",
            '.gitignore' => ".lyn-cache/\ndatabase/*.sqlite\ndatabase/*.sqlite-*\n.env\nvendor/\n",
            'lyn.json' => "{\n    \"sources\": {\n        \"ui\": \"App\\\\Ui\"\n    },\n    \"cache\": \".lyn-cache\",\n    \"pages\": \"ui/Pages\",\n    \"navigation\": \"spa\",\n    \"bootstrap\": \"app/boot.php\"\n}\n",
            'app/boot.php' => <<<'PHP'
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
PHP,
            'database/migrations/2026_01_01_000001_create_users_table.php' => <<<'PHP'
<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role')->default('member');
            $t->timestamps();
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        Schema::dropIfExists('users');
    },
];
PHP,
            'public/index.php' => <<<'PHP'
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

\Lyn\Http\App::fromConfig(__DIR__ . '/../lyn.json')
    ->use(new \Lyn\Http\SecurityHeaders())
    ->run();
PHP,
            'ui/Pages/Index.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

use Lyn\Auth;
use Lyn\Page;

function Index(): mixed
{
    Page::title((string) env('APP_NAME', 'Lyn App'));
    $user = Auth::user();
    $count = state(0);

    return (
        <main style="max-width:640px;margin:48px auto;font-family:system-ui,sans-serif;padding:0 16px">
            <h1>Welcome to {env('APP_NAME', 'Lyn App')}</h1>
            <p>
                {$user !== null ? 'Signed in as ' . $user['email'] : 'Full-stack PHP without the bloat.'}
            </p>
            <div style="display:flex;gap:12px;align-items:center;margin:20px 0">
                <button onClick={() => $count++}>Clicked {$count} times</button>
                <a href="/login">Sign in</a>
                <a href="/dashboard">Dashboard</a>
                <a href="/_lyn/studio">Lyn Studio</a>
            </div>
        </main>
    );
}
PHP,
            'ui/Pages/Login.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

use Lyn\Auth;
use Lyn\Db\Db;
use Lyn\Page;
use Lyn\RateLimit;
use Lyn\Runtime\RpcError;

#[RateLimit(max: 10, decaySeconds: 60)]
function sign_in(string $email, string $password): string
{
    $clean = validate(['email' => $email, 'password' => $password], [
        'email' => 'required|email',
        'password' => 'required|string|min:6',
    ]);

    if (!Auth::attempt($clean)) {
        throw new RpcError('Invalid email or password.', 401);
    }
    return '/dashboard';
}

#[RateLimit(max: 5, decaySeconds: 60)]
function register_user(string $name, string $email, string $password): string
{
    $clean = validate(['name' => $name, 'email' => $email, 'password' => $password], [
        'name' => 'required|string|min:2|max:80',
        'email' => 'required|email|unique:users,email',
        'password' => 'required|string|min:8',
    ]);

    $id = Db::table('users')->insertGetId([
        'name' => $clean['name'],
        'email' => $clean['email'],
        'password' => Auth::hash($clean['password']),
        'role' => 'member',
    ]);
    Auth::login((int) $id);
    return '/dashboard';
}

function Login(): mixed
{
    Page::title('Sign In');
    $email = state('');
    $password = state('');
    $error = state('');

    return (
        <main style="max-width:420px;margin:48px auto;font-family:system-ui,sans-serif;padding:0 16px">
            <h1>Sign In</h1>
            {$error !== '' ? <p style="color:#dc2626">{$error}</p> : null}
            <div style="display:flex;flex-direction:column;gap:10px">
                <input type="email" placeholder="Email" value={$email} onInput={(e) => $email = e.target.value} />
                <input type="password" placeholder="Password" value={$password} onInput={(e) => $password = e.target.value} />
                <button onClick={() => {
                    try {
                        $dest = sign_in($email, $password);
                        navigate($dest, reload: true);
                    } catch (\Throwable $e) {
                        $error = $e->getMessage();
                    }
                }}>Sign In</button>
            </div>
        </main>
    );
}
PHP,
            'ui/Pages/Dashboard.lyn' => <<<'PHP'
<?php

namespace App\Ui\Pages;

use Lyn\Auth;
use Lyn\Page;

#[Auth]
function sign_out(): string
{
    Auth::logout();
    return '/';
}

#[Auth]
function Dashboard(): mixed
{
    Page::title('Dashboard');
    $user = Auth::user();

    return (
        <main style="max-width:640px;margin:48px auto;font-family:system-ui,sans-serif;padding:0 16px">
            <h1>Dashboard</h1>
            <p>Hello, {$user['name'] ?? 'User'} ({$user['email'] ?? ''})!</p>
            <button onClick={() => navigate(sign_out(), reload: true)}>Sign out</button>
        </main>
    );
}
PHP,
        ];

        $created = [];
        foreach ($files as $rel => $content) {
            $full = $targetDir . DIRECTORY_SEPARATOR . $rel;
            $dir = dirname($full);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            file_put_contents($full, $content);
            $created[] = $rel;
        }
        return $created;
    }

    /**
     * Generates a timestamped migration file in $migrationsDir.
     */
    public static function createMigration(string $name, string $migrationsDir): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $name), '_'));
        if ($slug === '') {
            throw new RuntimeException("Invalid migration name: '{$name}'");
        }
        if (!is_dir($migrationsDir)) {
            mkdir($migrationsDir, 0775, true);
        }
        $filename = date('Y_m_d_His') . '_' . $slug . '.php';
        $path = rtrim($migrationsDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
        $tableGuess = preg_replace('/^(create_|add_.*_to_|drop_)/', '', $slug);
        $tableGuess = preg_replace('/_table$/', '', (string) $tableGuess) ?: 'items';

        $stub = <<<PHP
<?php

declare(strict_types=1);

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('{$tableGuess}', static function (Table \$t): void {
            \$t->id();
            \$t->timestamps();
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        Schema::dropIfExists('{$tableGuess}');
    },
];
PHP;

        file_put_contents($path, $stub);
        return $path;
    }

    /**
     * Generates a Lyn ORM Model class file (e.g. `app/Models/Post.php`).
     */
    public static function createModel(string $name, string $modelsDir, string $namespace = 'App\\Models'): string
    {
        $class = preg_replace('/[^A-Za-z0-9_]/', '', $name) ?? '';
        if ($class === '' || !ctype_alpha($class[0])) {
            throw new RuntimeException("Invalid model name: '{$name}'");
        }
        $class = ucfirst($class);
        if (!is_dir($modelsDir)) {
            mkdir($modelsDir, 0775, true);
        }
        $path = rtrim($modelsDir, '/\\') . DIRECTORY_SEPARATOR . $class . '.php';
        if (is_file($path)) {
            throw new RuntimeException("Model already exists: {$path}");
        }

        $stub = <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Lyn\Db\Model;

final class {$class} extends Model
{
    protected static array \$fillable = [];
    protected static array \$hidden = [];
    protected static array \$casts = [];
}
PHP;

        file_put_contents($path, $stub);
        return $path;
    }
}
