<?php

declare(strict_types=1);

namespace Lyn\Db;

use JsonSerializable;
use LogicException;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;

/**
 * Lyn ORM Active Record base class.
 *
 * Features:
 *  - Mass-assignment protection ($fillable / $guarded)
 *  - Automatic secret stripping ($hidden) in toArray() & JSON serialization
 *  - Typed attribute casting ($casts: int, float, bool, string, array, json)
 *  - Dirty tracking (save() only updates modified columns)
 *  - Automatic UTC timestamps ($timestamps = true)
 *  - Opt-in soft deletes ($softDeletes = true) with restore() & forceDelete()
 *  - Relationships: hasOne, hasMany, belongsTo, belongsToMany (lazy + batched eager loading)
 *  - Lifecycle hooks: creating, created, updating, updated, deleting, deleted
 */
abstract class Model implements JsonSerializable
{
    protected static string $table = '';
    protected static string $primaryKey = 'id';
    protected static string $connection = 'default';

    /** @var list<string> allow-list for mass assignment (if non-empty, takes precedence over $guarded) */
    protected static array $fillable = [];

    /**
     * @var list<string> block-list for mass assignment when $fillable is empty. The default '*' blocks every
     * column, so a model that lists nothing can't be filled from request data by accident: fill() throws until
     * the model lists its $fillable columns (or sets $guarded = [] to accept every column).
     */
    protected static array $guarded = ['*'];

    /** @var list<string> columns excluded from toArray() and JSON output (e.g. ['password']) */
    protected static array $hidden = [];

    /** @var array<string, string> column => int|float|bool|string|array|json */
    protected static array $casts = [];

    protected static bool $timestamps = true;
    protected static bool $softDeletes = false;
    protected static string $deletedAtColumn = 'deleted_at';

    /** @var array<string, bool> "Class::method" => whether reading it as a property may call it */
    private static array $relationMethods = [];

    /** @var array<string, mixed> raw stored attributes */
    private array $attributes = [];

    /** @var array<string, mixed> snapshot of persisted attributes for dirty tracking */
    private array $original = [];

    /** @var array<string, mixed> loaded relations */
    private array $relations = [];

    private bool $exists = false;

    /** @param array<string, mixed> $attributes */
    public function __construct(array $attributes = [])
    {
        if ($attributes !== []) {
            $this->fill($attributes);
        }
    }

    /**
     * Hydrates a persisted database row into a Model instance.
     *
     * @param array<string, mixed> $row
     */
    public static function hydrate(array $row): static
    {
        $instance = new static();
        $instance->attributes = $row;
        $instance->original = $row;
        $instance->exists = true;
        return $instance;
    }

    public static function tableName(): string
    {
        if (static::$table !== '') {
            return static::$table;
        }
        $short = static::class;
        if (($pos = strrpos($short, '\\')) !== false) {
            $short = substr($short, $pos + 1);
        }
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
        if (str_ends_with($snake, 'y') && !preg_match('/[aeiou]y$/', $snake)) {
            return substr($snake, 0, -1) . 'ies';
        }
        if (str_ends_with($snake, 's') || str_ends_with($snake, 'x') || str_ends_with($snake, 'ch') || str_ends_with($snake, 'sh')) {
            return $snake . 'es';
        }
        return $snake . 's';
    }

    public static function primaryKeyName(): string
    {
        return static::$primaryKey;
    }

    public static function connectionForClass(): string
    {
        return static::$connection;
    }

    public static function usesSoftDeletes(): bool
    {
        return static::$softDeletes;
    }

    public static function deletedAtColumn(): string
    {
        return static::$deletedAtColumn;
    }

    public function connectionName(): string
    {
        return static::$connection;
    }

    // --- Static Query Shortcuts ---

    /** @return ModelQuery<static> */
    public static function query(): ModelQuery
    {
        return new ModelQuery(static::class);
    }

