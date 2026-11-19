export type SaleConfirmationLine = {
    id: number;
    product_name: string;
    quantity: number;
    unit_price: string;
    line_total: string;
};

export type SaleConfirmation = {
    id: number;
    number: string;
    status: 'completed' | 'partially_refunded' | 'refunded' | 'voided';
    status_label: string;
    sold_at: string;
    item_count: number;
    total_amount: string;
    lines: SaleConfirmationLine[];
    profit?: string;
};
