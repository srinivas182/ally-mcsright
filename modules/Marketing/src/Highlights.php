<?php

declare(strict_types=1);

namespace Modules\Marketing;

/**
 * Owner's request (19 Dec 2026): the RightAlly features that get a broker's attention, said once, in plain words, and
 * used everywhere the public reads about them: their own pages on rightally.app, the "New in RightAlly" highlights on
 * the home and For brokers pages, each state's page, and the AI content desk (so an article on recruiting mentions the
 * agent database, and says only what is true).
 *
 * Every sentence here must stay true of the product. Where something depends on a third party (an MLS allowing agent
 * data, a Realtor association's forms), the sentence says so.
 */
final class Highlights
{
    /** The heading of the highlights on the home and For brokers pages (also how a page is known to have them). */
    public const HOME_HEADING = 'New in RightAlly: what brokers ask about';

    /** States where the contract assistant writes contracts (ContractInterview's sets). */
    public const CONTRACT_STATES = ['TX', 'FL', 'IL', 'MS'];

    /**
     * key => title, one line, page path, the desk topics it suits, and the plain facts the AI writer may use.
     *
     * @var array<string, array{title: string, line: string, href: string, topics: list<string>, facts: list<string>}>
     */
    public const FEATURES = [
        'recruiting' => [
            'title' => 'Find agents ready to move',
            'line' => 'See every agent in your market with their last 12 months of sales from the MLS, who is likely to move and why, and recruit them from one board.',
            'href' => '/features/recruiting',
            'topics' => ['recruiting', 'recruiting-ready', 'brokerage-ops', 'open-brokerage', 'commission-plans', 'all-in-one'],
            'facts' => [
                'RightAlly lists the agents in a brokerage\'s market with their closed sales, listing and buyer sides, and volume for the last 12 months, where the brokerage\'s MLS allows agent production data.',
                'Each agent gets a "likely to move" score from 0 to 100 with the reasons in plain words, such as a recent change of brokerage or sales that went up.',
                'One press adds an agent to a recruiting board (to reach, talking, meeting set, offer made), and the broker is alerted when an agent on the board changes brokerage or their sales jump.',
            ],
        ],
        'contracts' => [
            'title' => 'Contracts written from a conversation',
            'line' => 'Your agent answers plain questions, typed or spoken, and Ally fills in the state\'s contract and addenda. The broker approves before the client signs.',
            'href' => '/features/contract-assistant',
            'topics' => ['contracts', 'transaction-management', 'compliance', 'ai-for-agents', 'all-in-one'],
            'facts' => [
                'In Texas, RightAlly adds the TREC forms itself and keeps them on TREC\'s newest edition; the assistant fills the One to Four Family Residential Contract (Resale), the Third Party Financing Addendum and the Sale of Other Property addendum box by box.',
                'In Florida, Illinois and Mississippi the assistant fills the association contract forms the brokerage uploads once (those forms are licensed to association members).',
                'The assistant never suggests amounts and never writes legal wording; every contract goes to the broker to approve before the client signs.',
            ],
        ],
        'ally' => [
            'title' => 'Ally, the AI assistant on every page',
            'line' => 'Type or speak: Ally finds the page, starts the task, drafts the message and answers questions about your own business.',
            'href' => '/features/ai-assistant',
            'topics' => ['ai-for-agents', 'follow-up', 'lead-generation', 'agent-business', 'crm-real-estate', 'switching-systems'],
            'facts' => [
                'Every RightAlly page has an assistant that takes typing or speech and can open pages, start tasks and draft messages.',
                'An agent\'s assistant only sees that agent\'s own work, and one brokerage\'s data is never visible to another.',
                'Texting from RightAlly only reaches people who agreed to be texted, between 8am and 9pm their time.',
            ],
        ],
        'content' => [
            'title' => 'A website that writes local articles',
            'line' => 'Your website publishes articles for buyers and sellers in your own cities, written by AI from local figures, with you approving each one.',
            'href' => '/features/ai-assistant',
            'topics' => ['agent-websites', 'lead-generation', 'market-for-agents', 'agent-business'],
            'facts' => [
                'A brokerage\'s RightAlly website can publish articles for buyers and sellers about its own cities, each checked against the brokerage\'s other pages so it is not repeated.',
                'Articles never describe who should live somewhere, to follow Fair Housing rules.',
            ],
        ],
    ];

    public const AGENT_JOURNEY = 'A day in your business with RightAlly';

    /**
     * Owner's request (19 Dec 2026): why RightAlly, told as an agent's day.
     *
     * @return array<string, mixed>
     */
    public static function agentJourney(): array
    {
        return ['type' => 'journey', 'heading' => self::AGENT_JOURNEY, 'text' => 'Everything on your phone, and an assistant that does the typing, so your day goes to clients.', 'items' => [
            ['when' => '7:45', 'title' => 'Know who to call today', 'text' => 'Today\'s 10: who to call and why, with big Call and Text buttons.',
                'moment' => 'Call first: looked at 3 homes last night', 'href' => ''],
            ['when' => '10:00', 'title' => 'Talk instead of type', 'text' => 'Say your notes after a showing. Ally saves them and sets the reminder.',
                'moment' => '"Remind me to call the Reeds Friday"', 'href' => '/features/ai-assistant'],
            ['when' => '12:30', 'title' => 'Write the offer by answering questions', 'text' => 'Ally fills the contract and addenda; your broker approves.',
                'moment' => 'Write the contract · question 6 of 18', 'href' => '/features/contract-assistant'],
            ['when' => '3:00', 'title' => 'Your website works while you show homes', 'text' => 'Homes from the MLS on your own site; new leads come straight to you.',
                'moment' => 'New lead · saved a search', 'href' => ''],
            ['when' => '5:30', 'title' => 'Know what you will be paid', 'text' => 'Every deal with its closing date and your share after splits and fees.',
                'moment' => 'Next closing · your share worked out', 'href' => ''],
            ['when' => 'Evening', 'title' => 'Follow-up drafted for you', 'text' => 'Ally drafts the message after today\'s showings. You read it and send.',
                'moment' => 'Draft ready · after your showing', 'href' => '/features/ai-assistant'],
        ]];
    }

    /**
     * The features block for a page: these features, each with a "Learn more" link.
     *
     * @param  list<string>|null  $keys
     * @return array<string, mixed>
     */
    public static function block(string $heading, ?array $keys = null): array
    {
        $items = [];
        foreach ($keys ?? array_keys(self::FEATURES) as $key) {
            $f = self::FEATURES[$key];
            $items[] = ['title' => $f['title'], 'text' => $f['line'], 'href' => $f['href']];
        }

        return ['type' => 'features', 'heading' => $heading, 'items' => $items];
    }

    /** What the AI writer may say about RightAlly for a topic (HQ's desks only), as an instruction with its facts. */
    public static function forWriter(string $topic, string $state): string
    {
        $facts = [];
        foreach (self::FEATURES as $key => $f) {
            if (! in_array($topic, $f['topics'], true) || ($key === 'contracts' && ! in_array($state, self::CONTRACT_STATES, true))) {
                continue;
            }
            foreach ($f['facts'] as $fact) {
                $facts[] = '- '.$fact.' (source: RightAlly, https://rightally.app'.$f['href'].')';
            }
        }
        if ($facts === []) {
            return '';
        }

        return "End with a short section headed \"How RightAlly helps\" that says how RightAlly helps with this topic, using only these facts about RightAlly (do not add features that are not listed):\n".implode("\n", $facts);
    }
}
