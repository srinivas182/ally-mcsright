<?php

declare(strict_types=1);

namespace Modules\Crm\Connect;

use Illuminate\Support\Facades\Cache;
use Modules\Core\Connect\ConnectionData;
use Modules\Core\Connect\ConnectorKit;
use Modules\Crm\Enums\Origin;
use Modules\Crm\Models\Contact;

/**
 * Owner's request (Dec 2026): GoHighLevel both ways. For people who came from GoHighLevel, what happens here goes back:
 * notes logged here, the contact's stage here, and their deal's status, as "RightAlly: …" tags (each GoHighLevel
 * account has its own pipelines, so tags are what every workflow can use). Only connections that allow it (the token
 * has "Edit Contacts"), only the people each connection covers, and nothing that GoHighLevel just told us about.
 */
final class GoHighLevelOutbox
{
    public static function noteLogged(int $contactId, int $activityId): void
    {
        self::send($contactId, 'note', $activityId);
    }

    public static function stageChanged(int $contactId): void
    {
        self::send($contactId, 'stage', $contactId);
    }

    public static function dealChanged(int $contactId, int $dealId): void
    {
        self::send($contactId, 'deal', $dealId);
    }

    private static function send(int $contactId, string $entity, int $localId): void
    {
        if (GoHighLevel::$quiet) {
            return;
        }
        try {
            $contact = Contact::query()->find($contactId);
            if ($contact === null) {
                return;
            }
            // The stage goes only when it changed since the last one sent (any other edit to the contact is not news).
            if ($entity === 'stage') {
                $key = 'ghl-stage:'.$contact->tenant_id.':'.$contact->id;
                if (Cache::get($key) === $contact->lifecycle->value) {
                    return;
                }
                Cache::put($key, $contact->lifecycle->value, now()->addDays(90));
            }
            $kit = app(ConnectorKit::class);
            foreach ($kit->connections('gohighlevel') as $c) {
                if (($c->settings['write_back'] ?? true) !== false && self::covers($c, $contact) && $kit->externalId($c, 'contact', $contact->id) !== null) {
                    PushToGoHighLevel::dispatch($c->id, $entity, $localId);
                }
            }
        } catch (\Throwable $e) {
            report($e); // never break the save that caused it
        }
    }

    private static function covers(ConnectionData $c, Contact $contact): bool
    {
        return $c->ownerUserId === null
            ? $contact->origin === Origin::Company
            : $contact->origin === Origin::Personal && $contact->owner_user_id === $c->ownerUserId;
    }
}
