import { Head, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useReducer, useState } from 'react';
import { CartLine } from '@/components/sales/cart-line';
import { CartTotalBar } from '@/components/sales/cart-total-bar';
import { CategoryChips } from '@/components/sales/category-chips';
import type { CategoryNode } from '@/components/sales/category-chips';
import { ProductResults } from '@/components/sales/product-results';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useProductSearch } from '@/hooks/use-product-search';
import {
    cartItemCount,
    cartReducer,
    cartTotalCents,
    currencyDecimals,
    fromCents,
} from '@/lib/cart';
import { formatMoney } from '@/lib/format-money';
import { create } from '@/routes/sales';

type Props = {
    idempotencyKey: string;
    categories: CategoryNode[];
};

export default function SalesCreate({ categories }: Props) {
    const { shop } = usePage().props;
    const [search, setSearch] = useState('');
    const [path, setPath] = useState<number[]>([]);
    const [cart, dispatch] = useReducer(cartReducer, []);
    const category = path.length > 0 ? path[path.length - 1] : null;
    const { products, status, refreshing, retry } = useProductSearch(
        search,
        category,
    );
    const decimals = useMemo(
        () => currencyDecimals(shop.currency),
        [shop.currency],
    );

    useEffect(() => {
        dispatch({ type: 'syncStock', products });
    }, [products]);

    const total = formatMoney(
        fromCents(cartTotalCents(cart, decimals), decimals),
        shop.currency,
    );

    return (
        <>
            <Head title="New Sale" />

            <div className="grid gap-6 p-4 md:grid-cols-2 md:items-start">
                <section
                    aria-label="Find products"
                    className="min-w-0 space-y-4"
                >
                    <div className="space-y-2">
                        <Label htmlFor="sale-product-search">
                            Search products
                        </Label>
                        <Input
                            id="sale-product-search"
                            type="search"
                            className="h-11"
                            value={search}
                            placeholder="Product name"
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </div>
                    <CategoryChips
                        categories={categories}
                        path={path}
                        onPathChange={setPath}
                    />
                    <ProductResults
                        products={products}
                        status={status}
                        refreshing={refreshing}
                        currency={shop.currency}
                        onAdd={(product) => dispatch({ type: 'add', product })}
                        onRetry={retry}
                    />
                </section>

                <section aria-label="Cart" className="min-w-0 space-y-3">
                    <h2 className="text-lg font-semibold">Cart</h2>
                    {cart.length === 0 ? (
                        <div className="rounded-lg border p-6 text-center text-sm text-muted-foreground">
                            Tap a product to add it to the sale.
                        </div>
                    ) : (
                        <ul className="space-y-2">
                            {cart.map((line) => (
                                <CartLine
                                    key={line.product_id}
                                    line={line}
                                    currency={shop.currency}
                                    decimals={decimals}
                                    onQuantityChange={(productId, quantity) =>
                                        dispatch({
                                            type: 'setQuantity',
                                            productId,
                                            quantity,
                                        })
                                    }
                                    onRemove={(productId) =>
                                        dispatch({ type: 'remove', productId })
                                    }
                                />
                            ))}
                        </ul>
                    )}
                </section>

                <CartTotalBar
                    className="md:col-span-2"
                    itemCount={cartItemCount(cart)}
                    total={total}
                />
            </div>
        </>
    );
}

SalesCreate.layout = {
    breadcrumbs: [
        {
            title: 'New Sale',
            href: create(),
        },
    ],
};
