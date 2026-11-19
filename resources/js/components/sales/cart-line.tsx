import { Minus, Plus, Trash2 } from 'lucide-react';
import { useId, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { CartLine as CartLineModel } from '@/lib/cart';
import { fromCents, lineTotalCents } from '@/lib/cart';
import { formatMoney } from '@/lib/format-money';

type Props = {
    line: CartLineModel;
    error?: string;
    currency: string;
    decimals: number;
    onQuantityChange: (productId: number, quantity: number) => void;
    onRemove: (productId: number) => void;
};

export function CartLine({
    line,
    error,
    currency,
    decimals,
    onQuantityChange,
    onRemove,
}: Props) {
    const inputId = useId();
    const errorId = useId();
    const [draft, setDraft] = useState<string | null>(null);

    const commitDraft = () => {
        if (draft !== null) {
            onQuantityChange(line.product_id, parseInt(draft, 10));
            setDraft(null);
        }
    };

    return (
        <li className="space-y-2 rounded-lg border p-3">
            <div className="flex items-start justify-between gap-2">
                <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{line.name}</p>
                    <p className="text-sm text-muted-foreground tabular-nums">
                        {formatMoney(line.unit_price, currency)} each
                    </p>
                </div>
                <Button
                    type="button"
                    variant="ghost"
                    className="size-11 shrink-0"
                    aria-label={`Remove ${line.name}`}
                    onClick={() => onRemove(line.product_id)}
                >
                    <Trash2 />
                </Button>
            </div>
            <div className="flex items-center justify-between gap-2">
                <div className="flex items-center gap-1">
                    <Button
                        type="button"
                        variant="outline"
                        className="size-11"
                        aria-label={`Decrease quantity of ${line.name}`}
                        disabled={line.quantity <= 1}
                        onClick={() =>
                            onQuantityChange(line.product_id, line.quantity - 1)
                        }
                    >
                        <Minus />
                    </Button>
                    <Label htmlFor={inputId} className="sr-only">
                        Quantity of {line.name}
                    </Label>
                    <Input
                        id={inputId}
                        inputMode="numeric"
                        pattern="[0-9]*"
                        className="h-11 w-16 text-center tabular-nums"
                        aria-invalid={error ? true : undefined}
                        aria-describedby={error ? errorId : undefined}
                        value={draft ?? String(line.quantity)}
                        onChange={(event) =>
                            setDraft(event.target.value.replace(/\D/g, ''))
                        }
                        onBlur={commitDraft}
                        onKeyDown={(event) => {
                            if (event.key === 'Enter') {
                                event.preventDefault();
                                commitDraft();
                            }
                        }}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        className="size-11"
                        aria-label={`Increase quantity of ${line.name}`}
                        onClick={() =>
                            onQuantityChange(line.product_id, line.quantity + 1)
                        }
                    >
                        <Plus />
                    </Button>
                </div>
                <span className="font-semibold tabular-nums">
                    {formatMoney(
                        fromCents(lineTotalCents(line, decimals), decimals),
                        currency,
                    )}
                </span>
            </div>
            {error && (
                <p
                    id={errorId}
                    role="alert"
                    className="text-sm text-red-600 dark:text-red-400"
                >
                    {error}
                </p>
            )}
            <p
                role="status"
                aria-live="polite"
                className="min-h-4 text-xs text-amber-700 dark:text-amber-300"
            >
                {line.notice}
            </p>
        </li>
    );
}
