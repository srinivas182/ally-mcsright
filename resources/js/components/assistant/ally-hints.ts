/**
 * UX2 (owner's design, Dec 2026): a question to try with Ally on each page, shown beside the assistant button the first
 * time a page is opened in a visit. Keyed by the page's menu address; a main menu's own hint covers its other pages.
 */
export const ALLY_PAGE_HINTS: Record<string, string> = {
    '/dashboard': 'Which agents need help this week?',
    '/agent': 'What should I do first today?',
    // QA 30 Dec (B241): an agent's own page gets an agent's question.
    '/roster/me': 'What do I still need to send for my license and onboarding?',
    '/tasks': 'Which of my tasks are late?',
    '/insights': 'How did this month compare with last month?',
    '/contacts': 'Who have I not spoken to in 90 days?',
    '/leads': 'Which new leads have not had a reply yet?',
    '/inbox': 'Draft a reply to my newest message.',
    '/opportunities': 'Who is closest to buying or selling?',
    '/appointments': 'What showings do I have this week?',
    '/deals': 'Which deals might miss their closing date?',
    '/deals/listings': 'Which listings have had no showings this week?',
    '/deals/review': 'Which files have waited longest for review?',
    '/forms/templates': 'Help me fill in a purchase contract.',
    '/deals/money': 'How much commission closes this month?',
    '/outreach': 'Write a market update email for my past clients.',
    '/automations': 'Set up follow-up texts for new website leads.',
    '/social': 'Write a post about my newest listing.',
    '/studio': 'Make a just-listed flyer for my newest listing.',
    '/ads': 'Which ad brought in the most leads?',
    '/settings/website': 'What should I add to my website first?',
    '/settings/mls': 'How do I show MLS homes on my website?',
    '/users': 'Which agents have not logged in this week?',
    '/recruiting': 'Write a message to an agent I want to hire.',
    '/roster/licenses': 'Whose license expires in the next 60 days?',
    '/learn': 'Which training should a new agent start with?',
    '/compensation/plans': 'Explain how our commission plan pays an agent.',
    '/finance/payouts': 'Which agents are waiting to be paid?',
    '/compensation/revenue-share': 'How is revenue share worked out?',
    '/compensation/network': 'Who brought in the most agents this year?',
    '/finance/invoices': 'Which invoices are overdue?',
    '/studio/brand': 'Pick colors that match my logo.',
    '/settings/billing': 'What does my plan include?',
    '/apps': 'Which apps can I connect?',
};

/** What to suggest on a menu's other pages. */
export const ALLY_MENU_HINTS: Record<string, string> = {
    Dashboard: 'Which agents need help this week?',
    CRM: 'Who should I call today?',
    Transactions: 'Which deals need my attention?',
    Marketing: 'Write a post about my newest listing.',
    'Website & IDX': 'What should I add to my website first?',
    Team: 'Which agents need help this week?',
    Money: 'How much commission closes this month?',
    Settings: "Can't find a setting? Ask me where it is.",
};
