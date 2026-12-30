<?php

declare(strict_types=1);

namespace Modules\Crm\Leads;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Actions\Timeline;
use Modules\Crm\Consent;
use Modules\Crm\Enums\Lifecycle;
use Modules\Crm\Enums\Origin;
use Modules\Crm\Enums\Source;
use Modules\Crm\Inbox\Inbox;
use Modules\Crm\Models\AiThread;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Lead;
use Modules\Crm\Models\LeadSource;
use Modules\Crm\Webhooks\CrmEvents;

/**
 * Every lead comes in here, whatever the source (specs/grow/04): it is matched to an existing contact by email
 * or phone (or a company contact is created), attributed to a channel, recorded with any written consent, and
 * routed. Callers never learn whether the contact already existed.
 */
final class LeadIntake
{
    /** QA 19 Dec (B088): whether a phone-matched contact is plainly the person who just wrote in. */
    private static function samePerson(Contact $c, string $first, string $last, ?string $email): bool
    {
        if ($email !== null && $c->primary_email !== null && mb_strtolower((string) $c->primary_email) !== mb_strtolower($email)) {
            return false;
        }
        $norm = fn (string $v): string => (string) preg_replace('/[^a-z]/', '', mb_strtolower($v));
        $given = $norm($first.$last);
        if ($given === '') {
            return true;
        }
        $known = $norm((string) $c->first_name.(string) $c->last_name);

        return $known === '' || $known === $given || ($norm($first) !== '' && $norm($first) === $norm((string) $c->first_name));
    }

    public function __construct(private readonly Timeline $timeline, private readonly Consent $consent, private readonly LeadRouting $routing) {}

