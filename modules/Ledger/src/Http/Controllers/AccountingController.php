<?php

declare(strict_types=1);

namespace Modules\Ledger\Http\Controllers;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Support\Phone;
use Modules\Core\Tenancy\TenantContext;
use Modules\Ledger\Accounting\BankFeeds\BankFeeds;
use Modules\Ledger\Accounting\BankReconciliation;
use Modules\Ledger\Accounting\Bills;
use Modules\Ledger\Accounting\Invoices;
use Modules\Sites\Models\Site;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Finance → Bills, Invoices and Bank reconciliation (AC1, specs/finance/20). */
final class AccountingController
{
    public function bills(Bills $bills): Response
    {
        Gate::authorize('finance.ledger.view');

        return Inertia::render('finance/bills', $bills->summary() + ['accounts' => $bills->expenseAccounts()]);
    }

    public function storeBill(Request $request, Bills $bills): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $data = $request->validate(['vendor' => ['required', 'string', 'max:160'], 'bill_number' => ['nullable', 'string', 'max:60'], 'bill_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:bill_date'], 'account_code' => ['required', 'string', 'max:25'], 'amount' => ['required', 'string', 'max:20'],
            'memo' => ['nullable', 'string', 'max:500'], 'file' => ['nullable', 'file', 'max:10240']],
            ['vendor.required' => 'Type who the bill is from.', 'due_date.after_or_equal' => 'The due date can\'t be before the bill date.']);
        $bills->create($data, $request->file('file'), self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Bill added to the books.']);

        return back();
    }

    public function payBill(Request $request, Bills $bills, string $bill): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $data = $request->validate(['paid_on' => ['required', 'date'], 'reference' => ['nullable', 'string', 'max:60']]);
        $bills->pay($bill, $data['paid_on'], $data['reference'] ?? null, self::user($request));

        return back();
    }

    public function voidBill(Request $request, Bills $bills, string $bill): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $bills->void($bill, (string) $request->validate(['reason' => ['required', 'string', 'max:150']])['reason'], self::user($request));

        return back();
    }

    public function billFile(Bills $bills, string $bill): StreamedResponse
    {
        Gate::authorize('finance.ledger.view');
        $path = $bills->file($bill) ?? abort(404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store']);
    }

    public function invoices(Invoices $invoices): Response
    {
        Gate::authorize('finance.ledger.view');

        return Inertia::render('finance/invoices', $invoices->summary() + ['accounts' => $invoices->incomeAccounts()]);
    }

    public function storeInvoice(Request $request, Invoices $invoices): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $data = $request->validate(['customer' => ['required', 'string', 'max:160'], 'customer_email' => ['nullable', 'email', 'max:150'], 'customer_address' => ['nullable', 'string', 'max:300'],
            'issue_date' => ['required', 'date'], 'due_date' => ['required', 'date', 'after_or_equal:issue_date'], 'account_code' => ['required', 'string', 'max:25'],
            'memo' => ['nullable', 'string', 'max:500'], 'lines' => ['required', 'array', 'min:1', 'max:30'], 'lines.*.description' => ['nullable', 'string', 'max:200'],
            'lines.*.amount' => ['nullable', 'string', 'max:20']],
            // QA 22 Dec (Lakshmi B156): the boxes' own names, in plain words.
            ['customer.required' => 'Type who the invoice is for in "Bill to".', 'customer_email.email' => 'Type a working email address, or leave it empty.',
                'due_date.after_or_equal' => 'The due date can\'t be before the invoice date.', 'issue_date.required' => 'Choose the invoice date.', 'due_date.required' => 'Choose the due date.']);
        foreach ((array) $data['lines'] as $i => $l) {
            if (str_starts_with(trim((string) ($l['amount'] ?? '')), '-')) {
                throw ValidationException::withMessages(['lines' => 'Line '.($i + 1).': an amount can\'t be below zero. To give money back, issue a credit instead.']);
            }
        }
        $data['lines'] = array_values(array_map(fn (array $l): array => ['description' => (string) ($l['description'] ?? ''), 'amount' => (string) ($l['amount'] ?? '0')], $data['lines']));
        $invoices->create($data, self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invoice issued.']);

        return back();
    }

    public function invoicePaid(Request $request, Invoices $invoices, string $invoice): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $data = $request->validate(['paid_on' => ['required', 'date'], 'reference' => ['nullable', 'string', 'max:60']]);
        $invoices->paid($invoice, $data['paid_on'], $data['reference'] ?? null, self::user($request));

        return back();
    }

    public function voidInvoice(Request $request, Invoices $invoices, string $invoice): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $invoices->void($invoice, (string) $request->validate(['reason' => ['required', 'string', 'max:150']], ['reason.required' => 'Say why you are voiding it.'])['reason'], self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Invoice voided. It stays on the list, marked Void.']); // B152

        return back();
    }

    /** The invoice as a PDF to email or print. */
    public function invoicePdf(Invoices $invoices, TenantContext $tenants, string $invoice): HttpResponse
    {
        Gate::authorize('finance.ledger.view');
        $inv = $invoices->find($invoice) ?? abort(404);

        // QA 22 Dec (Lakshmi B152): the brokerage's address, phone, email and logo, and how to reach them to pay. Bank
        // details are never printed: invoices get copied and forwarded, and wiring instructions are how fraud starts.
        $site = class_exists(Site::class) ? Site::query()->where('kind', 'brokerage')->first() : null;
        $info = (array) ($site->info ?? []);
        $from = ['street' => (string) ($info['street'] ?? ''), 'city' => trim(implode(', ', array_filter([(string) ($info['city'] ?? ''), trim(($info['state'] ?? '').' '.($info['zip'] ?? ''))]))),
            'phone' => Phone::format((string) ($info['phone'] ?? '')), 'email' => (string) ($info['email'] ?? ''),
            'logo' => is_string($site?->brand['logo_url'] ?? null) && str_starts_with((string) $site->brand['logo_url'], 'https://') ? (string) $site->brand['logo_url'] : null];
        $date = fn (?string $d): string => $d !== null && $d !== '' ? CarbonImmutable::parse($d)->format('M j, Y') : '';
        $inv = ['issue_date' => $date($inv['issue_date']), 'due_date' => $date($inv['due_date']), 'paid_on' => $date($inv['paid_on'] ?? null)] + $inv;

        return Pdf::loadView('ledger::invoice', ['inv' => $inv, 'brokerage' => $tenants->current()->name, 'from' => $from])->setPaper('letter')
            ->stream('invoice-'.$inv['number'].'.pdf');
    }

    public function bank(Request $request, BankReconciliation $bank): Response
    {
        Gate::authorize('finance.ledger.view');
        $month = is_string($request->query('month')) && preg_match('/^\d{4}-\d{2}$/', $request->query('month')) === 1 ? $request->query('month')
            : CarbonImmutable::today()->subMonthNoOverflow()->format('Y-m');

        return Inertia::render('finance/bank', ['summary' => $bank->summary($month, self::user($request)), 'accounts' => array_merge(app(Bills::class)->expenseAccounts(), app(Invoices::class)->incomeAccounts()),
            'feed' => app(BankFeeds::class)->status()]); // BK1
    }

    public function importBank(Request $request, BankReconciliation $bank): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $data = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'ending_balance' => ['required', 'string', 'max:20'], 'file' => ['required', 'file', 'max:5120']]);
        $ending = (int) round((float) str_replace([',', '$', ' '], '', $data['ending_balance']) * 100);
        $bank->import($data['month'], (string) file_get_contents($request->file('file')->getRealPath()), $ending, self::user($request));

        return redirect('/finance/bank?month='.$data['month']);
    }

    /** BK1: what the page needs to open the bank-feed provider's own sign-in. */
    public function feedStart(Request $request, BankFeeds $feeds): JsonResponse
    {
        Gate::authorize('finance.ledger.adjust');

        return response()->json($feeds->start(self::user($request)));
    }

    public function feedFinish(Request $request, BankFeeds $feeds): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $feeds->finish($request->validate(['public_token' => ['nullable', 'string', 'max:300'], 'access_token' => ['nullable', 'string', 'max:300'],
            'user_guid' => ['nullable', 'string', 'max:100']]), self::user($request));

        return back();
    }

    public function feedAccount(Request $request, BankFeeds $feeds): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $feeds->choose((string) $request->validate(['account' => ['required', 'string', 'max:120']])['account'], self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Connected. Transactions come in every morning.']);

        return back();
    }

    public function feedSync(Request $request, BankFeeds $feeds): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $n = $feeds->sync();
        Inertia::flash('toast', ['type' => 'success', 'message' => $n === 0 ? 'Up to date.' : "{$n} transactions brought in."]);

        return back();
    }

    public function feedDisconnect(Request $request, BankFeeds $feeds): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $feeds->disconnect(self::user($request));

        return back();
    }

    /** BK1: fill a month's reconciliation from the feed instead of a downloaded statement. */
    public function importFromFeed(Request $request, BankReconciliation $bank): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $data = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/'], 'ending_balance' => ['nullable', 'string', 'max:20']]);
        $ending = isset($data['ending_balance']) && trim($data['ending_balance']) !== '' ? (int) round((float) str_replace([',', '$', ' '], '', $data['ending_balance']) * 100) : null;
        $bank->importFromFeed($data['month'], $ending, self::user($request));

        return redirect('/finance/bank?month='.$data['month']);
    }

    public function addToBooks(Request $request, BankReconciliation $bank, int $line): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $bank->addToBooks($line, (string) $request->validate(['account_code' => ['required', 'string', 'max:25']])['account_code'], self::user($request));

        return back();
    }

    public function matchBank(Request $request, BankReconciliation $bank, int $line): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $bank->match($line, (int) $request->validate(['ledger_line_id' => ['required', 'integer']])['ledger_line_id'], self::user($request));

        return back();
    }

    public function approveBank(Request $request, BankReconciliation $bank): RedirectResponse
    {
        Gate::authorize('finance.ledger.adjust');
        $bank->approve((string) $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/']])['month'], self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Reconciliation approved and locked.']);

        return back();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