    /** @return ModelQuery<static> */
    public static function where(string|\Closure $column, mixed $operator = null, mixed $value = null): ModelQuery
    {
        return func_num_args() === 2
            ? static::query()->where($column, $operator)
            : static::query()->where($column, $operator, $value);
    }

    /** @return ModelQuery<static> */
    public static function with(string ...$relations): ModelQuery
    {
        return static::query()->with(...$relations);
    }

    /** @return ModelQuery<static> */
    public static function withTrashed(): ModelQuery
    {
        return static::query()->withTrashed();
    }

    /** @return ModelQuery<static> */
    public static function onlyTrashed(): ModelQuery
    {
        return static::query()->onlyTrashed();
    }

    /** @return list<static> */
    public static function all(): array
    {
        return static::query()->get();
    }

    public static function find(int|string $id): ?static
    {
        return static::query()->find($id);
    }

    public static function findOrFail(int|string $id): static
    {
        return static::query()->findOrFail($id);
    }

    /** @param array<string, mixed> $attributes */
    public static function create(array $attributes): static
    {
        $model = new static($attributes);
        $model->save();
        return $model;
    }

    /**
     * Finds the first record matching $attributes, or creates it with $attributes + $values.
     * Safe against same-millisecond concurrent inserts (catches UNIQUE constraint violation and re-reads).
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public static function firstOrCreate(array $attributes, array $values = []): static
    {
        $find = static function () use ($attributes): ?static {
            $q = static::query();
            foreach ($attributes as $k => $v) {
                $q = $q->where($k, $v);
            }
            return $q->first();
        };

        $found = $find();
        if ($found !== null) {
            return $found;
        }
        try {
            return static::create($attributes + $values);
        } catch (\PDOException $e) {
            if (self::isUniqueViolation($e)) {
                $winner = $find();
                if ($winner !== null) {
                    return $winner;
                }
            }
            throw $e;
        }
    }

    /**
     * Updates the first record matching $attributes with $values, or creates it.
     * Safe against same-millisecond concurrent inserts.
     *
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $values
     */
    public static function updateOrCreate(array $attributes, array $values = []): static
    {
        $find = static function () use ($attributes): ?static {
            $q = static::query();
            foreach ($attributes as $k => $v) {
                $q = $q->where($k, $v);
            }
            return $q->first();
        };

        $found = $find();
        if ($found !== null) {
            $found->update($values);
            return $found;
        }
        try {
            return static::create($attributes + $values);
        } catch (\PDOException $e) {
            if (self::isUniqueViolation($e)) {
                $winner = $find();
                if ($winner !== null) {
                    $winner->update($values);
                    return $winner;
                }
            }
            throw $e;
        }
    }

    private static function isUniqueViolation(\PDOException $e): bool
    {
        $code = (string) $e->getCode();
        $msg = strtolower($e->getMessage());
        return $code === '23000' || $code === '23505'
            || str_contains($msg, 'unique constraint')
            || str_contains($msg, 'duplicate entry');
    }

    // --- Instance Attributes, Casting & Dirty Tracking ---

    /**
     * Mass-assigns attributes subject to $fillable / $guarded rules.
     *
     * @param array<string, mixed> $attributes
     */
    public function fill(array $attributes): static
    {
        if ($attributes !== [] && static::isTotallyGuarded()) {
            // Silently dropping everything would save empty rows; saying so points at the missing $fillable
            $first = (string) array_key_first($attributes);
            throw new LogicException(static::class . " blocks mass assignment of '{$first}': it lists no \$fillable columns. "
                . 'List the columns users may set in $fillable, or set $guarded = [] to accept every column.');
        }
        foreach ($attributes as $key => $value) {
            if ($this->isFillable((string) $key)) {
                $this->setAttribute((string) $key, $value);
            }
        }
        return $this;
    }

