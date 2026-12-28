<?php

namespace App\Actions\Jetstream;

use App\Support\TakeTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

class DeleteUser implements DeletesUsers
{
    /**
     * The team deleter implementation.
     *
     * @var DeletesTeams
     */
    protected $deletesTeams;

    /**
     * Create a new action instance.
     *
     * @return void
     */
    public function __construct(DeletesTeams $deletesTeams)
    {
        $this->deletesTeams = $deletesTeams;
    }

    /**
     * Delete the given user.
     *
     * @param  mixed  $user
     * @return void
     */
    public function delete($user)
    {
        TakeTurns::on($user, function () use ($user) {
            $this->deleteTeams($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $this->forgetPersonalData($user);
            $user->delete();
        }, $user);
    }

    /**
     * EA-4 (POPIA s24): what an account leaves behind in records that outlive it carries no personal information. The
     * sharing audit trail keeps what happened, but the person's address in it becomes "deleted account"; their bell
     * notices, sign-in claim codes and sessions go with the account. Shares other people made to their address belong to
     * those companies' records and stay until they end (and are then pruned on schedule).
     */
    protected function forgetPersonalData($user): void
    {
        $email = mb_strtolower((string) $user->email);
        $gone = 'deleted account';

        // Only a proven address is the person's (EA-8, review N-1): an unverified one, possible only in break-glass local
        // mode, must not reach into other companies' sharing trails and wipe someone else's address from them.
        if ($user->email_verified_at !== null) {
            DB::table('file_share_events')->whereRaw('lower(actor_email) = ?', [$email])->update(['actor_email' => $gone]);
            DB::table('file_share_events')->whereRaw('lower(subject_email) = ?', [$email])->update(['subject_email' => $gone]);
        }
        DB::table('notifications')->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->getKey())->delete();
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->getKey())->delete();
        }

        if ($user->email_verified_at !== null && Schema::hasTable('dotsso_claims')) {
            DB::table('dotsso_claims')->whereRaw('lower(email) = ?', [$email])->delete();
        }
    }

    /**
     * Delete the teams and team associations attached to the user.
     *
     * @param  mixed  $user
     * @return void
     */
    protected function deleteTeams($user)
    {
        // Deleting an account must not silently destroy a COMPANY's files: a company team the
        // person owns may hold the business's records, and team deletion is an operator-approved
        // flow (DeleteTeamForm), never a side effect. Ownership must be transferred, or the team's
        // deletion approved, before the account can go (R-25).
        $blocking = $user->ownedTeams->first(fn ($team) => ! $team->personal_team);

        if ($blocking) {
            throw ValidationException::withMessages([
                'password' => __('You still own the company ":team". Transfer its ownership or have its deletion approved before deleting your account.', ['team' => $blocking->name]),
            ]);
        }

        $user->teams()->detach();

        $user->ownedTeams->each(function ($team) {
            $this->deletesTeams->delete($team);
        });
    }
}
