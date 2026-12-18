<?php

declare(strict_types=1);

namespace Modules\Crm\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Access\Permissions;
use Modules\Core\Audit\AuditEvent;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Audit\AuditPresenter;
use Modules\Core\CustomFields\CustomFields;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Leads\VisitorJourneys;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Actions\Pipelines;
use Modules\Crm\Consent;
use Modules\Crm\Consent\ConsentRequests;
use Modules\Crm\ContactVisibility;
use Modules\Crm\CrmAccess;
use Modules\Crm\Enums\Lifecycle;
use Modules\Crm\Enums\Origin;
use Modules\Crm\Enums\Relation;
use Modules\Crm\Enums\Source;
use Modules\Crm\FieldSuggestions;
use Modules\Crm\FollowUpPlans;
use Modules\Crm\Leads\LikelyToSell;
use Modules\Crm\Models\Activity;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\ContactBrief;
use Modules\Crm\Models\ContactScore;
use Modules\Crm\Models\Conversation;
use Modules\Crm\Models\Intent;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadSource;
use Modules\Crm\Models\Memory;
use Modules\Crm\Models\Opportunity;
use Modules\Crm\Models\PlanEnrollment;
use Modules\Crm\Models\Referral;
use Modules\Crm\Models\Relationship;
use Modules\Crm\Models\SavedSearch;
use Modules\Crm\Models\Stage;
use Modules\Crm\Models\Tag;
use Modules\Crm\Models\Task;
use Modules\Crm\Referrals;
use Modules\Crm\SmartLists;
use Modules\Crm\Voice\RecordedCalls;

/**
 * Contacts list, quick add and contact detail. Everything goes through ContactVisibility; a
 * contact the user may not see is "not found", so its existence is never revealed.
 */
final class ContactController
{
    public function __construct(private readonly ContactVisibility $visibility) {}

