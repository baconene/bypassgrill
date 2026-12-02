export interface BillPayment {
    key: string;
    bill_id: number;
    name: string;
    category: string;
    usage: 'business' | 'personal' | 'shared' | null;
    business_percentage: number | string | null;
    payment_type: 'installment' | 'fixed' | 'variable' | 'planned';
    is_estimated: boolean;
    frequency: string;
    installment_id: number | null;
    number: number | null;
    count: number | null;
    amount: number;
    due_date: string;
    paid_at: string | null;
    payment_date_known: boolean;
    can_pay: boolean;
}
export const money = (value: number) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
    }).format(value / 100);
export const cents = (value: number) => Math.round(value * 100);
export function allocation(row: BillPayment, business: boolean): number | null {
    if (!business) {
        return cents(row.amount);
    }

    if (row.usage === 'business') {
        return cents(row.amount);
    }

    if (row.usage === 'personal') {
        return 0;
    }

    if (row.usage === 'shared' && row.business_percentage !== null) {
        return Math.round(
            (cents(row.amount) * Number(row.business_percentage)) / 100,
        );
    }

    return null;
}
export const addDays = (date: string, count: number) => {
    const d = new Date(`${date}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + count);

    return d.toISOString().slice(0, 10);
};
export const monthAt = (date: string, offset: number) => {
    const d = new Date(`${date.slice(0, 7)}-01T00:00:00Z`);
    d.setUTCMonth(d.getUTCMonth() + offset);

    return d.toISOString().slice(0, 7);
};
export const within = (date: string, from: string, to: string) =>
    (!from || date >= from) && (!to || date <= to);
export const statusOf = (row: BillPayment, today: string) =>
    row.paid_at ? 'paid' : row.due_date < today ? 'overdue' : 'unpaid';
export const scheduled = (row: BillPayment, today: string) =>
    !row.paid_at && row.due_date >= today;
export const outstanding = (row: BillPayment, today: string) =>
    !row.paid_at &&
    (row.installment_id !== null || row.due_date <= today || row.can_pay);
export function csv(headers: string[], rows: unknown[][]): string {
    const cell = (value: unknown) => {
        let text = String(value ?? '');

        if (/^[=+@\-\t\r]/.test(text)) {
            text = `'${text}`;
        }

        return `"${text.replaceAll('"', '""')}"`;
    };

    return (
        '\uFEFF' +
        [headers, ...rows].map((row) => row.map(cell).join(',')).join('\r\n')
    );
}