    /**
     * @param  array<string, mixed>  $in
     */
    public function receive(LeadSource $source, array $in, ?Request $request = null, ?User $assignTo = null): Lead
    {
        $email = mb_strtolower(trim((string) ($in['email'] ?? '')));
        $email = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_substr($email, 0, 254) : null;
        $phone = trim((string) ($in['phone'] ?? '')) !== '' ? ManageContacts::e164((string) $in['phone']) : null;
        $first = mb_substr(trim(strip_tags((string) ($in['first_name'] ?? ''))), 0, 80);
        $last = mb_substr(trim(strip_tags((string) ($in['last_name'] ?? ''))), 0, 80);
        if ($first === '' && $last === '' && trim((string) ($in['name'] ?? '')) !== '') {
            // QA 16 Dec (Lakshmi B035): "The Reeds (QA test)" is a family, not someone called "The": no first name, so
            // emails say "Hi there"; notes in brackets are not part of the name.
            $parts = preg_split('/\s+/', trim((string) preg_replace('/\([^)]*\)/', '', strip_tags((string) $in['name'])))) ?: [];
            if (count($parts) > 1 && in_array(mb_strtolower((string) $parts[0]), ['the', 'mr', 'mr.', 'mrs', 'mrs.', 'ms', 'ms.', 'dr', 'dr.'], true)) {
                array_shift($parts);
                $parts = ['', ...$parts]; // "Mrs Lee" and "The Reeds": a last name only
            }
            $first = mb_substr((string) array_shift($parts), 0, 80);
            $last = mb_substr(implode(' ', $parts), 0, 80);
        }

        $errors = [];
        if ($first === '' && $last === '') {
            $errors['first_name'] = 'Enter a name.';
        }
        // QA 28 Dec (N014, N027, N028): what the visitor typed must be right, or they are told and can fix it. A wrong
        // phone was dropped quietly before, so the agent got a lead with no phone and the visitor never knew.
        // Only forms a person fills in (check_typed); leads from Zapier, Facebook or email keep what is usable.
        $strict = (bool) ($in['check_typed'] ?? false);
        $typedEmail = $strict ? trim((string) ($in['email'] ?? '')) : '';
        $typedPhone = $strict ? trim((string) ($in['phone'] ?? '')) : '';
        if ($typedEmail !== '' && $email === null) {
            $errors['email'] = 'Check the email address, for example name@example.com.';
        }
        if ($typedPhone !== '' && $phone === null) {
            $errors['phone'] = 'Type a 10-digit US phone number, for example (713) 555-0142.';
        }
        if ($email === null && $phone === null && ! isset($errors['email']) && ! isset($errors['phone'])) {
            $errors['email'] = 'Enter an email address or a US phone number.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $externalId = isset($in['external_id']) && trim((string) $in['external_id']) !== '' ? mb_substr(trim((string) $in['external_id']), 0, 100) : null;
        if ($externalId !== null && ($existing = Lead::query()->where('source_id', $source->id)->where('external_id', $externalId)->first()) !== null) {
            return $existing; // a retry (Zapier, webhooks): never a second lead
        }

        $sourceValue = (Source::tryFrom((string) ($in['source'] ?? '')) ?? $source->source)->value;
        $landing = isset($in['landing_url']) ? mb_substr(trim((string) $in['landing_url']), 0, 500) : null;
        $referrer = trim((string) ($in['referrer'] ?? ''));
        $utm = Attribution::utm($in, $landing);
        $intent = in_array($in['intent'] ?? null, ['buy', 'sell', 'rent'], true) ? (string) $in['intent'] : null;
        $zip = preg_match('/^\d{5}/', trim((string) ($in['zip'] ?? '')), $z) === 1 ? $z[0] : null;
        $price = static fn ($v): ?int => is_numeric(str_replace([',', '$'], '', (string) $v)) && (int) str_replace([',', '$'], '', (string) $v) > 0 ? min(4_000_000_000, (int) str_replace([',', '$'], '', (string) $v)) : null;
        $message = mb_substr(trim(strip_tags((string) ($in['message'] ?? ''))), 0, 4000);
        $property = mb_substr(trim(strip_tags((string) ($in['property'] ?? ''))), 0, 200);

        $run = fn (): Lead => DB::connection((new Lead)->getConnectionName())->transaction(function () use ($source, $email, $phone, $first, $last, $externalId, $sourceValue, $landing, $referrer, $utm, $intent, $zip, $price, $in, $message, $property, $request): Lead {
            // QA 19 Dec (Lakshmi B088): the email decides first. A phone match alone only joins the enquiry to that
            // contact when it is plainly the same person; a partner or family member sharing a phone (another name or
            // another email) gets their own contact, so their name and email are never lost.
            $byEmail = $email !== null ? Contact::query()->where('primary_email', $email)->orderBy('id')->first() : null;
            $byPhone = $byEmail === null && $phone !== null ? Contact::query()->where('primary_phone', $phone)->orderBy('id')->first() : null;
            $sharesPhoneWith = null;
            if ($byPhone !== null && ! self::samePerson($byPhone, $first, $last, $email)) {
                $sharesPhoneWith = $byPhone;
                $byPhone = null;
            }
            $contact = $byEmail ?? $byPhone;
            if ($byPhone !== null && $email !== null && $byPhone->primary_email === null) {
                $byPhone->update(['emails' => [...(array) $byPhone->emails, ['address' => $email, 'label' => 'personal', 'primary' => true]]]);
            }
            $isNew = $contact === null;
            if ($contact === null) {
                $contact = Contact::query()->create([
                    'type' => 'person', 'first_name' => $first, 'last_name' => $last,
                    'emails' => $email !== null ? [['address' => $email, 'label' => 'personal', 'primary' => true]] : [],
                    'phones' => $phone !== null ? [['e164' => $phone, 'label' => 'mobile', 'primary' => true, 'can_text' => true]] : [],
                    'origin' => Origin::Company, 'source' => Source::from($sourceValue), 'source_detail' => mb_substr($source->name, 0, 150),
                    'lifecycle' => Lifecycle::Lead, 'owner_user_id' => null,
                ]);
            }

            try {
                $lead = Lead::query()->create([
                    'contact_id' => $contact->id, 'source_id' => $source->id, 'external_id' => $externalId, 'source' => $sourceValue,
                    'channel' => Attribution::channel($referrer, $utm, $sourceValue), 'referrer_host' => Attribution::host($referrer) !== '' ? mb_substr(Attribution::host($referrer), 0, 120) : null,
                    'utm' => $utm !== [] ? $utm : null, 'landing_url' => $landing !== '' ? $landing : null, 'intent' => $intent, 'zip' => $zip,
                    'price_min' => $price($in['price_min'] ?? $in['price'] ?? null), 'price_max' => $price($in['price_max'] ?? $in['price'] ?? null),
                    'property' => $property !== '' ? $property : null, 'message' => $message !== '' ? $message : null, 'status' => 'new', 'new_contact' => $isNew,
                ]);
            } catch (QueryException $e) {
                // Two copies of the same retry at once.
                if ($externalId !== null && ($dupe = Lead::query()->where('source_id', $source->id)->where('external_id', $externalId)->first()) !== null) {
                    return $dupe;
                }
                throw $e;
            }

            $what = ucfirst(str_replace('_', ' ', $sourceValue)).' lead'.($intent !== null ? " ({$intent})" : '').($property !== '' ? ": {$property}" : '')
                .(($from = PageOrigin::label(isset($in['form_page']) ? (string) $in['form_page'] : $landing)) !== null ? ", from {$from}" : ''); // Dec 2026: which page they came from
            $this->timeline->system($contact, $isNew ? "New {$what}".($message !== '' ? " — \"{$message}\"" : '') : "New inquiry from this contact. {$what}".($message !== '' ? " — \"{$message}\"" : ''));
            if ($sharesPhoneWith !== null && $isNew) {
                $this->timeline->system($contact, 'Gave the same phone number as '.trim((string) $sharesPhoneWith->name).'. Saved as a separate person so neither name nor email is lost; merge them if they are the same person.');
            }

            $wording = trim((string) ($in['consent_text'] ?? ''));
            if ($phone !== null && ! empty($in['sms_consent']) && $wording !== '' && $contact->refresh()->primary_phone === $phone) {
                $chat = is_array($in['ai_handoff'] ?? null) && ($in['ai_handoff']['origin'] ?? null) === 'website_chat';
                $how = $chat ? 'chat' : (in_array($source->kind, ['form', 'website'], true) || $source->source->value === 'website' ? 'web_form' : 'connected_app');
                // Proof that travels with the contact (specs/grow/11): where they agreed, to what wording, from which page.
                $this->consent->optInSms($contact, 'web_form', mb_substr($wording, 0, 500), null, $request, ['source' => $how, 'ref' => $landing ?: $source->name,
                    'evidence' => ['form' => $source->name, 'page' => $landing, 'checked' => true, 'phone' => $phone]]);
            }

            $source->forceFill(['last_lead_at' => CarbonImmutable::now()])->save();

            return $lead;
        }, 3);

        /** @var Lead $lead */
        $lead = app(AuditLogger::class)->asAutomation('lead_intake', null, 'Receive leads from '.$source->name, $run);
        if ($lead->status === 'new' && $lead->wasRecentlyCreated) {
            // A sign code's lead goes to that listing's agent, unless the person already has an agent.
            // QA (Lakshmi B039): someone who writes to an agent goes to that agent, unless another agent already has them
            // (a contact the brokerage itself holds, as a house lead, moves to the agent they chose).
            $current = $lead->contact?->owner_user_id !== null ? User::query()->find($lead->contact->owner_user_id) : null;
            if ($assignTo !== null && ($current === null || ($current->id !== $assignTo->id && ! $current->isKind(UserKind::Agent)))) {
                // QA 17 Dec (Lakshmi B068, Dinakar FB-23): says how they came to this agent (their card, page, sign or chat).
                $this->routing->assign($lead, $assignTo, 'came through '.($source->name === 'Website' ? 'their page' : lcfirst($source->name)));
            } else {
                $this->routing->route($lead);
            }
            app(LeadCopies::class)->send($lead); // FX6: pond leads to the broker; copies for owners and staff who asked
            app(AiResponder::class)->leadReceived($lead->refresh(), self::handoff($in['ai_handoff'] ?? null));
            self::websiteFollowUp($lead->refresh(), $message, $source->heading ?: $source->name);
            app(LeadScoring::class)->score($lead->refresh());
            CrmEvents::lead($lead);
        }

        return $lead->refresh();
    }

    /**
     * QA (Lakshmi B038, B043): a website enquiry starts the person's inbox conversation and, unless the AI first
     * responder is already writing to them, gets a short "we got your message" email.
     */
    private static function websiteFollowUp(Lead $lead, string $message, string $form): void
    {
        $contact = $lead->contact;
        if ($lead->source !== 'website' || $contact === null) {
            return;
        }
        try {
            $inbox = app(Inbox::class);
            if ($message !== '') {
                $inbox->fromWebsite($contact, $message, 'Website: '.$form);
            }
            if (! AiThread::query()->where('lead_id', $lead->id)->exists()) {
                $agent = $lead->assigned_user_id !== null ? User::query()->find($lead->assigned_user_id) : null;
                $inbox->thankWebsiteVisitor($contact, app(TenantContext::class)->current()->name, $agent instanceof User && $agent->isKind(UserKind::Agent) ? $agent->first_name : null);
            }
        } catch (\Throwable $e) {
            report($e); // never lose the lead over a thank-you note
        }
    }

    /**
     * What the website assistant tells the AI first responder about a lead (specs/websites/14).
     *
     * @return array{skip: bool, origin: string, assistant: string}
     */
    private static function handoff(mixed $h): array
    {
        $h = is_array($h) ? $h : [];

        return ['skip' => (bool) ($h['skip'] ?? false), 'origin' => is_string($h['origin'] ?? null) ? $h['origin'] : '',
            'assistant' => is_string($h['assistant'] ?? null) ? $h['assistant'] : ''];
    }
}
