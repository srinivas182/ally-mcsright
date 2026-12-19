<?php

declare(strict_types=1);

namespace Modules\Marketing;

/**
 * Owner's request (19 Dec 2026): For brokers and For agents tell a story, not a list of boxes. First a journey across
 * the page (a brokerage's life, from hiring an agent to paying them; an agent's day), each stop linking to a section
 * below that shows one thing RightAlly does, big, beside a picture of its screen. The feature boxes come after.
 *
 * Every claim here must stay true of the product. Pictures are illustrations with made-up people and numbers, never
 * anyone's account; where a feature needs something switched on (an MLS allowing agent data, AI voice calls, a
 * state's association forms) the words say so.
 */
final class BrokerStory
{
    public const BROKER_JOURNEY = 'From your first hire to your next payout';

    public const AGENT_JOURNEY = 'A day in your business with RightAlly';

    /** The original starter headline of For brokers: the one-time update changes it only while it is still this. */
    public const OLD_BROKER_HERO = 'One system for your whole brokerage';

    /** What lands on a broker's screen in one day, beside the For brokers headline: mark, title, words, button, time. */
    public const HERO_FEED = [
        ['!', 'Daniel Brooks just changed brokerage', 'On your recruiting board · likely to move: 74', 'Call', '8:02 am'],
        ['→', 'New lead called in 48 seconds', 'Tour booked Saturday · sent to Maya', 'Open', '11:15 am'],
        ['✓', 'Contract ready for you to approve', '1408 Wren Ln · TREC 20-19 + financing', 'Review', '2:40 pm'],
        ['$', 'Payout ready: $10,117', 'Split, cap and fees worked out from your plan', 'Pay', '5:05 pm'],
    ];

    /** @return array<string, mixed> the For brokers top of page */
    public static function brokerHero(): array
    {
        return ['type' => 'hero', 'heading' => 'Grow your brokerage. Run all of it from one place.',
            'text' => 'Find the agents who are ready to move, have new leads called within a minute, write contracts from a conversation and pay commissions without spreadsheets. We move you in.',
            'cta_label' => 'Choose a package', 'cta_href' => '/pricing', 'second_label' => 'Free Health Check', 'second_href' => '/health-check'];
    }

    /** @return array<string, mixed> a brokerage's life, start to finish, each stop linking to its section below */
    public static function brokerJourney(): array
    {
        return ['type' => 'journey', 'heading' => self::BROKER_JOURNEY,
            'text' => 'Follow one agent through your brokerage: found, hired, busy, compliant and paid. RightAlly carries each step, so your time goes to people.', 'items' => [
                ['when' => '1 · Recruit', 'title' => 'Spot the agent ready to move', 'text' => 'MLS sales and a likely-to-move score for every agent in your market.', 'moment' => 'Likely to move: 82 · sales up 41%', 'href' => '#recruit'],
                ['when' => '2 · Hire', 'title' => 'They join in minutes', 'text' => 'Your own join page. Their license is checked; they pay their own seat or you cover it.', 'moment' => 'New agent joined · license confirmed', 'href' => '#join'],
                ['when' => '3 · Leads', 'title' => 'Every lead called within a minute', 'text' => 'AI voice calls new leads who opted in and hands warm ones to the right agent.', 'moment' => 'Lead called in 48 seconds · to Maya', 'href' => '#leads'],
                ['when' => '4 · Contract', 'title' => 'The offer, from a conversation', 'text' => 'Agents answer questions, Ally fills the state forms, you approve.', 'moment' => 'Contract to approve · 3 forms', 'href' => '#contracts'],
                ['when' => '5 · Compliance', 'title' => 'Files checked before you look', 'text' => 'Missing signatures and forms, old form editions and expired licenses flagged.', 'moment' => 'File ready to approve · 0 problems', 'href' => '#compliance'],
                ['when' => '6 · Payday', 'title' => 'Commissions worked out', 'text' => 'Splits, caps and revenue share from your plans, ready to pay.', 'moment' => 'Payout ready · cap 68% reached', 'href' => '#commissions'],
                ['when' => '7 · Grow', 'title' => 'They bring the next agent', 'text' => 'Revenue share pays agents for the agents they bring. The cycle starts again.', 'moment' => 'Maya invited 2 agents this month', 'href' => '#network'],
            ]];
    }

