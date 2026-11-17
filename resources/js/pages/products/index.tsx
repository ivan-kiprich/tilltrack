import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import Heading from '@/components/heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatMoney } from '@/lib/format-money';
import { index } from '@/routes/products';

type StockStatus = 'ok' | 'low' | 'out';

type ProductLookupItem = {
    id: number;
    name: string;
    category: string;
    selling_price: string;
    quantity: number;
    stock_status: StockStatus;
};

type CategoryOption = {
    id: number;
    name: string;
};

type ProductFilters = {
    search: string | null;
    category: number | null;
};

type PaginatedProducts = {
    data: ProductLookupItem[];
    links: { prev: string | null; next: string | null };
    meta: {
        current_page: number;
        last_page: number;
        from: number | null;
        to: number | null;
        total: number;
    };
};

type Props = {
    products: PaginatedProducts;
    categories: CategoryOption[];
    filters: ProductFilters;
};

const ALL_CATEGORIES = 'all';
const SEARCH_DEBOUNCE_MS = 300;
const PARTIAL_PROPS = ['products', 'filters'];

const stockBadge: Record<StockStatus, { label: string; className: string }> = {
    out: {
        label: 'Out of stock',
        className: 'border-transparent bg-destructive text-white',
    },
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

export default function ProductsIndex({
    products,
    categories,
    filters,
}: Props) {
    const { shop } = usePage().props;
    const [search, setSearch] = useState(filters.search ?? '');
    const isFirstRender = useRef(true);

    const visit = (nextSearch: string, nextCategory: number | null) => {
        const query: Record<string, string | number> = {};

        if (nextSearch.trim() !== '') {
            query.search = nextSearch.trim();
        }

        if (nextCategory !== null) {
            query.category = nextCategory;
        }

        router.get(index.url(), query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: PARTIAL_PROPS,
        });
    };

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;

            return;
        }

        if (search.trim() === (filters.search ?? '')) {
            return;
        }

        const timer = setTimeout(
            () => visit(search, filters.category),
            SEARCH_DEBOUNCE_MS,
        );

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const hasFilters = filters.search !== null || filters.category !== null;
    const { meta, links } = products;

    return (
        <>
            <Head title="Products" />

            <div className="space-y-4 p-4">
                <Heading
                    title="Products"
                    description="Look up prices and stock"
                />

                <div className="flex flex-col gap-2 sm:flex-row">
                    <Input
                        type="search"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Search products"
                        aria-label="Search products"
                        className="h-11 w-full sm:flex-1"
                    />
                    <Select
                        value={
                            filters.category !== null
                                ? String(filters.category)
                                : ALL_CATEGORIES
                        }
                        onValueChange={(value) =>
                            visit(
                                search,
                                value === ALL_CATEGORIES ? null : Number(value),
                            )
                        }
                    >
                        <SelectTrigger
                            aria-label="Category"
                            className="h-11 w-full min-w-0 sm:w-64"
                        >
                            <SelectValue placeholder="All categories" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL_CATEGORIES}>
                                All categories
                            </SelectItem>
                            {categories.map((category) => (
                                <SelectItem
                                    key={category.id}
                                    value={String(category.id)}
                                >
                                    {category.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                {products.data.length === 0 ? (
                    <div className="rounded-lg border p-6 text-center text-sm text-muted-foreground">
                        <p>No products match your search.</p>
                        {hasFilters && (
                            <Button variant="link" asChild>
                                <Link href={index()}>Clear filters</Link>
                            </Button>
                        )}
                    </div>
                ) : (
                    <ul className="space-y-2">
                        {products.data.map((product) => (
                            <li
                                key={product.id}
                                className="space-y-1 rounded-lg border p-3"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <span className="min-w-0 font-medium break-words">
                                        {product.name}
                                    </span>
                                    <Badge
                                        className={
                                            stockBadge[product.stock_status]
                                                .className
                                        }
                                    >
                                        {stockBadge[product.stock_status].label}
                                    </Badge>
                                </div>
                                <div className="flex items-center justify-between gap-2">
                                    <span className="min-w-0 truncate text-sm text-muted-foreground">
                                        {product.category}
                                    </span>
                                    <span className="font-semibold tabular-nums">
                                        {formatMoney(
                                            product.selling_price,
                                            shop.currency,
                                        )}
                                    </span>
                                </div>
                                <p className="text-sm text-muted-foreground tabular-nums">
                                    Quantity: {product.quantity}
                                </p>
                            </li>
                        ))}
                    </ul>
                )}

                {meta.last_page > 1 && (
                    <nav
                        aria-label="Pagination"
                        className="flex items-center justify-between gap-2"
                    >
                        <Button
                            variant="outline"
                            asChild={links.prev !== null}
                            disabled={links.prev === null}
                        >
                            {links.prev !== null ? (
                                <Link
                                    href={links.prev}
                                    preserveScroll
                                    only={PARTIAL_PROPS}
                                >
                                    Previous
                                </Link>
                            ) : (
                                'Previous'
                            )}
                        </Button>
                        <div className="text-center text-xs text-muted-foreground">
                            <p>
                                Page {meta.current_page} of {meta.last_page}
                            </p>
                            <p>
                                Showing {meta.from}-{meta.to} of {meta.total}
                            </p>
                        </div>
                        <Button
                            variant="outline"
                            asChild={links.next !== null}
                            disabled={links.next === null}
                        >
                            {links.next !== null ? (
                                <Link
                                    href={links.next}
                                    preserveScroll
                                    only={PARTIAL_PROPS}
                                >
                                    Next
                                </Link>
                            ) : (
                                'Next'
                            )}
                        </Button>
                    </nav>
                )}
            </div>
        </>
    );
}

ProductsIndex.layout = {
    breadcrumbs: [
        {
            title: 'Products',
            href: index(),
        },
    ],
};
