import { Plus } from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import type { SaleProduct, StockStatus } from '@/lib/cart';
import { formatMoney } from '@/lib/format-money';
import { cn } from '@/lib/utils';
import type { ProductSearchStatus } from '@/hooks/use-product-search';

const stockBadge: Record<StockStatus, { label: string; className: string }> = {
    low: {
        label: 'Low stock',
        className:
            'border-transparent bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200',
    },
    ok: {
        label: 'In stock',
        className:
            'border-transparent bg-green-100 text-green-900 dark:bg-green-900/40 dark:text-green-200',
    },
};

type Props = {
    products: SaleProduct[];
    status: ProductSearchStatus;
    refreshing: boolean;
    currency: string;
    onAdd: (product: SaleProduct) => void;
    onRetry: () => void;
};

export function ProductResults({
    products,
    status,
    refreshing,
    currency,
    onAdd,
    onRetry,
}: Props) {
    if (status === 'loading') {
        return (
            <div className="space-y-2" aria-busy="true">
                {[0, 1, 2, 3].map((key) => (
                    <Skeleton key={key} className="h-16 w-full" />
                ))}
            </div>
        );
    }

    if (status === 'error') {
        return (
            <Alert variant="destructive">
                <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
                    <span>Could not load products.</span>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="h-11"
                        onClick={onRetry}
                    >
                        Retry
                    </Button>
                </AlertDescription>
            </Alert>
        );
    }

    if (products.length === 0) {
        return (
            <div
                className={cn(
                    'rounded-lg border p-6 text-center text-sm text-muted-foreground',
                    refreshing && 'opacity-60',
                )}
            >
                No products in stock match.
            </div>
        );
    }

    return (
        <ul
            className={cn(
                'space-y-2 transition-opacity',
                refreshing && 'opacity-60',
            )}
            aria-busy={refreshing}
        >
            {products.map((product) => (
                <li
                    key={product.id}
                    className="flex min-h-11 items-center gap-3 rounded-lg border p-3"
                >
                    <div className="min-w-0 flex-1 space-y-1">
                        <p className="truncate font-medium">{product.name}</p>
                        <p className="truncate text-sm text-muted-foreground">
                            {product.category}
                        </p>
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="font-semibold tabular-nums">
                                {formatMoney(product.selling_price, currency)}
                            </span>
                            <Badge
                                className={
                                    stockBadge[product.stock_status].className
                                }
                            >
                                {stockBadge[product.stock_status].label}
                            </Badge>
                        </div>
                    </div>
                    <Button
                        type="button"
                        className="size-11 shrink-0"
                        aria-label={`Add ${product.name}`}
                        onClick={() => onAdd(product)}
                    >
                        <Plus />
                    </Button>
                </li>
            ))}
        </ul>
    );
}
