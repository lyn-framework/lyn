<?php

declare(strict_types=1);

namespace Lyn\Tests;

use InvalidArgumentException;
use Lyn\Cli\AppScaffold;
use Lyn\Db\Db;
use Lyn\Db\Model;
use Lyn\Db\Relation;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Live\Live;
use Lyn\Validation\Validator;

/**
 * Data-layer findings from feedback #3: mass assignment (#9, #20), relation reads calling any method (#21),
 * numeric min/max (#22) and the database and validation items of #26.
 */
final class Feedback3DataTest
{
    public function run(): void
    {
        Db::reset();
        Db::connect('sqlite::memory:');
        try {
            Schema::create('fb_members', static function (Table $t): void {
                $t->id();
                $t->string('name');
                $t->boolean('is_admin')->default(false);
                $t->timestamps();
            });
            Schema::create('fb_notes', static function (Table $t): void {
                $t->id();
                $t->integer('fb_member_id');
                $t->string('body');
                $t->timestamps();
            });

            $this->guardedBypass();
            $this->closedByDefault();
            $this->relationReads();
            $this->dbItems();
            $this->liveTracking();
            $this->validatorItems();
        } finally {
            Live::reset();
            Db::reset();
        }
    }

    /** #9: guard entries must hold however the key is spelled. */
    private function guardedBypass(): void
    {
        foreach ([' is_admin', 'IS_ADMIN', 'is_admin ', "is_admin\n", 'Is_Admin'] as $key) {
            $m = FbGuardedMember::create(['name' => 'a', $key => 1]);
            $row = Db::table('fb_members')->find((int) $m->getKey());
            Assert::same(0, (int) ($row['is_admin'] ?? -1), 'guarded is_admin kept with key ' . json_encode($key));
        }
        foreach ([' id', 'ID'] as $key) {
            $m = FbGuardedMember::create(['name' => 'b', $key => 999]);
            Assert::true($m->getKey() !== 999, 'guarded id kept with key ' . json_encode($key));
        }
        Assert::same(null, Db::table('fb_members')->find(999), 'no row written with a chosen id');

        // $fillable compares exactly, so a respelled key is dropped rather than written
        $m = FbFillableMember::create(['name' => 'c', 'NAME' => 'x', ' is_admin' => 1, 'IS_ADMIN' => 1]);
        Assert::same('c', $m->name, 'fillable key kept');
        Assert::same(0, (int) (Db::table('fb_members')->find((int) $m->getKey())['is_admin'] ?? -1), 'fillable blocks respelled keys');
    }

    /** #20: a model that lists nothing can't be mass-assigned. */
    private function closedByDefault(): void
    {
        Assert::throws(
            static fn () => FbBareMember::create(['name' => 'd', 'is_admin' => 1]),
            'mass assignment',
            'a model without $fillable or $guarded refuses mass assignment',
        );
        Assert::same(0, Db::table('fb_members')->where('name', 'd')->count(), 'nothing written');

        // Setting attributes one by one still works on a closed model
        $m = new FbBareMember();
        $m->name = 'e';
        $m->save();
        Assert::true($m->getKey() !== null, 'direct assignment saves');

        // $guarded = [] opts back in to an open model
        $open = FbOpenMember::create(['name' => 'f', 'is_admin' => 1]);
        Assert::same(1, (int) (Db::table('fb_members')->find((int) $open->getKey())['is_admin'] ?? 0), '$guarded = [] is open');

        $dir = sys_get_temp_dir() . '/lyn_fb3_models_' . bin2hex(random_bytes(4));
        try {
            $file = AppScaffold::createModel('Invoice', $dir);
            $src = (string) file_get_contents($file);
            Assert::contains('protected static array $fillable = [', $src, 'make:model writes a $fillable list');
            Assert::notContains('$guarded = []', $src, 'make:model does not open the model');
        } finally {
            @unlink($dir . '/Invoice.php');
            @rmdir($dir);
        }
    }

