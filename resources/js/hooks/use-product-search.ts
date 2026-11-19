import { router, useHttp } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import type { SaleProduct } from '@/lib/cart';
import { login } from '@/routes';
import { products as productsRoute } from '@/routes/sales';

const SEARCH_DEBOUNCE_MS = 300;

type SearchResponse = { data: SaleProduct[] };

export type ProductSearchStatus = 'loading' | 'ready' | 'error';

function responseStatus(error: unknown): number | null {
    const status = (error as { response?: { status?: unknown } } | null)
        ?.response?.status;

    return typeof status === 'number' ? status : null;
}

export function useProductSearch(search: string, category: number | null) {
    const http = useHttp<Record<string, never>, SearchResponse>();
    const httpRef = useRef(http);
    const requestId = useRef(0);
    const trimmed = search.trim();
    const [debounced, setDebounced] = useState(trimmed);
    const [reloadToken, setReloadToken] = useState(0);
    const [products, setProducts] = useState<SaleProduct[]>([]);
    const [status, setStatus] = useState<ProductSearchStatus>('loading');
    const [refreshing, setRefreshing] = useState(false);

    useEffect(() => {
        httpRef.current = http;
    });

    useEffect(() => {
        const timer = setTimeout(
            () => setDebounced(trimmed),
            SEARCH_DEBOUNCE_MS,
        );

        return () => clearTimeout(timer);
    }, [trimmed]);

    useEffect(() => {
        const id = ++requestId.current;
        const query: { search?: string; category?: number } = {};

        if (debounced !== '') {
            query.search = debounced;
        }

        if (category !== null) {
            query.category = category;
        }

        httpRef.current.cancel();
        setRefreshing(true);

        httpRef.current
            .get(productsRoute.url({ query }))
            .then((response) => {
                if (id !== requestId.current) {
                    return;
                }

                setProducts(response.data);
                setStatus('ready');
                setRefreshing(false);
            })
            .catch((error: unknown) => {
                if (id !== requestId.current) {
                    return;
                }

                const statusCode = responseStatus(error);

                if (statusCode === 401) {
                    router.visit(login());

                    return;
                }

                if (statusCode === 419) {
                    window.location.reload();

                    return;
                }

                setStatus('error');
                setRefreshing(false);
            });
    }, [debounced, category, reloadToken]);

    useEffect(
        () => () => {
            requestId.current++;
            httpRef.current.cancel();
        },
        [],
    );

    const retry = useCallback(() => {
        setStatus('loading');
        setReloadToken((token) => token + 1);
    }, []);

    return { products, status, refreshing, retry };
}
