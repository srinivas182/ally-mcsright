/**
 * QA2: journals show plain names instead of system codes (commission_recognised → "Commission earned").
 */
const TYPES: Record<string, string> = {
    manual: 'Manual entry',
    adjustment: 'Adjustment',
    opening: 'Opening balance',
    reversal: 'Reversal',
    agent_invoice: 'Agent invoice',
    agent_payment: 'Agent payment',
    agent_plan: 'Agent plan fee',
    bank_entry: 'Bank entry',
    bill: 'Bill',
    bill_payment: 'Bill payment',
    commission_received: 'Commission money received',
    commission_recognised: 'Commission earned',
    earnest_money: 'Earnest money',
    invoice: 'Invoice',
    invoice_payment: 'Invoice payment',
    payout: 'Payout to agents',
    payout_return: 'Payout returned by the bank',
    revenue_share: 'Revenue share',
};

const SOURCES: Record<string, string> = {
    agent_billing: 'Agent billing',
    bank_line: 'Bank line',
    bill: 'Bill',
    contacts: 'Contacts',
    deal: 'Deal',
    deposit: 'Deposit',
    invoice: 'Invoice',
    payout_line: 'Payout',
    payout_run: 'Payout run',
    plan: 'Plan',
    revenue_share: 'Revenue share',
    website_accounts: 'Website',
};

function humanise(code: string): string {
    const words = code.replace(/[_-]+/g, ' ').trim();

    return words.charAt(0).toUpperCase() + words.slice(1);
}

/** "commission_recognised" → "Commission earned"; unknown codes become readable words. */
export function journalType(code: string): string {
    return TYPES[code] ?? humanise(code);
}

/** "deal 01JX…" → "From a deal"; the id stays out of sight. */
export function journalSource(source: string | null): string | null {
    if (!source) {
        return null;
    }
    const type = source.split(' ')[0];

    return `From: ${SOURCES[type] ?? humanise(type)}`;
}
