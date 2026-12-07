<?php

namespace App\Http\Middleware;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\EntitlementRefusal;
use Closure;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * R-81: while a person works here, their companies, roles and access follow InfoDot within about a minute.
 *
 * Does nothing unless DOTCONNECT_ENABLED is on and the account is linked to InfoDot. It runs before the current team
 * is settled, so a person removed from a company lands in a workspace they still have.
 *
 * When InfoDot cannot be reached, its last answer is used for fifteen minutes. After that a company's files are not
 * shown until InfoDot answers again (R-81 decision 4: Dot.Files fails closed); a personal workspace carries on, because
 * no company's membership decides who may open it. A person InfoDot has suspended is signed out.
 */
class FollowBusinessContext
{
    public function __construct(private FollowInfoDotContext $follow) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! Connect::enabled() || ! $user instanceof User || blank($user->infodot_user_uuid) || EnsureCompanyHoldsPlatform::exempts($request)) {
            return $next($request);
        }

        try {
            $outcome = ($this->follow)($user);
        } catch (ConnectUnavailable $e) {
            return $this->unknown($request, $next, $user, $e);
        }

        if ($outcome === FollowInfoDotContext::ENDED) {
            return $this->signOut($request);
        }

        return $next($request);
    }

    private function unknown(Request $request, Closure $next, User $user, ConnectUnavailable $e): Response
    {
        // A missing setting on this server is ours to fix and says nothing about the person: carry on as before Connect.
        if ($e->reason === 'not_configured') {
            Log::warning('Dot Connect is on but not configured; the business context is not being followed.');

            return $next($request);
        }

        $team = $user->currentTeam;

        if ($team instanceof Team && ! $team->personal_team && filled($team->infodot_team_uuid)) {
            Log::warning('Dot Connect: no recent answer from InfoDot; a company workspace is held closed.', ['reason' => $e->reason, 'team_id' => $team->id]);

            return EntitlementRefusal::unavailable($request, 'Dot.Files cannot confirm your access to '.$team->name.' right now, so its files are closed for the moment. Nothing has been deleted or changed. Please try again in a minute.');
        }

        return $next($request);
    }

    private function signOut(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect()->route('login');
    }
}
