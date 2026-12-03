<?php

declare(strict_types=1);

namespace Modules\Crm\Mcp;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Mcp\RightAllyTool;
use Modules\Crm\Inbox\Inbox;

/**
 * Sends one text or one email to one contact, exactly as the Inbox does: the same consent, quiet hours, Do Not Call
 * and Fair Housing checks, from the brokerage's number, kept in the conversation. One person at a time, never a list:
 * the preview shows the whole message and why it could not go, before anything is sent.
 */
#[Description('Send one text or one email to one contact, e.g. "text Bella that the showing moved to 3pm". Give the contact id from search_contacts, the channel (sms or email), the message, and a subject for email. Texts go only to people who agreed to texts, between 8am and 9pm their time. One contact only; never a group or list.')]
final class SendMessage extends RightAllyTool
{
    protected string $name = 'send_message';

    protected bool $writes = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'contact_id' => $schema->string()->description('The contact id from search_contacts')->required(),
            'channel' => $schema->string()->enum(['sms', 'email'])->required(),
            'message' => $schema->string()->description('The whole message, in the agent\'s own voice')->required(),
            'subject' => $schema->string()->description('Email subject'),
        ];
    }

    protected function allows(User $user): bool
    {
        return $user->kind !== UserKind::HqStaff;
    }

    /** @return array<string, mixed> */
    protected function preview(Request $request, User $user): array
    {
        $in = self::input($request);
        $c = McpContacts::visible($user, $in['contact_id']);
        $problems = app(Inbox::class)->check($c, $in['channel'], $in['message']);

        return ['action' => $in['channel'] === 'sms' ? 'Send a text' : 'Send an email', 'to' => trim($c->first_name.' '.$c->last_name),
            'subject' => $in['subject'] ?? null, 'message' => $in['message'], 'can_send' => $problems === [] ? 'Yes' : 'No: '.implode(' ', $problems)];
    }

    /** @return array<string, mixed> */
    protected function run(Request $request, User $user): array
    {
        $in = self::input($request);
        $c = McpContacts::visible($user, $in['contact_id']);
        $m = app(Inbox::class)->send($c, $in['channel'], $in['message'], $in['subject'] ?? null, $user, true);

        return ['sent' => ['to' => trim($c->first_name.' '.$c->last_name), 'channel' => $in['channel'], 'status' => $m->status, 'link' => url('/inbox')]];
    }

    /** @return array{contact_id: string, channel: string, message: string, subject?: string|null} */
    private static function input(Request $request): array
    {
        $in = $request->validate(['contact_id' => ['required', 'string'], 'channel' => ['required', 'in:sms,email'], 'message' => ['required', 'string', 'max:5000'],
            'subject' => ['nullable', 'string', 'max:200']]);
        $subject = trim((string) ($in['subject'] ?? ''));
        if ($in['channel'] === 'email' && $subject === '') {
            throw ValidationException::withMessages(['subject' => 'An email needs a subject.']);
        }

        return ['contact_id' => (string) $in['contact_id'], 'channel' => (string) $in['channel'], 'message' => (string) $in['message'], 'subject' => $subject !== '' ? $subject : null];
    }
}
