<?php

declare(strict_types=1);

namespace Modules\Team\Help;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\Enums\UserStatus;
use Modules\Core\Notices\Notices;
use Modules\Core\Support\Connections;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;

/**
 * Support requests to RightAlly HQ (CH1, specs/team/01). Kept in the control database so HQ can answer every
 * brokerage from one queue; the text is encrypted. HQ's answer is emailed to the person and shown on their Help
 * page. Asking for passwords, card numbers or bank details is never needed, and the form says so.
 */
final class SupportTickets
{
    public const TOPICS = ['how_to' => 'How do I…?', 'problem' => 'Something is not working', 'billing' => 'Billing and credits', 'idea' => 'An idea or request',
        'data' => 'My data or privacy', 'callback' => 'Please call me back', 'concierge' => 'Set it up for me']; // SX5 call me back, SX6 concierge setup

    public function __construct(private readonly TenantContext $tenants) {}

    public function open(User $by, string $topic, string $subject, string $body, ?string $page): string
    {
        $errors = [];
        if (! isset(self::TOPICS[$topic])) {
            $errors['topic'] = 'Choose what it is about.';
        }
        if (trim($subject) === '') {
            $errors['subject'] = 'Give it a short title.';
        }
        if (mb_strlen(trim($body)) < 10) {
            $errors['body'] = 'Tell us a little more, so we can help the first time.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $ulid = (string) Str::ulid();
        DB::connection(Connections::control())->table('support_tickets')->insert(['ulid' => $ulid, 'tenant_id' => $this->tenants->id(), 'user_id' => $by->id,
            'user_name' => mb_substr((string) $by->name, 0, 160), 'user_email' => (string) $by->email, 'topic' => $topic, 'subject' => mb_substr(trim(strip_tags($subject)), 0, 160),
            'body' => Crypt::encryptString(mb_substr(trim($body), 0, 5000)), 'page' => $page !== null ? mb_substr($page, 0, 200) : null, 'status' => 'open',
            'created_at' => now(), 'updated_at' => now()]);
        app(AuditLogger::class)->record('team.support.opened', metadata: ['ticket' => $ulid, 'topic' => $topic]);

        return $ulid;
    }

    /** Features a brokerage can ask RightAlly to switch on (PG4), keyed as the pages send them. */
    public const SWITCH_ON = ['studio' => 'Ally Studio', 'social' => 'Social posting', 'ads' => 'Listing ads', 'postcards' => 'Postcards', 'voice' => 'AI voice-overs',
        'property_lookup' => 'Property lookups', 'texting' => 'Texting'];

    /** What HQ sets up for each one, so the request says what to do (a brokerage switch alone may already be on). */
    public const SWITCH_ON_NEEDS = ['ads' => 'Meta Ads or Google Ads under HQ › Services; then the brokerage connects its own ad account.',
        'social' => 'The social posting apps (Meta, LinkedIn, Google Business Profile) under HQ › Services.', 'postcards' => 'The direct mail printer under HQ › Services.',
        'voice' => 'The AI voice service under HQ › Services.', 'studio' => 'Ally Studio for this brokerage under HQ › Switches, and its image services under HQ › Services.',
        'property_lookup' => 'The property data provider under HQ › Services.',
        'texting' => 'Texting for this brokerage under HQ › Texts and calls, and its texting registration under HQ › Texting approvals.'];

    /**
     * PG4: "Ask RightAlly to switch it on". One open request per feature per brokerage; asking again does not add another.
     * Cory decision 2 (Dec 2026): a paid tool can cost the brokerage, so a request from anyone but an owner waits for an
     * owner's OK before it reaches RightAlly.
     *
     * @return 'sent'|'to_owner'|'already'
     */
    public function askToSwitchOn(User $by, string $feature, ?string $page): string
    {
        $name = self::SWITCH_ON[$feature] ?? throw ValidationException::withMessages(['feature' => 'Unknown feature.']);
        $subject = "Please switch on {$name}";
        $asked = DB::connection(Connections::control())->table('support_tickets')->where('tenant_id', $this->tenants->id())->where('subject', $subject)
            ->whereIn('status', ['open', 'awaiting_owner'])->orderBy('id')->first();
        if ($asked !== null) {
            // The owner asking for what an agent asked for is the owner's OK.
            if ($asked->status === 'awaiting_owner' && $by->isKind(UserKind::Owner)) {
                $this->decide((string) $asked->ulid, $by, true);

                return 'sent';
            }

            return 'already';
        }
        $needs = self::SWITCH_ON_NEEDS[$feature]; // every switch-on feature says what HQ must set up
        $ulid = $this->open($by, 'idea', $subject, "{$by->name} asked to switch on {$name} for this brokerage. What it needs: {$needs}", $page);
        if ($by->isKind(UserKind::Owner)) {
            return 'sent';
        }
        DB::connection(Connections::control())->table('support_tickets')->where('ulid', $ulid)->update(['status' => 'awaiting_owner', 'updated_at' => now()]);
        foreach (User::query()->where('kind', UserKind::Owner)->where('status', UserStatus::Active)->get() as $owner) {
            app(Notices::class)->add($owner, 'switch_on_request', "{$by->name} asked to switch on {$name}",
                'It may cost the brokerage. Approve it on the Help page and RightAlly sets it up, or decline it.', '/help', true);
        }

        return 'to_owner';
    }

    /**
     * Requests from the brokerage's people that wait for an owner's OK (Cory decision 2).
     *
     * @return list<array{ulid: string, subject: string, by: string, created_at: string}>
     */
    public function awaitingOwner(): array
    {
        return array_values(DB::connection(Connections::control())->table('support_tickets')->where('tenant_id', $this->tenants->id())->where('status', 'awaiting_owner')
            ->orderBy('id')->get()->map(fn (\stdClass $t): array => ['ulid' => (string) $t->ulid, 'subject' => (string) $t->subject, 'by' => (string) $t->user_name,
                'created_at' => (string) $t->created_at])->all());
    }

    /** An owner approves (it goes to RightAlly) or declines (the person who asked is told) a waiting request. */
    public function decide(string $ulid, User $owner, bool $approve): void
    {
        abort_unless($owner->isKind(UserKind::Owner), 403);
        $db = DB::connection(Connections::control())->table('support_tickets');
        $t = (clone $db)->where('ulid', $ulid)->where('tenant_id', $this->tenants->id())->where('status', 'awaiting_owner')->first();
        if ($t === null) {
            throw ValidationException::withMessages(['request' => 'That request has already been decided.']);
        }
        (clone $db)->where('ulid', $ulid)->update(['status' => $approve ? 'open' : 'declined', 'updated_at' => now()]);
        app(AuditLogger::class)->record($approve ? 'team.support.switch_on_approved' : 'team.support.switch_on_declined', metadata: ['ticket' => $ulid, 'by' => $owner->id]);
        $asker = User::query()->find($t->user_id);
        if ($asker instanceof User) {
            app(Notices::class)->add($asker, 'switch_on_request', $approve ? "{$owner->name} approved: ".$t->subject : "{$owner->name} declined: ".$t->subject,
                $approve ? 'RightAlly will reply by email.' : 'Talk to your broker if you still need it.', '/help');
        }
    }

    /**
     * This person's requests in this brokerage, newest first.
     *
     * @return list<array{ulid: string, topic: string, subject: string, body: string, status: string, reply: string|null, created_at: string, replied_at: string|null, file: string|null}>
     */
    public function mine(User $user): array
    {
        return array_values(DB::connection(Connections::control())->table('support_tickets')->where('tenant_id', $this->tenants->id())->where('user_id', $user->id)
            ->orderByDesc('id')->limit(50)->get()->map(fn (\stdClass $t): array => self::row($t))->all());
    }

    public function close(string $ulid, User $user): void
    {
        DB::connection(Connections::control())->table('support_tickets')->where('ulid', $ulid)->where('tenant_id', $this->tenants->id())->where('user_id', $user->id)
            ->update(['status' => 'closed', 'updated_at' => now()]);
    }

    /**
     * HQ's queue: open ones first, then recent answers.
     *
     * @return list<array<string, mixed>>
     */
    public static function queue(string $status = 'open'): array
    {
        $rows = DB::connection(Connections::control())->table('support_tickets')->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderBy($status === 'open' ? 'id' : 'updated_at', $status === 'open' ? 'asc' : 'desc')->limit(200)->get();
        $names = Tenant::query()->whereIn('id', $rows->pluck('tenant_id')->unique())->pluck('name', 'id');

        return array_values($rows->map(fn (\stdClass $t): array => self::row($t) + ['brokerage' => (string) ($names[$t->tenant_id] ?? '—'), 'name' => (string) $t->user_name,
            'email' => (string) $t->user_email, 'page' => $t->page])->all());
    }

    public static function reply(string $ulid, string $reply, User $by): void
    {
        $db = DB::connection(Connections::control())->table('support_tickets');
        $t = $db->where('ulid', $ulid)->first();
        if ($t === null) {
            abort(404);
        }
        if (mb_strlen(trim($reply)) < 2) {
            throw ValidationException::withMessages(['reply' => 'Write the answer.']);
        }
        DB::connection(Connections::control())->table('support_tickets')->where('id', $t->id)->update(['reply' => Crypt::encryptString(mb_substr(trim($reply), 0, 5000)),
            'status' => 'answered', 'replied_by' => $by->id, 'replied_at' => CarbonImmutable::now(), 'updated_at' => now()]);
        Notification::route('mail', (string) $t->user_email)->notify(new SupportReplyMail((string) $t->subject, trim($reply)));
        app(AuditLogger::class)->record('hq.support.replied', metadata: ['ticket' => $ulid, 'tenant' => (int) $t->tenant_id], severity: 'notice');
    }

    /** @return array{ulid: string, topic: string, subject: string, body: string, status: string, reply: string|null, created_at: string, replied_at: string|null, file: string|null} */
    private static function row(\stdClass $t): array
    {
        return ['ulid' => (string) $t->ulid, 'topic' => self::TOPICS[$t->topic] ?? (string) $t->topic, 'subject' => (string) $t->subject,
            'body' => Crypt::decryptString((string) $t->body), 'status' => (string) $t->status, 'reply' => $t->reply !== null ? Crypt::decryptString((string) $t->reply) : null,
            'created_at' => (string) $t->created_at, 'replied_at' => $t->replied_at !== null ? (string) $t->replied_at : null,
            'file' => isset($t->file_path) ? (string) ($t->file_name ?? 'file') : null];
    }
}
