<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Cli\AppScaffold;
use Lyn\Db\Db;
use Lyn\Db\Model;
use Lyn\Db\Relation;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Runtime\RpcError;

require_once __DIR__ . '/TestDb.php';

/** On SQLite, or on the server LYN_TEST_DB_DSN names (tests/TestDb.php). */
final class OrmTest
{
    public function run(): void
    {
        Db::reset();
        TestDb::open();
        Db::enableQueryLog(true);

        // Setup schema
        Schema::create('orm_users', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('is_admin')->default(false);
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('orm_profiles', static function (Table $t): void {
            $t->id();
            $t->integer('orm_user_id');
            $t->string('bio');
            $t->timestamps();
        });
        Schema::create('orm_posts', static function (Table $t): void {
            $t->id();
            $t->integer('orm_user_id');
            $t->string('title');
            $t->timestamps();
        });
        Schema::create('orm_comments', static function (Table $t): void {
            $t->id();
            $t->integer('orm_post_id');
            $t->string('body');
            $t->timestamps();
        });
        Schema::create('orm_tags', static function (Table $t): void {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('orm_post_tag', static function (Table $t): void {
            $t->id();
            $t->integer('orm_post_id');
            $t->integer('orm_tag_id');
        });

        // 1. Table name inference
        Assert::same('orm_users', OrmUser::tableName(), 'pluralized snake_case table name');
        Assert::same('orm_categories', OrmCategory::tableName(), '-y -> -ies pluralization');

        // 2. Create, mass-assignment protection, casts, hidden, timestamps, lifecycle hooks
        OrmUser::$hookLog = [];
        $alice = OrmUser::create([
            'name' => 'Alice',
            'email' => 'alice@example.com',
            'password' => 'hashed-secret',
            'is_admin' => true, // NOT in $fillable -> must be ignored!
            'meta' => ['plan' => 'pro', 'seats' => 5],
        ]);
        Assert::same(1, $alice->getKey(), 'auto-increment ID populated');
        Assert::true($alice->exists(), 'model marked as exists');
        Assert::same(['creating', 'created'], OrmUser::$hookLog, 'create lifecycle hooks fired');
        Assert::same(null, $alice->is_admin, 'mass assignment blocked is_admin on create');
        Assert::same(false, OrmUser::find(1)?->is_admin, 'DB default 0 cast to bool false');
        Assert::same(['plan' => 'pro', 'seats' => 5], $alice->meta, 'JSON cast round-trip');
        Assert::true($alice->created_at !== null, 'created_at auto-set');

        // Hidden fields stripped from toArray() and JSON
        $arr = $alice->toArray();
        Assert::same(false, array_key_exists('password', $arr), 'password hidden in toArray()');
        $json = json_decode((string) json_encode($alice), true);
        Assert::same(false, array_key_exists('password', $json), 'password hidden in jsonSerialize()');

        // 3. Dirty tracking & no-op save
        Assert::same(false, $alice->isDirty(), 'freshly saved model is clean');
        Db::flushQueryLog();
        $alice->save();
        Assert::same(0, count(Db::queryLog()), 'no SQL emitted when saving clean model');

        $alice->name = 'Alice Smith';
        Assert::true($alice->isDirty('name'), 'name is dirty');
        Assert::same('Alice', $alice->getOriginal('name'), 'getOriginal preserves old value');
        OrmUser::$hookLog = [];
        $alice->save();
        Assert::same(['updating', 'updated'], OrmUser::$hookLog, 'update lifecycle hooks fired');
        Assert::same('Alice Smith', OrmUser::find(1)?->name, 'update persisted');

        // 4. firstOrCreate & updateOrCreate
        $existing = OrmUser::firstOrCreate(['email' => 'alice@example.com'], ['name' => 'Ignored', 'password' => 'x']);
        Assert::same(1, $existing->getKey(), 'firstOrCreate returns existing');
        $bob = OrmUser::updateOrCreate(['email' => 'bob@example.com'], ['name' => 'Bob', 'password' => 'pw']);
        Assert::same(2, $bob->getKey(), 'updateOrCreate inserts new');
        OrmUser::updateOrCreate(['email' => 'bob@example.com'], ['name' => 'Bobby']);
        Assert::same('Bobby', OrmUser::find(2)?->name, 'updateOrCreate updates existing');

        // 5. findOrFail throws HTTP 404 RpcError
        $status404 = null;
        try {
            OrmUser::findOrFail(9999);
        } catch (RpcError $e) {
            $status404 = $e->status;
        }
        Assert::same(404, $status404, 'findOrFail throws 404 RpcError');

        // 6. Soft deletes: delete, withTrashed, onlyTrashed, restore, forceDelete
        $carol = OrmUser::create(['name' => 'Carol', 'email' => 'carol@example.com', 'password' => 'pw']);
        $carol->delete();
        Assert::true($carol->trashed(), 'trashed() true after soft delete');
        Assert::same(null, OrmUser::find($carol->getKey()), 'soft-deleted excluded from default queries');
        Assert::same(2, OrmUser::query()->count(), 'default count excludes trashed');
        Assert::same(3, OrmUser::withTrashed()->count(), 'withTrashed includes trashed');
        Assert::same(1, OrmUser::onlyTrashed()->count(), 'onlyTrashed returns only trashed');

        $carol->restore();
        Assert::same(false, $carol->trashed(), 'restore clears deleted_at');
        Assert::same(3, OrmUser::query()->count(), 'restored included in default queries');

        $carol->forceDelete();
        Assert::same(2, OrmUser::withTrashed()->count(), 'forceDelete permanently removes row');

        // 7. Relationships: hasOne, hasMany, belongsTo, belongsToMany (attach/detach/sync)
        OrmProfile::create(['orm_user_id' => 1, 'bio' => 'Alice bio']);
        $p1 = OrmPost::create(['orm_user_id' => 1, 'title' => 'First Post']);
        $p2 = OrmPost::create(['orm_user_id' => 1, 'title' => 'Second Post']);
        $p3 = OrmPost::create(['orm_user_id' => 2, 'title' => 'Bob Post']);
        OrmComment::create(['orm_post_id' => $p1->getKey(), 'body' => 'Nice!']);
        OrmComment::create(['orm_post_id' => $p1->getKey(), 'body' => 'Great!']);
        OrmComment::create(['orm_post_id' => $p3->getKey(), 'body' => 'Hello Bob']);

        $tPhp = OrmTag::create(['name' => 'php']);
        $tLyn = OrmTag::create(['name' => 'lyn']);
        $tOrm = OrmTag::create(['name' => 'orm']);

        // belongsToMany attach / duplicate-safe / detach / sync
        $p1->tags()->attach([$tPhp->getKey(), $tLyn->getKey()]);
        $p1->tags()->attach($tPhp->getKey()); // duplicate ignored
        Assert::same(2, count($p1->tags), 'belongsToMany attach deduplicates');
        $p1->tags()->detach($tLyn->getKey());
        $p1->refresh();
        Assert::same(1, count($p1->tags), 'belongsToMany detach removes row');
        $p1->tags()->sync([$tLyn->getKey(), $tOrm->getKey()]);
        $p1->refresh();
        Assert::same(['lyn', 'orm'], array_map(static fn (OrmTag $t): string => $t->name, $p1->tags), 'belongsToMany sync replaces rows');

        // Lazy belongsTo & hasOne
        Assert::same('Alice Smith', $p1->author?->name, 'belongsTo lazy load');
        Assert::same('Alice bio', $alice->profile?->bio, 'hasOne lazy load');

        // 8. N+1 Query Prevention Proof with nested eager loading!
        Db::flushQueryLog();
        $users = OrmUser::with('profile', 'posts.comments', 'posts.tags')->orderBy('id', 'ASC')->get();
        $queryCount = count(Db::queryLog());
        // 1 (users) + 1 (profiles) + 1 (posts) + 1 (comments) + 1 (pivot) + 1 (tags) = 6 constant queries!
        Assert::same(6, $queryCount, 'nested eager loading runs constant 6 queries (zero N+1)');

        // Accessing loaded relations fires ZERO additional queries!
        Db::flushQueryLog();
        Assert::same('Alice bio', $users[0]->profile?->bio, 'eager hasOne loaded');
        Assert::same(null, $users[1]->profile, 'missing eager hasOne is null');
        Assert::same(2, count($users[0]->posts), 'eager hasMany loaded');
        Assert::same(2, count($users[0]->posts[0]->comments), 'nested eager posts.comments loaded');
        Assert::same(2, count($users[0]->posts[0]->tags), 'nested eager posts.tags loaded');
        Assert::same(0, count(Db::queryLog()), 'zero extra queries when reading eager-loaded relations');

        // toArray() includes loaded relations recursively
        $nestedArr = $users[0]->toArray();
        Assert::same('Alice bio', $nestedArr['profile']['bio'] ?? null, 'toArray includes eager relations');
        Assert::same(2, count($nestedArr['posts'][0]['comments'] ?? []), 'toArray includes nested relations');

        // 9. Model pagination
        $paged = OrmPost::with('author')->orderBy('id', 'ASC')->paginate(2, 1);
        Assert::same(3, $paged['total'], 'paginate total');
        Assert::same(2, count($paged['items']), 'paginate items');
        Assert::true($paged['hasMore'], 'paginate hasMore');
        Assert::same('Alice Smith', $paged['items'][0]->author?->name, 'paginate preserves eager loading');

        // 10. CLI model scaffold
        $tmpModels = sys_get_temp_dir() . '/lyn_models_' . bin2hex(random_bytes(4));
        try {
            $file = AppScaffold::createModel('Invoice', $tmpModels);
            Assert::true(is_file($file), 'createModel wrote Invoice.php');
            Assert::contains('final class Invoice extends Model', (string) file_get_contents($file), 'valid Model stub');
        } finally {
            @unlink($tmpModels . '/Invoice.php');
            @rmdir($tmpModels);
            Db::reset();
            TestDb::close();
        }
    }
}

final class OrmUser extends Model
{
    protected static array $fillable = ['name', 'email', 'password', 'meta'];
    protected static array $hidden = ['password'];
    protected static array $casts = ['is_admin' => 'bool', 'meta' => 'json'];
    protected static bool $softDeletes = true;

    /** @var list<string> */
    public static array $hookLog = [];

    protected function creating(): void { self::$hookLog[] = 'creating'; }
    protected function created(): void { self::$hookLog[] = 'created'; }
    protected function updating(): void { self::$hookLog[] = 'updating'; }
    protected function updated(): void { self::$hookLog[] = 'updated'; }

    public function profile(): Relation { return $this->hasOne(OrmProfile::class); }
    public function posts(): Relation { return $this->hasMany(OrmPost::class); }
}

final class OrmProfile extends Model
{
    protected static array $fillable = ['orm_user_id', 'bio'];
}

final class OrmPost extends Model
{
    protected static array $fillable = ['orm_user_id', 'title'];

    public function author(): Relation { return $this->belongsTo(OrmUser::class, 'orm_user_id'); }
    public function comments(): Relation { return $this->hasMany(OrmComment::class); }
    public function tags(): Relation { return $this->belongsToMany(OrmTag::class, 'orm_post_tag'); }
}

final class OrmComment extends Model
{
    protected static array $fillable = ['orm_post_id', 'body'];
}

final class OrmTag extends Model
{
    protected static array $fillable = ['name'];
}

final class OrmCategory extends Model
{
}