    /** #21: reading a property or eager loading a name only calls methods declared to return a Relation. */
    private function relationReads(): void
    {
        $owner = FbFillableMember::create(['name' => 'owner']);
        FbNote::create(['fb_member_id' => $owner->getKey(), 'body' => 'hi']);
        $id = (int) $owner->getKey();

        $m = FbFillableMember::find($id);
        foreach (['delete', 'forceDelete', 'save', 'refresh', 'notARelation'] as $name) {
            Assert::same(null, $m?->{$name}, "reading \${$name} returns null");
        }
        Assert::true(FbFillableMember::find($id) !== null, 'reading $delete did not delete the row');
        Assert::same(0, FbFillableMember::$sideEffects, 'reading a non-relation method did not call it');

        Assert::throws(static fn () => FbFillableMember::with('delete')->where('id', $id)->get(), 'Unknown relation', 'with(delete) refused');
        Assert::throws(static fn () => FbFillableMember::with('notARelation')->where('id', $id)->get(), 'Unknown relation', 'with(untyped) refused');
        Assert::true(FbFillableMember::find($id) !== null, 'with(delete) did not delete the row');
        Assert::same(0, FbFillableMember::$sideEffects, 'with() did not call a non-relation method');

        // Real relations keep working, lazily and eagerly
        $notes = FbFillableMember::find($id)?->notes;
        Assert::same(1, is_array($notes) ? count($notes) : -1, 'lazy relation still loads');
        $loaded = FbFillableMember::with('notes')->where('id', $id)->get();
        Assert::same('hi', $loaded[0]->notes[0]->body ?? null, 'eager relation still loads');
    }

    /** #26: paging, count(), array bindings, bool casts, PostgreSQL defaults, identifier check. */
    private function dbItems(): void
    {
        Db::table('fb_notes')->insert([
            ['fb_member_id' => 1, 'body' => 'x'],
            ['fb_member_id' => 1, 'body' => 'x'],
            ['fb_member_id' => 2, 'body' => 'y'],
        ]);

        $page = Db::table('fb_notes')->paginate(10, PHP_INT_MAX);
        Assert::same([], $page['items'], 'a huge page number gives an empty page, not a TypeError');
        $modelPage = FbNote::query()->paginate(7, PHP_INT_MAX);
        Assert::same([], $modelPage['items'], 'ModelQuery paginate clamps too');

        // 'hi' belongs to relationReads(); x, x and y are the rows above
        $notHi = Db::table('fb_notes')->where('body', '!=', 'hi');
        Assert::same(2, $notHi->select('body')->distinct()->count(), 'count() honours DISTINCT');
        Assert::same(2, $notHi->select('fb_member_id')->groupBy('fb_member_id')->count(), 'count() counts groups');
        $paged = $notHi->select('body')->distinct()->orderBy('body')->paginate(1, 1);
        Assert::same(2, $paged['total'], 'paginate total honours DISTINCT');
        Assert::same(3, $notHi->count(), 'plain count unchanged');

        Assert::throws(static fn () => Db::table('fb_notes')->where('id', [1, 2])->get(), 'whereIn', 'array in where() is refused');
        Assert::throws(static fn () => Db::table('fb_notes')->insert(['fb_member_id' => 1, 'body' => ['a']]), 'array', 'array binding refused');

        $b = new FbBoolCast();
        $b->name = 'bool';
        foreach (['false' => 0, 'FALSE' => 0, '0' => 0, '' => 0, 'off' => 0, 'no' => 0, 'true' => 1, '1' => 1, 'yes' => 1] as $in => $stored) {
            $b->is_admin = (string) $in;
            Assert::same($stored, $b->getDirty()['is_admin'] ?? null, "bool cast stores '{$in}' as {$stored}");
        }

        Db::register('pgsql:host=127.0.0.1;port=5432;dbname=app', 'pg', 'pw', name: 'fbpg');
        $pg = new Table('flags', 'fbpg');
        $pg->boolean('on')->default(true);
        $pg->boolean('off')->default(false);
        $pg->boolean('zero')->default(0);
        $pgSql = $pg->toSql()[0];
        Assert::contains('"on" BOOLEAN NOT NULL DEFAULT TRUE', $pgSql, 'PostgreSQL boolean default TRUE');
        Assert::contains('"off" BOOLEAN NOT NULL DEFAULT FALSE', $pgSql, 'PostgreSQL boolean default FALSE');
        Assert::contains('"zero" BOOLEAN NOT NULL DEFAULT FALSE', $pgSql, 'PostgreSQL boolean default from 0');
        $sqlite = new Table('flags');
        $sqlite->boolean('on')->default(true);
        Assert::contains('"on" INTEGER NOT NULL DEFAULT 1', $sqlite->toSql()[0], 'SQLite boolean default stays 1');

        Assert::throws(static fn () => Db::quoteIdentifier("name\n.id"), 'Invalid SQL identifier', 'trailing newline in a part is refused');
    }

