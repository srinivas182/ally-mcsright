<?php

declare(strict_types=1);

namespace Modules\Sites\Http\Controllers;

use App\Models\User;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Core\Support\Phone;
use Modules\Core\Tenancy\Models\TenantDomain;
use Modules\Core\Tenancy\TenantContext;
use Modules\Listings\Idx\Subscriptions;
use Modules\Sites\Agents\AgentPages;
use Modules\Sites\AgentSites;
use Modules\Sites\Ailly\AillySettings;
use Modules\Sites\Content\MediaLibrary;
use Modules\Sites\Content\SocialLinks;
use Modules\Sites\Models\Site;
use Modules\Sites\Models\SitePage;
use Modules\Sites\Sections;
use Modules\Sites\SiteSetup;
use Modules\Sites\Support\DesignCards;

/** Settings → My website: an agent's own website, within the brokerage's brand kit (specs/websites/09). */
final class MyWebsiteController
{
    public function __construct(private readonly AgentSites $agents, private readonly SiteSetup $sites) {}

    /**
     * IDX8: agents inherit their brokerage's MLS boards: the listings on their website come from the same boards, with
     * the same notices. Shown read-only, so an agent knows where the homes come from and never has to sign up again.
     *
     * @return list<array{name: string, status: string, status_label: string}>
     */
    private static function boards(): array
    {
        if (! class_exists(Subscriptions::class)) {
            return [];
        }
        try {
            $all = app(Subscriptions::class)->forTenant(app(TenantContext::class)->id());
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_map(fn (array $b): array => ['name' => (string) $b['board'], 'status' => (string) $b['status'], 'status_label' => (string) $b['status_label']],
            array_filter($all, fn (array $b): bool => $b['status'] !== 'cancelled')));
    }

