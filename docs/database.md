# Database, Migrations & ORM

Lyn ships a zero-dependency PDO database layer (`Lyn\Db\Db`), a SQL-injection-hardened fluent query builder (`Lyn\Db\Query`), cross-driver schema migrations (`Schema`, `Migrator`), and an Active Record ORM (`Model`, `ModelQuery`, `Relation`). It has full native dialect support for **SQLite**, **MySQL / MariaDB**, **PostgreSQL**, and **Microsoft SQL Server (`sqlsrv`)**.

## Supported Databases & Cloud DSNs

| Database | PDO Driver | Works With |
| --- | --- | --- |
| **SQLite 3** | `pdo_sqlite` | Local `.sqlite` files, `:memory:` (tests) |
| **MySQL / MariaDB** | `pdo_mysql` | MySQL 8+, MariaDB, TiDB, Aurora MySQL, PlanetScale |
| **PostgreSQL** | `pdo_pgsql` | PostgreSQL 13+, Supabase, Neon, CockroachDB, Aurora Postgres |
| **SQL Server** | `pdo_sqlsrv` | SQL Server 2016+, Azure SQL (`IDENTITY`, `NVARCHAR`, `OFFSET/FETCH`, `MERGE`, `WITH (UPDLOCK)`) |

## Connecting

Put your connection details in a project-root `.env` file (created automatically by `lyn new`, and git-ignored):

```ini
# .env
APP_NAME="My Lyn App"
APP_ENV=local
APP_DEBUG=true
APP_KEY=replace-with-64-char-hex-secret

# Pick one driver:
# 1) SQLite (default — zero setup)
DB_DSN=sqlite:database/app.sqlite

# 2) MySQL / MariaDB / TiDB
# DB_DSN=mysql:host=127.0.0.1;port=3306;dbname=myapp;charset=utf8mb4
# DB_USER=root
# DB_PASS=secret

# 3) PostgreSQL (local)
# DB_DSN=pgsql:host=127.0.0.1;port=5432;dbname=myapp
# DB_USER=postgres
# DB_PASS=secret

# 4) Cloud PostgreSQL (Supabase / Neon / CockroachDB — TLS required)
# DB_DSN=pgsql:host=db.example.supabase.co;port=5432;dbname=postgres;sslmode=require
# DB_USER=postgres
# DB_PASS=secret

# 5) Microsoft SQL Server / Azure SQL
# DB_DSN=sqlsrv:Server=127.0.0.1,1433;Database=myapp;Encrypt=yes;TrustServerCertificate=yes
# DB_USER=sa
# DB_PASS=YourStrong!Passw0rd
```

Load `.env` and register your connection once in your `bootstrap` file (referenced by `"bootstrap": "app/boot.php"` in `lyn.json`):

```php
use Lyn\Config\Env;
use Lyn\Db\Db;

Env::load(__DIR__ . '/../.env');

// Prefer Db::register() in PHP-FPM so non-DB endpoints open 0 PDO connections
Db::register(
    dsn: (string) Env::get('DB_DSN', 'sqlite:' . __DIR__ . '/../database/app.sqlite'),
    username: Env::get('DB_USER'),
    password: Env::get('DB_PASS'),
);
```

