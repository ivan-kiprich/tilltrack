import { Head, Link, usePage } from '@inertiajs/react';
import { CheckCircle2 } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/format-date-time';
import { formatMoney } from '@/lib/format-money';
import { create } from '@/routes/sales';
import type { SaleConfirmation } from '@/types';

type Props = {
    sale: SaleConfirmation;
};

export default function SalesShow({ sale }: Props) {
    const { shop } = usePage().props;

    return (
        <>
            <Head title={`Sale ${sale.number}`} />

            <div className="mx-auto w-full max-w-xl space-y-4 p-4">
                <div className="flex items-start gap-3">
                    <CheckCircle2
                        className="mt-1 size-6 shrink-0 text-green-600"
                        aria-hidden="true"
                    />
                    <div className="min-w-0">
                        <h1 className="text-xl font-semibold">Sale complete</h1>
                        <p className="text-sm text-muted-foreground">
                            {sale.number} &middot;{' '}
                            {formatDateTime(sale.sold_at, shop.timezone)}
                        </p>
                        {sale.status !== 'completed' && (
                            <Badge variant="secondary" className="mt-1">
                                {sale.status_label}
                            </Badge>
                        )}
                    </div>
                </div>

                <ul className="space-y-2">
                    {sale.lines.map((line) => (
                        <li
                            key={line.id}
                            className="flex flex-wrap items-start justify-between gap-x-3 gap-y-1 rounded-lg border p-3"
                        >
                            <div className="min-w-0 flex-1">
                                <p className="font-medium break-words">
                                    {line.product_name}
                                </p>
                                <p className="text-sm text-muted-foreground tabular-nums">
                                    {line.quantity} &times;{' '}
                                    {formatMoney(
                                        line.unit_price,
                                        shop.currency,
                                    )}
                                </p>
                            </div>
                            <span className="font-semibold tabular-nums">
                                {formatMoney(line.line_total, shop.currency)}
                            </span>
                        </li>
                    ))}
                </ul>

                <dl className="space-y-1 rounded-lg border p-3">
                    <div className="flex justify-between text-sm">
                        <dt className="text-muted-foreground">Items</dt>
                        <dd className="tabular-nums">{sale.item_count}</dd>
                    </div>
                    <div className="flex justify-between text-lg font-semibold">
                        <dt>Total</dt>
                        <dd className="tabular-nums">
                            {formatMoney(sale.total_amount, shop.currency)}
                        </dd>
                    </div>
                    {sale.profit !== undefined && (
                        <div className="flex justify-between text-sm">
                            <dt className="text-muted-foreground">Profit</dt>
                            <dd className="tabular-nums">
                                {formatMoney(sale.profit, shop.currency)}
                            </dd>
                        </div>
                    )}
                </dl>

                <Button asChild size="lg" className="h-11 w-full sm:w-auto">
                    <Link href={create()}>New sale</Link>
                </Button>
            </div>
        </>
    );
}

SalesShow.layout = {
    breadcrumbs: [
        {
            title: 'Sale complete',
            href: create(),
        },
    ],
};