    /** #26: live() read tracking must not narrow a query with OR to one row channel. */
    private function liveTracking(): void
    {
        Live::reset();
        Live::channel('fb_notes:{id}', static fn (): bool => true, watch: false);

        [, $channels] = Live::trackReads(static fn () => Db::table('fb_notes')->where('id', 1)->get());
        Assert::same(['fb_notes:1'], $channels, 'plain id lookup keeps its row channel');

        [, $channels] = Live::trackReads(static fn () => Db::table('fb_notes')->where('id', 1)->orWhere('id', 2)->get());
        Assert::same(['fb_notes'], $channels, 'OR widens tracking to the table');

        [, $channels] = Live::trackReads(static fn () => Db::table('fb_notes')->where('id', 1)->whereNull('body', 'OR')->get());
        Assert::same(['fb_notes'], $channels, 'OR whereNull widens tracking to the table');

        [, $channels] = Live::trackReads(
            static fn () => Db::table('fb_notes')->where('id', 1)->where(static fn ($q) => $q->where('body', 'x')->orWhere('body', 'y'))->get(),
        );
        Assert::same(['fb_notes:1'], $channels, 'an AND group only narrows, so the row channel stays');

        [, $channels] = Live::trackReads(
            static fn () => Db::table('fb_notes')->where('id', 1)->orWhere(static fn ($q) => $q->where('body', 'y'))->get(),
        );
        Assert::same(['fb_notes'], $channels, 'an OR group widens tracking to the table');
        Live::reset();
    }

