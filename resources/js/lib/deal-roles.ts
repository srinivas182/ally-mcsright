/** QA 16 Dec (Lakshmi B041): the people on a deal, named in plain words rather than as stored keys. */
const LABELS: Record<string, string> = {
    buyer: 'Buyer',
    seller: 'Seller',
    co_op_agent: "Other side's agent",
    lender: 'Lender (loan officer)',
    title: 'Title company',
    escrow: 'Escrow officer',
    attorney: 'Attorney',
    inspector: 'Home inspector',
    other: 'Someone else',
};

export function roleLabel(role: string): string {
    return LABELS[role] ?? role.replace(/_/g, ' ');
}