    /**
     * The ten things a broker owner should see, in the order of the journey.
     *
     * @return list<array<string, mixed>>
     */
    public static function brokerSpotlights(): array
    {
        return [
            self::spot('recruit', 'Recruiting', 'See which agents are ready to move, before anyone else calls them',
                'Every agent in your market with their last 12 months of sales from the MLS, scored for how likely they are to move, with the reasons in plain words.', [
                    ['Know who is worth a call.', 'Sales, volume and how they compare with last year, for every agent outside your brokerage.'],
                    ['Know who may move.', 'A score from 0 to 100: changed brokerage, sales up, a team that split, a higher cap where they are.'],
                    ['Call at the right moment.', 'You are alerted the morning an agent on your board changes brokerage or their sales jump.'],
                ], 'See how recruiting works', '/features/recruiting', 'recruiting'),
            self::spot('join', 'Hiring', 'Agents join in minutes, with their license already checked',
                'Send your join link. The agent signs up, their license is checked against the state\'s public list, and they are set up with your plan, your forms and your training.', [
                    ['No paperwork chase.', 'Name, license and plan on one page; you confirm by hand only what the state list cannot.'],
                    ['Their seat, their way.', 'Agents pay RightAlly for their own seat, or you sponsor them and they pay nothing.'],
                    ['Ready on day one.', 'Their own website, CRM and Today\'s 10 are waiting for them the moment they join.'],
                ], 'Choose a package', '/pricing', 'join'),
            self::spot('leads', 'Leads', 'Every new lead called within a minute, even at 8 at night',
                'With AI voice calls switched on, a new lead who agreed to be called gets a call within a minute, between 8am and 9pm their time. Warm leads go straight to the right agent.', [
                    ['Speed wins the client.', 'The lead hears from you while they are still on your website.'],
                    ['The right agent, by your rules.', 'By ZIP code, price, lead source or taking turns, with the conversation attached.'],
                    ['Rules built in.', 'Only people who agreed are called or texted, and only between 8am and 9pm.'],
                ], 'See plans and add-ons', '/pricing', 'leads'),
            self::spot('agents', 'Agent productivity', 'Your agents know exactly who to call today',
                'Each agent opens RightAlly to Today\'s 10: who to call and why, with big Call and Text buttons. They talk instead of type, and Ally keeps the notes.', [
                    ['No list to build.', 'Who looked at homes last night, whose home anniversary is coming, who has gone quiet.'],
                    ['Easy at any age.', 'A simple view with big buttons, a microphone on every page and practice clients to try things on.'],
                    ['English and Spanish.', 'Menus, the simple view and client pages work in both.'],
                ], 'See what agents get', '/for-agents', 'agents'),
            self::spot('contracts', 'Contracts, in Texas, Florida, Illinois and Mississippi', 'Contracts written from a conversation, approved by you',
                'Your agent answers plain questions, typed or spoken. Ally fills in the state contract and the right addenda, box by box, and sends it to you to approve before the client signs.', [
                    ['TREC built in.', 'In Texas RightAlly adds the TREC forms and keeps them on TREC\'s newest edition.'],
                    ['No numbers made up.', 'Ally never suggests amounts and never writes legal wording.'],
                    ['You approve first.', 'Nothing reaches a client until you have checked it, or sent it back with a note.'],
                ], 'See the contract assistant', '/features/contract-assistant', 'contracts'),
            self::spot('compliance', 'Compliance', 'Files checked before you open them',
                'Every deal file is checked as documents arrive: missing signatures and forms, old form editions, expired licenses. You see one queue of files to approve, each with its problems and the fix.', [
                    ['One review queue.', 'Files and contracts waiting for you, oldest first, each with what is missing.'],
                    ['Fair Housing and texting rules.', 'Ads and articles are checked for wording; texts only go to people who agreed.'],
                    ['Every change recorded.', 'A tamper-evident record of who did what and when, which you can export.'],
                ], 'See how we keep you safe', '/security', 'compliance'),
            self::spot('commissions', 'Money', 'Commissions worked out, payouts ready to pay',
                'Splits, caps, fees and revenue share are calculated from your own plans the moment a deal closes. Agents see their own numbers, so there is nothing to argue about.', [
                    ['Your plans, exactly.', 'Splits, caps, transaction fees and revenue share, per agent or per team.'],
                    ['Books and trust accounting.', 'Every closing lands in your books; 1099s at year end.'],
                    ['Agents see their own pay.', 'Each agent sees what they will be paid and why, and nobody else\'s.'],
                ], 'See plans', '/pricing', 'commissions'),
            self::spot('network', 'Revenue share', 'Agents who bring agents, and get paid for it',
                'Run a revenue share program from your own plans. Agents see their network grow, and each new agent they bring adds to what they earn.', [
                    ['Their network, live.', 'Each agent sees who they brought, and who those agents brought.'],
                    ['Paid from your plan.', 'Revenue share is worked out with each closing, under the rules you set.'],
                    ['Your recruiters multiply.', 'Every agent becomes a reason for the next one to join.'],
                ], 'See plans', '/pricing', 'network'),
            self::spot('websites', 'Websites', 'A website for the brokerage and every agent, that writes its own local articles',
                'Your brokerage site and a site for each agent, with homes for sale from the MLS. Ally writes articles about your own cities for you to approve, so people find you in search.', [
                    ['Homes from your MLS.', 'Search, maps and saved searches, with every new lead going straight to the agent.'],
                    ['Local articles, approved by you.', 'For buyers and sellers in your cities, never describing who should live where.'],
                    ['Ally on every site.', 'A chat assistant answers visitors and passes the lead on.'],
                ], 'See the AI assistant', '/features/ai-assistant', 'websites'),
            self::spot('studio', 'Marketing', 'Listing posts, reels and tours, made for you',
                'Ally Studio turns each listing into social posts, short videos and tours in your brokerage\'s colours. Staged photos are labeled "AI staged", as MLS rules expect.', [
                    ['From the listing, in minutes.', 'Photos, price and details become posts and reels ready to share.'],
                    ['Your brand on everything.', 'Your colours and logo, the same on every agent\'s posts.'],
                    ['Rules kept.', 'Fair Housing wording checks and honest labels on edited photos.'],
                ], 'Choose a package', '/pricing', 'studio'),
        ];
    }