    private function validatorItems(): void
    {
        // #22: numeric strings compare as numbers when a numeric type rule is present
        $int = ['n' => 'required|integer|min:1|max:10'];
        foreach (['999', '-5', '0', '11'] as $bad) {
            Assert::true(Validator::check(['n' => $bad], $int)[1] !== [], "integer|min:1|max:10 rejects '{$bad}'");
        }
        foreach (['1', '5', '10', 7] as $good) {
            Assert::same([], Validator::check(['n' => $good], $int)[1], 'integer|min:1|max:10 accepts ' . var_export($good, true));
        }
        Assert::true(Validator::check(['n' => '5000'], ['n' => 'numeric|between:1,100'])[1] !== [], 'numeric|between rejects 5000');
        Assert::same([], Validator::check(['n' => '50.5'], ['n' => 'numeric|between:1,100'])[1], 'numeric|between accepts 50.5');
        Assert::same([], Validator::check(['s' => 'abcdefghij'], ['s' => 'string|max:10'])[1], 'strings still compare length');
        Assert::true(Validator::check(['s' => '12345678901'], ['s' => 'string|max:10'])[1] !== [], 'digit strings without a numeric rule compare length');

        // #26 validator bugs
        Assert::same([], Validator::check(['u' => '01890a5d-ac96-774b-bcce-b302099a8057'], ['u' => 'uuid'])[1], 'uuid v7 accepted');
        Assert::same([], Validator::check(['u' => '1ef21d2f-1207-6660-8c4f-419efbd44d48'], ['u' => 'uuid'])[1], 'uuid v6 accepted');
        Assert::true(Validator::check(['u' => '01890a5d-ac96-074b-bcce-b302099a8057'], ['u' => 'uuid'])[1] !== [], 'uuid version 0 rejected');

        Assert::true(Validator::check(['c' => 'aaaa'], ['c' => 'required|regex:/^a+$/|max:3'])[1] !== [], 'rules after regex: still run');
        Assert::same([], Validator::check(['c' => 'beta'], ['c' => 'required|regex:/^(alpha|beta)$/i|max:5'])[1], 'a | inside the regex stays in it');
        Assert::same([], Validator::check(['c' => 'x|y'], ['c' => 'regex:#^x\|y$#|string'])[1], 'escaped | and other delimiters');
        Assert::same([], Validator::check(['c' => 'ab'], ['c' => 'regex:{^(a|b)+$}|max:2'])[1], 'bracket delimiters');
        Assert::true(Validator::check(['c' => 'abc'], ['c' => 'regex:{^(a|b)+$}|max:2'])[1] !== [], 'bracket delimiters end the regex');

        Assert::true(Validator::check(['n' => "5\n"], ['n' => 'integer'])[1] !== [], 'integer rejects a trailing newline');
        Assert::true(Validator::check(['s' => "ab\n"], ['s' => 'alpha'])[1] !== [], 'alpha rejects a trailing newline');
        Assert::true(Validator::check(['s' => "a-b\n"], ['s' => 'slug'])[1] !== [], 'slug rejects a trailing newline');

        [, $errors] = Validator::check([], ['items.*.qty' => 'required|integer']);
        Assert::true(isset($errors['items']), 'items.*.qty => required fails when items is missing');
        [, $errors] = Validator::check(['items' => 'nope'], ['items.*.qty' => 'required|integer']);
        Assert::true(isset($errors['items']), 'items.*.qty => required fails when items is not a list');
        Assert::same([], Validator::check(['items' => []], ['items.*.qty' => 'required|integer'])[1], 'an empty list has nothing to check');
        Assert::same([], Validator::check([], ['items.*.qty' => 'sometimes|required|integer'])[1], 'sometimes skips a missing list');
        Assert::same([], Validator::check([], ['items.*.qty' => 'integer'])[1], 'optional wildcard rules skip a missing list');

        // An array only satisfies a size rule when the field is declared an array
        $eight = array_fill(0, 8, 'x');
        Assert::true(Validator::check(['p' => $eight], ['p' => 'required|min:8'])[1] !== [], 'a list does not pass min:8 for a scalar field');
        Assert::same([], Validator::check(['p' => $eight], ['p' => 'required|array|min:8'])[1], 'array|min:8 counts items');
    }
}

final class FbGuardedMember extends Model
{
    protected static string $table = 'fb_members';
    protected static array $guarded = ['id', 'is_admin'];
}

final class FbFillableMember extends Model
{
    protected static string $table = 'fb_members';
    protected static array $fillable = ['name'];

    public static int $sideEffects = 0;

    public function notes(): Relation { return $this->hasMany(FbNote::class, 'fb_member_id'); }

    /** Untyped, so it may not be read as a relation. */
    public function notARelation()
    {
        self::$sideEffects++;
        return $this->hasMany(FbNote::class, 'fb_member_id');
    }
}

final class FbBareMember extends Model
{
    protected static string $table = 'fb_members';
}

final class FbOpenMember extends Model
{
    protected static string $table = 'fb_members';
    protected static array $guarded = [];
}

final class FbNote extends Model
{
    protected static array $fillable = ['fb_member_id', 'body'];
}

final class FbBoolCast extends Model
{
    protected static string $table = 'fb_members';
    protected static array $fillable = ['name', 'is_admin'];
    protected static array $casts = ['is_admin' => 'bool'];
}
