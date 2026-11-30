<?php

namespace Tests\Feature;

use App\Http\Livewire\FileSearch;
use App\Http\Livewire\NotificationBell;
use App\Mail\SuspiciousActivityAlert;
use App\Models\FileFlag;
use App\Models\FileShare;
use App\Models\Obj;
use App\Models\Team;
use App\Models\TeamDeletionRequest;
use App\Models\User;
use App\Notifications\FilesActivity;
use App\Services\PersonalDataExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Jetstream\Contracts\DeletesUsers;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-8: the findings of the independent re-score, each kept fixed. Trash reaches everything inside a trashed folder,
 * an unverified address names nothing, mail never turns a name into a link, decisions are taken once, and the pages
 * carry their titles, landmarks and labels.
 */
class ReviewFollowUpsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $acme;

    private Obj $root;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->owner = User::factory()->withPersonalTeam()->create(['email' => 'owner@acme.test', 'email_verified_at' => now()]);
        $this->acme = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => (string) Str::uuid()]);
        $this->owner->switchTeam($this->acme);
        $this->root = Obj::withoutGlobalScopes()->where('team_id', $this->acme->id)->whereNull('parent_id')->firstOrFail();
    }

    private function folder(string $name, Obj $parent): Obj
    {
        $obj = $this->acme->objects()->make(['parent_id' => $parent->id]);
        $obj->objectable()->associate($this->acme->folders()->create(['name' => $name]));
        $obj->save();

        return $obj;
    }

    private function file(string $name, Obj $parent): Obj
    {
        Storage::disk('local')->put($path = 'files/'.Str::random(10), 'x');
        $obj = $this->acme->objects()->make(['parent_id' => $parent->id]);
        $obj->objectable()->associate($this->acme->files()->create(['name' => $name, 'size' => 1, 'path' => $path, 'mime' => 'text/plain']));
        $obj->save();

        return $obj;
    }

    public function test_records_inside_a_trashed_folder_leave_search_and_count_as_trashed(): void
    {
        $alpha = $this->folder('Alpha', $this->root);
        $file = $this->file('Hidden report.txt', $this->folder('Beta', $alpha));
        $alpha->trash($this->owner->id);

        $this->actingAs($this->owner);
        $this->assertSame([], Livewire::test(FileSearch::class)->set('query', 'hidden report')->instance()->items->all());
        $this->assertSame(0, Obj::live()->whereKey($file->id)->count());
        $this->assertSame(1, Obj::inTrash()->whereKey($file->id)->count());
        $this->get(route('files.open', $file->objectable->uuid))->assertOk()->assertSee('trash', false);
    }

    public function test_restoring_into_a_folder_inside_the_trash_brings_the_record_back_to_the_front_door(): void
    {
        $alpha = $this->folder('Alpha', $this->root);
        $beta = $this->folder('Beta', $alpha);
        $file = $this->file('f.txt', $beta);
        $inner = $this->file('g.txt', $this->folder('Gamma', $beta));
        $file->trash($this->owner->id);
        $alpha->trash($this->owner->id);

        $this->actingAs($this->owner)->post(route('trash.restore', $file))->assertRedirect();

        $file->refresh();
        $this->assertSame($this->root->id, $file->parent_id);
        $this->assertFalse($file->objectable->isTrashed());
        $this->assertSame('acme / f.txt', $file->search_text);

        // A folder brought back to the front door takes its contents' search paths with it.
        $beta->trash($this->owner->id);
        $alpha->restore();
        $alpha->trash($this->owner->id);
        $this->actingAs($this->owner)->post(route('trash.restore', $beta))->assertRedirect();
        $this->assertSame('acme / beta / gamma / g.txt', $inner->fresh()->search_text);
    }

    public function test_an_unverified_address_names_nothing_in_the_export_and_scrubs_nothing_on_deletion(): void
    {
        $file = $this->file('Board pack.pdf', $this->root)->objectable;
        FileShare::forceCreate(['file_id' => $file->id, 'email' => 'victim@partner.test', 'created_by' => $this->owner->id, 'expires_at' => now()->addDays(5)]);
        DB::table('file_share_events')->insert(['file_uuid' => (string) $file->uuid, 'event' => 'created', 'actor_email' => 'owner@acme.test', 'subject_email' => 'victim@partner.test', 'created_at' => now()]);

        $impostor = User::factory()->withPersonalTeam()->create(['email' => 'victim@partner.test', 'email_verified_at' => null]);

        $export = app(PersonalDataExport::class)->for($impostor);
        $this->assertSame([], $export['shares_made_to_you']);
        $this->assertSame([], $export['sharing_activity_naming_you']);

        app(DeletesUsers::class)->delete($impostor->fresh());
        $this->assertSame('victim@partner.test', DB::table('file_share_events')->value('subject_email'));
    }

    public function test_the_activity_alert_never_turns_a_name_into_a_link(): void
    {
        $file = $this->file('[Open the invoice](https://evil.test/x)', $this->root)->objectable;
        $flag = FileFlag::forceCreate(['team_id' => $this->acme->id, 'file_id' => $file->id, 'rule' => 'version-churn', 'actor_id' => $this->owner->id, 'evidence' => ['count' => 6, 'window_minutes' => 60], 'status' => 'open']);

        $html = (new SuspiciousActivityAlert($flag, $file, $this->acme))->render();

        $this->assertStringNotContainsString('href="https://evil.test', $html);
        $this->assertStringContainsString('Open the invoice', $html);
    }

    public function test_the_bell_follows_only_this_apps_own_host(): void
    {
        $this->owner->notifyNow(new FilesActivity('share.requested', 'Lookalike', ['x'], rtrim(url('/'), '/').'.evil.test/phish', 'Open'), ['database']);
        $notice = $this->owner->notifications()->firstOrFail();

        $this->actingAs($this->owner);
        Livewire::test(NotificationBell::class)->call('open', $notice->id)->assertRedirect(route('files'));
    }

    public function test_a_company_deletion_request_is_decided_once(): void
    {
        $request = TeamDeletionRequest::create(['team_id' => $this->acme->id, 'requested_by' => $this->owner->id]);
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_operator' => true])->save();

        $this->actingAs($operator)->post(route('operator.deletion-requests.team.reject', $request), ['reason' => 'Not now'])->assertSessionHasNoErrors();
        $this->actingAs($operator)->post(route('operator.deletion-requests.team.approve', $request))->assertSessionHasErrors('status');

        $this->assertSame('rejected', $request->fresh()->status);
        $this->assertNotNull(Team::find($this->acme->id), 'a rejected request deletes nothing');
    }

    public function test_pages_carry_their_titles_landmarks_headings_and_labels(): void
    {
        $this->acme->forceFill(['infodot_team_uuid' => null])->save();
        $this->actingAs($this->owner);

        $this->get(route('trash'))->assertSee('<title>Trash · Dot.Files</title>', false);
        $this->get(route('files'))->assertSee('id="fx-records"', false);
        $this->get(route('teams.show', $this->acme))->assertSee('id="email"', false)->assertSee('Add team member');

        auth()->logout();
        $this->get('/privacy-policy')->assertSee('<main', false)->assertSee('<h1>Privacy policy</h1>', false);
    }
}
