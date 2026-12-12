import { usePage } from '@inertiajs/react';

/**
 * Dec 2026: an agent without a plan sees, on every page, how many enquiries from their page went to their broker in
 * the last 30 days, with one link to choose a plan. Visitors to the website never see this.
 */
export function MissedEnquiries() {
    const page = usePage();
    const missed = page.props.missedEnquiries ?? null;
    if (missed === null || page.url.startsWith('/plans')) {
        return null;
    }

    return (
        <div
            role="status"
            className="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-amber-50 px-4 py-2 text-center text-base text-amber-950 dark:bg-amber-950 dark:text-amber-100"
        >
            <span>
                {missed.asked > 0
                    ? `${missed.asked} ${missed.asked === 1 ? 'buyer or seller' : 'buyers and sellers'} asked about you in the last 30 days. Without a plan, they went to your broker.`
                    : 'Without a plan, enquiries from your page go to your broker.'}
            </span>
            <a href={missed.url} className="font-medium underline">
                Choose my plan
            </a>
        </div>
    );
}