    public function index(Request $request, SmartLists $smartLists, Pipelines $pipelines): Response
    {
        $user = self::user($request);
        $listKey = (string) $request->query('list', '');
        $listFilters = $listKey !== '' ? $smartLists->filtersFor($listKey, $user) : null;
        abort_if($listKey !== '' && $listFilters === null, 404);
        $tag = (string) $request->query('tag', '');
        $search = trim((string) $request->query('search', ''));
        $origin = (string) $request->query('origin', '');
        $lifecycle = (string) $request->query('lifecycle', '');
        $digits = (string) preg_replace('/\D/', '', $search);

        $query = $this->visibility->query($user);
        if ($listFilters !== null) {
            $smartLists->apply($query, $listFilters);
        }

        $contacts = $query
            ->when($tag !== '', fn ($q) => $q->whereHas('tags', fn ($t) => $t->where('name', $tag)))
            ->when($search !== '', fn ($q) => $q->where(function ($q) use ($search, $digits): void {
                $q->where('search_name', 'like', '%'.mb_strtolower($search).'%')
                    ->orWhere('primary_email', 'like', '%'.mb_strtolower($search).'%');
                if (strlen($digits) >= 3) {
                    $q->orWhere('primary_phone', 'like', '%'.$digits.'%');
                }
            }))
            ->when(Origin::tryFrom($origin) !== null, fn ($q) => $q->where('origin', $origin))
            ->when(Lifecycle::tryFrom($lifecycle) !== null, fn ($q) => $q->where('lifecycle', $lifecycle), fn ($q) => $listFilters !== null ? $q : $q->where('lifecycle', '!=', Lifecycle::Archived))
            ->orderByDesc('updated_at')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Contact $c): array => self::row($c));
        // Owner's request (Dec 2026): one list of people. Each row says if they are waiting for a reply and where their deal
        // stands, so Leads and Pipeline don't have to be checked separately.
        $ids = collect($contacts->items())->pluck('id')->filter()->all();
        $waiting = $ids === [] ? collect() : Conversation::query()->whereIn('contact_id', $ids)->whereNotNull('needs_reply_since')->pluck('contact_id')
            ->merge(Lead::query()->whereIn('contact_id', $ids)->whereNull('responded_at')->whereIn('status', ['new', 'assigned', 'offered'])->pluck('contact_id'))
            ->unique()->flip();
        $deals = $ids === [] ? collect() : Opportunity::query()->whereIn('contact_id', $ids)->where('status', 'open')->with('stage')->latest('id')->get()
            ->unique('contact_id')->mapWithKeys(fn ($o): array => [(int) $o->contact_id => (string) ($o->stage->name ?? '')]);
        $contacts->through(fn (array $row): array => self::withoutId($row + ['waiting' => $waiting->has($row['id']), 'deal' => $deals->get($row['id'])]));
        $stageCounts = $this->visibility->query($user)->where('lifecycle', '!=', Lifecycle::Archived)
            ->selectRaw('lifecycle, count(*) as n')->groupBy('lifecycle')->pluck('n', 'lifecycle')->map(fn ($n): int => (int) $n)->all();

        return Inertia::render('crm/contacts/index', [
            'contacts' => $contacts,
            'stageCounts' => $stageCounts,
            'filters' => ['search' => $search, 'origin' => $origin, 'lifecycle' => $lifecycle, 'list' => $listKey, 'tag' => $tag],
            'lists' => $smartLists->listsFor($user),
            'tags' => Tag::query()->orderBy('name')->pluck('name'),
            'lifecycles' => array_map(fn (Lifecycle $l): string => $l->value, Lifecycle::cases()),
            'sources' => array_map(fn (Source $s): string => $s->value, Source::cases()),
            'isManager' => CrmAccess::manager($user),
            // Dec 2026: plans a whole list can go onto, from the list's tile.
            'plans' => app(FollowUpPlans::class)->plansFor($user)->where('active', true)->map(fn ($p): array => ['ulid' => $p->ulid, 'name' => $p->name])->values(),
        ]);
    }

    /**
     * Type-to-find for pickers: visible contacts only, at most 8.
     */
    public function lookup(Request $request): JsonResponse
    {
        $user = self::user($request);
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        if (mb_strlen($q) < 2) {
            return response()->json(['contacts' => []]);
        }

        $matches = $this->visibility->query($user)->where(fn ($w) => $w->where('search_name', 'like', '%'.$q.'%')->orWhere('primary_email', 'like', '%'.$q.'%'))
            ->orderBy('search_name')->limit(8)->get()->map(fn (Contact $c): array => ['ulid' => $c->ulid, 'name' => $c->name, 'email' => $c->primary_email]);

        return response()->json(['contacts' => $matches]);
    }

    public function store(Request $request, ManageContacts $contacts): RedirectResponse
    {
        $data = $request->validate([
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'company_name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'string', 'max:254'],
            'phone' => ['nullable', 'string', 'max:30'],
            'source' => ['nullable', Rule::enum(Source::class)],
            'origin' => ['nullable', Rule::enum(Origin::class)],
        ]);

        $contact = $contacts->create($data, self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => "{$contact->name} added."]);

        return to_route('crm.contacts.show', $contact);
    }

    /** Custom field values on a contact (specs/core/10, N1). */
    public function saveFields(Request $request, Contact $contact): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($this->visibility->canManage($user, $contact), 403);
        $data = $request->validate(['fields' => ['required', 'array']]);
        app(CustomFields::class)->save('contact', $contact->id, (array) $data['fields'], $user, $contact->owner_user_id);

        return back();
    }

    /** "Fill with AI": a suggested value from the notes, which the person confirms before it is saved (N1). */
    public function suggestField(Request $request, Contact $contact): JsonResponse
    {
        $user = self::user($request);
        abort_unless($this->visibility->canManage($user, $contact), 403);
        $data = $request->validate(['key' => ['required', 'string', 'max:60']]);

        return response()->json(app(FieldSuggestions::class)->suggest($contact, (string) $data['key'], $user));
    }

    /** "Why can I see this?" (specs/core/03, R1). */
    public function why(Request $request, Contact $contact): JsonResponse
    {
        $user = self::user($request);
        abort_unless($this->visibility->canSee($user, $contact), 404);
        $owner = $contact->owner_user_id !== null ? User::query()->find($contact->owner_user_id) : null;
        $explained = app(Permissions::class)->explain($user, 'crm.contacts.view', $contact, $owner?->name);
        if ($user->kind === UserKind::Assistant && $contact->owner_user_id === $user->assisted_user_id) {
            $explained = ['allowed' => true, 'reasons' => ['You assist '.($owner->name ?? 'the agent').', who this contact belongs to.']];
        }
        if (! $explained['allowed'] || $explained['reasons'] === []) {
            $explained = ['allowed' => true, 'reasons' => [$contact->origin === Origin::Company
                ? 'It is a company contact, and you manage the brokerage\'s company contacts.'
                : 'It is your contact.']];
        }

        return response()->json($explained);
    }

    /** LN4: use the name the phone network has on file (the agent saw it and chose it). */
    public function useCallerName(Request $request, Contact $contact, ManageContacts $contacts): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $name = trim((string) $contact->caller_name);
        if ($name === '') {
            return back();
        }
        $parts = preg_split('/\s+/', $name) ?: [$name];
        $contacts->update($contact, ['first_name' => (string) array_shift($parts), 'last_name' => implode(' ', $parts)], $user);
        $contact->newQuery()->whereKey($contact->id)->update(['caller_name' => null]);

        return back();
    }

    public function show(Request $request, Contact $contact): Response
    {
        $user = self::user($request);
        abort_unless($this->visibility->canSee($user, $contact), 404);
        app(AuditLogger::class)->record('crm.contact.viewed', $contact);

        $visibleIds = $this->visibility->query($user)->pluck('id')->all();

        $savedSearches = SavedSearch::query()->where('contact_id', $contact->id)->latest('id')->get()
            ->map(fn (SavedSearch $s): array => ['ulid' => $s->ulid, 'name' => $s->name, 'frequency' => $s->frequency, 'last_sent_at' => $s->last_sent_at?->toIso8601String(),
                'sent_count' => $s->sent_count, 'unsubscribed' => $s->unsubscribed_at !== null, 'texts' => (bool) $s->text_alerts]);

        // QA 16 Dec (Lakshmi B021): what they did on the website (homes viewed and saved, searches), on their contact.
        $journey = rescue(fn (): ?array => app(VisitorJourneys::class)->forContact($contact->id), null, false);

        return Inertia::render('crm/contacts/show', [
            'savedSearches' => $savedSearches,
            'website' => $journey === null ? null : ['stats' => $journey['stats'], 'events' => array_slice(array_values(array_filter($journey['events'],
                fn (array $e): bool => $e['type'] !== 'page')), 0, 30)],
            'maySell' => app(LikelyToSell::class)->reasons($contact), // Dec 2026
            'contact' => self::withoutId(self::row($contact)) + [
                'first_name' => $contact->first_name, 'last_name' => $contact->last_name, 'company_name' => $contact->company_name,
                'emails' => $contact->emails, 'phones' => $contact->phones,
                'address' => ['line1' => $contact->address_line1, 'line2' => $contact->address_line2, 'city' => $contact->city, 'state' => $contact->state, 'zip' => $contact->zip],
                'birthday' => $contact->birthday?->toDateString(),
                'consent' => [
                    'email' => $contact->email_opt_in, 'sms' => $contact->sms_opt_in, 'do_not_call' => $contact->do_not_call,
                    'sms_method' => $contact->sms_consent_method, 'auto_text_allowed' => app(Consent::class)->canAutoText($contact),
                    'status' => app(Consent::class)->status($contact), 'report' => CrmAccess::manager($user) ? '/contacts/'.$contact->ulid.'/consent-report' : null,
                    'default_wording' => Consent::DEFAULT_SMS_WORDING, 'history' => DataController::consentHistory($contact),
                    // CN1: one-tap consent by email.
                    'ask_blocker' => app(ConsentRequests::class)->blocker($contact),
                    'asked_at' => app(ConsentRequests::class)->lastSent($contact)?->toDateString(),
                ],
            ],
            // LN4 (E24): email and phone checks, the phone network's name for them, and "may have moved".
            'checks' => ['email' => $contact->email_status, 'phone' => $contact->phone_type, 'caller_name' => $contact->caller_name, 'moved' => $contact->moved_note],
            // VO1: recorded calls with notes, and AI call conversations.
            'calls' => ['blocker' => app(RecordedCalls::class)->blocker($contact, $user), 'list' => app(RecordedCalls::class)->forContact($contact)],
            'households' => $contact->households()->with('members')->get()->map(fn ($h): array => [
                'ulid' => $h->ulid, 'name' => $h->name,
                'members' => $h->members->whereIn('id', $visibleIds)->map(fn (Contact $m): array => ['ulid' => $m->ulid, 'name' => $m->name])->values(),
            ]),
            'relationships' => Relationship::query()->where('contact_id', $contact->id)->whereIn('related_contact_id', $visibleIds)->with('related')->get()
                ->map(fn (Relationship $r): array => ['relation' => $r->relation->value, 'ulid' => $r->related->ulid, 'name' => $r->related->name]),
            'timeline' => Activity::query()->where('contact_id', $contact->id)->orderByDesc('pinned')->orderByDesc('occurred_at')->limit(100)->get()
                ->map(fn (Activity $a): array => [
                    'ulid' => $a->ulid, 'type' => $a->type, 'direction' => $a->direction, 'outcome' => $a->outcome,
                    'duration_minutes' => $a->duration_seconds !== null ? intdiv($a->duration_seconds, 60) : null,
                    'subject' => $a->subject, 'body' => $a->body, 'pinned' => $a->pinned,
                    'by' => $a->user_id !== null ? User::query()->whereKey($a->user_id)->value('first_name') : null,
                    'occurred_at' => $a->occurred_at->toIso8601String(),
                ]),
            'tasks' => Task::query()->where('contact_id', $contact->id)->whereNull('completed_at')->orderBy('due_at')->get()
                ->map(fn (Task $t): array => TaskController::row($t, $user->timezone !== null && $user->timezone !== '' ? $user->timezone : 'America/New_York')),
            'tags' => $contact->tags()->orderBy('name')->get()->map(fn (Tag $t): array => ['id' => $t->id, 'name' => $t->name]),
            'pipelines' => app(Pipelines::class)->all($user)->map(fn ($p): array => ['ulid' => $p->ulid, 'name' => $p->name,
                'stages' => $p->stages->map(fn ($s): array => ['ulid' => $s->ulid, 'name' => $s->name])->values()])->values(),
            'stage' => $contact->stage_id !== null ? Stage::query()->whereKey($contact->stage_id)->value('ulid') : null,
            'brief' => ($brief = ContactBrief::query()->where('contact_id', $contact->id)->first()) !== null ? [
                'content' => $brief->content, 'stale' => $brief->stale, 'generated_at' => $brief->generated_at->toIso8601String(),
            ] : null,
            'score' => ($score = ContactScore::query()->where('contact_id', $contact->id)->first()) !== null
                ? ['buyer' => $score->buyer, 'seller' => $score->seller, 'timeframe' => $score->timeframe, 'reasons' => $score->reasons] : null,
            'intents' => Intent::query()->where('contact_id', $contact->id)->where('status', 'open')->orderBy('due_on')->get()
                ->map(fn (Intent $i): array => ['id' => $i->id, 'kind' => $i->kind, 'summary' => $i->summary, 'due_on' => $i->due_on?->toDateString()]),
            'memories' => Memory::query()->where('contact_id', $contact->id)->orderBy('id')->get()
                ->map(fn (Memory $m): array => ['id' => $m->id, 'category' => $m->category, 'detail' => $m->detail]),
            'referral' => [
                'by' => ($ref = Referral::query()->with('referrer')->where('referred_contact_id', $contact->id)->first()) !== null
                    && $this->visibility->canSee($user, $ref->referrer) ? ['ulid' => $ref->referrer->ulid, 'name' => $ref->referrer->name] : null,
                'stats' => app(Referrals::class)->stats($contact),
            ],
            'canDownloadEvidence' => $user->isKind(UserKind::Owner),
            'history' => $this->visibility->canManage($user, $contact) ? AuditEvent::query()->where('subject_type', 'Contact')->where('subject_id', $contact->ulid)
                ->orderByDesc('chain_seq')->limit(25)->get()->map(fn (AuditEvent $e): array => AuditPresenter::row($e))->values() : [],
            'rhythm' => $contact->rhythm,
            'closedOn' => $contact->closed_on?->toDateString(),
            'plans' => app(FollowUpPlans::class)->plansFor($user)->where('active', true)->map(fn ($p): array => ['ulid' => $p->ulid, 'name' => $p->name])->values(),
            'enrollments' => PlanEnrollment::query()->with('plan')->where('contact_id', $contact->id)->where('status', 'active')->get()
                ->map(fn (PlanEnrollment $e): array => ['id' => $e->id, 'plan' => $e->plan->name, 'next_due_at' => $e->next_due_at?->toIso8601String()]),
            'canManage' => $this->visibility->canManage($user, $contact),
            'customFields' => app(CustomFields::class)->valuesFor('contact', $contact->id, $user, $contact->owner_user_id),
            'agents' => CrmAccess::manager($user) && $contact->origin === Origin::Company
                ? User::query()->where('status', UserStatus::Active)->whereIn('kind', [UserKind::Agent, UserKind::Owner, UserKind::Staff])
                    ->orderBy('first_name')->get()->map(fn (User $a): array => ['id' => $a->id, 'name' => $a->name])
                : [],
            'lifecycles' => array_map(fn (Lifecycle $l): string => $l->value, Lifecycle::cases()),
            'relations' => array_map(fn (Relation $r): string => $r->value, Relation::cases()),
        ]);
    }

    public function update(Request $request, Contact $contact, ManageContacts $contacts): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($this->visibility->canSee($user, $contact), 404);
        abort_unless($this->visibility->canManage($user, $contact), 403);

        $data = $request->validate([
            'first_name' => ['sometimes', 'string', 'max:80'],
            'last_name' => ['sometimes', 'string', 'max:80'],
            'company_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'address_line1' => ['sometimes', 'nullable', 'string', 'max:150'],
            'address_line2' => ['sometimes', 'nullable', 'string', 'max:150'],
            'city' => ['sometimes', 'nullable', 'string', 'max:80'],
            'state' => ['sometimes', 'nullable', 'string', 'size:2'],
            'zip' => ['sometimes', 'nullable', 'string', 'max:10'],
            'birthday' => ['sometimes', 'nullable', 'date'],
            'lifecycle' => ['sometimes', Rule::enum(Lifecycle::class)],
            'rhythm' => ['sometimes', 'nullable', Rule::in(['A', 'B', 'C', 'D'])],
            'closed_on' => ['sometimes', 'nullable', 'date'],
        ]);

        $contacts->update($contact, $data, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved.']);

        return back();
    }

    public function assign(Request $request, Contact $contact, ManageContacts $contacts): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($this->visibility->canSee($user, $contact), 404);
        $data = $request->validate(['owner_user_id' => ['required', 'integer']]);
        $newOwner = User::query()->whereKey($data['owner_user_id'])->first();
        abort_if($newOwner === null, 422);

        $contacts->assignOwner($contact, $newOwner, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Assigned to {$newOwner->name}."]);

        return back();
    }

    public function relate(Request $request, Contact $contact, ManageContacts $contacts): RedirectResponse
    {
        $user = self::user($request);
        abort_unless($this->visibility->canSee($user, $contact), 404);
        $data = $request->validate([
            'related' => ['required', 'string', 'size:26'],
            'relation' => ['required', Rule::enum(Relation::class)],
            'household' => ['sometimes', 'boolean'],
        ]);
        $related = Contact::query()->where('ulid', $data['related'])->first();
        abort_if($related === null || ! $this->visibility->canSee($user, $related), 404);

        $contacts->relate($contact, $related, Relation::from($data['relation']), $user);
        if (($data['household'] ?? false) === true) {
            $contacts->createHousehold(trim($contact->last_name.' household') ?: 'Household', [$contact, $related], $user);
        }

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function withoutId(array $row): array
    {
        unset($row['id']);

        return $row;
    }

    /** @return array<string, mixed> */
    private static function row(Contact $c): array
    {
        return [
            'id' => $c->id,
            'ulid' => $c->ulid,
            'name' => $c->name,
            'email' => $c->primary_email,
            'phone' => $c->primary_phone,
            'origin' => $c->origin->value,
            'source' => $c->source->value,
            // QA 17 Dec (Dinakar BUG-020): which form brought them (Business card, Ally chat, Agent pages, Refer a friend).
            'source_detail' => LeadSource::query()->whereKey(Lead::query()->where('contact_id', $c->id)->orderBy('id')->value('source_id'))->value('name'),
            'lifecycle' => $c->lifecycle->value,
            'owner_user_id' => $c->owner_user_id,
            'owner' => $c->owner_user_id !== null ? User::query()->whereKey($c->owner_user_id)->first()?->name : null,
            'last_activity_at' => $c->last_activity_at?->toIso8601String(),
        ];
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->kind !== UserKind::HqStaff, 403);

        return $user;
    }
}
