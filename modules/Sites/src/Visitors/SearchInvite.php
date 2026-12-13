<?php

declare(strict_types=1);

namespace Modules\Sites\Visitors;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Crm\Actions\Timeline;
use Modules\Crm\ContactVisibility;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\SavedSearch;
use Modules\Sites\Mail\SearchInviteMail;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SiteVisitor;
use Modules\Sites\SiteSetup;

/**
 * Dec 2026 (owner's request): "Invite to my home search". The agent sends a contact one link; opening it signs them in
 * on the agent's website (their page's home search, or the brokerage's), with their saved search ready if they have
 * one. From then on, the homes they look at and save show on their timeline, and count towards "May sell soon" and
 * the lead score, as with anyone who signs in. The link only works for 14 days and only on this brokerage's website.
 */
final class SearchInvite
{
    public const DAYS = 14;

    public function __construct(private readonly ContactVisibility $visibility, private readonly SiteSetup $sites, private readonly Visitors $visitors) {}

    /** The personal link for a contact (no email sent); the agent can text it from the inbox. */
    public function link(Contact $contact, User $agent): string
    {
        $this->guard($contact, $agent);
        $host = $this->sites->liveHost();
        if ($host === null || Site::query()->where('kind', 'brokerage')->where('status', 'live')->doesntExist()) {
            throw ValidationException::withMessages(['invite' => 'Your brokerage\'s website isn\'t live yet, so there\'s no home search to invite them to.']);
        }

        // URL-safe: the encrypted value is base64, so + and / become - and _.
        return 'https://'.$host.'/_invite/'.strtr(Crypt::encryptString((string) json_encode(['c' => $contact->ulid, 'a' => $agent->id, 't' => $contact->tenant_id,
            'e' => CarbonImmutable::now()->addDays(self::DAYS)->getTimestamp()])), '+/', '-_');
    }

    /** Emails the invitation from the agent, and notes it on the contact's timeline. */
    public function send(Contact $contact, User $agent, string $note = ''): string
    {
        $email = (string) $contact->primary_email;
        if ($email === '' || $contact->email_status === 'bounced' || $contact->email_status === 'invalid') {
            throw ValidationException::withMessages(['invite' => $email === '' ? 'Add their email address first, or copy the link and text it.' : 'Their email address doesn\'t work. Copy the link and text it instead.']);
        }
        $link = $this->link($contact, $agent);
        $brokerage = Site::query()->where('kind', 'brokerage')->first();
        Mail::to($email)->send(new SearchInviteMail((string) $contact->first_name, $agent->name, (string) $agent->email, $brokerage?->displayName() ?? '',
            mb_substr(trim(strip_tags($note)), 0, 600), $link, self::DAYS));
        app(Timeline::class)->log($contact, ['type' => 'note', 'body' => 'Invited to search homes on the website (link emailed to '.$email.').'], $agent);
        app(AuditLogger::class)->record('sites.search_invite_sent', $contact, metadata: ['by' => $agent->id]);

        return $link;
    }

    /**
     * Opening the link: this browser is signed in as the contact. Returns the visitor and where to go next (the
     * agent's home search with their saved search, if any). Null when the link is wrong, old, or from another brokerage.
     *
     * @return array{visitor: SiteVisitor, to: string}|null
     */
    public function accept(Site $site, string $token, string $vid): ?array
    {
        try {
            $p = json_decode(Crypt::decryptString(strtr($token, '-_', '+/')), true, 4, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($p) || (int) ($p['e'] ?? 0) < CarbonImmutable::now()->getTimestamp() || (int) ($p['t'] ?? 0) !== $site->tenant_id || ! Visitors::validVid($vid)) {
            return null;
        }
        $contact = Contact::query()->where('ulid', (string) ($p['c'] ?? ''))->first();
        $email = $contact !== null ? mb_strtolower((string) $contact->primary_email) : '';
        if ($contact === null || $email === '' && $contact->primary_phone === null) {
            return null;
        }
        $visitor = $this->visitors->resolve($site, $vid);
        // Someone who already has an account here (by email, or linked to this contact): the same account.
        $account = SiteVisitor::query()->whereNull('merged_into')->whereKeyNot($visitor->id)->where(fn ($q) => $q->where('contact_id', $contact->id)
            ->when($email !== '', fn ($e) => $e->orWhere(fn ($v) => $v->where('email', $email)->whereNotNull('verified_at'))))->orderBy('id')->first();
        if ($account !== null) {
            $this->visitors->merge($visitor, $account);
            $visitor = $account;
        }
        $visitor->forceFill(['contact_id' => $contact->id, 'email' => $visitor->email ?? ($email !== '' ? $email : null), 'name' => $visitor->name ?? trim($contact->first_name.' '.$contact->last_name),
            'verified_at' => $visitor->verified_at ?? CarbonImmutable::now()])->save();

        $agentSite = Site::query()->where('kind', 'agent')->where('user_id', (int) ($p['a'] ?? 0))->where('status', 'live')->first();
        $search = SavedSearch::query()->where('contact_id', $contact->id)->whereNull('unsubscribed_at')->latest('id')->first();
        $query = $search !== null ? http_build_query(array_filter($search->filters, fn ($v): bool => is_scalar($v) && $v !== '' && $v !== false)) : '';

        return ['visitor' => $visitor, 'to' => ($agentSite !== null ? '/agents/'.$agentSite->slug : '').'/homes'.($query !== '' ? '?'.$query : '')];
    }

    private function guard(Contact $contact, User $agent): void
    {
        if (! $this->visibility->canManage($agent, $contact)) {
            throw ValidationException::withMessages(['invite' => 'You can only invite your own contacts.']);
        }
    }
}
