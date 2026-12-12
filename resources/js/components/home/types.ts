export interface HomeProduct {
    id: number;
    name: string;
    price: number;
    description: string | null;
    image: string | null;
    soldOut: boolean;
    lowStock: boolean;
    category: string;
    /** Best picture for the dish: a transparent cutout, else the POS photo, else null (placeholder) */
    visual: string | null;
    /** True when `visual` is a transparent cutout that sits on a plate, not a photo filling it */
    cutout: boolean;
}

export interface HomeCategory {
    name: string;
    products: HomeProduct[];
}

export interface HomeAd {
    id?: number;
    title: string;
    body?: string | null;
    badge_text?: string | null;
    bg_color?: string | null;
}

export type OrderType = 'dine_in' | 'takeout' | 'delivery';

export const peso = (amount: number) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 2 }).format(amount);

/** Two-letter initials for a dish placeholder: "Grilled Pork Liempo" → "GL" */
export const initials = (name: string) => {
    const words = name.replace(/^(m|ac)\s*-\s*/i, '').split(/\s+/).filter((w) => /[a-z]/i.test(w));

    return ((words[0]?.[0] ?? '') + (words.length > 1 ? words[words.length - 1][0] : (words[0]?.[1] ?? ''))).toUpperCase();
};

/** POS names can carry an "M -" (meal) or "AC -" (à la carte) prefix; drop it for display */
export const displayName = (name: string) => name.replace(/^(m|ac)\s*-\s*/i, '').trim();
