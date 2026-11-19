import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

type Props = {
    itemCount: number;
    total: string;
    canSubmit: boolean;
    processing: boolean;
    onSubmit: () => void;
    className?: string;
};

export function CartTotalBar({
    itemCount,
    total,
    canSubmit,
    processing,
    onSubmit,
    className,
}: Props) {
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
                disabled={!canSubmit || processing}
                aria-busy={processing}
                onClick={onSubmit}
            >
                {processing ? (
                    <>
                        <Spinner /> Completing...
                    </>
                ) : (
                    'Complete sale'
                )}
            </Button>
        </div>
    );
}
