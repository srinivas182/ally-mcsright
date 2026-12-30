<?php

declare(strict_types=1);

namespace Modules\Sites\Ailly;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\AI\AiGateway;
use Modules\AI\Data\AiTask;
use Modules\AI\Data\RetrievedRecord;
use Modules\Billing\Usage\AssistantAllowance;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Booking\Appointments;
use Modules\Crm\Booking\Availability;
use Modules\Crm\Leads\LeadAlert;
use Modules\Crm\Leads\SpeedToLead;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\Task;
use Modules\Listings\Search\ListingSearch;
use Modules\Sites\Ai\ContentStudio;
use Modules\Sites\Jobs\WriteClosingBrief;
use Modules\Sites\Mail\BookingConfirmedMail;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SiteEvent;
use Modules\Sites\Models\SiteVisitor;
use Modules\Sites\SiteAccess;
use Modules\Sites\Tools\HomeCalculators;
use Modules\Sites\Visitors\JourneySummary;
use Modules\Sites\Visitors\SiteLeads;
use Modules\Sites\Visitors\Valuation;
use Modules\Sites\Visitors\Visitors;
use Throwable;

/**
 * AIlly, the website assistant (specs/websites/11). Answers visitors' questions, shows matching homes from the MLS,
 * asks for contact details when the brokerage chose, and ends every answer with a next step (book a call, see
 * homes, save the search, value my home). Every captured visitor becomes a lead on the brokerage's (or agent's) CRM.
 *
 * Keeping credits for real people:
 * - bots, too-fast requests and visitors past their daily message limit get no AI;
 * - each brokerage has a daily cap on new conversations and a monthly cap from its package;
 * - a common first question already answered on this website in the last day is answered again for free;
 * - after two off-topic messages the conversation ends politely;
 * - without credits (or if the AI is unavailable), AIlly asks for details so an agent replies instead.
 */
final class Assistant
{
    /** AI-8: a lead score from this up, with no details yet, alerts the website's agent to join the chat. */
    public const HOT_VISITOR = 80;

    public const FEATURE = 'sites.ailly';

    private const MAX_MESSAGES = 30;

    private const SCHEMA = ['type' => 'object', 'required' => ['reply', 'on_topic', 'next_step'], 'properties' => [
        'reply' => ['type' => 'string'], 'on_topic' => ['type' => 'boolean'], 'next_step' => ['type' => 'string'], 'lead_score' => ['type' => 'integer'],
        'answered' => ['type' => 'boolean'], 'commute' => ['type' => ['object', 'null'], 'properties' => ['to' => ['type' => ['string', 'null']]]],
        'valuation' => ['type' => ['object', 'null'], 'properties' => ['zip' => ['type' => ['string', 'null']], 'beds' => ['type' => ['integer', 'null']], 'sqft' => ['type' => ['integer', 'null']]]],
        'search' => ['type' => ['object', 'null'], 'properties' => ['q' => ['type' => ['string', 'null']], 'min_price' => ['type' => ['integer', 'null']],
            'max_price' => ['type' => ['integer', 'null']], 'beds' => ['type' => ['integer', 'null']], 'baths' => ['type' => ['integer', 'null']],
            'near' => ['type' => ['object', 'null'], 'properties' => ['place' => ['type' => ['string', 'null']], 'miles' => ['type' => ['number', 'null']],
                'brand' => ['type' => ['string', 'null']], 'brand_within_miles' => ['type' => ['number', 'null']]]]]]]];

    private const NEXT_STEPS = ['book_call', 'book_listing', 'see_homes', 'save_search', 'home_value', 'use_location', 'none'];

    /** QA 17 Dec (B046): said before the answer when the visitor's own message gave their details. */
    private ?string $notice = null;

    /** @var array{name: string, email: string, phone: string}|null details the visitor typed in this message, for the booking form (QA 24 Dec FB-25) */
    private ?array $visitor = null;

    /**
     * The name, email and US phone a visitor typed in a chat message ("I'm Ana Ruiz, 713-555-0199, ana@x.com"), or null
     * when it has neither an email nor a phone.
     *
     * @return array{name: string, email: string, phone: string}|null
     */
    public static function detailsIn(string $text): ?array
    {
        $email = preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $m) === 1 ? mb_strtolower($m[0]) : '';
        $phone = preg_match('/(?<![\d$,.])(?:\+?1[\s.\-]?)?\(?(\d{3})\)?[\s.\-]?(\d{3})[\s.\-]?(\d{4})(?!\d)/', $text, $p) === 1 ? $p[1].$p[2].$p[3] : '';
        if ($email === '' && $phone === '') {
            return null;
        }
        $name = preg_match('/(?i:\bI\'?m|\bI am|\bmy name is|\bthis is|\bname:)\s+([A-Z][\p{L}\'\-]+(?:\s+[A-Z][\p{L}\'\-]+){0,3})/u', $text, $n) === 1 ? trim($n[1]) : '';

