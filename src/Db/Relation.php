<?php

declare(strict_types=1);

namespace Lyn\Db;

use InvalidArgumentException;

/**
 * Relationship descriptor supporting lazy loading, batched N+1-free eager loading,
 * and many-to-many pivot operations (attach, detach, sync).
 *
 * @template TRelated of Model
 */
final class Relation
{
    public const HAS_ONE = 'hasOne';
    public const HAS_MANY = 'hasMany';
    public const BELONGS_TO = 'belongsTo';
    public const BELONGS_TO_MANY = 'belongsToMany';

    /**
     * @param class-string<TRelated> $relatedClass
     */
    public function __construct(
        public readonly string $type,
        public readonly Model $parent,
        public readonly string $relatedClass,
        public readonly string $foreignKey,
        public readonly string $localKey,
        public readonly ?string $pivotTable = null,
        public readonly ?string $relatedPivotKey = null,
    ) {
    }

    /**
     * Executes the relation query for a single parent model (lazy load).
     *
     * @return TRelated|list<TRelated>|null
     */
    public function getResults(): Model|array|null
    {
        $localVal = $this->parent->getAttribute($this->localKey);
        if ($localVal === null) {
            return ($this->type === self::HAS_MANY || $this->type === self::BELONGS_TO_MANY) ? [] : null;
        }

        /** @var ModelQuery<TRelated> $q */
        $q = ($this->relatedClass)::query();

        return match ($this->type) {
            self::HAS_ONE => $q->where($this->foreignKey, $localVal)->first(),
            self::HAS_MANY => $q->where($this->foreignKey, $localVal)->get(),
            self::BELONGS_TO => $q->where($this->foreignKey, $localVal)->first(),
            self::BELONGS_TO_MANY => $this->loadBelongsToMany([$this->parent])[(string) $localVal] ?? [],
            default => throw new InvalidArgumentException("Unknown relation type: {$this->type}"),
        };
    }

    /**
     * Batch-loads this relation for a list of parent models in a single SQL query (zero N+1),
     * attaching the loaded results onto each parent under $relationName.
     *
     * @param list<Model> $parents
     * @param list<string> $nested child relations to eager-load on the related models
     */
    public function eagerLoad(array $parents, string $relationName, array $nested = []): void
    {
        if ($parents === []) {
            return;
        }

        $keys = [];
        foreach ($parents as $p) {
            $v = $p->getAttribute($this->localKey);
            if ($v !== null) {
                $keys[(string) $v] = $v;
            }
        }
        $uniqueKeys = array_values($keys);

        if ($uniqueKeys === []) {
            $empty = ($this->type === self::HAS_MANY || $this->type === self::BELONGS_TO_MANY) ? [] : null;
            foreach ($parents as $p) {
                $p->setRelation($relationName, $empty);
            }
            return;
        }

        if ($this->type === self::BELONGS_TO_MANY) {
            $grouped = $this->loadBelongsToMany($parents, $nested);
            foreach ($parents as $p) {
                $k = (string) ($p->getAttribute($this->localKey) ?? '');
                $p->setRelation($relationName, $grouped[$k] ?? []);
            }
            return;
        }

        /** @var ModelQuery<TRelated> $q */
        $q = ($this->relatedClass)::query()->whereIn($this->foreignKey, $uniqueKeys);
        if ($nested !== []) {
            $q = $q->with(...$nested);
        }
        $relatedRows = $q->get();

        if ($this->type === self::HAS_ONE || $this->type === self::BELONGS_TO) {
            $map = [];
            foreach ($relatedRows as $r) {
                $k = (string) ($r->getAttribute($this->foreignKey) ?? '');
                if (!isset($map[$k])) {
                    $map[$k] = $r;
                }
            }
            foreach ($parents as $p) {
                $k = (string) ($p->getAttribute($this->localKey) ?? '');
                $p->setRelation($relationName, $map[$k] ?? null);
            }
            return;
        }

        // HAS_MANY
        $grouped = [];
        foreach ($relatedRows as $r) {
            $k = (string) ($r->getAttribute($this->foreignKey) ?? '');
            $grouped[$k][] = $r;
        }
        foreach ($parents as $p) {
            $k = (string) ($p->getAttribute($this->localKey) ?? '');
            $p->setRelation($relationName, $grouped[$k] ?? []);
        }
    }