    public function isFillable(string $key): bool
    {
        // Only plain column names: the query builder trims names and SQLite and MySQL ignore case, so
        // ' is_admin' or 'IS_ADMIN' would otherwise write the guarded is_admin column under another spelling
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $key) !== 1) {
            return false;
        }
        if (static::$fillable !== []) {
            return in_array($key, static::$fillable, true);
        }
        $lower = strtolower($key);
        foreach (static::$guarded as $guard) {
            $guard = strtolower(trim((string) $guard));
            if ($guard === '*' || $guard === $lower) {
                return false;
            }
        }
        return true;
    }

    /** True when mass assignment can't set any column: no $fillable list and '*' in $guarded. */
    public static function isTotallyGuarded(): bool
    {
        return static::$fillable === [] && in_array('*', array_map(static fn (mixed $g): string => trim((string) $g), static::$guarded), true);
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $this->serializeForStorage($key, $value);
    }

    public function getAttribute(string $key): mixed
    {
        if (array_key_exists($key, $this->attributes)) {
            return $this->castAttribute($key, $this->attributes[$key]);
        }
        if (array_key_exists($key, $this->relations)) {
            return $this->relations[$key];
        }
        if (static::isRelationMethod($key)) {
            $res = $this->{$key}();
            if ($res instanceof Relation) {
                $loaded = $res->getResults();
                $this->relations[$key] = $loaded;
                return $loaded;
            }
        }
        return null;
    }

    /**
     * Whether $name is a relationship method: one declared to return a Relation. `$model->{$name}` and
     * `with($name)` call only these, so a name taken from a request can't reach delete(), save() or any other
     * public method. The return type is read without calling the method.
     */
    public static function isRelationMethod(string $name): bool
    {
        if ($name === '' || !method_exists(static::class, $name)) {
            return false; // not cached, so made-up names from requests don't grow the cache
        }
        $cacheKey = static::class . '::' . strtolower($name);
        if (!isset(self::$relationMethods[$cacheKey])) {
            $method = new ReflectionMethod(static::class, $name);
            $type = $method->getReturnType();
            self::$relationMethods[$cacheKey] = !$method->isStatic()
                && $method->getNumberOfRequiredParameters() === 0
                && $type instanceof ReflectionNamedType
                && !$type->isBuiltin()
                && is_a($type->getName(), Relation::class, true);
        }
        return self::$relationMethods[$cacheKey];
    }

    public function __get(string $name): mixed
    {
        return $this->getAttribute($name);
    }

    public function __set(string $name, mixed $value): void
    {
        $this->setAttribute($name, $value);
    }

    public function __isset(string $name): bool
    {
        return array_key_exists($name, $this->attributes) || array_key_exists($name, $this->relations);
    }

    public function getKey(): int|string|null
    {
        $val = $this->attributes[static::$primaryKey] ?? null;
        return (is_int($val) || is_string($val)) ? $val : null;
    }

    public function exists(): bool
    {
        return $this->exists;
    }

    public function trashed(): bool
    {
        return static::$softDeletes && ($this->attributes[static::$deletedAtColumn] ?? null) !== null;
    }

    /** @return array<string, mixed> columns that changed since last save/load */
    public function getDirty(): array
    {
        $dirty = [];
        foreach ($this->attributes as $k => $v) {
            if (!array_key_exists($k, $this->original) || $this->original[$k] !== $v) {
                $dirty[$k] = $v;
            }
        }
        return $dirty;
    }

    public function isDirty(?string $attribute = null): bool
    {
        $dirty = $this->getDirty();
        return $attribute === null ? $dirty !== [] : array_key_exists($attribute, $dirty);
    }

    /** @return array<string, mixed>|mixed */
    public function getOriginal(?string $key = null): mixed
    {
        return $key === null ? $this->original : ($this->original[$key] ?? null);
    }

    // --- Persistence ---

    public function save(): bool
    {
        $now = gmdate('Y-m-d H:i:s');

        if ($this->exists) {
            $dirty = $this->getDirty();
            if ($dirty === []) {
                return true;
            }
            $this->updating();
            if (static::$timestamps) {
                $this->attributes['updated_at'] = $now;
                $dirty = $this->getDirty();
            }
            $key = $this->getKey();
            if ($key === null) {
                throw new RuntimeException('Cannot update model without primary key value');
            }
            Db::table(static::tableName(), static::$connection)
                ->where(static::$primaryKey, $key)
                ->update($dirty);
            $this->original = $this->attributes;
            $this->updated();
            return true;
        }

        $this->creating();
        if (static::$timestamps) {
            $this->attributes['created_at'] ??= $now;
            $this->attributes['updated_at'] ??= $now;
        }

        $id = Db::table(static::tableName(), static::$connection)->insertGetId($this->attributes);
        if (!isset($this->attributes[static::$primaryKey]) && $id !== '') {
            $this->attributes[static::$primaryKey] = ctype_digit($id) ? (int) $id : $id;
        }
        $this->exists = true;
        $this->original = $this->attributes;
        $this->created();
        return true;
    }

    /** @param array<string, mixed> $attributes */
    public function update(array $attributes): bool
    {
        $this->fill($attributes);
        return $this->save();
    }

    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }
        $this->deleting();
        $key = $this->getKey();
        if ($key === null) {
            return false;
        }

        if (static::$softDeletes) {
            $now = gmdate('Y-m-d H:i:s');
            $this->attributes[static::$deletedAtColumn] = $now;
            Db::table(static::tableName(), static::$connection)
                ->where(static::$primaryKey, $key)
                ->update([static::$deletedAtColumn => $now]);
            $this->original = $this->attributes;
            $this->deleted();
            return true;
        }

        Db::table(static::tableName(), static::$connection)
            ->where(static::$primaryKey, $key)
            ->delete();
        $this->exists = false;
        $this->deleted();
        return true;
    }

    public function forceDelete(): bool
    {
        if (!$this->exists) {
            return false;
        }
        $key = $this->getKey();
        if ($key === null) {
            return false;
        }
        $this->deleting();
        Db::table(static::tableName(), static::$connection)
            ->where(static::$primaryKey, $key)
            ->delete();
        $this->exists = false;
        $this->deleted();
        return true;
    }

    public function restore(): bool
    {
        if (!static::$softDeletes || !$this->exists) {
            return false;
        }
        $key = $this->getKey();
        if ($key === null) {
            return false;
        }
        $this->attributes[static::$deletedAtColumn] = null;
        Db::table(static::tableName(), static::$connection)
            ->where(static::$primaryKey, $key)
            ->update([static::$deletedAtColumn => null]);
        $this->original = $this->attributes;
        return true;
    }

    public function refresh(): static
    {
        $key = $this->getKey();
        if ($key === null) {
            return $this;
        }
        $row = Db::table(static::tableName(), static::$connection)->find($key, static::$primaryKey);
        if ($row !== null) {
            $this->attributes = $row;
            $this->original = $row;
            $this->relations = [];
            $this->exists = true;
        }
        return $this;
    }

    // --- Relationships ---

    public function setRelation(string $name, mixed $value): void
    {
        $this->relations[$name] = $value;
    }

    public function relationLoaded(string $name): bool
    {
        return array_key_exists($name, $this->relations);
    }

    /**
     * @template TRelated of Model
     * @param class-string<TRelated> $related
     * @return Relation<TRelated>
     */
    protected function hasOne(string $related, ?string $foreignKey = null, ?string $localKey = null): Relation
    {
        return new Relation(
            Relation::HAS_ONE,
            $this,
            $related,
            $foreignKey ?? $this->defaultForeignKey(),
            $localKey ?? static::$primaryKey,
        );
    }

    /**
     * @template TRelated of Model
     * @param class-string<TRelated> $related
     * @return Relation<TRelated>
     */
    protected function hasMany(string $related, ?string $foreignKey = null, ?string $localKey = null): Relation
    {
        return new Relation(
            Relation::HAS_MANY,
            $this,
            $related,
            $foreignKey ?? $this->defaultForeignKey(),
            $localKey ?? static::$primaryKey,
        );
    }

    /**
     * @template TRelated of Model
     * @param class-string<TRelated> $related
     * @return Relation<TRelated>
     */
    protected function belongsTo(string $related, ?string $foreignKey = null, ?string $ownerKey = null): Relation
    {
        $short = $related;
        if (($pos = strrpos($short, '\\')) !== false) {
            $short = substr($short, $pos + 1);
        }
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
        return new Relation(
            Relation::BELONGS_TO,
            $this,
            $related,
            $ownerKey ?? $related::primaryKeyName(),
            $foreignKey ?? ($snake . '_id'),
        );
    }

    /**
     * @template TRelated of Model
     * @param class-string<TRelated> $related
     * @return Relation<TRelated>
     */
    protected function belongsToMany(
        string $related,
        string $pivotTable,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
    ): Relation {
        $short = $related;
        if (($pos = strrpos($short, '\\')) !== false) {
            $short = substr($short, $pos + 1);
        }
        $relSnake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
        return new Relation(
            Relation::BELONGS_TO_MANY,
            $this,
            $related,
            $foreignPivotKey ?? $this->defaultForeignKey(),
            static::$primaryKey,
            $pivotTable,
            $relatedPivotKey ?? ($relSnake . '_id'),
        );
    }

    // --- Serialization (safe for .lyn props & JSON APIs) ---

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $hidden = array_flip(static::$hidden);
        $out = [];
        foreach ($this->attributes as $k => $v) {
            if (isset($hidden[$k])) {
                continue;
            }
            $out[$k] = $this->castAttribute($k, $v);
        }
        foreach ($this->relations as $name => $rel) {
            if (isset($hidden[$name])) {
                continue;
            }
            if ($rel instanceof self) {
                $out[$name] = $rel->toArray();
            } elseif (is_array($rel)) {
                $out[$name] = array_map(
                    static fn (mixed $item): mixed => $item instanceof self ? $item->toArray() : $item,
                    $rel,
                );
            } else {
                $out[$name] = $rel;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    // --- Lifecycle Hooks (override in subclasses) ---

    protected function creating(): void {}
    protected function created(): void {}
    protected function updating(): void {}
    protected function updated(): void {}
    protected function deleting(): void {}
    protected function deleted(): void {}

    // --- Helpers ---

    private function defaultForeignKey(): string
    {
        $short = static::class;
        if (($pos = strrpos($short, '\\')) !== false) {
            $short = substr($short, $pos + 1);
        }
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short)) . '_id';
    }

    private function castAttribute(string $key, mixed $value): mixed
    {
        if ($value === null || !isset(static::$casts[$key])) {
            return $value;
        }
        return match (strtolower(static::$casts[$key])) {
            'int', 'integer' => (int) $value,
            'float', 'double', 'real' => (float) $value,
            'bool', 'boolean' => self::toBool($value),
            'string' => (string) $value,
            'array', 'json' => is_array($value) ? $value : (json_decode((string) $value, true) ?? []),
            default => $value,
        };
    }

    /** Form values arrive as strings, where 'false', 'off' and 'no' mean false even though PHP reads them as true. */
    private static function toBool(mixed $value): bool
    {
        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['', '0', 'false', 'off', 'no'], true);
        }
        return (bool) $value;
    }

    private function serializeForStorage(string $key, mixed $value): mixed
    {
        if ($value === null || !isset(static::$casts[$key])) {
            return $value;
        }
        return match (strtolower(static::$casts[$key])) {
            'bool', 'boolean' => self::toBool($value) ? 1 : 0,
            'array', 'json' => is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => $value,
        };
    }
}
