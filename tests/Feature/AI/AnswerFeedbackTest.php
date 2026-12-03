<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;

/* AI-2: thumbs up or down on any AI answer; one vote per person per answer; HQ sees counts per feature. */

it('records a thumbs up or down from the back office, once per answer, for known AI features only', function (): void {
    $this->onTenantHost('acme');
    $ann = User::factory()->create();

    $this->actingAs($ann)->postJson('/ai/feedback', ['feature' => 'ai.assistant', 'ref' => 'T1', 'helpful' => true])->assertOk();
    $this->actingAs($ann)->postJson('/ai/feedback', ['feature' => 'ai.assistant', 'ref' => 'T1', 'helpful' => false, 'reason' => 'Wrong date'])->assertOk();
    $this->actingAs($ann)->postJson('/ai/feedback', ['feature' => 'not.a.feature', 'helpful' => true])->assertUnprocessable();
    auth()->forgetGuards();
    $this->app['auth']->guard('web')->logout();
    $this->postJson('/ai/feedback', ['feature' => 'ai.assistant', 'helpful' => true])->assertUnauthorized();

    $row = DB::table('ai_answer_feedback')->sole();
    expect((bool) $row->helpful)->toBeFalse()->and($row->reason)->toBe('Wrong date')->and((int) $row->user_id)->toBe($ann->id);
});

it('shows HQ what people said per AI feature, across brokerages', function (): void {
    config(['core.hq_host' => 'app.rightally.io']);
    $this->artisan('tenants:bootstrap-hq');
    $hq = Tenant::query()->where('type', 'hq')->sole();
    $staff = app(TenantContext::class)->runAs($hq, fn () => User::factory()->hqStaff()->create());
    foreach (Tenant::factory()->count(2)->create() as $i => $tenant) {
        DB::table('ai_answer_feedback')->insert(['tenant_id' => $tenant->id, 'feature_key' => 'sites.ailly', 'ref' => 'c:'.$i, 'helpful' => $i === 0, 'created_at' => now()]);
    }

    $this->actingAs($staff)->get('http://app.rightally.io/hq/ai/quality')->assertInertia(fn (Assert $p) => $p
        ->where('feedback.0', ['feature' => 'sites.ailly', 'up' => 1, 'down' => 1]));
});