    /**
     * Attaches one or more related IDs in a belongsToMany pivot table (skips duplicates).
     *
     * @param int|string|list<int|string> $ids
     * @param array<string, mixed> $extraPivotColumns
     */
    public function attach(int|string|array $ids, array $extraPivotColumns = []): void
    {
        $this->assertBelongsToMany();
        $parentId = $this->parent->getKey();
        if ($parentId === null) {
            throw new InvalidArgumentException('Cannot attach pivot rows on an unsaved model');
        }
        $idList = array_values(array_unique(is_array($ids) ? $ids : [$ids]));
        $conn = $this->parent->connectionName();

        Db::transaction(function () use ($idList, $parentId, $conn, $extraPivotColumns): void {
            foreach ($idList as $relatedId) {
                $exists = Db::table((string) $this->pivotTable, $conn)
                    ->where($this->foreignKey, $parentId)
                    ->where((string) $this->relatedPivotKey, $relatedId)
                    ->exists();
                if (!$exists) {
                    Db::table((string) $this->pivotTable, $conn)->insert([
                        $this->foreignKey => $parentId,
                        (string) $this->relatedPivotKey => $relatedId,
                    ] + $extraPivotColumns);
                }
            }
        }, $conn);
    }

    /**
     * Detaches specific related IDs (or all if null) from the pivot table.
     *
     * @param int|string|list<int|string>|null $ids
     */
    public function detach(int|string|array|null $ids = null): int
    {
        $this->assertBelongsToMany();
        $parentId = $this->parent->getKey();
        if ($parentId === null) {
            return 0;
        }
        $q = Db::table((string) $this->pivotTable, $this->parent->connectionName())
            ->where($this->foreignKey, $parentId);
        if ($ids !== null) {
            $q = $q->whereIn((string) $this->relatedPivotKey, is_array($ids) ? $ids : [$ids]);
        }
        return $q->delete();
    }

    /**
     * Replaces the pivot table rows for this parent with exactly $ids.
     *
     * @param list<int|string> $ids
     */
    public function sync(array $ids): void
    {
        $this->assertBelongsToMany();
        Db::transaction(function () use ($ids): void {
            $this->detach();
            if ($ids !== []) {
                $this->attach($ids);
            }
        }, $this->parent->connectionName());
    }

    /**
     * @param list<Model> $parents
     * @param list<string> $nested
     * @return array<string, list<TRelated>>
     */
    private function loadBelongsToMany(array $parents, array $nested = []): array
    {
        $parentIds = [];
        foreach ($parents as $p) {
            $id = $p->getAttribute($this->localKey);
            if ($id !== null) {
                $parentIds[(string) $id] = $id;
            }
        }
        if ($parentIds === []) {
            return [];
        }

        $conn = $this->parent->connectionName();
        $pivotRows = Db::table((string) $this->pivotTable, $conn)
            ->whereIn($this->foreignKey, array_values($parentIds))
            ->get();

        if ($pivotRows === []) {
            return [];
        }

        $relatedIds = [];
        foreach ($pivotRows as $pr) {
            $rid = $pr[(string) $this->relatedPivotKey] ?? null;
            if ($rid !== null) {
                $relatedIds[(string) $rid] = $rid;
            }
        }
        if ($relatedIds === []) {
            return [];
        }

        $relatedPk = ($this->relatedClass)::primaryKeyName();
        /** @var ModelQuery<TRelated> $q */
        $q = ($this->relatedClass)::query()->whereIn($relatedPk, array_values($relatedIds));
        if ($nested !== []) {
            $q = $q->with(...$nested);
        }
        $relatedById = [];
        foreach ($q->get() as $rel) {
            $relatedById[(string) $rel->getKey()] = $rel;
        }

        $grouped = [];
        foreach ($pivotRows as $pr) {
            $pid = (string) ($pr[$this->foreignKey] ?? '');
            $rid = (string) ($pr[(string) $this->relatedPivotKey] ?? '');
            if (isset($relatedById[$rid])) {
                $grouped[$pid][] = $relatedById[$rid];
            }
        }
        return $grouped;
    }

    private function assertBelongsToMany(): void
    {
        if ($this->type !== self::BELONGS_TO_MANY || $this->pivotTable === null || $this->relatedPivotKey === null) {
            throw new InvalidArgumentException('Pivot operations (attach/detach/sync) are only available on belongsToMany relations');
        }
    }
}
