<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\Obj;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * R-81 Phase 3: a document's page offers "Open in Dot.Sheet" when InfoDot's registry says Dot.Sheet opens that kind
 * of file from Dot.Files and the person may use Dot.Sheet in the file's company. The link carries the uuid only.
 * With Dot Connect off (the default) nothing is offered and InfoDot is not asked.
 */
class ConnectOpenInTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private FakeHub $hub;

    private User $user;

    private Team $acme;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Cache::flush();

        config([
            'scout.driver' => 'collection',
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'files',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => 'files-test-secret',
        ]);

        $this->hub = (new FakeHub)->install();
        $this->hub->platforms[0]['opens'] = [['from' => 'files', 'label' => 'Open in Dot.Sheet', 'extensions' => ['csv', 'xlsx', 'xls'], 'path' => '/open/files/{uuid}']];
        $this->hub->person(self::PERSON, self::ACME);
        $this->mayUse(['files', 'sheet']);

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->acme->users()->attach($this->user->id, ['role' => 'editor']);
        $this->user->switchTeam($this->acme);
        $this->actingAs($this->user);
    }

    /** @param  list<string>  $platforms */
    private function mayUse(array $platforms): void
    {
        $this->hub->people[self::PERSON]['companies'][0]['platforms'] = $platforms;
        Cache::flush();
    }

    private function fileIn(Team $team, string $name): File
    {
        Storage::disk('local')->put($path = 'files/'.Str::random(12), "a,b\n1,2\n");
        $file = $team->files()->create(['name' => $name, 'size' => 8, 'path' => $path, 'mime' => 'text/csv']);
        $root = Obj::withoutGlobalScopes()->where('team_id', $team->id)->whereNull('parent_id')->firstOrFail();
        $obj = $team->objects()->make(['parent_id' => $root->id]);
        $obj->objectable()->associate($file);
        $obj->save();

        return $file->refresh();
    }

    public function test_a_spreadsheet_file_offers_open_in_dot_sheet_with_only_its_uuid_in_the_link(): void
    {
        $file = $this->fileIn($this->acme, 'Sales 2026.CSV');

        $this->get('/o/'.$file->uuid)->assertOk()
            ->assertSee('Open in Dot.Sheet')
            ->assertSee('href="https://sheet.hub.test/open/files/'.$file->uuid.'"', false);
    }

    public function test_a_file_dot_sheet_does_not_open_offers_nothing(): void
    {
        $file = $this->fileIn($this->acme, 'Lease 2027.pdf');

        $this->get('/o/'.$file->uuid)->assertOk()->assertDontSee('Open in Dot.Sheet');
    }

    public function test_it_is_not_offered_when_the_person_may_not_use_dot_sheet_in_that_company(): void
    {
        $this->mayUse(['files']);
        $file = $this->fileIn($this->acme, 'Sales 2026.csv');

        $this->get('/o/'.$file->uuid)->assertOk()->assertDontSee('Open in Dot.Sheet');
    }

    public function test_with_connect_off_nothing_is_offered_and_infodot_is_not_asked(): void
    {
        config(['dotconnect.enabled' => false]);
        $file = $this->fileIn($this->acme, 'Sales 2026.csv');
        $before = count($this->hub->requests);

        $this->get('/o/'.$file->uuid)->assertOk()->assertDontSee('Open in Dot.Sheet');
        $this->assertCount($before, $this->hub->requests);
    }

    public function test_a_company_infodot_does_not_know_offers_nothing_and_the_page_still_opens(): void
    {
        $file = $this->fileIn($this->acme, 'Sales 2026.csv');
        $this->acme->forceFill(['infodot_team_uuid' => null])->save();

        $this->get('/o/'.$file->uuid)->assertOk()->assertSee('Sales 2026.csv')->assertDontSee('Open in Dot.Sheet');
    }

    public function test_a_document_in_the_trash_offers_nothing(): void
    {
        $file = $this->fileIn($this->acme, 'Sales 2026.csv');
        $file->obj()->withoutGlobalScope('team')->firstOrFail()->trash($this->user->id);

        $this->get('/o/'.$file->uuid)->assertOk()->assertDontSee('Open in Dot.Sheet');
    }
}
