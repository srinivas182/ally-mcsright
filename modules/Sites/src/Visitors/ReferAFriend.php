<?php

declare(strict_types=1);

namespace Modules\Sites\Visitors;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Actions\ManageContacts;
use Modules\Crm\Connect\Importer;
use Modules\Crm\ContactVisibility;
use Modules\Crm\Models\Contact;
use Modules\Crm\Models\Lead;
use Modules\Crm\Referrals;
use Modules\Sites\Models\Site;

/**
 * "Refer a friend" on an agent's page (owner's request, Dec 2026). A past client sends a friend's details: the friend
 * arrives in the agent's CRM as a new lead, "Referred by …"; the person who referred is found among the agent's
 * contacts (or added) and the referral is recorded, so the thank-you task is made now and the "send a thank-you gift"
 * task when the friend's deal closes (Referrals).
 *
 * The friend gave no consent to texts (TCPA): they are never opted in from this form. The referrer must confirm the
 * friend agreed to be contacted.
 */
final class ReferAFriend
{
    public function __construct(private readonly SiteLeads $leads, private readonly ManageContacts $contacts, private readonly Referrals $referrals,
        private readonly ContactVisibility $visibility) {}

    /**
     * @param  array{you_name: string, you_email: string, you_phone: string, friend_name: string, friend_email: string, friend_phone: string, note: string}  $in
     */
    public function send(Site $brokerage, User $agent, array $in, Request $request): Lead
    {
        $errors = [];
        if (trim($in['you_name']) === '' || (trim($in['you_email']) === '' && trim($in['you_phone']) === '')) {
            $errors['you_name'] = 'Enter your name and an email or phone number.';
        }
        if (trim($in['friend_name']) === '' || (trim($in['friend_email']) === '' && trim($in['friend_phone']) === '')) {
            $errors['friend_name'] = "Enter your friend's name and an email or phone number.";
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $note = trim($in['note']) !== '' ? "\n".mb_substr(trim($in['note']), 0, 1500) : '';
        $by = trim($in['you_name']).' ('.collect([trim($in['you_email']), trim($in['you_phone'])])->filter()->implode(', ').')';
        $lead = $this->leads->capture($brokerage, SiteLeads::source('Refer a friend', 'Refer a friend'), [
            'name' => trim($in['friend_name']), 'email' => trim($in['friend_email']), 'phone' => trim($in['friend_phone']),
            'message' => mb_substr('Referred by '.$by.' on '.$agent->first_name."'s page. Your friend's referral: say who sent you when you get in touch.".$note, 0, 4000),
            'sms_consent' => false, 'consent_text' => '',
        ], $request, 'lead', null, [], $agent);

        $friend = $lead->contact_id !== null ? Contact::query()->find($lead->contact_id) : null;
        $referrer = $this->referrer($agent, $in);
        if ($friend instanceof Contact && $referrer instanceof Contact && ! $friend->is($referrer)) {
            rescue(fn () => $this->referrals->record($friend, $referrer, $agent), null, false);
        }

        return $lead;
    }

    /**
     * The person who referred: one of the agent's contacts, or added to them. Never someone the agent can't see.
     *
     * @param  array{you_name: string, you_email: string, you_phone: string}  $in
     */
    private function referrer(User $agent, array $in): ?Contact
    {
        $found = Importer::existing($in['you_email'], $in['you_phone']);
        if ($found instanceof Contact) {
            return $this->visibility->canSee($agent, $found) ? $found : null;
        }
        $parts = preg_split('/\s+/', trim($in['you_name']), 2) ?: [''];

        return rescue(fn (): Contact => $this->contacts->create(['first_name' => mb_substr($parts[0], 0, 80), 'last_name' => mb_substr($parts[1] ?? '', 0, 80),
            'email' => trim($in['you_email']), 'phone' => trim($in['you_phone']), 'source' => 'Referred a friend'], $agent), null, false);
    }
}
