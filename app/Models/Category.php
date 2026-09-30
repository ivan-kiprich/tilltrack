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