    /**
     * Owner's request (19 Dec 2026): more things few other systems have, as compact cards after the big sections.
     *
     * @return array<string, mixed>
     */
    public static function brokerMore(): array
    {
        return ['type' => 'features', 'heading' => 'And more you won\'t find in other brokerage software', 'items' => [
            ['title' => 'Buyer agreements, guarded', 'text' => 'Since the 2024 NAR settlement a buyer needs a written agreement before touring. RightAlly checks it is in place, with guided buyer consultations.', 'href' => ''],
            ['title' => 'CMAs and net sheets', 'text' => 'Comparative market analyses, seller net sheets and buyer cost estimates, made from the deal in minutes.', 'href' => ''],
            ['title' => 'Practice with AI role-play', 'text' => 'Agents practise real conversations with an AI playing a made-up client, and can rehearse tomorrow\'s appointment. Feedback after every try.', 'href' => ''],
            ['title' => 'Listing ads made with AI', 'text' => 'Ads for each listing written with AI and published from RightAlly, plus a marketing check that reviews the wording.', 'href' => ''],
            ['title' => 'Ask your database', 'text' => 'Ask in plain words, "who bought in Plano five years ago?", and get the list. Contact briefs before every call.', 'href' => '/features/ai-assistant'],
            ['title' => 'A referral network that takes no cut', 'text' => 'Send and receive agent-to-agent referrals across the RightAlly network. RightAlly takes no share of referral fees.', 'href' => ''],
            ['title' => 'Game plan and coaching', 'text' => 'Each agent\'s weekly game plan, activity and recognitions, so you coach the right people at the right time.', 'href' => ''],
            ['title' => 'Books that reconcile themselves', 'text' => 'Ledger, trust accounts and a read-only bank feed for reconciliation. Money never moves through it.', 'href' => ''],
        ]];
    }

