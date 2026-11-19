import { ChevronLeft } from 'lucide-react';
import { useMemo } from 'react';
import { Button } from '@/components/ui/button';

export type CategoryNode = {
    id: number;
    name: string;
    parent_id: number | null;
};

type Props = {
    categories: CategoryNode[];
    path: number[];
    onPathChange: (path: number[]) => void;
};

export function CategoryChips({ categories, path, onPathChange }: Props) {
    const { byId, childrenOf } = useMemo(() => {
        const byId = new Map(categories.map((node) => [node.id, node]));
        const childrenOf = new Map<number | null, CategoryNode[]>();

        categories.forEach((node) => {
            const siblings = childrenOf.get(node.parent_id) ?? [];

            siblings.push(node);
            childrenOf.set(node.parent_id, siblings);
        });

        return { byId, childrenOf };
    }, [categories]);

    const currentId = path.length > 0 ? path[path.length - 1] : null;
    const current = currentId === null ? null : byId.get(currentId);
    const options = childrenOf.get(currentId) ?? [];

    return (
        <div
            role="group"
            aria-label="Categories"
            className="flex flex-wrap items-center gap-2"
        >
            <Button
                type="button"
                variant={path.length === 0 ? 'default' : 'outline'}
                aria-pressed={path.length === 0}
                className="h-11"
                onClick={() => onPathChange([])}
            >
                All
            </Button>
            {path.length > 0 && (
                <Button
                    type="button"
                    variant="ghost"
                    className="h-11"
                    onClick={() => onPathChange(path.slice(0, -1))}
                >
                    <ChevronLeft />
                    Back
                </Button>
            )}
            {current && (
                <Button type="button" aria-pressed className="h-11 max-w-full">
                    <span className="truncate">{current.name}</span>
                </Button>
            )}
            {options.map((node) => (
                <Button
                    key={node.id}
                    type="button"
                    variant="outline"
                    aria-pressed={false}
                    className="h-11 max-w-full"
                    onClick={() => onPathChange([...path, node.id])}
                >
                    <span className="truncate">{node.name}</span>
                </Button>
            ))}
        </div>
    );
}
