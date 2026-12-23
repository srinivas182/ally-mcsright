<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Modules\Core\Security\BotProtection;
use Modules\Core\Tenancy\TenantContext;
use Modules\Sites\Models\Site;
use Modules\Sites\Rendering\Chrome;
use Modules\Sites\Rendering\Seo;
use Modules\Sites\Support\FormNotice;
use Modules\Sites\Visitors\ReferAFriend;

/** "Refer a friend to {agent}" (owner's request, Dec 2026): the page inside the agent's website, and the form. */
final class ReferAFriendController
{
    public function __construct(private readonly TenantContext $tenants) {}

    public function show(Request $request, Site $agent): Response
    {
        $site = Site::query()->where('kind', 'brokerage')->firstOrFail();
        $owner = User::query()->findOrFail($agent->user_id);
        $path = '/agents/'.$agent->slug.'/refer-a-friend';

        return response()->view('sites::agents.refer', [
            'site' => $site, 'current' => $path, 'first' => $owner->first_name !== '' ? $owner->first_name : $owner->name, 'agentName' => $owner->name,
            'seo' => Seo::build($site, $request->getSchemeAndHttpHost(), $path, 'Refer a friend to '.$owner->name.' | '.$site->displayName(),
                'Know someone buying or selling a home? Introduce them to '.$owner->name.' of '.$site->displayName().'.', null, false, [['Agents', '/agents'], [$owner->name, '/agents/'.$agent->slug]]),
            'chrome' => Chrome::for($site, $this->tenants->id()),
            ...SiteController::form($request),
        ])->header('Cache-Control', $request->query('sent') === null && $request->query('error') === null ? 'public, max-age=60, s-maxage=300' : 'no-store');
    }

    public function send(Request $request, ReferAFriend $refer): RedirectResponse
    {
        $brokerage = Site::query()->where('kind', 'brokerage')->where('status', 'live')->first();
        $agentSite = is_string($request->input('agent')) && preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', (string) $request->input('agent')) === 1
            ? Site::query()->where('ulid', $request->input('agent'))->where('kind', 'agent')->where('status', 'live')->first() : null;
        $back = $request->getSchemeAndHttpHost().($agentSite !== null ? '/agents/'.$agentSite->slug.'/refer-a-friend' : '/agents');
        $owner = $agentSite !== null ? User::query()->find($agentSite->user_id) : null;
        if ($brokerage === null || ! $owner instanceof User || ! $owner->isActive() || trim((string) $request->input('website', '')) !== '') {
            return redirect($back.'?sent=1', 303); // honeypot, bot check, or no such agent
        }
        try {
            $shown = (int) Crypt::decryptString((string) $request->input('t', ''));
        } catch (\Throwable) {
            $shown = PHP_INT_MAX;
        }
        if (time() - $shown < 3 || ! RateLimiter::attempt('site-refer:'.$request->ip(), 10, fn (): bool => true)) {
            return redirect($back.'?sent=1', 303);
        }
        // QA (Dinakar BUG-008): a person who did not finish the bot check is told so, never quietly thanked.
        if (! app(BotProtection::class)->passes($request, $this->tenants->id())) {
            BotProtection::dropped('refer a friend', 'bot check', $this->tenants->idOrNull());

            return FormNotice::back($back, BotProtection::RETRY, 'refer', $request->all());
        }
        if (! $request->boolean('friend_ok')) {
            return FormNotice::back($back, 'Please confirm your friend is happy to be contacted.', 'refer', $request->all());
        }
        $s = fn (string $k, int $max): string => mb_substr(trim(strip_tags((string) $request->input($k, ''))), 0, $max);
        try {
            $refer->send($brokerage, $owner, ['you_name' => $s('you_name', 120), 'you_email' => $s('you_email', 190), 'you_phone' => $s('you_phone', 30),
                'friend_name' => $s('friend_name', 120), 'friend_email' => $s('friend_email', 190), 'friend_phone' => $s('friend_phone', 30), 'note' => $s('note', 1500)], $request);
        } catch (ValidationException $e) {
            return FormNotice::back($back, (string) (collect($e->errors())->flatten()->first() ?? 'Please check the form.'), 'refer', $request->all());
        }

        return redirect($back.'?sent=1#refer', 303);
    }
}
