<?php

declare(strict_types=1);

namespace Modules\Team\Http;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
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

        return Inertia::render('profile/finish', ['percent' => $s['percent'], 'items' => $s['items'], 'photo' => $s['kit']['headshot'],
            'details' => ['title' => $d['title'] ?? '', 'phone' => $d['phone'] ?? '', 'bio' => $d['bio'] ?? '', 'areas' => $d['areas'] ?? '',
                'instagram' => $d['instagram'] ?? '', 'booking_url' => $d['booking_url'] ?? ''], 'name' => $d['display_name'] ?? $user->name]);
    }

    public function save(Request $request, ProfileFinish $profile): RedirectResponse
    {
        $user = self::person($request);
        $data = $request->validate([
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240', 'dimensions:min_width=300,min_height=300'],
            'title' => ['nullable', 'string', 'max:60'], 'phone' => ['nullable', 'string', 'max:30'], 'bio' => ['nullable', 'string', 'max:1500'],
            'areas' => ['nullable', 'string', 'max:200'], 'instagram' => ['nullable', 'string', 'max:60'], 'booking_url' => ['nullable', 'string', 'max:300'],
        ], ['photo.dimensions' => 'Use a photo at least 300 pixels wide and tall.', 'photo.image' => 'Use a JPG, PNG or WebP photo.']);
        $details = array_filter(array_intersect_key($data, array_flip(['title', 'phone', 'bio', 'areas', 'instagram', 'booking_url'])), fn ($v, string $k): bool => $request->exists($k), ARRAY_FILTER_USE_BOTH);
        $profile->save($user, array_map(fn ($v): string => (string) $v, $details), $request->file('photo'));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved.']);

        return back();
    }

    public function bio(Request $request, ProfileFinish $profile): JsonResponse
    {
        $user = self::person($request);
        $data = $request->validate(['years' => ['nullable', 'string', 'max:200'], 'areas' => ['nullable', 'string', 'max:300'], 'different' => ['nullable', 'string', 'max:800']]);

        return response()->json(['bio' => $profile->writeBio($user, array_map(fn ($v): string => (string) $v, $data))]);
    }
}
