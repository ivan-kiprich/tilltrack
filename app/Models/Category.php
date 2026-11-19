<?php

declare(strict_types=1);

namespace App\Models;

use App\Exceptions\CategoryHierarchyException;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $parent_id
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Category|null $parent
 * @property-read Collection<int, Category> $children
 * @property-read Collection<int, Product> $products
 */
#[Fillable(['name', 'parent_id'])]
final class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory;

    public const int MAX_DEPTH = 3;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'parent_id' => 'integer',
        ];
    }

    /**
     * Enforce the tree rules on every Eloquent write path.
     */
    protected static function booted(): void
    {
        self::saving(function (Category $category): void {
            if (! $category->isDirty('parent_id')) {
                return;
            }

            $error = $category->parentAssignmentError($category->parent_id);

            if ($error !== null) {
                throw new CategoryHierarchyException($error);
            }
        });
    }

    /**
     * Trim the category name on write.
     *
     * @return Attribute<string, string>
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => mb_trim($value),
        );
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Limit the query to root categories.
     *
     * @param  Builder<Category>  $query
     */
    #[Scope]
    protected function roots(Builder $query): void
    {
        $query->whereNull('parent_id');
    }

    /**
     * Take a row lock on the category and report whether it exists.
     *
     * Must run inside a transaction. Uses an explicit locking read so the lock is taken on every driver
     * and serializes against a concurrent category delete.
     */
    public static function lockExisting(int $id): bool
    {
        return self::query()->whereKey($id)->lockForUpdate()->first(['id']) !== null;
    }

    public function isRoot(): bool
    {
        return $this->parent_id === null;
    }

    /**
     * The nesting level of this category: 1 for a root, 2 for a child, and so on.
     */
    public function level(): int
    {
        if ($this->parent_id === null) {
            return 1;
        }

        return 1 + (self::levelOfId($this->parent_id) ?? 0);
    }

    /**
     * The id of this category plus the ids of all its descendants.
     *
     * @return list<int>
     */
    public function selfAndDescendantIds(): array
    {
        return array_merge(...$this->subtreeLevels());
    }

    /**
     * Check whether this category may take the given parent, without writing anything.
     *
     * @return string|null A human-readable reason, or null when the assignment is allowed.
     */
    public function parentAssignmentError(?int $parentId): ?string
    {
        if ($parentId === null) {
            return null;
        }

        if ($this->exists) {
            if ($parentId === $this->id) {
                return 'A category cannot be its own parent.';
            }

            if (in_array($parentId, $this->selfAndDescendantIds(), true)) {
                return 'A category cannot be moved under one of its own sub-categories.';
            }
        }

        $parentLevel = self::levelOfId($parentId);

        if ($parentLevel === null) {
            return null;
        }

        $subtreeHeight = $this->exists ? count($this->subtreeLevels()) : 1;

        if ($parentLevel + $subtreeHeight > self::MAX_DEPTH) {
            return 'Categories can be nested at most '.self::MAX_DEPTH.' levels deep.';
        }

        return null;
    }

    /**
     * Select options for the parent field: id => "Root > Child" path label.
     *
     * Excludes the given category and its descendants, and every candidate that would break the depth limit.
     * Built from a single query.
     *
     * @return array<int, string>
     */
    public static function parentOptionsFor(?Category $category): array
    {
        $nodes = self::treeNodes();
        $levels = self::levelsFrom($nodes);

        $excluded = [];
        $height = 1;

        if ($category?->exists === true) {
            $excluded = [$category->id => true];
            $frontier = [$category->id];
            $height = 0;

            while ($frontier !== []) {
                $height++;
                $next = [];

                foreach ($nodes as $id => $node) {
                    if ($node['parent_id'] !== null && in_array($node['parent_id'], $frontier, true) && ! isset($excluded[$id])) {
                        $excluded[$id] = true;
                        $next[] = $id;
                    }
                }

                $frontier = $next;
            }
        }

        $options = [];

        foreach ($nodes as $id => $node) {
            if (isset($excluded[$id]) || $levels[$id] + $height > self::MAX_DEPTH) {
                continue;
            }

            $options[$id] = self::pathLabel($nodes, $id);
        }

        asort($options);

        return $options;
    }

    /**
     * Select options for choosing a category: id => "Root > Child" path label, every level included.
     *
     * @return array<int, string>
     */
    public static function pathOptions(): array
    {
        $nodes = self::treeNodes();
        $options = [];

        foreach (array_keys($nodes) as $id) {
            $options[$id] = self::pathLabel($nodes, $id);
        }

        asort($options);

        return $options;
    }

    /**
     * Flat category list for client-side pickers, sorted by name.
     *
     * @return list<array{id: int, name: string, parent_id: int|null}>
     */
    public static function treeForPicker(): array
    {
        $nodes = [];

        foreach (self::query()->orderBy('name')->get(['id', 'parent_id', 'name']) as $category) {
            $nodes[] = ['id' => $category->id, 'name' => $category->name, 'parent_id' => $category->parent_id];
        }

        return $nodes;
    }

    /**
     * Active (non-archived) product count per category id, including all descendants.
     *
     * Two queries in total, rolled up in PHP.
     *
     * @return array<int, int>
     */
    public static function rolledUpActiveProductCounts(): array
    {
        $nodes = self::treeNodes();

        /** @var array<int, int> $direct */
        $direct = Product::query()
            ->selectRaw('category_id, count(*) as aggregate')
            ->groupBy('category_id')
            ->pluck('aggregate', 'category_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();

        $totals = [];

        foreach ($direct as $categoryId => $count) {
            $id = (int) $categoryId;
            $visited = [];

            while (isset($nodes[$id]) && ! isset($visited[$id])) {
                $visited[$id] = true;
                $totals[$id] = ($totals[$id] ?? 0) + $count;
                $id = $nodes[$id]['parent_id'] ?? 0;
            }
        }

        return $totals;
    }

    /**
     * Nesting level (1 for a root) per category id, from a single query.
     *
     * @return array<int, int>
     */
    public static function levelsById(): array
    {
        return self::levelsFrom(self::treeNodes());
    }

    /**
     * Build the "Root > Child" label for a node, guarded against cyclic data.
     *
     * @param  array<int, array{parent_id: int|null, name: string}>  $nodes
     */
    private static function pathLabel(array $nodes, int $id): string
    {
        $path = [$nodes[$id]['name']];
        $visited = [$id => true];
        $parentId = $nodes[$id]['parent_id'];

        while ($parentId !== null && isset($nodes[$parentId]) && ! isset($visited[$parentId])) {
            $visited[$parentId] = true;
            array_unshift($path, $nodes[$parentId]['name']);
            $parentId = $nodes[$parentId]['parent_id'];
        }

        return implode(' > ', $path);
    }

    /**
     * @return array<int, array{parent_id: int|null, name: string}>
     */
    private static function treeNodes(): array
    {
        $nodes = [];

        foreach (self::query()->get(['id', 'parent_id', 'name']) as $row) {
            $nodes[$row->id] = ['parent_id' => $row->parent_id, 'name' => $row->name];
        }

        return $nodes;
    }

    /**
     * @param  array<int, array{parent_id: int|null, name: string}>  $nodes
     * @return array<int, int>
     */
    private static function levelsFrom(array $nodes): array
    {
        $levels = [];

        foreach (array_keys($nodes) as $id) {
            $level = 1;
            $parentId = $nodes[$id]['parent_id'];
            $visited = [$id => true];

            while ($parentId !== null && isset($nodes[$parentId]) && ! isset($visited[$parentId])) {
                $visited[$parentId] = true;
                $level++;
                $parentId = $nodes[$parentId]['parent_id'];
            }

            $levels[$id] = $level;
        }

        return $levels;
    }

    /**
     * Breadth-first walk of this category's subtree, one list of ids per level.
     *
     * @return non-empty-list<list<int>>
     */
    private function subtreeLevels(): array
    {
        $frontier = [$this->id];
        $levels = [$frontier];
        $visited = [$this->id => true];

        while (true) {
            /** @var list<int> $next */
            $next = [];

            foreach (self::query()->whereIn('parent_id', $frontier)->pluck('id') as $id) {
                $id = (int) $id;

                if (isset($visited[$id])) {
                    continue;
                }

                $visited[$id] = true;
                $next[] = $id;
            }

            if ($next === []) {
                return $levels;
            }

            $levels[] = $next;
            $frontier = $next;
        }
    }

    /**
     * Walk up from the given category id and return its level, or null if it does not exist.
     */
    private static function levelOfId(int $id): ?int
    {
        $current = self::query()->whereKey($id)->first(['id', 'parent_id']);

        if ($current === null) {
            return null;
        }

        $level = 1;
        $visited = [$current->id => true];

        while ($current->parent_id !== null && $level <= self::MAX_DEPTH) {
            if (isset($visited[$current->parent_id])) {
                break;
            }

            $current = self::query()->whereKey($current->parent_id)->first(['id', 'parent_id']);

            if ($current === null) {
                break;
            }

            $visited[$current->id] = true;
            $level++;
        }

        return $level;
    }
}
