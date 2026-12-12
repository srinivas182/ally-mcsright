<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Core\Push\PushSender;
use Modules\Core\Support\Connections;
use Modules\Crm\Leads\LeadAlert;

/* Dec 2026: alerts on the agent's phone the moment a lead or a reply arrives, switched on from each device. */

beforeEach(function (): void {
    $this->onTenantHost('acme');
    $this->ann = User::factory()->create(['first_name' => 'Ann']);
    $this->sent = [];
    $sent = &$this->sent;
    app()->instance(PushSender::class, new class($sent) extends PushSender
    {
        public function __construct(private array &$log) {}

        public function send(string $endpoint, string $publicKey, string $authToken, array $message): bool
        {
            $this->log[] = [$endpoint, $message];

            return ! str_contains($endpoint, 'gone');
        }
    });
});

it('lets a device switch alerts on, sends new-lead alerts to it with the lead\'s page, and forgets devices that stopped taking them', function (): void {
    // No keys yet: nothing is offered and nothing is sent.
    $this->actingAs($this->ann)->get('/agent')->assertInertia(fn ($p) => $p->where('pushKey', null));

    config(['core.webpush.public' => 'BPUBLICKEY', 'core.webpush.private' => 'private']);
    $this->actingAs($this->ann)->get('/agent')->assertInertia(fn ($p) => $p->where('pushKey', 'BPUBLICKEY'));
    $this->actingAs($this->ann)->postJson('/push/subscribe', ['endpoint' => 'http://insecure.test/x', 'keys' => ['p256dh' => 'k', 'auth' => 'a']])->assertStatus(422);
    $this->actingAs($this->ann)->postJson('/push/subscribe', ['endpoint' => 'https://push.example/phone', 'keys' => ['p256dh' => 'k1', 'auth' => 'a1']])->assertOk()
        ->assertJson(['devices' => 1]);
    $this->actingAs($this->ann)->postJson('/push/subscribe', ['endpoint' => 'https://push.example/gone', 'keys' => ['p256dh' => 'k2', 'auth' => 'a2']])->assertOk()
        ->assertJson(['devices' => 2]);

    $this->ann->notify(new LeadAlert('New lead: Jane Doe', 'Jane wants to see 12 Oak St.', 'https://acme.rightally.app/contacts/abc', 'Call now'));
    expect(collect($this->sent)->pluck(0)->all())->toBe(['https://push.example/phone', 'https://push.example/gone'])
        ->and($this->sent[0][1])->toBe(['title' => 'New lead: Jane Doe', 'body' => 'Jane wants to see 12 Oak St.', 'url' => 'https://acme.rightally.app/contacts/abc']);
    // The device that no longer takes alerts is forgotten.
    expect(DB::connection(Connections::cell())->table('core_push_subscriptions')->pluck('endpoint')->all())->toBe(['https://push.example/phone']);

    // Switched off from the phone: nothing more is sent there.
    $this->actingAs($this->ann)->postJson('/push/unsubscribe', ['endpoint' => 'https://push.example/phone'])->assertOk();
    $this->sent = [];
    $this->ann->notify(new LeadAlert('New lead: Bob', 'Bob wrote.', 'https://acme.rightally.app/contacts/def'));
    expect($this->sent)->toBe([]);
});
