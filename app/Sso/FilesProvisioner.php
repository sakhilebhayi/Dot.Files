<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use App\Services\InfoDot\RedeemedCompanies;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Dot.Files' users table. Matching rules and the claim flow live in
 * the package; this class only reads and writes users. It never touches a password, a team membership, two-factor
 * settings or tokens.
 */
class FilesProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // A shared browser must not carry the last person's entitlement answer into this sign-in. Company teams are not in
        // the OIDC token (phase 3/4): the person lands in their own workspace, and EnsureCurrentTeam settles it.
        session()->forget(RedeemedCompanies::PERSONAL_SESSION_KEY);

        // R-81: with Connect on, the person's companies are read from InfoDot now, and they open in the business they are
        // working in. If InfoDot cannot be asked they land in their own workspace, as before, and the next page asks again.
        if ($user instanceof User) {
            try {
                app(FollowInfoDotContext::class)($user, atSignIn: true);
            } catch (ConnectUnavailable $e) {
                Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
            }
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if (! $user instanceof User) {
            return;
        }

        Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
    }
}
