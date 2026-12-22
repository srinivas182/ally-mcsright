<?php

declare(strict_types=1);

namespace Modules\Marketing\Http;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Audit\AuditLogger;
use Modules\Core\Security\BotProtection;
use Modules\Core\Tenancy\Enums\TenantType;
use Modules\Core\Tenancy\Models\Tenant;
use Modules\Core\Tenancy\TenantContext;
use Modules\Crm\Enums\Source;
use Modules\Crm\Leads\LeadIntake;
use Modules\Crm\Models\LeadSource;
use Modules\Sites\Support\FormNotice;

/**
 * CT1: "Talk to us" on RightAlly's own website (blog posts and landing pages). Each answer becomes a lead in HQ's own
 * CRM, named after the page it came from, so HQ sees which posts and pages bring brokerages in.
 *
 * Same protections as the brokerage websites' forms: a hidden trap field, a time check (too fast for a person), a
 * per-address limit and the bot check when HQ has switched it on. Texting consent is opt-in: the box starts unticked.
 */
final class TalkController
{
    /** The texting consent shown under the form and kept with each lead (TCPA). */
    public const CONSENT = 'I agree to receive calls and text messages, including automated messages, from RightAlly about its software at this number. Consent is not a condition of purchase. Message and data rates may apply. Reply STOP to opt out.';

    public const AGENTS = ['1' => 'Just me', '2-10' => '2 to 10', '11-50' => '11 to 50', '51-200' => '51 to 200', '200+' => 'More than 200'];

    public function __invoke(Request $request, TenantContext $tenants, LeadIntake $intake): RedirectResponse
    {
        $path = '/'.ltrim((string) (parse_url((string) $request->input('return', '/'), PHP_URL_PATH) ?: '/'), '/');
        $back = $request->getSchemeAndHttpHost().$path;
        if (trim((string) $request->input('website', '')) !== '') {
            return redirect($back.'?sent=1#talk', 303); // trap field: say thanks, keep nothing
        }
        try {
            $shown = (int) Crypt::decryptString((string) $request->input('t', ''));
        } catch (\Throwable) {
            $shown = PHP_INT_MAX;
        }
        $hq = Tenant::query()->where('type', TenantType::Hq)->orderBy('id')->first();
        if (time() - $shown < 3 || ! RateLimiter::attempt('talk:'.$request->ip(), 10, fn (): bool => true)
            || ! app(BotProtection::class)->passes($request, $hq?->id)) {
            return redirect($back.'?sent=1#talk', 303);
        }
        if ($hq === null) {
            return FormNotice::back($back, 'Please email us instead; this form is not ready yet.', 'talk', $request->all(), 'talk_error');
        }
        $page = mb_substr(trim(strip_tags((string) $request->input('page', ''))), 0, 100);
        $brokerage = mb_substr(trim(strip_tags((string) $request->input('brokerage', ''))), 0, 120);
        $agents = array_key_exists((string) $request->input('agents'), self::AGENTS) ? self::AGENTS[(string) $request->input('agents')] : '';
        $about = array_filter([$brokerage !== '' ? 'Brokerage: '.$brokerage : null, $agents !== '' ? 'Agents: '.$agents : null]);
        $message = trim(($about !== [] ? implode('. ', $about).".\n" : '').mb_substr(trim((string) $request->input('message', '')), 0, 3000));
        try {
            $tenants->runAs($hq, function () use ($intake, $request, $page, $message, $back): void {
                $name = mb_substr(match (true) {
                    str_starts_with($page, 'Blog: ') => 'RightAlly blog: '.mb_substr($page, 6),
                    $page !== '' => 'RightAlly page: '.$page,
                    default => 'RightAlly website',
                }, 0, 120);
                $source = LeadSource::query()->firstOrCreate(['kind' => 'form', 'name' => $name],
                    ['source' => Source::Website, 'token' => Str::random(40), 'consent_wording' => self::CONSENT, 'heading' => 'Talk to us', 'active' => true]);
                $lead = $intake->receive($source, ['name' => (string) $request->input('name', ''), 'email' => (string) $request->input('email', ''),
                    'phone' => (string) $request->input('phone', ''), 'message' => $message, 'landing_url' => $back,
                    'sms_consent' => $request->boolean('sms_consent'), 'consent_text' => self::CONSENT], $request);
                app(AuditLogger::class)->record('marketing.talk.received', $lead, metadata: ['page' => $page], severity: 'info');
            });
        } catch (ValidationException $e) {
            return FormNotice::back($back, (string) (collect($e->errors())->flatten()->first() ?? 'Please check the form.'), 'talk', $request->all(), 'talk_error');
        }

        return redirect($back.'?sent=1#talk', 303);
    }
}
