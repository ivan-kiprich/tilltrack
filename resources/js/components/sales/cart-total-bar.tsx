import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

type Props = {
    itemCount: number;
    total: string;
    className?: string;
};

export function CartTotalBar({ itemCount, total, className }: Props) {
    return (
        <div
            className={cn(
                'sticky bottom-0 z-20 -mx-4 flex items-center justify-between gap-3 border-t bg-background/95 p-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))] backdrop-blur',
                className,
            )}
        >
            <div className="min-w-0">
                <p className="text-xs text-muted-foreground">
                    {itemCount} {itemCount === 1 ? 'item' : 'items'}
                </p>
                <p className="truncate text-lg font-semibold tabular-nums">
                    {total}
                </p>
            </div>
            <Button
                type="button"
                size="lg"
                className="h-11 shrink-0"
                disabled
                aria-disabled="true"
            >
                Complete sale
            </Button>
        </div>
    );
}
