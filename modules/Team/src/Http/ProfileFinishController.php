<?php

declare(strict_types=1);

namespace Modules\Team\Http;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Ads\Studio\BrandKits;
use Modules\Ads\Studio\StudioHeadshots;
use Modules\Core\Support\Phone;
use Modules\Crm\FairHousing;
use Modules\Team\Profile\ProfileFinish;

/** Broker feedback (Dec 2026): "Finish your profile" in under five minutes. */
final class ProfileFinishController
{
    private static function person(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && ProfileFinish::for($user), 403);

        return $user;
    }

    public function show(Request $request, ProfileFinish $profile): Response
    {
        $user = self::person($request);
        $s = $profile->status($user);
        $d = $s['kit']['details'];
        $shown = $s['shown'];

        // QA 17 Dec (B065, B057): the phone given at sign-up is filled in, shown formatted.
        return Inertia::render('profile/finish', ['percent' => $s['percent'], 'items' => $s['items'], 'photo' => $s['kit']['headshot'],
            'details' => ['title' => $shown['title'], 'phone' => Phone::format($shown['phone'] !== '' ? $shown['phone'] : (string) ($user->phone ?? '')), 'bio' => $shown['bio'], 'areas' => $shown['areas'],
                'instagram' => $shown['instagram'], 'booking_url' => $shown['booking_url']], 'name' => $d['display_name'] ?? $user->name,
            // Dec 2026: studio versions of the photo to pick from (when the photo tool is on).
            'studio' => rescue(fn (): array => app(StudioHeadshots::class)->options($user), [], false), 'photoTool' => app(BrandKits::class)->cutoutReady()]);
    }

    public function save(Request $request, ProfileFinish $profile): RedirectResponse
    {
        $user = self::person($request);
        $data = $request->validate([
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:min_width=400,min_height=400'],
            'title' => ['nullable', 'string', 'max:60'], 'phone' => ['nullable', 'string', 'max:30', Phone::rule()], 'bio' => ['nullable', 'string', 'max:1500'],
            'areas' => ['nullable', 'string', 'max:200'], 'instagram' => ['nullable', 'string', 'max:60'], 'booking_url' => ['nullable', 'string', 'max:300'],
        ], ['photo.dimensions' => 'Use a photo at least 400 pixels wide and tall.', 'photo.image' => 'Use a JPG, PNG or WebP photo.']);
        if (isset($data['phone'])) {
            $data['phone'] = Phone::format((string) $data['phone']);
        }
        // QA 30 Dec (B158): the bio, title and areas go on the public website, so they get the Fair Housing check.
        FairHousing::refuse(array_intersect_key($data, array_flip(['bio', 'title', 'areas'])), ['bio' => 'Your bio', 'title' => 'Your title', 'areas' => 'The areas you serve']);
        $details = array_filter(array_intersect_key($data, array_flip(['title', 'phone', 'bio', 'areas', 'instagram', 'booking_url'])), fn ($v, string $k): bool => $request->exists($k), ARRAY_FILTER_USE_BOTH);
        $profile->save($user, array_map(fn ($v): string => (string) $v, $details), $request->file('photo'));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved.']);

        return back();
    }

    /** Dec 2026: the studio version (or the original) the person picked. */
    public function headshot(Request $request, StudioHeadshots $studio): RedirectResponse
    {
        $user = self::person($request);
        $data = $request->validate(['choice' => ['required', 'string', 'max:20']]);
        $studio->choose($user, (string) $data['choice']);
        rescue(fn () => app(ProfileFinish::class)->syncWebsitePhoto($user), null, true);
        Cache::forget('profile-finish:'.$user->tenant_id.':'.$user->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'This is now your photo on designs, your email signature and your website.']);

        return back();
    }

    public function bio(Request $request, ProfileFinish $profile): JsonResponse
    {
        $user = self::person($request);
        $data = $request->validate(['years' => ['nullable', 'string', 'max:200'], 'areas' => ['nullable', 'string', 'max:300'], 'different' => ['nullable', 'string', 'max:800']]);
        // QA 30 Dec (B158): the AI repeated "safe white Christian neighborhoods" from the answers; the answers are
        // checked first, and so is what comes back.
        FairHousing::refuse(['different' => $data['different'] ?? '', 'areas' => $data['areas'] ?? ''], ['different' => 'Your answer', 'areas' => 'The areas you serve']);
        $bio = $profile->writeBio($user, array_map(fn ($v): string => (string) $v, $data));
        FairHousing::refuse(['answers' => $bio], ['answers' => 'The bio the AI wrote']);

        return response()->json(['bio' => $bio]);
    }
}
