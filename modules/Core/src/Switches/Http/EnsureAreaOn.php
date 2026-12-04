<?php

declare(strict_types=1);

namespace Modules\Core\Switches\Http;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Modules\Core\Identity\AgentAssistants;
use Modules\Core\Identity\Enums\UserKind;
use Modules\Core\Identity\RecruiterArea;
use Modules\Core\Switches\Areas;
use Modules\Core\Switches\FeatureSwitches;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages in a switched-off area answer "not found" (FL1, specs/core/16): the area does not exist for this brokerage.
 * Pages in a seat-limited area answer "forbidden" with a plain reason for people without a seat.
 */
final class EnsureAreaOn
{
    public function __construct(private readonly Areas $areas, private readonly FeatureSwitches $switches) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // RC1: a recruiter opens only their own area; anything else takes them home.
        if ($user instanceof User && ! RecruiterArea::allows($user, '/'.$request->path())) {
            abort_unless($request->isMethod('GET'), 403, 'Recruiters can only use their network, revenue share and money pages.');

            return redirect(RecruiterArea::HOME);
        }
        // AG1: an agent's own assistant opens only what their preset allows.
        if ($user instanceof User && ! app(AgentAssistants::class)->allowsPath($user, '/'.$request->path())) {
            abort(403, 'Your agent has not given you access to this. Ask them if you need it.');
        }
        $area = $this->areas->forPath('/'.$request->path());
        if ($area === null) {
            return $next($request);
        }
        if (! $this->switches->on($area)) {
            abort_if(! $user instanceof User || ! $user->isKind(UserKind::HqStaff), 404);
        }
        if ($user instanceof User && ! $this->switches->allows($user, $area)) {
            abort(403, 'You need a seat for '.($this->areas->get($area)['label'] ?? 'this').'. Ask your broker to give you one.');
        }

        return $next($request);
    }
}
