<?php

declare(strict_types=1);

namespace Modules\Core\Brief;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Billing\Onboarding\Setup;
use Modules\Connect\Models\Connection;
use Modules\Core\Access\Fields;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Navigation\NavigationRegistry;
use Modules\Core\Simple\SimpleMode;
use Modules\Crm\Brief\MorningList;
use Modules\Crm\Models\Contact;
use Modules\Insights\DashboardNumbers;
use Modules\Insights\Numbers;
use Modules\Insights\WeekNumbers;
use Modules\Recruiting\MyNetwork;
use Modules\Roster\MlsIds;
use Modules\Sites\Agents\PageScore;

/**
 * The daily brief on the home pages (specs/core/09): Dashboard for owners and staff, Today for agents and their
 * assistants (an assistant sees the brief of the agent they work for).
 */
final class BriefController
{
    public function dashboard(Request $request, DailyBriefs $briefs): Response|RedirectResponse
    {
        $user = self::user($request);
        if ($user->isKind(UserKind::HqStaff) && $request->user()?->can('hq.tenants.manage')) {
            return redirect('/hq/today'); // HQ3: HQ staff land on what is waiting
        }
        if (SimpleMode::on($user)) {
            return redirect('/simple');
        }

        // MK2: owners see how far they are with "Get set up" until it is done.
        $setup = $user->isKind(UserKind::Owner) && class_exists(Setup::class) ? app(Setup::class)->for($user) : null;

        return Inertia::render('dashboard', ['firstName' => $user->first_name, 'brief' => $briefs->for($user), 'briefEmail' => self::emailOn($briefs, $user),
            // Dec 2026: each agent's last 7 days (owners and staff).
            'team' => DailyBriefs::manager($user) && class_exists(WeekNumbers::class) ? rescue(fn (): array => app(WeekNumbers::class)->team(), [], false) : [],
            'setup' => $setup !== null && $setup['done'] < $setup['total'] ? ['done' => $setup['done'], 'total' => $setup['total']] : null,
            // UX2 (owner's design, Dec 2026): what needs you today, and the numbers you chose.
            'needs' => app(NavigationRegistry::class)->waiting($user),
            'numbers' => class_exists(DashboardNumbers::class) ? rescue(fn (): array => app(DashboardNumbers::class)->for($user), [], true) : [],
            'numberChoices' => class_exists(DashboardNumbers::class) ? self::numberChoices($user) : null]);
    }

    /**
     * UX2: what "Add a number" offers this person: what to count, the periods, and (for owners and staff) the agents.
     *
     * @return array{measures: list<array{key: string, label: string}>, periods: array<string, string>, agents: list<array{ulid: string, name: string}>, canShare: bool}
     */
    private static function numberChoices(User $user): array
    {
        $manager = $user->isKind(UserKind::Owner) || $user->isKind(UserKind::Staff);
        $measures = [];
        foreach (DashboardNumbers::MEASURES as $key => [$label]) {
            if ($key === 'commission' && ! Fields::visible($user, 'commission')) {
                continue;
            }
            if ($key === 'agents_joined' && ! $manager) {
                continue;
            }
            $measures[] = ['key' => $key, 'label' => $label];
        }
        $people = Numbers::people($user);
        $agents = [];
        if ($people !== false) {
            foreach (User::query()->where('kind', UserKind::Agent)->where('status', 'active')->when(is_array($people), fn ($q) => $q->whereIn('id', (array) $people))
                ->orderBy('first_name')->limit(300)->get(['ulid', 'first_name', 'last_name']) as $u) {
                $agents[] = ['ulid' => (string) $u->ulid, 'name' => (string) $u->name];
            }
        }

        return ['measures' => $measures, 'periods' => DashboardNumbers::PERIODS, 'agents' => $agents, 'canShare' => $manager];
    }

    public function agent(Request $request, DailyBriefs $briefs): Response|RedirectResponse
    {
        $user = self::user($request);
        if (SimpleMode::on($user)) {
            return redirect('/simple');
        }
        $for = $user->assistedAgent ?? $user;

        return Inertia::render('agent/home', ['firstName' => $user->first_name, 'assisting' => $user->assistedAgent?->name, 'brief' => $briefs->for($for),
            // UX2 (sprint 5): the same top as the owner's dashboard, for the agent's own work.
            'needs' => app(NavigationRegistry::class)->waiting($user),
            'numbers' => class_exists(DashboardNumbers::class) ? rescue(fn (): array => app(DashboardNumbers::class)->for($for), [], true) : [],
            'numberChoices' => class_exists(DashboardNumbers::class) && $user->assistedAgent === null ? self::numberChoices($user) : null,
            'briefEmail' => self::emailOn($briefs, $user),
            // SX6: the morning text with today's list (the CRM's; the agent's own opt-in).
            'morningText' => class_exists(MorningList::class) && $user->assistedAgent === null ? app(MorningList::class)->textOn($user) : null,
            // CM4: the agent's own link for bringing in other agents (they become the sponsor).
            // AG1: on the brokerage's website when it is live (mcs-realty.rightally.site/join/mariachen).
            'joinLink' => class_exists(MyNetwork::class) && $user->isKind(UserKind::Agent) ? app(MyNetwork::class)->shareUrl($user, $request->getSchemeAndHttpHost()) : null,
            // ML1: the agent's MLS ID, found in the MLS for them to confirm, or typed once.
            'mlsId' => class_exists(MlsIds::class) && $user->assistedAgent === null && ($user->isKind(UserKind::Agent) || $user->isKind(UserKind::Owner))
                ? app(MlsIds::class)->forAgent($user) : null,
            // Dec 2026: step 1 for a new agent: bring their contacts in (link their CRM or upload a spreadsheet).
            'bringContacts' => $user->assistedAgent === null && self::noContactsYet($user),
            // Dec 2026: how the agent's page did this week, with ways to share it.
            'pageScore' => $user->assistedAgent === null && class_exists(PageScore::class)
                ? rescue(fn (): ?array => app(PageScore::class)->for($user), null, false) : null,
            // Dec 2026: the last 7 days in four numbers.
            'week' => class_exists(WeekNumbers::class) ? rescue(fn (): array => app(WeekNumbers::class)->for($for), null, false) : null]);
    }

    public function email(Request $request, DailyBriefs $briefs): RedirectResponse
    {
        $on = $request->boolean('on');
        $briefs->setEmail(self::user($request), $on);
        Inertia::flash('toast', ['type' => 'success', 'message' => $on ? 'You\'ll get your brief by email at 7am on weekdays.' : 'Morning email turned off.']);

        return back();
    }

    private static function emailOn(DailyBriefs $briefs, User $user): bool
    {
        try {
            return $briefs->emailOn($user);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Nobody in their CRM yet, and no app of theirs bringing people in. */
    private static function noContactsYet(User $user): bool
    {
        if (! class_exists(Contact::class) || ! class_exists(Connection::class)) {
            return false;
        }

        return rescue(fn (): bool => ! Contact::query()->where('owner_user_id', $user->id)->exists()
            && ! Connection::query()->where('owner_user_id', $user->id)->exists(), false, false);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
