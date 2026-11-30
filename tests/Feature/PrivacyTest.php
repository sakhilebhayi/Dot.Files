<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileShare;
use App\Models\Team;
use App\Models\User;
use App\Notifications\FilesActivity;
use App\Services\PrivacyRetention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Tests\TestCase;

/**
 * EA-4 (POPIA): records holding personal information are removed when their period ends, an account's deletion takes
 * its personal information out of what outlives it, a person can download their own data and nobody else's, and the
 * privacy policy describes what the product really does.
 */
class PrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $member;

    private Team $acme;

    private File $file;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['scout.driver' => 'collection']);

        $this->owner = User::factory()->withPersonalTeam()->create(['email' => 'owner@acme.test']);
        $this->acme = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false]);
        $this->owner->switchTeam($this->acme);
        $this->member = User::factory()->withPersonalTeam()->create(['email' => 'member@acme.test', 'name' => 'Member']);
        $this->acme->users()->attach($this->member, ['role' => 'editor']);

        Storage::disk('local')->put($path = 'files/'.Str::random(8), 'x');
        $this->file = $this->acme->files()->create(['name' => 'Contract.pdf', 'size' => 1, 'path' => $path, 'uploaded_by' => $this->member->id]);
    }

    private function event(string $actor, string $subject, $at): void
    {
        DB::table('file_share_events')->insert(['file_uuid' => (string) $this->file->uuid, 'event' => 'created', 'actor_email' => $actor, 'subject_email' => $subject, 'created_at' => $at]);
    }

    public function test_records_past_their_period_are_removed_and_current_ones_kept(): void
    {
        $this->event('owner@acme.test', 'old@partner.test', now()->subMonths(25));
        $this->event('owner@acme.test', 'new@partner.test', now()->subMonths(2));

        FileShare::forceCreate(['file_id' => $this->file->id, 'email' => 'ended@partner.test', 'created_by' => $this->owner->id, 'expires_at' => now()->subMonths(25)]);
        FileShare::forceCreate(['file_id' => $this->file->id, 'email' => 'live@partner.test', 'created_by' => $this->owner->id, 'expires_at' => now()->addDays(10)]);
        FileShare::forceCreate(['file_id' => $this->file->id, 'email' => 'revoked@partner.test', 'created_by' => $this->owner->id, 'expires_at' => now()->addDays(10), 'revoked_at' => now()->subMonths(26)]);

        $flag = fn (string $status, $decided) => DB::table('file_flags')->insert(['team_id' => $this->acme->id, 'file_id' => $this->file->id, 'rule' => 'version_churn', 'actor_id' => $this->member->id, 'evidence' => '{}', 'status' => $status, 'decided_at' => $decided, 'created_at' => now()->subMonths(30), 'updated_at' => now()]);
        $flag('dismissed', now()->subMonths(25));
        $flag('open', null);

        $this->owner->notifyNow(new FilesActivity('share.requested', 'Old', ['x'], url('/'), 'Open'), ['database']);
        DB::table('notifications')->update(['read_at' => now()->subMonths(7)]);
        $this->owner->notifyNow(new FilesActivity('share.requested', 'New', ['x'], url('/'), 'Open'), ['database']);

        $removed = app(PrivacyRetention::class)->prune();

        $this->assertSame(1, $removed['share_events']);
        $this->assertSame(['new@partner.test'], DB::table('file_share_events')->pluck('subject_email')->all());
        $this->assertEqualsCanonicalizing(['live@partner.test'], FileShare::pluck('email')->all());
        $this->assertSame(['open'], DB::table('file_flags')->pluck('status')->all(), 'open flags are never pruned');
        $this->assertSame(['New'], $this->owner->notifications()->get()->pluck('data.title')->all());
    }

    public function test_the_daily_sweep_runs_from_ordinary_traffic_once_a_day(): void
    {
        Cache::flush();
        $this->event('owner@acme.test', 'old@partner.test', now()->subMonths(30));

        $this->get('/');
        $this->assertSame(0, DB::table('file_share_events')->count());

        $this->event('owner@acme.test', 'old2@partner.test', now()->subMonths(30));
        $this->get('/');
        $this->assertSame(1, DB::table('file_share_events')->count(), 'at most once a day');

        $this->artisan('files:prune-records')->assertSuccessful();
        $this->assertSame(0, DB::table('file_share_events')->count());
    }

    public function test_deleting_an_account_takes_its_personal_information_out_of_what_remains(): void
    {
        $this->event('member@acme.test', 'guest@partner.test', now());
        $this->event('owner@acme.test', 'Member@Acme.test', now());
        $this->member->notifyNow(new FilesActivity('share.approved', 'Yours', ['x'], url('/'), 'Open'), ['database']);
        DB::table('dotsso_claims')->insert(['claim_id' => Str::random(20), 'user_key' => 'k', 'email' => 'member@acme.test', 'sub' => 's', 'code_hash' => 'h', 'expires_at' => now()->addMinutes(5), 'created_at' => now(), 'updated_at' => now()]);

        // The same action Jetstream's "Delete account" form runs.
        app(DeletesUsers::class)->delete($this->member->fresh());

        $this->assertNull(User::find($this->member->id));
        $this->assertSame(0, DB::table('file_share_events')->where('actor_email', 'like', '%member%')->orWhere('subject_email', 'like', '%member%')->count());
        $this->assertSame(2, DB::table('file_share_events')->where(fn ($q) => $q->where('actor_email', 'deleted account')->orWhere('subject_email', 'deleted account'))->count());
        $this->assertSame(0, DB::table('notifications')->where('notifiable_id', $this->member->id)->count());
        $this->assertSame(0, DB::table('dotsso_claims')->count());
        $this->assertNotNull(File::withoutGlobalScopes()->find($this->file->id), 'documents stay with the company');
    }

    public function test_a_person_downloads_their_own_data_and_nobody_elses(): void
    {
        FileShare::forceCreate(['file_id' => $this->file->id, 'email' => 'member@acme.test', 'created_by' => $this->owner->id, 'expires_at' => now()->addDays(5)]);
        FileShare::forceCreate(['file_id' => $this->file->id, 'email' => 'someone@else.test', 'created_by' => $this->owner->id, 'expires_at' => now()->addDays(5)]);
        $this->member->notifyNow(new FilesActivity('share.approved', 'Approved for you', ['x'], url('/'), 'Open'), ['database']);
        $this->owner->notifyNow(new FilesActivity('share.requested', 'Owner only', ['x'], url('/'), 'Open'), ['database']);

        $response = $this->actingAs($this->member)->get(route('profile.data-export'))->assertOk();

        $this->assertStringContainsString('attachment; filename="dot-files-my-data-', (string) $response->headers->get('Content-Disposition'));
        $data = json_decode($response->getContent(), true);
        $this->assertSame('member@acme.test', $data['account']['email']);
        $this->assertSame(['Contract.pdf'], array_column($data['documents_you_filed'], 'name'));
        $this->assertCount(1, $data['shares_made_to_you']);
        $this->assertSame(['Approved for you'], array_column($data['notices'], 'title'));
        $this->assertStringNotContainsString('someone@else.test', $response->getContent());
        $this->assertStringNotContainsString('Owner only', $response->getContent());

        auth()->logout();
        $this->get(route('profile.data-export'))->assertRedirect();
    }

    public function test_the_profile_offers_the_download_and_the_policy_describes_the_product(): void
    {
        $this->actingAs($this->member)->get('/user/profile')->assertOk()->assertSee('Download my data');

        $this->get('/privacy-policy')->assertOk()
            ->assertSee('Sharing records')
            ->assertSee('Activity review')
            ->assertSee('24 months')
            ->assertSee('Profile → Your data', false)
            ->assertDontSee('no separate sharing or permission model')
            ->assertDontSee('href="/contact"', false);
    }
}
