import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useMemo, useReducer, useState } from 'react';
import type { ActionDispatch } from 'react';
import { CartLine } from '@/components/sales/cart-line';
import { CartTotalBar } from '@/components/sales/cart-total-bar';
import { CategoryChips } from '@/components/sales/category-chips';
import type { CategoryNode } from '@/components/sales/category-chips';
import { ProductResults } from '@/components/sales/product-results';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useProductSearch } from '@/hooks/use-product-search';
import type { CartAction } from '@/lib/cart';
import {
    cartItemCount,
    cartReducer,
    cartTotalCents,
    currencyDecimals,
    fromCents,
} from '@/lib/cart';
import { formatMoney } from '@/lib/format-money';
import { login } from '@/routes';
import { create, store } from '@/routes/sales';

type Props = {
    idempotencyKey: string;
    categories: CategoryNode[];
};

type SaleForm = {
    idempotency_key: string;
    lines: { product_id: number; quantity: number }[];
};

const USED_KEYS_STORAGE = 'sales.usedIdempotencyKeys';

function usedSaleKeys(): string[] {
    if (typeof window === 'undefined') {
        return [];
    }

    try {
        const parsed: unknown = JSON.parse(
            window.sessionStorage.getItem(USED_KEYS_STORAGE) ?? '[]',
        );

        return Array.isArray(parsed)
            ? parsed.filter((key): key is string => typeof key === 'string')
            : [];
    } catch {
        return [];
    }
}

function markSaleKeyUsed(key: string): void {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.sessionStorage.setItem(
            USED_KEYS_STORAGE,
            JSON.stringify([...usedSaleKeys(), key].slice(-50)),
        );
    } catch {
        // sessionStorage unavailable: the server-side guard still applies.
    }
}

export default function SalesCreate({ idempotencyKey, categories }: Props) {
    const { shop } = usePage().props;
    const [search, setSearch] = useState('');
    const [path, setPath] = useState<number[]>([]);
    const [cart, cartDispatch] = useReducer(cartReducer, []);
    const form = useForm<SaleForm>({ idempotency_key: '', lines: [] });
    const { clearErrors } = form;
    const dispatch: ActionDispatch<[CartAction]> = (action) => {
        clearErrors();
        cartDispatch(action);
    };
    const category = path.length > 0 ? path[path.length - 1] : null;
    const { products, status, refreshing, retry } = useProductSearch(
        search,
        category,
    );
    const decimals = useMemo(
        () => currencyDecimals(shop.currency),
        [shop.currency],
    );

    const keyIsUsed = usedSaleKeys().includes(idempotencyKey);

    useEffect(() => {
        if (keyIsUsed) {
            router.reload({ only: ['idempotencyKey'] });
        }
    }, [keyIsUsed, idempotencyKey]);

    useEffect(() => {
        cartDispatch({ type: 'syncStock', products });
    }, [products]);

    const total = formatMoney(
        fromCents(cartTotalCents(cart, decimals), decimals),
        shop.currency,
    );

    const submit = () => {
        if (cart.length === 0 || form.processing || keyIsUsed) {
            return;
        }

        const key = idempotencyKey;

        form.transform(() => ({
            idempotency_key: key,
            lines: cart.map(({ product_id, quantity }) => ({
                product_id,
                quantity,
            })),
        }));
        form.submit(store(), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => markSaleKeyUsed(key),
            onHttpException: (response) => {
                if (response.status === 401) {
                    router.visit(login());

                    return false;
                }

                if (response.status === 419) {
                    window.location.reload();

                    return false;
                }
            },
        });
    };

    const lineError = (index: number): string | undefined =>
        form.errors[`lines.${index}.quantity` as keyof SaleForm] ??
        form.errors[`lines.${index}.product_id` as keyof SaleForm];
    const saleError = form.errors.lines ?? form.errors.idempotency_key;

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
                            {cart.map((line, index) => (
                                <CartLine
                                    key={line.product_id}
                                    line={line}
                                    error={lineError(index)}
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

                {saleError && (
                    <div
                        role="alert"
                        className="rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-800 md:col-span-2 dark:border-red-900 dark:bg-red-950 dark:text-red-200"
                    >
                        {saleError}
                    </div>
                )}

                <CartTotalBar
                    className="md:col-span-2"
                    canSubmit={cart.length > 0 && !keyIsUsed}
                    processing={form.processing}
                    onSubmit={submit}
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
