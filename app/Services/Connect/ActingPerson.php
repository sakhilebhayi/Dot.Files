<?php

namespace App\Services\Connect;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Jwt\Pass;

/**
 * The person and company a pass names, as this app knows them (R-81). A pass says a platform is acting for someone;
 * what that someone may do is still decided here, from their own membership and role in the company's library.
 */
class ActingPerson
{
    public const OK = 'ok';

    public const NOT_FOUND = 'not_found';

    public const NO_ACCESS = 'no_access';

    public const UNCONFIRMED = 'access_unconfirmed';

    private function __construct(public readonly string $outcome, public readonly ?User $user = null, public readonly ?Team $team = null) {}

    public static function from(Pass $pass): self
    {
        $team = $pass->companyUuid === null ? null : Team::query()->where('infodot_team_uuid', $pass->companyUuid)->first();

        // A company that never opened Dot.Files has no library: the same answer as a missing document.
        if ($team === null) {
            return new self(self::NOT_FOUND);
        }

        $user = $pass->personUuid === null ? null : User::query()->where('infodot_user_uuid', $pass->personUuid)->first();

        if ($user === null) {
            return new self(self::NO_ACCESS);
        }

        if (! $user->belongsToTeam($team)) {
            // InfoDot may have added them since they were last here: ask once, then go by what this app holds.
            try {
                app(FollowInfoDotContext::class)($user);
            } catch (ConnectUnavailable) {
                return new self(self::UNCONFIRMED);
            }

            if (! $user->fresh()->belongsToTeam($team)) {
                return new self(self::NO_ACCESS);
            }
        }

        return new self(self::OK, $user, $team);
    }

    public function ok(): bool
    {
        return $this->outcome === self::OK;
    }

    public function may(string $permission): bool
    {
        return $this->user !== null && $this->team !== null && $this->user->hasTeamPermission($this->team, $permission);
    }
}