    public function index(Request $request, MediaLibrary $media): Response
    {
        $user = self::user($request);
        $site = $this->agents->forUser($user);
        $rules = AgentSites::rules();
        $brokerage = $this->sites->brokerageSite();
        $host = $this->sites->liveHost();

        return Inertia::render('settings/my-website', [
            'mls_boards' => self::boards(),
            'available' => $brokerage !== null && $rules['enabled'],
            'brokerage_live' => $brokerage?->status === 'live',
            'rules' => $rules,
            'specialties' => collect(AgentSites::SPECIALTIES)->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label])->values(),
            'site' => $site === null ? null : [
                'ulid' => $site->ulid, 'status' => $site->status, 'template' => $site->template, 'brand' => $site->brand, 'info' => $site->info,
                'url' => $host !== null ? 'https://'.$host.'/agents/'.$site->slug : null,
                'referral' => $host !== null && $site->status === 'live' && $rules['referrals'] ? 'https://'.$host.'/r/'.$site->slug : null,
                'pages' => SitePage::query()->where('site_id', $site->id)->orderBy('position')->get()->map(fn (SitePage $p): array => ['ulid' => $p->ulid, 'path' => $p->path, 'title' => $p->title,
                    'has_draft' => $p->draft_sections !== null])->values(),
                'library' => AgentPages::state($site),
                'domains' => TenantDomain::query()->where('site_ulid', $site->ulid)->get()->map(fn (TenantDomain $d): array => ['host' => $d->host,
                    'verified' => $d->verification_status->value === 'verified'])->values(),
                'credentials' => ['licence' => AgentSites::profile($site)['licence'], 'mls_ids' => AgentSites::profile($site)['mls_ids']],
                'ailly' => ['name' => (string) (($site->settings ?? [])['ailly']['name'] ?? ''), 'photo' => ($site->settings ?? [])['ailly']['photo'] ?? null,
                    'default_name' => AillySettings::for($brokerage)['name'], 'enabled' => AillySettings::for($brokerage)['enabled']],
            ],
            'templates' => DesignCards::all(),
            'media' => $site !== null ? PageEditorController::mediaList($site, $media) : [],
            'cname_target' => (string) config('sites.cname_target'),
        ]);
    }

    /** A QR code for the agent's referral link (AW1), for cards, signs and flyers. */
    public function qr(Request $request): HttpResponse
    {
        $site = self::mine($this->agents, self::user($request));
        $host = $this->sites->liveHost();
        abort_unless($host !== null && $site->status === 'live' && AgentSites::rules()['referrals'], 404);
        $png = (new Writer(new GDLibRenderer(600, 2)))->writeString('https://'.$host.'/r/'.$site->slug);

        return response($png, 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'inline; filename="my-website-qr.png"', 'Cache-Control' => 'private, max-age=300']);
    }

    /** Adds a ready-made page to the agent's website, or takes it off (owner's request, Dec 2026). */
    public function page(Request $request, AgentPages $pages): RedirectResponse
    {
        $data = $request->validate(['type' => ['required', 'string', 'in:'.implode(',', array_keys(AgentPages::TYPES))], 'on' => ['required', 'boolean']]);
        $pages->set(self::mine($this->agents, self::user($request)), (string) $data['type'], (bool) $data['on'], self::user($request));
        $label = AgentPages::TYPES[(string) $data['type']][2];
        Inertia::flash('toast', ['type' => 'success', 'message' => $data['on'] ? '"'.$label.'" is on your website.' : '"'.$label.'" is off your website.']);

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $this->agents->provision(self::user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Your website is ready. Add your photo and story, then publish it.']);

        return back();
    }

    public function update(Request $request): RedirectResponse
    {
        $user = self::user($request);
        $site = self::mine($this->agents, $user);
        $rules = ['name' => ['nullable', 'string', 'max:120'], 'tagline' => ['nullable', 'string', 'max:160'], 'bio' => ['nullable', 'string', 'max:4000'],
            'phone' => ['nullable', 'string', 'max:30', Phone::rule()], 'email' => ['nullable', 'email', 'max:150'], 'areas' => ['nullable', 'string', 'max:200'], 'languages' => ['nullable', 'string', 'max:120'],
            'photo' => ['nullable', 'string', 'size:26'], 'template' => ['nullable', 'string'], 'brand' => ['nullable', 'array'],
            'brand.primary' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'brand.accent' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'ailly_name' => ['nullable', 'string', 'max:30'], 'ailly_photo' => ['nullable', 'string', 'size:26'],
            'social' => ['nullable', 'array'], 'social.*' => ['nullable', 'string', 'max:290'],
            'video' => ['nullable', 'string', 'max:300', function (string $attr, mixed $v, \Closure $fail): void {
                if (is_string($v) && trim($v) !== '' && Sections::video(trim($v)) === null) {
                    $fail('Paste a YouTube or Vimeo link, for example https://www.youtube.com/watch?v=…');
                }
            }],
            'specialties' => ['nullable', 'array', 'max:6'], 'specialties.*' => ['string', 'in:'.implode(',', array_keys(AgentSites::SPECIALTIES))]];
        // QA 18 Dec (W045, W046): every message names the box in plain words.
        $messages = ['specialties.max' => 'Pick up to 6, the things you are best at.', 'photo.size' => 'Choose your photo again.',
            'ailly_photo.size' => 'Choose the assistant photo again.', 'ailly_name.max' => 'Keep the assistant name to 30 characters or fewer.'];
        $names = ['name' => 'name', 'tagline' => 'tagline', 'bio' => 'your story', 'phone' => 'phone', 'email' => 'email', 'areas' => 'areas you serve',
            'languages' => 'languages', 'photo' => 'your photo', 'ailly_name' => 'assistant name', 'ailly_photo' => 'assistant photo', 'video' => 'intro video'];
        $validator = Validator::make($request->all(), $rules, $messages, $names);
        $errors = $validator->errors()->toArray();
        // QA 18 Dec (W049): a social link that isn't that network's page is refused, not silently dropped.
        foreach ((array) $request->input('social', []) as $network => $value) {
            if (is_string($network) && is_string($value) && trim($value) !== '' && SocialLinks::one($network, $value) === null) {
                $errors['social.'.$network] = ['Paste your '.(SocialLinks::NETWORKS[$network] ?? 'profile').' link, for example '.SocialLinks::example($network).'.'];
            }
        }

        // QA 18 Dec (W052, W053, W054): what is right is saved; only the boxes in red keep their old value.
        $data = Arr::only($request->all(), array_keys(array_filter($rules, fn (string $k): bool => ! str_contains($k, '.'), ARRAY_FILTER_USE_KEY)));
        $info = (array) ($site->info ?? []);
        foreach (array_keys($errors) as $key) {
            $top = explode('.', (string) $key)[0];
            if ($top === 'social') {
                $network = explode('.', (string) $key)[1] ?? '';
                $social = (array) ($data['social'] ?? []);
                $social[$network] = ((array) ($info['social'] ?? []))[$network] ?? null;
                $data['social'] = $social;
            } elseif (in_array($top, ['ailly_name', 'ailly_photo'], true)) {
                $data[$top] = ((array) (($site->settings ?? [])['ailly'] ?? []))[$top === 'ailly_name' ? 'name' : 'photo'] ?? null;
            } elseif ($top === 'brand' || $top === 'template') {
                unset($data[$top]);
            } else {
                $data[$top] = $info[$top] ?? null;
            }
        }
        $this->agents->saveProfile($site, Arr::except($data, ['ailly_name', 'ailly_photo']), $user);
        Cache::forget('profile-finish:'.$user->tenant_id.':'.$user->id); // the "Your profile is …% done" bar counts these (B087)
        if ($request->has('ailly_name') || $request->has('ailly_photo')) {
            try {
                AillySettings::saveAgentPersona($site->fresh() ?? $site, $data['ailly_name'] ?? null, $data['ailly_photo'] ?? null, $user);
            } catch (ValidationException $e) {
                $errors += ['ailly_photo' => array_values(Arr::flatten($e->errors()))];
            }
        }
        if ($errors !== []) {
            $n = count($errors);
            $errors['form'] = ['Everything else is saved. Fix the '.($n === 1 ? 'box' : $n.' boxes').' marked in red, then press Save again.'];

            throw ValidationException::withMessages($errors);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved.']);

        return back();
    }

    public function publish(Request $request): RedirectResponse
    {
        $user = self::user($request);
        $live = (bool) $request->validate(['live' => ['required', 'boolean']])['live'];
        $site = self::mine($this->agents, $user);
        $this->agents->publish($site, $live, $user);
        $warning = $live ? AgentSites::licenceWarning($site) : null; // QA 30 Dec (B191)
        Inertia::flash('toast', $warning !== null ? ['type' => 'warning', 'message' => 'Your website is live. '.$warning]
            : ['type' => 'success', 'message' => $live ? 'Your website is live.' : 'Your website is offline.']);

        return back();
    }

    public function domain(Request $request): RedirectResponse
    {
        $user = self::user($request);
        $this->agents->addDomain(self::mine($this->agents, $user), (string) $request->validate(['host' => ['required', 'string', 'max:253']])['host'], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Domain added. Add the DNS record shown; it goes live once verified.']);

        return back();
    }

    private static function mine(AgentSites $agents, User $user): Site
    {
        return $agents->forUser($user) ?? abort(404);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
