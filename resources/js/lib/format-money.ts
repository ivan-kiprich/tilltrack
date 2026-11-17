export function formatMoney(amount: string, currency: string): string {
    try {
        return new Intl.NumberFormat(undefined, {
            style: 'currency',
            currency,
        }).format(Number(amount));
    } catch {
        return `${amount} ${currency}`;
    }
}