        return ['name' => $name, 'email' => $email, 'phone' => $phone];
    }

    public function __construct(private readonly AiGateway $gateway, private readonly TenantContext $tenants, private readonly Visitors $visitors,
        private readonly ListingSearch $search, private readonly ContentStudio $studio) {}

    public static function brokerageSite(): ?Site
    {
        return Site::query()->where('kind', 'brokerage')->where('status', 'live')->first();
    }

    /**
     * Opens a conversation (or refuses: bots, the daily or monthly cap).
     *
     * @return array{conversation: string, greeting: string, name: string, needs_contact: bool}
     */
    public function start(Site $site, Request $request): array
    {
        $settings = AillySettings::for(self::brokerageSite());
        if (! $settings['enabled'] || self::isBot($request)) {
            throw ValidationException::withMessages(['ailly' => 'Unavailable.']);
        }
        $db = DB::connection(Connections::cell())->table('ailly_conversations')->where('tenant_id', $this->tenants->id());
        $today = (clone $db)->where('created_at', '>=', CarbonImmutable::now()->startOfDay())->count();
        $month = (clone $db)->where('created_at', '>=', CarbonImmutable::now()->startOfMonth())->count();
        if ($today >= $settings['daily_cap'] || $month >= $this->monthlyCap()) {
            throw ValidationException::withMessages(['ailly' => 'Busy.']);
        }
        $vid = $request->input('vid');
        $visitor = Visitors::validVid($vid) ? $this->visitors->resolve($site, (string) $vid) : null;
        $ulid = (string) Str::ulid();
        $variant = Experiments::variant(self::brokerageSite(), $visitor !== null ? $visitor->vid : $ulid);
        DB::connection(Connections::cell())->table('ailly_conversations')->insert(['ulid' => $ulid, 'tenant_id' => $this->tenants->id(), 'site_id' => $site->id,
            'visitor_id' => $visitor?->id, 'variant' => $variant, 'page' => mb_substr((string) $request->input('page', ''), 0, 300), 'ip_hash' => hash('sha256', (string) $request->ip().config('app.key')),
            'created_at' => now(), 'updated_at' => now()]);
        $persona = AillySettings::persona($site, self::brokerageSite());
        $back = $visitor !== null ? $this->welcomeBack($visitor) : null;
        $seen = Experiments::apply(self::brokerageSite(), $variant, $settings, $persona['name']);
        $greeting = $back['text'] ?? $seen['greeting'];
        $this->say($ulid, 'ailly', $greeting);

        return ['conversation' => $ulid, 'greeting' => $greeting, 'name' => $persona['name'], 'needs_contact' => false,
            'search_url' => $back['url'] ?? null];
    }

    /**
     * A returning visitor's greeting: how many homes are new (or reduced) for their last search since their previous
     * visit. Worked out in code, no AI.
     *
     * @return array{text: string, url: string}|null
     */
    private function welcomeBack(SiteVisitor $visitor): ?array
    {
        if ($visitor->visits < 2) {
            return null;
        }
        $last = SiteEvent::query()->where('visitor_id', $visitor->id)->where('type', 'search')->latest('id')->first();
        if ($last === null || ($last->created_at !== null && $last->created_at->gt(CarbonImmutable::now()->subHour()))) {
            return null; // no search yet, or one from this same visit
        }
        $f = array_filter((array) ($last->data ?? []), fn ($v, $k): bool => in_array($k, ['q', 'min_price', 'max_price', 'beds', 'baths'], true) && $v !== null && $v !== '', ARRAY_FILTER_USE_BOTH);
        $since = $last->created_at ?? CarbonImmutable::now()->subDays(7);
        $found = $this->search->search($this->tenants->id(), $f + ['since' => CarbonImmutable::parse($since)->toIso8601String(), 'per_page' => 1]);
        $about = JourneySummary::describeSearch($f);
        if ($found['total'] === 0) {
            return ['text' => 'Welcome back! Nothing new for '.($about ?: 'your last search').' since you looked. Want me to widen it, or set up alerts so you hear first?',
                'url' => '/homes?'.http_build_query($f)];
        }

        return ['text' => 'Welcome back! '.$found['total'].' '.($found['total'] === 1 ? 'home is' : 'homes are').' new or reduced for '.($about ?: 'your last search')
            .' since you looked. Want to see them, or tell me what to change?', 'url' => '/homes?'.http_build_query($f + ['sort' => 'newest'])];
    }

    /**
     * One visitor message and AIlly's answer.
     *
     * @param  array{lat: float, lng: float}|null  $location  the visitor's location, only when they shared it for this question
     * @return array{reply: string, next_step: string, homes: list<array<string, mixed>>, needs_contact: bool, ended: bool, value: array<string, mixed>|null, agent: bool, search_url: string|null}
     */
    public function reply(Site $site, string $conversation, string $text, Request $request, ?array $location = null): array
    {
        $c = $this->conversation($conversation);
        $settings = AillySettings::for(self::brokerageSite());
        $text = mb_substr(trim(strip_tags($text)), 0, 800);
        if ($text === '' || $c->status !== 'open' || self::isBot($request)) {
            throw ValidationException::withMessages(['message' => 'Unavailable.']);
        }
        $settings['gate'] = Experiments::apply(self::brokerageSite(), $c->variant, $settings, '')['gate'];
        if ($c->taken_by !== null) {
            // An agent has the chat: AIlly stays quiet and the agent hears about it.
            $this->say($conversation, 'visitor', $text);
            DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)->increment('visitor_messages');
            app(LiveChat::class)->visitorWrote($c, $text);

            return $this->out('', 'none', [], false, agent: true);
        }
        $hasContact = $c->lead_id !== null;
        // Value first: every question gets an answer; the offer to take details rides along after enough answers.
        $ask = self::offerNow($settings, $hasContact, (int) $c->ai_replies + (int) $c->cached_replies + 1);
        if ((int) $c->visitor_messages >= self::MAX_MESSAGES || $this->visitorMessagesToday($c) >= $settings['visitor_daily']) {
            return $this->out($hasContact ? 'You\'ve asked great questions! Your agent has this whole chat and will pick it up from here.'
                : 'You\'ve asked great questions! An agent who knows the area can take it from here. Leave your name and number and they\'ll pick up right where we left off.',
                'book_call', [], ! $hasContact);
        }
        $this->say($conversation, 'visitor', $text);
        DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)->increment('visitor_messages');
        // QA 17 Dec (Lakshmi B046, Dinakar FB-25): a visitor who types their phone or email in the chat is a lead at once,
        // without the form asking again. No texting consent comes from this (that needs the form's own tick box).
        if (! $hasContact && ($details = self::detailsIn($text)) !== null) {
            try {
                $this->capture($site, $conversation, $details, $request, app(SiteLeads::class));
                $hasContact = true;
                $ask = false;
                $this->notice = 'Thanks'.($details['name'] !== '' ? ', '.strtok($details['name'], ' ') : '').'! I\'ve passed your details to an agent.';
                $this->visitor = $details;
                $c = $this->conversation($conversation);
            } catch (Throwable $e) {
                report($e);
            }
        }

        // A common first question already answered on this website today: free.
        $hash = hash('sha256', $site->id.'|'.self::normalise($text));
        $onHome = preg_match('#/homes/[0-9A-HJKMNP-TV-Z]{26}#', (string) $c->page) === 1;
        if ((int) $c->visitor_messages === 0 && ! $onHome && ($hit = $this->cached($site, $hash)) !== null) {
            DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)->increment('cached_replies');
            $this->say($conversation, 'ailly', $hit['answer'], cached: true);

            return $this->out($hit['answer'], $hit['next_step'], [], $ask);
        }

        // The brokerage's own answer to this question: word for word, free.
        if (($own = app(BrokerageAnswers::class)->match($text)) !== null) {
            DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)->increment('cached_replies');
            $this->say($conversation, 'ailly', $own, from: 'answers');

            return $this->out($own, 'none', [], $ask);
        }

        $transcript = $this->transcript((int) $c->id);
        $facts = $this->studio->facts($site, null);
        $info = [...$this->siteFacts($site), ...$this->homeFacts((string) $c->page)];
        try {
            $result = $this->gateway->run(new AiTask(self::FEATURE, 'sites.ailly', 'ailly:'.$conversation.':'.((int) $c->visitor_messages + 1),
                inputs: ['name' => AillySettings::persona($site, self::brokerageSite())['name'], 'brokerage' => $site->displayName(), 'area' => (string) ($site->info['area'] ?? $site->info['areas'] ?? 'the area'),
                    'today' => CarbonImmutable::now()->toFormattedDateString(), 'page' => (string) ($c->page ?: 'the home page'),
                    'contact' => $hasContact ? 'the visitor already shared them and has been thanked; do not ask again or thank them again.'
                        // QA 17 Dec (Dinakar BUG-022): after a booking the assistant never says it can't book.
                        .(in_array($c->outcome ?? null, ['call', 'showing', 'listing'], true) ? ' Their '.$c->outcome.' is already booked or requested in this chat and the agent confirms it; never say you cannot book.' : '')
                        : ($settings['gate'] === 'booking' ? 'only ask when they want to book a call or a showing.' : 'do not ask in your reply; the website asks at the right moment.')],
                context: [RetrievedRecord::fromModel($site, ['website_facts' => implode("\n", [...$info, ...$facts['lines']]),
                    'brokerage_answers' => app(BrokerageAnswers::class)->asContext()])],
                untrustedContent: [$transcript], outputSchema: self::SCHEMA));
            $json = (array) ($result->json ?? []);
        } catch (Throwable $e) {
            report($e);

            // Never "unavailable": offer the agent as the next step, and keep the chat open.
            return $this->out('Good question. That one is best answered by an agent who knows the area. Want one to reach out, or is there something else I can help with?', 'book_call', [], false);
        }
        $override = null;
        if (is_array($json['search'] ?? null) && is_array($json['search']['near'] ?? null)) {
            // AI-3: homes near the visitor, a place they named, or a brand ("within 3 miles, near a Starbucks").
            [$homes, $override, $nearNext] = $this->nearbyHomes($json['search'], $location);
            $json['next_step'] = $nearNext ?? ($json['next_step'] ?? 'see_homes');
        } else {
            $homes = is_array($json['search'] ?? null) ? $this->homes($json['search']) : [];
        }
        $value = is_array($json['valuation'] ?? null) ? $this->value($json['valuation']) : null;
        $allowed = ContentStudio::numbers($transcript.' '.implode(' ', [...$info, ...$facts['lines']]).' '.json_encode($homes).' '.json_encode($value));
        $allowed = [...$allowed, ...ContentStudio::numbers(app(BrokerageAnswers::class)->asContext())];
        [$reply, $removed] = ContentStudio::guard(mb_substr(trim((string) ($json['reply'] ?? '')), 0, 1200), $allowed, 'ailly');
        $reply = $override ?? ($reply !== '' ? $reply : 'I can help with homes and real estate here. What would you like to know?');
        // QA 16 Dec (Lakshmi B022): it only says it found homes when it did, and never that it saved a search itself
        // (the visitor saves it with the button, which also asks for their email).
        if ($override === null && is_array($json['search'] ?? null) && $homes === []) {
            $reply = 'I didn\'t find homes for sale that match all of that right now. Want me to widen the price or the area? Or save the search, and new matches will come to you as soon as they list.';
            $json['next_step'] = 'save_search';
        }
        $reply = trim((string) preg_replace('/[^.!?]*\b(I\'ve|I have|I) (saved|set up|created)\b[^.!?]*\bsearch\b[^.!?]*[.!?]\s*/i', '', $reply)) ?: 'Tap "Save a search and get alerts" and new matches will come to you as soon as they list.';
        // AI-8: the drive from the home on this page to a place the visitor named.
        $to = is_array($json['commute'] ?? null) ? trim(mb_substr((string) ($json['commute']['to'] ?? ''), 0, 120)) : '';
        if ($to !== '' && ($home = $this->homeOnPage((string) $c->page)) !== null) {
            $reply = trim($reply.' '.Commute::sentence($to, app(Commute::class)->drive($home['lat'], $home['lng'], $to)));
        }
        $next = in_array($json['next_step'] ?? null, self::NEXT_STEPS, true) ? (string) $json['next_step'] : 'none';
        $onTopic = (bool) ($json['on_topic'] ?? true);
        $score = isset($json['lead_score']) && is_numeric($json['lead_score']) ? max(0, min(100, (int) $json['lead_score'])) : null;

        DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)
            ->incrementEach(['ai_replies' => 1, 'off_topic' => $onTopic ? 0 : 1], ['lead_score' => $score ?? $c->lead_score, 'updated_at' => now()]
                + (is_array($json['search'] ?? null) ? ['wants' => json_encode(self::wants((array) json_decode((string) ($c->wants ?? '[]'), true), $json['search']))] : []));
        $this->say($conversation, 'ailly', $reply, $homes, flags: $removed);
        if ($onTopic && ($json['answered'] ?? true) === false) {
            app(BrokerageAnswers::class)->unanswered($text);
        }
        if ($score !== null && $hasContact) {
            $this->hotAlert((int) $c->id);
        } elseif ($score !== null && $score >= self::HOT_VISITOR) {
            $this->hotVisitor($c, $score);
        }
        if (! $onTopic && (int) $c->off_topic >= 1) {
            DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)->update(['status' => 'ended', 'ended_at' => now()]);

            return $this->out('I\'m only able to help with homes and real estate here. If you have a question about buying, selling or this area, start a new chat any time.', 'none', [], false, true);
        }
        // Answers about the home on the page (its monthly cost, the drive from it) are not reused on other pages.
        if ((int) $c->visitor_messages === 0 && $onTopic && $homes === [] && ! $onHome) {
            $this->remember($site, $hash, $reply, $next);
        }

        return $this->out($reply, $value !== null && $next === 'none' ? 'book_listing' : $next, $homes, $ask, value: $value,
            searchUrl: is_array($json['search'] ?? null) ? self::searchUrl($json['search']) : null);
    }

    /**
     * Whether this answer carries the gentle offer to take the visitor's details: on the Nth answer and every N after,
     * only on the "after" setting, and never once they have shared them.
     *
     * @param  array{gate: string, gate_after: int}  $settings
     */
    public static function offerNow(array $settings, bool $hasContact, int $answer): bool
    {
        return ! $hasContact && $settings['gate'] !== 'booking' && $answer >= $settings['gate_after'] && $answer % $settings['gate_after'] === 0;
    }

    /**
     * A likely price range for the visitor's home from similar homes for sale in its ZIP (a starting point an agent
     * confirms with recent sales; the widget says so).
     *
     * @param  array<string, mixed>  $v
     * @return array{low: int, mid: int, high: int, comps: int, basis: string, zip: string}|null
     */
    private function value(array $v): ?array
    {
        $zip = is_string($v['zip'] ?? null) && preg_match('/^\d{5}$/', $v['zip']) === 1 ? $v['zip'] : null;
        if ($zip === null) {
            return null;
        }
        $e = app(Valuation::class)->estimate($this->tenants->id(), $zip, isset($v['beds']) ? (int) $v['beds'] : null, isset($v['sqft']) ? (int) $v['sqft'] : null);

        return $e !== null ? ['low' => $e['low'], 'mid' => $e['mid'], 'high' => $e['high'], 'comps' => $e['comps'], 'basis' => $e['basis'], 'zip' => $zip] : null;
    }

    /**
     * The visitor shared their details (or asked to book a call or a showing): a lead in the CRM, with the chat.
     *
     * @param  array<string, mixed>  $in
     */
    /**
     * The visitor shared their details, perhaps booking a time: a lead in the CRM with the chat, and, when they chose a
     * time, a call, showing or listing appointment in the agent's tasks with a confirmation email (calendar invite).
     *
     * @param  array<string, mixed>  $in
     * @return array{booked: string|null}
     */
    public function capture(Site $site, string $conversation, array $in, Request $request, SiteLeads $leads): array
    {
        $c = $this->conversation($conversation);
        $want = in_array($in['want'] ?? null, ['call', 'showing', 'listing'], true) ? (string) $in['want'] : null;
        $slot = null;
        $agent = null;
        if ($want !== null && is_string($in['slot'] ?? null) && $in['slot'] !== '') {
            [$agent, $slot] = $this->chosenSlot($site, (string) $in['slot'], (string) ($in['slot_agent'] ?? ''), $want);
        }
        // A call, showing or listing appointment needs a time the visitor chose: one of the open times, or when suits them.
        if ($want !== null && $slot === null && trim((string) ($in['when'] ?? '')) === '') {
            throw ValidationException::withMessages(['when' => 'Please choose a time that suits you.']);
        }
        $tz = app(Availability::class)->timezone();
        $when = $slot !== null ? $slot->setTimezone($tz)->format('D M j, g:i A T') : mb_substr((string) ($in['when'] ?? ''), 0, 120);
        $lines = [];
        if ($want === 'call') {
            $lines[] = ($slot !== null ? 'Booked a call' : 'Asked for a call').($when !== '' ? ': '.$when : '').'.';
        }
        if ($want === 'listing') {
            $lines[] = ($slot !== null ? 'Booked a listing appointment' : 'Asked about selling their home').($when !== '' ? ': '.$when : '').'.';
        }
        $home = null;
        if ($want === 'showing' && is_string($in['listing'] ?? null) && preg_match('/^[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}$/', $in['listing']) === 1) {
            $home = $this->search->find($this->tenants->id(), $in['listing']);
            $lines[] = ($slot !== null ? 'Booked a showing of ' : 'Asked to see ').($home !== null ? ListingSearch::label($home).($home['mls_number'] ? ' (MLS# '.$home['mls_number'].')' : '') : 'a home')
                .($slot !== null ? ': '.$when : '').'.';
        }
        if ($want === 'call' && $slot === null && $when === '') {
            $lines[0] = 'Asked for a call (no time chosen).';
        }
        $looking = self::lookingFor((array) json_decode((string) ($c->wants ?? '[]'), true));
        if ($looking !== null) {
            $lines[] = $looking;
        }
        $persona = AillySettings::persona($site, self::brokerageSite())['name'];
        $lines[] = 'Chat with '.$persona.' on the website:';
        $lines[] = mb_substr($this->transcript((int) $c->id), -3000);
        $source = SiteLeads::source('Ally chat', 'Website assistant');
        $lead = $leads->capture($site, $source, ['name' => (string) ($in['name'] ?? ''), 'email' => (string) ($in['email'] ?? ''), 'phone' => (string) ($in['phone'] ?? ''),
            'message' => mb_substr(implode("\n", $lines), 0, 4000), 'intent' => $want === 'showing' ? 'buy' : ($want === 'listing' ? 'sell' : (string) ($in['intent'] ?? '')),
            'landing_url' => (string) ($c->page ?? ''), 'sms_consent' => (bool) ($in['sms_consent'] ?? false),
            // Texts pick the chat up in the same name; a booked time needs no qualifying texts (the booking confirms it).
            'ai_handoff' => ['skip' => $slot !== null, 'origin' => 'website_chat', 'assistant' => $persona]], $request, 'ailly', $home['ulid'] ?? null, ['conversation' => $conversation], $agent);
        $contact = $lead->contact_id !== null ? Contact::query()->find($lead->contact_id) : null;
        if ($slot !== null) {
            $task = app(Availability::class)->book($agent, $contact instanceof Contact ? $contact : null, $slot, $want, implode("\n", array_slice($lines, 0, -2)));
            if ($contact instanceof Contact) {
                BookingTexts::confirm($task, $contact, $persona);
            }
            $email = (string) ($in['email'] ?? '');
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                Mail::to($email)->send(new BookingConfirmedMail($want, $slot, $tz, $agent->name, $site->displayName(), $home !== null ? ListingSearch::label($home) : null,
                    (string) ($agent->phone ?? '')));
            }
        }
        // AP2: a time asked for in their own words (or none) is a requested appointment for the lead's agent to confirm.
        if ($want !== null && $slot === null) {
            try {
                $owner = $lead->assigned_user_id ?? User::query()->where('kind', UserKind::Owner)->where('status', 'active')->orderBy('id')->value('id');
                if ($owner !== null) {
                    app(Appointments::class)->request($contact instanceof Contact ? $contact : null, (int) $owner, $want, $when, 'the website chat');
                }
            } catch (Throwable $x) {
                report($x);
            }
        }
        $outcome = match ($want) {
            'call' => 'call', 'listing' => 'listing', 'showing' => 'showing', default => 'lead'
        };
        $rank = ['none' => 0, 'lead' => 1, 'showing' => 2, 'call' => 3, 'listing' => 4];
        DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)->update(['lead_id' => $lead->id,
            'outcome' => $rank[$outcome] >= ($rank[$c->outcome] ?? 0) ? $outcome : $c->outcome, 'updated_at' => now()]);
        $visitor = SiteVisitor::query()->where('contact_id', $lead->contact_id)->whereNull('merged_into')->orderBy('id')->first();
        if ($visitor !== null && $c->visitor_id !== null && $visitor->id !== (int) $c->visitor_id) {
            DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)->update(['visitor_id' => $visitor->id]);
        }
        if ($visitor !== null) {
            WriteClosingBrief::dispatch($visitor->id, true);
        }
        $this->hotAlert((int) $c->id, $want !== null);
        $booked = $slot !== null ? $slot->setTimezone($tz)->format('l, F j \a\t g:i A T') : null;
        $with = $agent !== null ? $agent->first_name : 'an agent';
        $this->say($conversation, 'ailly', match (true) {
            $booked !== null && $want === 'showing' => 'You\'re booked to see the home on '.$booked.' with '.$with.'. A confirmation is on its way.',
            $booked !== null && $want === 'listing' => 'Your home value appointment is booked for '.$booked.' with '.$with.'. A confirmation is on its way.',
            $booked !== null => 'Your call is booked for '.$booked.' with '.$with.'. A confirmation is on its way.',
            $want === 'call' => 'Thanks! An agent will call you'.($when !== '' ? ' '.$when : ' soon').'.',
            $want === 'showing' => 'Thanks! An agent will be in touch to set up the showing.',
            $want === 'listing' => 'Thanks! An agent will be in touch about your home\'s value.',
            default => 'Thanks! I\'ve passed your details to an agent. What else can I help with?',
        });

        return ['booked' => $booked];
    }

    /**
     * Open times to book on this website: the agent's own on an agent's website; otherwise the booking team's, each
     * time offered by the agent with the fewest upcoming bookings.
     *
     * @return list<array{start: string, label: string, agent: string, agent_name: string}>
     */
    public function slots(Site $site, string $kind): array
    {
        $kind = isset(Availability::KINDS[$kind]) ? $kind : 'call';
        $booking = app(Availability::class);
        $tz = $booking->timezone();
        $all = [];
        foreach ($this->bookingAgents($site) as $agent) {
            $load = Task::query()->where('assigned_to', $agent->id)->whereNull('completed_at')->where('due_at', '>=', now())->count();
            // QA 17 Dec (Dinakar BUG-022): a week of times, not only today's first eight, so a Saturday can be chosen.
            foreach ($booking->slots($agent, $kind, 7, 60) as $t) {
                $key = $t->toIso8601String();
                if (! isset($all[$key]) || $all[$key]['load'] > $load) {
                    $all[$key] = ['t' => $t, 'agent' => $agent, 'load' => $load];
                }
            }
        }
        ksort($all);
        // Up to three times a day across the coming days (12 in all), so the visitor sees more than one day.
        $perDay = [];
        $spread = [];
        foreach ($all as $x) {
            $day = $x['t']->setTimezone($tz)->toDateString();
            if (($perDay[$day] ?? 0) < 3 && count($spread) < 12) {
                $perDay[$day] = ($perDay[$day] ?? 0) + 1;
                $spread[] = $x;
            }
        }

        return array_map(fn (array $x): array => ['start' => $x['t']->toIso8601String(), 'label' => $x['t']->setTimezone($tz)->format('D M j, g:i A'),
            'agent' => (string) $x['agent']->ulid, 'agent_name' => (string) $x['agent']->first_name], $spread);
    }

    /** @return list<User> */
    private function bookingAgents(Site $site): array
    {
        if ($site->kind === 'agent') {
            $agent = User::query()->whereKey($site->user_id)->first();

            return $agent instanceof User ? [$agent] : [];
        }

        return app(Availability::class)->team(AillySettings::for(self::brokerageSite())['team']);
    }

    /**
     * The slot the visitor chose, checked against what this website offers.
     *
     * @return array{0: User, 1: CarbonImmutable}
     */
    private function chosenSlot(Site $site, string $slot, string $agentUlid, string $kind): array
    {
        try {
            $start = CarbonImmutable::parse($slot);
        } catch (Throwable) {
            throw ValidationException::withMessages(['slot' => 'Choose a time.']);
        }
        $agent = collect($this->bookingAgents($site))->first(fn (User $u): bool => $u->ulid === $agentUlid)
            ?? throw ValidationException::withMessages(['slot' => 'Choose one of the times shown.']);
        // Checked before the lead is saved, so a taken time asks the visitor to choose again without a half-made lead.
        if (! collect(app(Availability::class)->slots($agent, $kind, 14, 200))->contains(fn (CarbonImmutable $s): bool => $s->equalTo($start))) {
            throw ValidationException::withMessages(['slot' => 'That time was just taken. Please choose another.']);
        }

        return [$agent, $start];
    }

    /**
     * Tells the lead's agent right away when the chat shows they are ready (lead score 70+, or they asked for a call or
     * a showing): a text if they opted in to lead texts, and an email. Once per conversation.
     */
    private function hotAlert(int $conversationId, bool $asked = false): void
    {
        $c = DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $conversationId)->first();
        if ($c === null || $c->lead_id === null || $c->hot_alerted_at !== null || (! $asked && (int) ($c->lead_score ?? 0) < 70)) {
            return;
        }
        $lead = Lead::query()->whereKey((int) $c->lead_id)->first();
        $agent = $lead !== null && $lead->assigned_user_id !== null ? User::query()->whereKey($lead->assigned_user_id)->first() : null;
        if (! $lead instanceof Lead || ! $agent instanceof User || ! $agent->isActive()) {
            return;
        }
        DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $c->id)->update(['hot_alerted_at' => now()]);
        $why = $c->outcome === 'call' ? 'asked for a call' : ($c->outcome === 'showing' ? 'asked to see a home' : 'looks ready to move (lead score '.(int) $c->lead_score.')');
        $speed = app(SpeedToLead::class);
        $url = LiveChat::link((string) $c->ulid);
        $speed->textAgent($agent, 'RightAlly: hot website lead '.SpeedToLead::summary($lead).' '.$why.'. Join the chat or read the closing brief: '.$url);
        $agent->notify(new LeadAlert('Hot lead from your website chat', SpeedToLead::summary($lead).' '.$why.' in a chat with the website assistant. Join the chat while they are there, or read their closing brief.',
            $url, 'Join the chat'));
    }

    /**
     * AI-8: a visitor who looks ready to move but has not left details yet. The website's agent (or, on the brokerage's
     * website, its first few managers) gets one alert with a link to join the chat while the visitor is still there:
     * a text if they opted in to lead texts, and an email. Nothing about the visitor but what they asked; once per chat.
     */
    private function hotVisitor(\stdClass $c, int $score): void
    {
        if (! Cache::add('ailly-hot-visitor:'.$c->id, 1, now()->addDay())) {
            return;
        }
        $site = Site::query()->whereKey((int) $c->site_id)->first();
        $who = $site !== null && $site->kind === 'agent' && $site->user_id !== null
            ? User::query()->whereKey($site->user_id)->get()
            : User::query()->where('kind', '!=', UserKind::HqStaff)->where('status', 'active')->orderBy('id')->get()->filter(fn (User $u): bool => SiteAccess::manager($u))->take(3);
        $url = LiveChat::link((string) $c->ulid);
        foreach ($who as $user) {
            if (! $user->isActive()) {
                continue;
            }
            app(SpeedToLead::class)->textAgent($user, 'RightAlly: a visitor on your website looks ready to move (score '.$score.') and is chatting now. Join the chat: '.$url);
            $user->notify(new LeadAlert('A ready visitor is chatting on your website', 'The website assistant rates this visitor '.$score.' out of 100 and they have not left their details yet. Join the chat while they are there.',
                $url, 'Join the chat'));
        }
    }

    /**
     * What the visitor is looking for so far: each new search in the chat adds to (or changes) what they said before.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $search
     * @return array<string, mixed>
     */
    public static function wants(array $before, array $search): array
    {
        $place = is_string($search['q'] ?? null) && trim($search['q']) !== '' ? trim($search['q'])
            : (is_array($search['near'] ?? null) && is_string($search['near']['place'] ?? null) && ! in_array($search['near']['place'], ['', 'me'], true) ? trim($search['near']['place']) : null);
        $now = array_filter(['place' => $place, 'min_price' => is_numeric($search['min_price'] ?? null) ? (int) $search['min_price'] : null,
            'max_price' => is_numeric($search['max_price'] ?? null) ? (int) $search['max_price'] : null, 'beds' => is_numeric($search['beds'] ?? null) ? (int) $search['beds'] : null,
            'baths' => is_numeric($search['baths'] ?? null) ? (float) $search['baths'] : null,
            'near' => is_array($search['near'] ?? null) && is_string($search['near']['brand'] ?? null) && $search['near']['brand'] !== '' ? 'near a '.$search['near']['brand'] : null],
            fn ($v): bool => $v !== null && $v !== 0 && $v !== 0.0);

        return [...$before, ...$now];
    }

    /** @param  array<string, mixed>  $w */
    public static function lookingFor(array $w): ?string
    {
        $usd = fn (mixed $n): string => '$'.number_format((int) $n);
        $parts = array_values(array_filter([
            isset($w['place']) ? 'in '.$w['place'] : null,
            isset($w['min_price'], $w['max_price']) ? $usd($w['min_price']).' to '.$usd($w['max_price'])
                : (isset($w['max_price']) ? 'under '.$usd($w['max_price']) : (isset($w['min_price']) ? 'from '.$usd($w['min_price']) : null)),
            isset($w['beds']) ? $w['beds'].'+ bed' : null,
            isset($w['baths']) ? rtrim(rtrim(number_format((float) $w['baths'], 1), '0'), '.').'+ bath' : null,
            is_string($w['near'] ?? null) ? $w['near'] : null,
        ]));

        return $parts === [] ? null : 'Looking for: homes '.implode(', ', $parts).' (from the chat).';
    }

    /** The conversation (this brokerage's only). */
    public function conversation(string $ulid): \stdClass
    {
        $c = DB::connection(Connections::cell())->table('ailly_conversations')->where('tenant_id', $this->tenants->id())->where('ulid', $ulid)->first();
        if (! $c instanceof \stdClass) {
            throw ValidationException::withMessages(['conversation' => 'Start a new chat.']);
        }

        return $c;
    }

    /** The package's monthly conversations (HQ sets them per package); 500 without a package. */
    /** The brokerage's monthly conversations: its package's, or HQ's own number for it (AO1). */
    private function monthlyCap(): int
    {
        return AssistantAllowance::for($this->tenants->id())['monthly'];
    }

    private function visitorMessagesToday(\stdClass $c): int
    {
        $q = DB::connection(Connections::cell())->table('ailly_conversations')->where('tenant_id', $this->tenants->id())->where('created_at', '>=', CarbonImmutable::now()->startOfDay());
        $q = $c->visitor_id !== null ? $q->where('visitor_id', $c->visitor_id) : $q->where('ip_hash', $c->ip_hash);

        return (int) $q->sum('visitor_messages');
    }

    /**
     * Up to three matching homes from the brokerage's licensed MLS listings (shown by the website, not written by the AI).
     *
     * @param  array<string, mixed>  $s
     * @return list<array<string, mixed>>
     */
    private function homes(array $s): array
    {
        $found = $this->search->search($this->tenants->id(), array_filter(['q' => $s['q'] ?? null, 'min_price' => $s['min_price'] ?? null, 'max_price' => $s['max_price'] ?? null,
            'beds' => $s['beds'] ?? null, 'baths' => $s['baths'] ?? null, 'per_page' => 3], fn ($v): bool => $v !== null && $v !== ''));

        return array_map(fn (array $h): array => $this->card($h), $found['results']);
    }

    /**
     * AI-3: homes within a distance of the visitor (when they shared their location for this question), a place they
     * named, or near a brand; with a plain reply of our own when the search needs something first.
     *
     * @param  array<string, mixed>  $s
     * @param  array{lat: float, lng: float}|null  $location
     * @return array{0: list<array<string, mixed>>, 1: string|null, 2: string|null} homes, a reply to use instead, the next step
     */
    private function nearbyHomes(array $s, ?array $location): array
    {
        $near = (array) $s['near'];
        $filters = ['min_price' => $s['min_price'] ?? null, 'max_price' => $s['max_price'] ?? null, 'beds' => $s['beds'] ?? null, 'baths' => $s['baths'] ?? null];
        $r = app(NearbyHomes::class)->find($this->tenants->id(), $near, $location, $filters);
        $brand = trim((string) ($near['brand'] ?? ''));
        $miles = (float) ($near['miles'] ?? NearbyHomes::DEFAULT_MILES) ?: NearbyHomes::DEFAULT_MILES;
        $homes = array_map(fn (array $h): array => $this->card($h) + ['nearby' => $h['nearby'] ?? (isset($h['miles']) ? number_format((float) $h['miles'], 1).' mi away' : null)], $r['homes']);

        return match ($r['status']) {
            'need_location' => [[], 'Happy to look around where you are. Tap "Use my location" below, or tell me a town, ZIP or address.', 'use_location'],
            'no_place' => [[], 'I couldn\'t find that place on the map. Could you give me the town, ZIP or a street address?', 'none'],
            'none_near_brand' => [[], 'I didn\'t find homes for sale within a short walk of '.($brand !== '' ? 'a '.$brand : 'that').' within '.rtrim(rtrim(number_format($miles, 1), '0'), '.').' miles right now. Want me to look a little further out?', 'none'],
            'no_places_service' => [$homes, $homes === [] ? 'I didn\'t find homes for sale in that distance right now. Want me to look a little further out?'
                : 'Here are the nearest homes for sale. I can\'t check where each '.$brand.' is on this website yet, so ask me about any of them.', null],
            default => [$homes, $homes === [] ? 'I didn\'t find homes for sale in that distance right now. Want me to look a little further out?' : null, null],
        };
    }

    /**
     * One home as the chat shows it.
     *
     * @param  array<string, mixed>  $h
     * @return array<string, mixed>
     */
    private function card(array $h): array
    {
        return ['ulid' => (string) $h['ulid'], 'label' => ListingSearch::label($h), 'price' => isset($h['price']) ? (int) $h['price'] : null,
            'beds' => isset($h['beds']) ? (int) $h['beds'] : null, 'baths' => isset($h['baths_full']) ? (int) $h['baths_full'] : null,
            'photo' => is_string($h['photo'] ?? null) ? $h['photo'] : null, 'url' => ListingSearch::publicUrl((string) $h['ulid'], ListingSearch::label($h)),
            'attribution' => (string) ($h['attribution'] ?? '')];
    }

    /**
     * C03: on a listing page, what AIlly may say about that home without looking anything up: the features seen in
     * its photos and the nearby schools and transit (straight-line, never rated). Empty elsewhere.
     *
     * @return list<string>
     */
    private function homeFacts(string $page): array
    {
        if (preg_match('#/homes/([0-9A-HJKMNP-TV-Z]{26})#', $page, $m) !== 1) {
            return [];
        }
        $home = $this->search->find($this->tenants->id(), $m[1]);
        if ($home === null) {
            return [];
        }
        $lines = ['The visitor is looking at '.ListingSearch::label($home).'.'];
        if (($home['features'] ?? []) !== []) {
            $lines[] = 'Seen in its photos (confirm with an agent before promising): '.implode(', ', $home['features']).'.';
        }
        if (($home['nearby'] ?? null) !== null) {
            $near = array_map(fn (array $p): string => $p['name'].' ('.mb_strtolower($p['type']).', '.$p['miles'].')', [...$home['nearby']['schools'], ...$home['nearby']['transit'], ...($home['nearby']['shops'] ?? [])]);
            $lines[] = 'Nearby, straight-line: '.implode('; ', $near).'. Never rate or rank schools; attendance depends on the school district.';
        }
        // AI-3: the same monthly estimate the page shows, with the brokerage's own figures, so "what would I pay a month?" gets an answer.
        $price = isset($home['price']) ? (int) $home['price'] : 0;
        if ($price > 0) {
            $c = HomeCalculators::defaults(self::brokerageSite());
            $loan = $price * (1 - $c['down_pct'] / 100);
            $r = $c['rate'] / 100 / 12;
            $n = $c['years'] * 12;
            $pi = $r > 0 ? $loan * $r / (1 - (1 + $r) ** -$n) : $loan / max(1, $n);
            $monthly = (int) round($pi + $price * $c['tax_rate'] / 100 / 12 + $c['insurance']);
            $lines[] = sprintf('Estimated monthly cost of this home: about $%s (%s%% down, %s%% rate, %d years, with estimated property tax and insurance; HOA not included). '
                .'Always call it an estimate; a lender gives the real figure.', number_format($monthly), rtrim(rtrim(number_format((float) $c['down_pct'], 1), '0'), '.'),
                rtrim(rtrim(number_format((float) $c['rate'], 2), '0'), '.'), (int) $c['years']);
        }

        return $lines;
    }

    /** @return array{lat: float, lng: float}|null the home on a listing page, when it has a point on the map */
    private function homeOnPage(string $page): ?array
    {
        if (preg_match('#/homes/([0-9A-HJKMNP-TV-Z]{26})#', $page, $m) !== 1) {
            return null;
        }
        $home = $this->search->find($this->tenants->id(), $m[1]);

        return $home !== null && is_numeric($home['latitude'] ?? null) && is_numeric($home['longitude'] ?? null)
            ? ['lat' => (float) $home['latitude'], 'lng' => (float) $home['longitude']] : null;
    }

    /** @return list<string> */
    private function siteFacts(Site $site): array
    {
        $i = $site->info;

        // QA 24 Dec (Dinakar BUG-022): say which days can be booked online, so a Saturday request is not left hanging.
        $days = app(Availability::class)->bookingDays($this->bookingAgents($site));

        return array_values(array_filter([
            $days !== '' ? 'Online booking (calls and showings): '.$days.', not on public holidays. For any other day or time the visitor writes it under "Another time" in the booking form and an agent confirms; office hours are not the same as booking times.' : null,
            'Brokerage: '.$site->displayName(),
            isset($i['area']) || isset($i['areas']) ? 'Serves: '.(string) ($i['area'] ?? $i['areas']) : null,
            isset($i['phone']) ? 'Phone: '.(string) $i['phone'] : null,
            isset($i['email']) ? 'Email: '.(string) $i['email'] : null,
            isset($i['address']) ? 'Office: '.(is_array($i['address']) ? implode(', ', array_filter(array_map('strval', $i['address']))) : (string) $i['address']) : null,
            'Pages: /homes (search homes), /home-value (what is my home worth), /market (market reports), /agents, /contact',
        ]));
    }

    private function transcript(int $conversationId): string
    {
        return DB::connection(Connections::cell())->table('ailly_messages')->where('conversation_id', $conversationId)->orderByDesc('id')->limit(12)->get(['role', 'body'])
            ->reverse()->filter(fn (object $m): bool => $m->role !== 'note')
            ->map(fn (object $m): string => match ($m->role) {
                'visitor' => 'Visitor: ', 'agent' => 'Agent (a person on the team): ', default => 'Assistant: '
            }.(string) $m->body)->implode("\n");
    }

    /**
     * @param  list<array<string, mixed>>  $homes
     * @param  list<string>  $flags  what the content guard removed (the Fair Housing audit)
     */
    private function say(string $conversation, string $role, string $body, array $homes = [], bool $cached = false, array $flags = [], ?string $from = null): void
    {
        $id = (int) DB::connection(Connections::cell())->table('ailly_conversations')->where('tenant_id', $this->tenants->id())->where('ulid', $conversation)->value('id');
        DB::connection(Connections::cell())->table('ailly_messages')->insert(['tenant_id' => $this->tenants->id(), 'conversation_id' => $id, 'role' => $role, 'body' => $body,
            'listings' => $homes !== [] ? json_encode(array_column($homes, 'ulid')) : null, 'cached' => $cached, 'flags' => $flags !== [] ? json_encode($flags) : null,
            'answered_from' => $role === 'ailly' ? ($from ?? ($cached ? 'cache' : 'ai')) : null, 'created_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.u')]);
        DB::connection(Connections::cell())->table('ailly_conversations')->where('id', $id)->update(['updated_at' => now()]);
    }

    /** @return array{answer: string, next_step: string}|null */
    private function cached(Site $site, string $hash): ?array
    {
        $db = DB::connection(Connections::cell())->table('ailly_answer_cache')->where('tenant_id', $this->tenants->id())->where('site_id', $site->id)->where('question_hash', $hash)
            ->where('expires_at', '>', now());
        $row = (clone $db)->first(['id', 'answer', 'next_step']);
        if ($row === null) {
            return null;
        }
        DB::connection(Connections::cell())->table('ailly_answer_cache')->where('id', $row->id)->increment('hits');

        return ['answer' => (string) $row->answer, 'next_step' => (string) $row->next_step];
    }

    private function remember(Site $site, string $hash, string $answer, string $next): void
    {
        DB::connection(Connections::cell())->table('ailly_answer_cache')->updateOrInsert(['tenant_id' => $this->tenants->id(), 'site_id' => $site->id, 'question_hash' => $hash],
            ['answer' => $answer, 'next_step' => $next, 'expires_at' => now()->addDay(), 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Same question, however it is typed: lower case, letters and digits only, single spaces. */
    public static function normalise(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', mb_strtolower($text))));
    }

    public static function isBot(Request $request): bool
    {
        return preg_match(Visitors::BOTS, (string) $request->userAgent()) === 1 || (string) $request->userAgent() === '' || trim((string) $request->input('website', '')) !== '';
    }

    /**
     * @param  list<array<string, mixed>>  $homes
     * @param  array<string, mixed>|null  $value
     * @return array{reply: string, next_step: string, homes: list<array<string, mixed>>, needs_contact: bool, ended: bool, value: array<string, mixed>|null, agent: bool, search_url: string|null}
     */
    private function out(string $reply, string $next, array $homes, bool $needsContact, bool $ended = false, ?array $value = null, bool $agent = false, ?string $searchUrl = null): array
    {
        if ($this->notice !== null && $reply !== '') {
            // QA 24 Dec (Dinakar BUG-022): the visitor is thanked once ("Thanks, Alex! … Thanks, Alex." read twice).
            $reply = $this->notice.' '.(self::withoutThanks($reply) ?: $reply);
            $this->notice = null;
        }

        // QA 24 Dec (Dinakar FB-25): the name and number typed in the chat fill in the booking form, so it never asks again.
        // Only to this visitor's own browser, and only what they typed in this message.
        $visitor = $this->visitor;
        $this->visitor = null;

        return ['reply' => $reply, 'next_step' => $next, 'homes' => $homes, 'needs_contact' => $needsContact, 'ended' => $ended, 'value' => $value, 'agent' => $agent, 'search_url' => $searchUrl, 'visitor' => $visitor];
    }

    /** A reply's opening "Thanks, Alex." or "Thank you!" taken off, when the visitor has just been thanked. */
    public static function withoutThanks(string $reply): string
    {
        return ltrim((string) preg_replace('/^\s*(thanks|thank you)(\s+(so much|again))?(,\s*[\p{L}\'\-]+)?\s*[.!]+\s*/iu', '', $reply));
    }

    /**
     * The website's home search with what the visitor asked for in the chat (place, price, beds, baths), so "See all
     * homes" and "Save a search" carry their needs over. A distance search keeps its place name only.
     *
     * @param  array<string, mixed>  $s
     */
    public static function searchUrl(array $s): ?string
    {
        $q = array_filter(['q' => is_string($s['q'] ?? null) ? trim($s['q']) : (is_array($s['near'] ?? null) && is_string($s['near']['place'] ?? null) && $s['near']['place'] !== 'me' ? trim($s['near']['place']) : null),
            'min_price' => is_numeric($s['min_price'] ?? null) ? (int) $s['min_price'] : null, 'max_price' => is_numeric($s['max_price'] ?? null) ? (int) $s['max_price'] : null,
            'beds' => is_numeric($s['beds'] ?? null) ? (int) $s['beds'] : null, 'baths' => is_numeric($s['baths'] ?? null) ? (int) $s['baths'] : null],
            fn ($v): bool => $v !== null && $v !== '' && $v !== 0);

        return $q === [] ? null : '/homes?'.http_build_query($q);
    }

    /**
     * New messages for the widget since the last one it showed: an agent's replies and notes while they have the chat.
     *
     * @return array{messages: list<array{id: int, role: string, body: string, by: string|null}>, agent: string|null}
     */
    public function poll(string $conversation, int $after): array
    {
        $c = $this->conversation($conversation);
        $agent = $c->taken_by !== null ? User::query()->whereKey((int) $c->taken_by)->first() : null;
        $messages = array_values(array_filter(app(LiveChat::class)->messages((int) $c->id, $after), fn (array $m): bool => in_array($m['role'], ['agent', 'note'], true)));

        return ['messages' => array_map(fn (array $m): array => ['id' => $m['id'], 'role' => $m['role'], 'body' => $m['body'], 'by' => $m['by']], $messages),
            'agent' => $agent?->first_name];
    }
}
