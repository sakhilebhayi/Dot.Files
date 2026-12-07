<?php

namespace Tests\Feature;

use App\Models\FileShare;
use App\Models\Team;
use App\Models\User;
use App\Services\FileShareService;
use App\Services\InfoDot\RedeemedCompanies;
use App\Sso\FilesProvisioner;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies, roles and access in Dot.Files follow InfoDot while they work, and
 * InfoDot's changes arrive as events. With it off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Cache::flush();

        config([
            'scout.driver' => 'collection',
            'ecosystem.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'files',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => 'files-test-secret',
        ]);

        $this->hub = (new FakeHub)->install();
        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /** One company in InfoDot's answer about a person. */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'member' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /** What InfoDot says about the person from now on. */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'files',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    private function open(): TestResponse
    {
        return $this->actingAs($this->user->fresh())->get(route('files'));
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor'): Team
    {
        $team = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach($this->user->id, ['role' => $role]);

        return $team;
    }

    private function deliver(string $type, ?string $company, ?string $person, array $data = []): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_with_connect_off_infodot_is_never_asked_and_nothing_changes(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->open()->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('files'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame('Acme', $team->name);
        $this->assertSame($this->user->id, $team->user_id);
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_is_attached_with_the_role_infodot_gives(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $team->users()->whereKey($this->user->id)->value('team_user.role'));
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_files_is_not_created_or_joined(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_someone_removed_in_infodot_loses_the_company_within_a_minute_and_lands_in_their_own_workspace(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);

        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertTrue($person->currentTeam->personal_team);
    }

    public function test_a_role_changed_in_infodot_is_followed(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('editor', $team->users()->whereKey($this->user->id)->value('team_user.role'));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $team->users()->whereKey($this->user->id)->value('team_user.role'));
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: false, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(RedeemedCompanies::PERSONAL_SESSION_KEY, false);
    }

    // ---- InfoDot cannot be reached ---------------------------------------------------------------

    public function test_when_infodot_is_down_the_last_answer_is_used_for_fifteen_minutes_then_a_company_is_held_closed(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->hub->down = true;
        $this->travel(10)->minutes();
        $this->open()->assertOk();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));

        $this->travel(6)->minutes();
        $this->open()->assertStatus(503)->assertSee('cannot confirm your access to Acme')->assertDontSee('Recent');

        // Nothing was taken away, and the person can still sign out.
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->actingAs($this->user->fresh())->post(route('logout'))->assertRedirect();
    }

    public function test_a_personal_workspace_stays_open_when_infodot_cannot_be_reached(): void
    {
        $this->hub->down = true;

        $this->open()->assertOk();
    }

    public function test_infodot_coming_back_opens_the_company_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->hub->down = true;
        $this->open()->assertStatus(503);

        $this->hub->down = false;
        $this->open()->assertOk();
    }

    public function test_a_missing_secret_on_this_server_locks_nobody_out(): void
    {
        config(['dotconnect.secret' => null]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);

        $this->open()->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest();
        // Their memberships are not touched: suspension ends the session, it does not rewrite the company.
        $this->assertSame(1, DB::table('team_user')->where('user_id', $this->user->id)->count());
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_opens_in_the_business_they_are_working_in(): void
    {
        $this->memberOf(self::ACME, 'Acme');
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'editor')], self::GLOBEX);

        app(FilesProvisioner::class)->afterSignIn($this->user, []);

        $this->assertSame($globex->id, $this->user->fresh()->current_team_id);
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $this->hub->down = true;

        app(FilesProvisioner::class)->afterSignIn($this->user, []);

        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_a_removal_event_takes_the_person_out_at_once_and_ends_the_shares_they_made(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->user->switchTeam($team);
        $share = $this->shareBy($team);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $person = $this->user->fresh();
        $this->assertFalse($person->belongsToTeam($team));
        $this->assertNull($person->current_team_id);
        $this->assertNotNull($share->fresh()->revoked_at);
    }

    public function test_a_lowered_role_arrives_as_an_event_and_ends_the_shares_they_made(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $share = $this->shareBy($team);

        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'editor', 'infodot_role' => 'member'])->assertOk();

        $this->assertSame('editor', $team->users()->whereKey($this->user->id)->value('team_user.role'));
        $this->assertNotNull($share->fresh()->revoked_at);
    }

    public function test_a_closed_company_is_unlinked_and_its_files_stay_with_the_owner(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertNull($team->fresh()->infodot_team_uuid);
        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertNotNull(Team::find($team->id));
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_is_accepted_and_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('member.removed', self::GLOBEX, self::PERSON)->assertOk();
        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();

        $this->assertSame('editor', $team->users()->whereKey($this->user->id)->value('team_user.role'));
    }

    public function test_an_event_makes_the_next_page_ask_infodot_again(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);
        $this->open()->assertOk();

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['azp' => 'sheet']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    /** An active share of one of the company's files, made by the person. */
    private function shareBy(Team $team): FileShare
    {
        Storage::disk('local')->put($path = 'files/'.Str::random(8).'.txt', 'budget numbers');
        $file = $team->files()->create(['name' => 'Budget 2027.txt', 'size' => 14, 'path' => $path]);

        return app(FileShareService::class)->share($this->user->fresh(), $file, 'pat@rival.test', 30);
    }
}
