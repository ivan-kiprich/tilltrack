<?php

declare(strict_types=1);

namespace App\Actions\Categories;

use App\Exceptions\CategoryHierarchyException;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class SaveCategory
{
    /**
     * Create or update a category through the single locked write path.
     *
     * @param  array{name: string, parent_id?: int|null}  $data
     *
     * @throws ValidationException
     */
    public function handle(User $actor, ?Category $category, array $data): Category
    {
        $category ??= new Category;

        Gate::forUser($actor)->authorize($category->exists ? 'update' : 'create', $category->exists ? $category : Category::class);

        try {
            return DB::transaction(function () use ($category, $data): Category {
                Category::query()->lockForUpdate()->pluck('id');

                $category->fill([
                    'name' => $data['name'],
                    'parent_id' => $data['parent_id'] ?? null,
                ])->save();

                return $category;
            });
        } catch (CategoryHierarchyException $exception) {
            throw ValidationException::withMessages(['parent_id' => $exception->getMessage()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A category with this name already exists.']);
        }
    }
}
