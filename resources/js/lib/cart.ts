export type StockStatus = 'ok' | 'low';

export type SaleProduct = {
    id: number;
    name: string;
    category: string;
    selling_price: string;
    quantity: number;
    stock_status: StockStatus;
};

export type CartLine = {
    product_id: number;
    name: string;
    unit_price: string;
    quantity: number;
    max_quantity: number;
    notice: string | null;
};

export type CartAction =
    | { type: 'add'; product: SaleProduct }
    | { type: 'setQuantity'; productId: number; quantity: number }
    | { type: 'remove'; productId: number }
    | { type: 'syncStock'; products: SaleProduct[] };

export function stockNotice(max: number): string {
    return `Only ${max} in stock`;
}

export function currencyDecimals(currency: string): number {
    try {
        return (
            new Intl.NumberFormat(undefined, {
                style: 'currency',
                currency,
            }).resolvedOptions().maximumFractionDigits ?? 2
        );
    } catch {
        return 2;
    }
}

export function toCents(price: string, decimals: number): number {
    const [whole = '0', fraction = ''] = price.split('.');

    if (!/^\d+$/.test(whole) || (fraction !== '' && !/^\d+$/.test(fraction))) {
        return 0;
    }

    const minor = fraction.padEnd(decimals, '0').slice(0, decimals);

    return Number(whole) * 10 ** decimals + (minor === '' ? 0 : Number(minor));
}

export function fromCents(cents: number, decimals: number): string {
    if (decimals === 0) {
        return String(cents);
    }

    const factor = 10 ** decimals;
    const whole = Math.floor(cents / factor);
    const fraction = String(cents % factor).padStart(decimals, '0');

    return `${whole}.${fraction}`;
}

export function lineTotalCents(line: CartLine, decimals: number): number {
    return toCents(line.unit_price, decimals) * line.quantity;
}

export function cartTotalCents(lines: CartLine[], decimals: number): number {
    return lines.reduce((sum, line) => sum + lineTotalCents(line, decimals), 0);
}

export function cartItemCount(lines: CartLine[]): number {
    return lines.reduce((sum, line) => sum + line.quantity, 0);
}

function clampLine(line: CartLine, quantity: number): CartLine {
    if (!Number.isFinite(quantity) || quantity < 1) {
        return { ...line, quantity: 1, notice: null };
    }

    if (quantity > line.max_quantity) {
        return {
            ...line,
            quantity: line.max_quantity,
            notice: stockNotice(line.max_quantity),
        };
    }

    return { ...line, quantity, notice: null };
}

export function cartReducer(lines: CartLine[], action: CartAction): CartLine[] {
    switch (action.type) {
        case 'add': {
            const { product } = action;
            const existing = lines.find(
                (line) => line.product_id === product.id,
            );

            if (!existing) {
                return [
                    ...lines,
                    {
                        product_id: product.id,
                        name: product.name,
                        unit_price: product.selling_price,
                        quantity: 1,
                        max_quantity: product.quantity,
                        notice: null,
                    },
                ];
            }

            return lines.map((line) =>
                line.product_id === product.id
                    ? clampLine(
                          { ...line, max_quantity: product.quantity },
                          line.quantity + 1,
                      )
                    : line,
            );
        }
        case 'setQuantity':
            return lines.map((line) =>
                line.product_id === action.productId
                    ? clampLine(line, action.quantity)
                    : line,
            );
        case 'remove':
            return lines.filter((line) => line.product_id !== action.productId);
        case 'syncStock': {
            const stock = new Map(
                action.products.map((product) => [
                    product.id,
                    product.quantity,
                ]),
            );

            return lines.map((line) => {
                const max = stock.get(line.product_id);

                if (max === undefined || max === line.max_quantity) {
                    return line;
                }

                const next = { ...line, max_quantity: max };

                return line.quantity > max
                    ? {
                          ...next,
                          quantity: max,
                          notice: stockNotice(max),
                      }
                    : next;
            });
        }
    }
}