    /** @return list<array<string, mixed>> what an agent should see on For agents */
    public static function agentSpotlights(): array
    {
        return [
            self::spot('today', 'Your day', 'Open your phone and know who to call',
                'Today\'s 10 shows who to call and why, with big Call and Text buttons. No list to build, nothing to remember.', [
                    ['Who is ready.', 'Who looked at homes last night, who has gone quiet, whose home anniversary is near.'],
                    ['Talk instead of type.', 'Say your notes after a showing; Ally saves them and sets the reminder.'],
                    ['English and Spanish.', 'Menus and client pages work in both.'],
                ], 'Start now', '/agents', 'agents'),
            self::spot('contracts', 'Contracts, in Texas, Florida, Illinois and Mississippi', 'Write the offer by answering questions',
                'Press Write the contract and answer plain questions, typed or spoken. Ally fills in the state contract and the right addenda, box by box.', [
                    ['No forms to hunt for.', 'Ally adds the financing, HOA or sale-of-other-property addendum when the deal needs it.'],
                    ['No numbers made up.', 'Ally never suggests amounts and never writes legal wording.'],
                    ['Your broker approves first.', 'Nothing goes to your client until your broker has checked it.'],
                ], 'See the contract assistant', '/features/contract-assistant', 'contracts'),
            self::spot('websites', 'Your website', 'Your own website, with homes for sale and leads that come to you',
                'Homes from the MLS on a website in your name. People who save a search or ask a question come straight to you, and Ally writes local articles you approve.', [
                    ['Your name, your leads.', 'Leads from your site are yours, and your private contacts stay yours if you move.'],
                    ['Found in search.', 'Local articles about your own cities, approved by you.'],
                    ['Posts made for you.', 'Each listing becomes social posts and short videos in minutes.'],
                ], 'Start now', '/agents', 'websites'),
            self::spot('commissions', 'Your money', 'Know what you will be paid, before closing day',
                'Every deal with its closing date and your share after splits, caps and fees, worked out from your plan. Bring agents and see your revenue share grow.', [
                    ['No surprises.', 'Your share on every deal, and how close you are to your cap.'],
                    ['Your network.', 'See the agents you brought and what they add to your revenue share.'],
                    ['Year end done.', 'Your 1099 and every payout in one place.'],
                ], 'Start now', '/agents', 'commissions'),
        ];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $points
     * @return array<string, mixed>
     */
    private static function spot(string $anchor, string $kicker, string $heading, string $text, array $points, string $label, string $href, string $visual): array
    {
        return ['type' => 'spotlight', 'anchor' => $anchor, 'kicker' => $kicker, 'heading' => $heading, 'text' => $text,
            'items' => array_map(fn (array $p): array => ['title' => $p[0], 'text' => $p[1]], $points), 'cta_label' => $label, 'cta_href' => $href, 'visual' => $visual];
    }

    /**
     * The pictures beside each section: illustrations of RightAlly's screens with made-up people and numbers.
     * kind list: rows [name, under the name, figure, under the figure, change, badge, badge tone]; chat: lines [who, words];
     * checks: rows [label, state]. toast: [mark, title, words, button].
     */
    public const SCREENS = [
        'recruiting' => ['title' => 'Agent database', 'sub' => 'Agents in your market · last 12 months from the MLS', 'kind' => 'list', 'rows' => [
            ['Maya Okafor', 'Lone Star Realty Group', '31 sides', '$12.4M', '+41%', '82', 'hot'],
            ['Hannah Whitfield', 'Moved 18 Nov from Lone Star Realty', '19 sides', '$6.6M', '+73%', '69', 'hot'],
            ['Priya Natarajan', 'Heights Home Partners', '24 sides', '$8.7M', '+26%', '61', ''],
            ['Carlos Mendez', 'Bayou City Properties', '22 sides', '$7.0M', '-12%', '38', 'low'],
        ], 'legend' => 'Likely to move, 0 to 100', 'toast' => ['!', 'Daniel Brooks just changed brokerage', 'On your recruiting board · likely to move: 74', 'Call']],
        'join' => ['title' => 'Join Lone Star Realty', 'sub' => 'Your join page · takes about 5 minutes', 'kind' => 'checks', 'rows' => [
            ['Name, email and phone', 'done'], ['Texas license 0791234 · active', 'done'], ['Plan: 80/20 split, $16,000 cap', 'done'], ['Seat: sponsored by the brokerage', 'done'], ['Welcome training', 'next'],
        ], 'toast' => ['✓', 'Jordan Ellis joined your brokerage', 'License checked with the state list', 'Open']],
        'leads' => ['title' => 'New website lead', 'sub' => 'Asked about 1408 Wren Ln · 7:52 pm', 'kind' => 'chat', 'lines' => [
            ['q', 'Calling now · agreed to calls on your website'],
            ['a', 'Hi, this is Ally from Lone Star Realty. You asked about Wren Lane?'],
            ['q', 'Yes, could we see it Saturday morning?'],
            ['a', 'Saturday at 10 works. I will text you Maya\'s details now.'],
        ], 'chips' => ['Called in 48 seconds', 'Tour booked', 'Assigned to Maya'], 'toast' => null],
        'agents' => ['title' => 'Today\'s 10', 'sub' => 'Monday · who to call and why', 'kind' => 'list', 'rows' => [
            ['Sam Reed', 'Looked at 3 homes last night', '', '', '', 'Call', ''],
            ['The Garcias', 'Bought 5 years ago today', '', '', '', 'Text', ''],
            ['Lena Park', 'Saved search: 3 new matches', '', '', '', 'Call', ''],
            ['Tom Wills', 'Quiet for 30 days', '', '', '', 'Text', 'low'],
        ], 'legend' => 'Big buttons · or just say "call Sam"', 'toast' => null],
        'contracts' => ['title' => 'Write the contract', 'sub' => '1408 Wren Ln · buyer offer · question 6 of 18', 'kind' => 'chat', 'lines' => [
            ['q', 'What is the sales price?'], ['a', '438,000'], ['q', 'How will the buyer pay: cash, or a loan?'], ['a', 'Conventional loan, 38,000 down'], ['q', 'Who is the title company?'],
        ], 'chips' => ['Purchase contract', 'Financing addendum', 'HOA addendum'], 'toast' => ['✓', 'Sent to your broker to approve', 'Nothing goes to the client before that', 'Open']],
        'compliance' => ['title' => 'Files to approve', 'sub' => 'Oldest first · problems already listed', 'kind' => 'checks', 'rows' => [
            ['14 Oak Lane · buyer initials missing on page 4', 'problem'], ['22 Elm St · seller disclosure not signed', 'problem'], ['1408 Wren Ln · all signatures and dates in', 'done'],
            ['9 Birch Ct · lead-based paint form added', 'done'],
        ], 'toast' => ['!', '2 files need a fix before you approve', 'The agents have been told what is missing', 'Review']],
        'commissions' => ['title' => 'Closing: 1408 Wren Ln', 'sub' => 'Maya Okafor · 80/20 split, $16,000 cap', 'kind' => 'list', 'rows' => [
            ['Gross commission', '3% of $438,000', '$13,140', '', '', '', ''],
            ['Brokerage share', '20%, cap 68% reached', '$2,628', '', '', '', ''],
            ['Transaction fee', 'Per your plan', '$395', '', '', '', ''],
            ['Maya\'s payout', 'Ready to pay', '$10,117', '', '', 'Pay', 'hot'],
        ], 'legend' => 'Made-up example', 'toast' => ['$', 'Revenue share added', '$131 to Lena Park, who brought Maya', 'View']],
        'network' => ['title' => 'Maya\'s network', 'sub' => 'Agents Maya brought, and who they brought', 'kind' => 'list', 'rows' => [
            ['Daniel Brooks', 'Joined March · brought 2 agents', '27 sides', '', '', 'Level 1', ''],
            ['Hannah Whitfield', 'Joined November', '19 sides', '', '', 'Level 1', ''],
            ['Jordan Ellis', 'Brought by Daniel', '4 sides', '', '', 'Level 2', 'low'],
        ], 'legend' => 'Revenue share under your plan', 'toast' => ['+', 'Maya invited 2 agents this month', 'Both are on your recruiting board', 'Open']],
        'websites' => ['title' => 'lonestarrealty.com', 'sub' => 'Homes for sale · local articles · agent pages', 'kind' => 'checks', 'rows' => [
            ['Homes for sale in Frisco · from your MLS', 'done'], ['New article: what buying in Frisco really costs', 'next'], ['Maya Okafor\'s page · 3 listings', 'done'], ['Saved search alerts · 214 people', 'done'],
        ], 'toast' => ['→', 'New lead: saved a search in Plano', 'Sent to Maya Okafor · from her page', 'Open']],
        'studio' => ['title' => 'Ally Studio', 'sub' => '1408 Wren Ln · made from the listing', 'kind' => 'checks', 'rows' => [
            ['Just listed post · square and story sizes', 'done'], ['Short video reel', 'done'], ['Virtual tour page', 'done'], ['Staged living room · labeled "AI staged"', 'done'],
        ], 'toast' => ['✓', 'Ready to share', 'In your colours, with your logo', 'Share']],
    ];
}
