<?php

namespace App\Services;

use App\Models\File;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything Dot.Files holds about one person, for their POPIA s23 access request (EA-4): their account, the companies
 * they belong to, the documents they filed (details, not the company's content), the shares they made and received,
 * the sharing activity that names them, their deletion requests, activity flags about their own actions, their
 * notices and their signed-in sessions. Only this person's data: nothing about anyone else beyond what names them.
 */
class PersonalDataExport
{
    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        // Records keyed by an address belong to whoever has proved that address (EA-8, review N-1): an unverified address
        // (possible only in break-glass local mode) names no shares and no sharing activity.
        $email = $user->email_verified_at !== null ? mb_strtolower((string) $user->email) : "\0unverified";
        $fileName = fn (?int $id) => $id === null ? null : File::withoutGlobalScopes()->whereKey($id)->value('name');

        return [
            'generated_at' => now()->toIso8601String(),
            'about' => 'Personal information Dot.Files holds about you. Documents are the companies\' records and are listed by name only.',
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
                'linked_to_infodot' => filled($user->infodot_user_uuid),
                'two_factor_enabled' => filled($user->two_factor_secret),
            ],
            'companies' => $user->allTeams()->map(fn ($team) => [
                'name' => $team->name,
                'role' => $user->ownsTeam($team) ? 'owner' : ($user->teamRole($team)?->key ?? null),
                'personal_workspace' => (bool) $team->personal_team,
            ])->values()->all(),
            'documents_you_filed' => File::withoutGlobalScopes()->where('uploaded_by', $user->id)->orderBy('id')
                ->get(['name', 'size', 'mime', 'infodot_reference', 'team_id', 'created_at'])
                ->map(fn ($f) => ['name' => $f->name, 'size_bytes' => (int) $f->size, 'type' => $f->mime, 'reference' => $f->infodot_reference, 'company' => DB::table('teams')->where('id', $f->team_id)->value('name'), 'filed_at' => $f->created_at?->toIso8601String()])
                ->all(),
            'shares_you_made_or_asked_for' => DB::table('file_shares')->where('created_by', $user->id)->orderBy('id')->get()
                ->map(fn ($s) => ['file' => $fileName($s->file_id), 'recipient' => $s->email, 'status' => $s->status ?? null, 'permission' => $s->permission ?? null, 'expires_at' => $s->expires_at, 'revoked_at' => $s->revoked_at])
                ->all(),
            'shares_made_to_you' => DB::table('file_shares')->whereRaw('lower(email) = ?', [$email])->orderBy('id')->get()
                ->map(fn ($s) => ['file' => $fileName($s->file_id), 'status' => $s->status ?? null, 'permission' => $s->permission ?? null, 'expires_at' => $s->expires_at, 'revoked_at' => $s->revoked_at, 'first_opened_at' => $s->first_opened_at, 'last_opened_at' => $s->last_opened_at, 'times_opened' => (int) $s->open_count])
                ->all(),
            'sharing_activity_naming_you' => DB::table('file_share_events')
                ->where(fn ($q) => $q->whereRaw('lower(actor_email) = ?', [$email])->orWhereRaw('lower(subject_email) = ?', [$email]))
                ->orderBy('id')->get(['event', 'actor_email', 'subject_email', 'note', 'created_at'])
                ->map(fn ($e) => (array) $e)->all(),
            'deletion_requests' => DB::table('bulk_deletion_requests')->where('requested_by', $user->id)->orderBy('id')->get()
                ->map(fn ($r) => ['items' => json_decode((string) ($r->object_names ?? '[]'), true), 'status' => $r->status, 'reason_if_rejected' => $r->rejected_reason, 'requested_at' => $r->created_at])
                ->all(),
            'activity_flags_about_your_actions' => DB::table('file_flags')->where('actor_id', $user->id)->orderBy('id')->get()
                ->map(fn ($f) => ['rule' => $f->rule, 'file' => $fileName($f->file_id), 'status' => $f->status, 'raised_at' => $f->created_at, 'decided_at' => $f->decided_at])
                ->all(),
            'notices' => $user->notifications()->orderBy('created_at')->get()
                ->map(fn ($n) => ['title' => $n->data['title'] ?? null, 'text' => $n->data['body'] ?? null, 'sent_at' => $n->created_at?->toIso8601String(), 'read_at' => $n->read_at?->toIso8601String()])
                ->all(),
            'signed_in_sessions' => Schema::hasTable('sessions')
                ? DB::table('sessions')->where('user_id', $user->id)->get(['ip_address', 'user_agent', 'last_activity'])
                    ->map(fn ($s) => ['ip_address' => $s->ip_address, 'browser' => $s->user_agent, 'last_active' => date(DATE_ATOM, (int) $s->last_activity)])->all()
                : [],
        ];
    }
}
