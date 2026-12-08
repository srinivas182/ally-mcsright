<?php

declare(strict_types=1);

namespace Modules\Team\Http;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Team\Ideas\Ideas;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Owner's request (Dec 2026): "Suggest an idea" for brokers, staff and agents; HQ › Ideas to group, plan and release them. */
final class IdeasController
{
    private static function person(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && ! $user->isKind(UserKind::HqStaff), 403);

        return $user;
    }

    public function index(Request $request, Ideas $ideas): Response
    {
        $user = self::person($request);

        return Inertia::render('ideas', ['mine' => $ideas->mine($user), 'roadmap' => $ideas->roadmap($user), 'statuses' => Ideas::STATUSES, 'credits' => Ideas::settings()]);
    }

    public function store(Request $request, Ideas $ideas): RedirectResponse
    {
        $d = $request->validate(['body' => ['required', 'string', 'min:10', 'max:4000'], 'page' => ['nullable', 'string', 'max:200'], 'may_name' => ['boolean']],
            ['body.*' => 'Tell us a little more: what would you like RightAlly to do?']);
        $ideas->submit(self::person($request), (string) $d['body'], isset($d['page']) ? (string) $d['page'] : null, (bool) ($d['may_name'] ?? false));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Thank you. We read every idea, and we will tell you when it moves.']);

        return back();
    }

    public function vote(Request $request, string $idea, Ideas $ideas): RedirectResponse
    {
        $ideas->vote(self::person($request), $idea);

        return back();
    }

    public function hq(Request $request): Response
    {
        $status = (string) $request->query('status', '');

        return Inertia::render('hq/ideas', ['ideas' => Ideas::hqList(isset(Ideas::STATUSES[$status]) ? $status : ''), 'statuses' => Ideas::STATUSES,
            'status' => isset(Ideas::STATUSES[$status]) ? $status : '', 'settings' => Ideas::settings()]);
    }

    public function hqUpdate(Request $request, string $idea): RedirectResponse
    {
        $d = $request->validate(['status' => ['required', Rule::in(array_keys(Ideas::STATUSES))], 'public_title' => ['nullable', 'string', 'max:160'], 'hq_note' => ['nullable', 'string', 'max:500']]);
        if (in_array($d['status'], ['planned', 'building'], true) && trim((string) ($d['public_title'] ?? '')) === '') {
            return back()->withErrors(['public_title' => 'Write the title everyone will see under "What we\'re building".']);
        }
        $by = $request->user();
        Ideas::update($idea, (string) $d['status'], $d['public_title'] ?? null, $d['hq_note'] ?? null, $by instanceof User ? $by : null);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. Everyone who asked for it has been told.']);

        return back();
    }

    public function hqGroup(Request $request, string $idea): RedirectResponse
    {
        $d = $request->validate(['into' => ['required', 'string', 'size:26']]);
        Ideas::group($idea, (string) $d['into']);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Grouped. Whoever asked will hear about it with the others.']);

        return back();
    }

    public function hqSettings(Request $request): RedirectResponse
    {
        $d = $request->validate(['first_credits' => ['required', 'integer', 'min:0', 'max:100000'], 'others_credits' => ['required', 'integer', 'min:0', 'max:100000']]);
        Ideas::saveSettings((int) $d['first_credits'], (int) $d['others_credits']);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved.']);

        return back();
    }

    /** HQ: every idea as a spreadsheet (one row per person who asked). */
    public function hqExport(): StreamedResponse
    {
        $cell = fn (?string $v): string => $v !== null && $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : (string) $v;

        return response()->streamDownload(function () use ($cell): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['Idea', 'Status', 'Asks', 'Brokerages', 'Votes', 'Public title', 'Who', 'What they said', 'Page', 'Can name them', 'When'], escape: '');
            foreach (Ideas::hqList() as $i) {
                foreach ($i['from'] as $f) {
                    fputcsv($out, [$cell($i['title']), Ideas::STATUSES[$i['status']] ?? $i['status'], $i['asks'], $i['brokerages'], $i['votes'], $cell((string) $i['public_title']),
                        $cell($f['who']), $cell($f['body']), $f['page'], $f['may_name'] ? 'Yes' : 'No', $f['at']], escape: '');
                }
            }
            fclose($out);
        }, 'ideas-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