SQLite connections automatically enable `PRAGMA foreign_keys = ON` and `busy_timeout = 5000`, and create missing parent directories. For file-based SQLite databases, enable WAL mode once via `Db::enableWal()`, `Db::connect($dsn, wal: true)`, or automatically during `Migrator::migrate()` (WAL persists in the database file header so you don't pay the pragma lock on every PHP-FPM request).

Named connections let you run **multiple different database engines** (e.g., PostgreSQL + MySQL + SQL Server + SQLite) side by side in the same app. Each connection keeps its own PDO handle, SQL dialect, identifier quoting, and transaction stack:

```php
// app/boot.php
use Lyn\Db\Db;
use Lyn\Live\Live;
use Lyn\Queue\Queue;

// Primary app DB (PostgreSQL)
Db::register(env('DB_DSN'), env('DB_USER'), env('DB_PASS'), name: 'default');

// Legacy reporting DB (MySQL / MariaDB)
Db::register(env('LEGACY_DSN'), env('LEGACY_USER'), env('LEGACY_PASS'), name: 'legacy');

// Enterprise ERP DB (Microsoft SQL Server)
Db::register(env('ERP_DSN'), env('ERP_USER'), env('ERP_PASS'), name: 'erp');

// Dedicated local SQLite for Queue & Live events (zero contention with main DB)
Db::register('sqlite:' . __DIR__ . '/../storage/queue.sqlite', name: 'queue');
Queue::useConnection('queue');
Live::useConnection('queue');
```

```php
// Query Builder — each connection uses its own SQL dialect automatically
$users   = db('users')->limit(20)->get();            // PostgreSQL ("users", LIMIT)
$reports = db('sales', 'legacy')->limit(20)->get();  // MySQL (`sales`, LIMIT)
$items   = db('inventory', 'erp')->limit(20)->get(); // SQL Server ([inventory], TOP 20)

// ORM Model bound to a specific connection
final class ErpInvoice extends \Lyn\Db\Model
{
    protected static string $connection = 'erp';
    protected static string $table = 'invoices';
}

// Per-connection transactions, schemas & migrations
Db::transaction(fn () => db('inventory', 'erp')->where('id', 5)->decrement('qty'), connection: 'erp');
Schema::create('audit', fn ($t) => $t->id(), connection: 'legacy');
$migrator = new \Lyn\Db\Migrator(__DIR__ . '/migrations/erp', connection: 'erp');
```

### Raw queries & nested transactions

```php
$rows = Db::select('SELECT * FROM users WHERE active = ?', [1]);
$one  = Db::selectOne('SELECT * FROM users WHERE id = ?', [$id]);
$n    = Db::statement('UPDATE users SET active = 0 WHERE id = ?', [$id]);

// Nested transactions use SQL SAVEPOINTs automatically
Db::transaction(function () use ($orderId): void {
    Db::table('orders')->where('id', $orderId)->update(['status' => 'paid']);
    Db::transaction(function () use ($orderId): void {
        Db::table('ledger')->insert(['order_id' => $orderId, 'amount' => 100]);
    });
});
```

## Fluent Query Builder

Use `Db::table('users')` or the `db('users')` helper. Every table and column identifier is strictly validated against SQL injection, and all values use PDO prepared statements.

```php
$active = db('users')
    ->select('id', 'name', 'email')
    ->where('active', 1)
    ->where(fn ($q) => $q->where('role', 'admin')->orWhere('score', '>=', 100))
    ->whereNotNull('verified_at')
    ->orderBy('id', 'DESC')
    ->paginate(perPage: 20, page: 1);
// ['items' => [...], 'total' => ..., 'page' => 1, 'perPage' => 20, 'lastPage' => ..., 'hasMore' => ...]
```

Supported methods:
- **Clauses**: `select()`, `distinct()`, `where()`, `orWhere()`, `whereIn()` (safely emits `1 = 0` on empty arrays), `whereNotIn()`, `whereNull()`, `whereNotNull()`, `join()`, `leftJoin()`, `groupBy()`, `orderBy()`, `limit()`, `offset()`, `lockForUpdate()`, `sharedLock()`.
- **Reads**: `get()`, `first()`, `find($id)`, `value($col)`, `pluck($col, $key)`, `count()`, `exists()`, `paginate($perPage, $page)`.
- **Writes**: `insert($rowOrRows)`, `insertGetId($row)`, `update($data)`, `increment($col, $n)`, `decrement($col, $n)`, `upsert($data, $uniqueBy, $updateCols)`, `delete()`.

### Joins, Pluck & Bulk Upsert

```php
// Join orders with customers
$rows = db('orders')
    ->select('orders.id', 'orders.total_cents', 'users.name')
    ->join('users', 'users.id', '=', 'orders.user_id')
    ->where('orders.status', 'paid')
    ->orderBy('orders.id', 'DESC')
    ->limit(25)
    ->get();

// Pluck key => value map (e.g. for <select> dropdowns)
$roles = db('roles')->orderBy('name')->pluck('name', 'id');
// [1 => 'Admin', 2 => 'Member', ...]

// Cross-driver upsert (SQLite / MySQL / PostgreSQL)
db('settings')->upsert(
    [['key' => 'site_name', 'value' => 'Lyn Shop'], ['key' => 'currency', 'value' => 'USD']],
    uniqueBy: ['key'],
    updateCols: ['value'],
);
```

## Schema & Migrations

Generate a migration:

```bash
php bin/lyn make:migration create_posts_table
```

```php
<?php

use Lyn\Db\Schema;
use Lyn\Db\Table;

return [
    'up' => static function (): void {
        Schema::create('posts', static function (Table $t): void {
            $t->id();
            $t->integer('user_id');
            $t->string('title');
            $t->text('body');
            $t->boolean('published')->default(false);
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
            $t->foreign('user_id', 'users', 'id', 'CASCADE');
            $t->index('user_id');
        }, ifNotExists: true);
    },
    'down' => static function (): void {
        Schema::dropIfExists('posts');
    },
];
```

Plain `.sql` migrations are also supported (use a `-- down` comment line to separate rollback SQL).

Run migrations from the CLI (or with one click from [Lyn Studio](studio.md)):

```bash
php bin/lyn migrate
php bin/lyn migrate:status
php bin/lyn migrate:rollback --steps=1
```

## Lyn ORM (`Lyn\Db\Model`)

Generate a model (and optional migration):

```bash
php bin/lyn make:model Post --migration
```

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Lyn\Db\Model;
use Lyn\Db\Relation;

final class User extends Model
{
    protected static array $fillable = ['name', 'email', 'password', 'meta'];
    protected static array $hidden = ['password'];
    protected static array $casts = ['is_admin' => 'bool', 'meta' => 'json'];
    protected static bool $softDeletes = true;

    public function profile(): Relation { return $this->hasOne(Profile::class); }
    public function posts(): Relation { return $this->hasMany(Post::class); }
}

final class Post extends Model
{
    protected static array $fillable = ['user_id', 'title', 'body'];

    public function author(): Relation { return $this->belongsTo(User::class, 'user_id'); }
    public function comments(): Relation { return $this->hasMany(Comment::class); }
    public function tags(): Relation { return $this->belongsToMany(Tag::class, 'post_tag'); }
}
```

### Key ORM features

- **Mass-assignment protection**: `$fillable` allow-list (or `$guarded = ['id']` when `$fillable` is empty) silently strips disallowed columns in `fill()`, `create()`, and `update()`.
- **Safe JSON serialization**: `Model` implements `JsonSerializable`. `$hidden` columns are automatically omitted in `toArray()` and `json_encode($model)`, keeping passwords out of `.lyn` component props and JSON APIs.
- **Typed casts**: `int`, `float`, `bool`, `string`, `array`, `json` cast on read and serialize automatically on write.
- **Dirty tracking**: `$user->isDirty()`, `$user->getDirty()`, `$user->getOriginal()`. `save()` emits no SQL if clean and updates only changed columns.
- **Automatic 404s**: `User::findOrFail($id)` and `->firstOrFail()` throw `RpcError('User not found', 404)`, which pages, JSON endpoints, and server functions translate to HTTP 404 automatically.
- **Soft deletes**: set `protected static bool $softDeletes = true;` to scope queries to `deleted_at IS NULL`, with `withTrashed()`, `onlyTrashed()`, `$model->restore()`, and `$model->forceDelete()`.
- **Lifecycle hooks**: override `creating()`, `created()`, `updating()`, `updated()`, `deleting()`, or `deleted()`.

### Relationships & N+1-free eager loading

```php
// Batched eager loading (supports nested dot notation — constant query count, zero N+1)
$users = User::with('profile', 'posts.comments', 'posts.tags')
    ->where('is_admin', false)
    ->latest()
    ->paginate(20, $page);

// Check whether a relation was eager-loaded
if ($user->relationLoaded('posts')) {
    foreach ($user->posts as $post) {
        echo $post->title;
    }
}

// Many-to-many pivot helpers (including extra pivot columns)
$post->tags()->attach([$tagA->getKey(), $tagB->getKey()]); // deduplicates automatically
$post->tags()->attach($tagA->getKey(), ['added_by' => $user->getKey()]);
$post->tags()->detach($tagA->getKey());
$post->tags()->sync([$tagB->getKey(), $tagC->getKey()]);   // transactional replace
```

### Creating, Reading, Updating & Deleting Models

```php
use App\Models\User;
use Lyn\Auth;

// Create & persist in one call (respects $fillable and $casts)
$user = User::create([
    'name' => 'Ada Lovelace',
    'email' => 'ada@example.com',
    'password' => Auth::hash('super-secret'),
    'meta' => ['plan' => 'pro', 'seats' => 5], // auto-encoded via $casts['meta'] = 'json'
]);

// Or instantiate, assign properties, and save
$draft = new User(['name' => 'Grace Hopper']);
$draft->email = 'grace@example.com';
$draft->save();

// Lookup by primary key (find returns null; findOrFail throws HTTP 404 RpcError)
$found = User::find($user->getKey());
$strict = User::findOrFail($user->getKey());

// Query chaining on ModelQuery
$proUsers = User::where('is_admin', false)
    ->whereNotNull('email')
    ->whereIn('id', [1, 2, 3])
    ->orderBy('name', 'ASC')
    ->limit(50)
    ->get();

$count = User::where('is_admin', true)->count();
$emails = User::where('is_admin', false)->pluck('email', 'id');

// Update attributes (only dirty columns are sent to SQL)
$user->update(['name' => 'Augusta Ada']);
$user->refresh(); // reload fresh column values from DB
```

### `firstOrCreate` & `updateOrCreate`

```php
// Find by email, or insert with combined attributes + defaults if missing
$user = User::firstOrCreate(
    ['email' => 'dev@example.com'],
    ['name' => 'New Dev', 'password' => Auth::hash('changeme')],
);

// Find by email and update name/meta, or insert a new record if not found
$user = User::updateOrCreate(
    ['email' => 'dev@example.com'],
    ['name' => 'Updated Dev', 'meta' => ['verified' => true]],
);
```

### Dirty Tracking & Safe JSON Serialization

```php
$user = User::findOrFail($id);
$user->name = 'Renamed User';

$user->isDirty();          // true
$user->isDirty('name');    // true
$user->isDirty('email');   // false
$user->getDirty();         // ['name' => 'Renamed User']
$user->getOriginal('name'); // previous name from DB

$user->save();             // runs UPDATE "users" SET "name" = ? WHERE "id" = ?
$user->save();             // no-op: 0 SQL queries when nothing is dirty

// $hidden columns (e.g. 'password') are automatically stripped in toArray() & json_encode()
$safeArray = $user->toArray();
```

### Soft Deletes & Trash Recovery

```php
// Model with `protected static bool $softDeletes = true;`
$user = User::findOrFail($id);
$user->delete();       // sets deleted_at = current timestamp (row remains in DB)
$user->trashed();      // true

// Default queries automatically exclude soft-deleted rows
User::find($id);                       // null
User::withTrashed()->find($id);        // returns the soft-deleted User
User::onlyTrashed()->latest()->get();  // lists all trashed users

// Restore or permanently erase
$user->restore();      // clears deleted_at
$user->forceDelete();  // executes DELETE FROM "users" WHERE "id" = ?
```

### Lifecycle Hooks & Custom Table / Connection Config

```php
<?php

namespace App\Models;

use Lyn\Db\Model;

final class Article extends Model
{
    protected static string $table = 'blog_articles';   // override inferred table name
    protected static string $primaryKey = 'id';         // custom PK if needed
    protected static string $connection = 'default';    // or 'analytics' for secondary DB
    protected static bool $timestamps = true;           // auto-manage created_at / updated_at
    protected static array $fillable = ['title', 'slug', 'body', 'published'];
    protected static array $casts = ['published' => 'bool'];

    protected function creating(): void
    {
        if (empty($this->slug)) {
            $this->slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', (string) $this->title), '-'));
        }
    }

    protected function deleting(): void
    {
        // Clean up child records or emit audit logs before delete
    }
}
```

### Using ORM Models Inside `.lyn` Pages & Server Functions

```php
<?php

namespace App\Ui\Pages;

use App\Models\Post;
use Lyn\Auth;

#[Auth]
function create_post(string $title, string $body): array
{
    $data = validate(
        ['title' => $title, 'body' => $body],
        ['title' => 'required|min:3|max:140', 'body' => 'required|min:10'],
    );

    $post = Post::create([
        'user_id' => Auth::id(),
        'title' => $data['title'],
        'body' => $data['body'],
    ]);

    return $post->toArray(); // JSON-safe array for the browser
}

function Posts(int $page = 1): mixed
{
    $result = Post::with('author', 'tags')->latest()->paginate(15, $page);

    return (
        <main>
            <h1>Posts ({$result['total']})</h1>
            {array_map(fn (Post $p) => (
                <article key={$p->getKey()}>
                    <h2>{$p->title}</h2>
                    <p>By {$p->author?->name ?? 'Unknown'}</p>
                </article>
            ), $result['items'])}
        </main>
    );
}
```

---

## Performance & Concurrency Best Practices

### Lazy Connections (`Db::register()`) & SQLite WAL Mode
In PHP-FPM, `Db::connect()` opens PDO immediately on every request. Prefer `Db::register()` in `bootstrap.php` so endpoints that don't query the database (like `/api/ping` or static pages) pay **zero** PDO overhead:

```php
use Lyn\Db\Db;

// Opens PDO lazily on first query (WAL mode is persistent in SQLite headers and enabled once by Migrator)
Db::register('sqlite:' . __DIR__ . '/storage/app.sqlite');

// Named secondary connection (e.g. isolate durable Queue or Live events from main app writes)
Db::register('sqlite:' . __DIR__ . '/storage/queue.sqlite', name: 'queue');
```

### Race-Safe Transactions (`BEGIN IMMEDIATE` + `lockForUpdate()`)
For concurrent millisecond mutations (wallet transfers, inventory decrements, seat reservations):

```php
Db::transaction(function () use ($accountId, $amount): void {
    $acc = Db::table('accounts')->where('id', $accountId)->lockForUpdate()->first();
    if ((int) $acc['balance'] < $amount) {
        throw new \Lyn\Runtime\RpcError('Insufficient funds', 422);
    }
    Db::table('accounts')->where('id', $accountId)->decrement('balance', $amount);
}, immediate: true);
```

- On **SQLite**, `immediate: true` issues `BEGIN IMMEDIATE` (acquiring the write lock up front so two simultaneous transactions serialize cleanly instead of throwing `SQLITE_BUSY` deadlocks).
- On **MySQL / PostgreSQL**, `lockForUpdate()` emits `SELECT ... FOR UPDATE`.
- On **SQL Server (`sqlsrv`)**, `lockForUpdate()` emits `WITH (UPDLOCK, ROWLOCK)` and nested transactions use `SAVE TRANSACTION` / `ROLLBACK TRANSACTION`.
- Nested `Db::transaction()` calls automatically use SQL `SAVEPOINT`s.

---

## Using NoSQL / Key-Value Stores (Redis, MongoDB, etc.)

Because Lyn is pure PHP with zero container lock-in, you can use PHP extensions (`ext-redis`, `ext-mongodb`) or any Composer SDK directly inside `.lyn` pages, JSON endpoints, and `#[Server]` functions alongside `Lyn\Db`:

```php
// Example: caching a query with native ext-redis inside a server function
function cached_leaderboard(): array
{
    $redis = new \Redis();
    $redis->connect((string) env('REDIS_HOST', '127.0.0.1'), (int) env('REDIS_PORT', 6379));

    $cached = $redis->get('leaderboard:top10');
    if (is_string($cached)) {
        return json_decode($cached, true);
    }

    $rows = db('scores')->orderBy('points', 'DESC')->limit(10)->get();
    $redis->setex('leaderboard:top10', 60, json_encode($rows));
    return $rows;
}
```
