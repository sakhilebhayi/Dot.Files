<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileLink;
use App\Models\FilePointer;
use App\Models\FileVersion;
use App\Models\Obj;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * R-81 Phase 2b: Dot.Files as the document service. Another platform works with a company's documents for the person
 * using it, with a pass InfoDot issued in that person's name; the person's own place in the company decides the rest.
 */
class ConnectDocumentServiceTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private const BASE = '/api/connect/v1/documents';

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
        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = $this->company(self::ACME, 'Acme');
        $this->acme->users()->attach($this->user->id, ['role' => 'editor']);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function company(string $uuid, string $name): Team
    {
        return Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
    }

    /** A pass from another platform acting for the person in a company. */
    private function pass(string $scope = 'documents.read documents.write', string $caller = 'sheet', ?string $company = self::ACME, ?string $person = self::PERSON, array $claims = []): string
    {
        return $this->hub->pass($claims + ['azp' => $caller, 'use' => 'on_behalf', 'sub' => $person, 'company' => $company, 'role' => 'editor', 'infodot_role' => 'member', 'scope' => $scope]);
    }

    /** A file in a company's library, filed by a person in the workspace. */
    private function fileIn(Team $team, string $name = 'Lease 2027.pdf', string $content = 'the lease'): File
    {
        Storage::disk('local')->put($path = 'files/'.Str::random(12), $content);
        $file = $team->files()->create(['name' => $name, 'size' => strlen($content), 'path' => $path, 'mime' => 'text/plain']);
        $root = Obj::withoutGlobalScopes()->where('team_id', $team->id)->whereNull('parent_id')->firstOrFail();
        $obj = $team->objects()->make(['parent_id' => $root->id]);
        $obj->objectable()->associate($file);
        $obj->save();

        return $file->refresh();
    }

    private function ask(string $method, string $path, array $body = [], ?string $pass = null, array $headers = []): TestResponse
    {
        $this->flushHeaders();

        return $this->withHeaders(['Authorization' => 'Bearer '.($pass ?? $this->pass())] + $headers)->json($method, self::BASE.$path, $body);
    }

    private function write(string $method, string $path, array $body = [], ?string $pass = null, ?string $key = null): TestResponse
    {
        return $this->ask($method, $path, $body, $pass, ['Idempotency-Key' => $key ?? 'key-'.Str::random(12)]);
    }

    // ---- who may come in ---------------------------------------------------------------------------

    public function test_with_connect_off_the_routes_do_not_exist(): void
    {
        config(['dotconnect.enabled' => false]);

        $this->ask('GET', '/')->assertNotFound();
        $this->write('POST', '/', ['name' => 'a.txt', 'content_b64' => base64_encode('x')])->assertNotFound();
    }

    public function test_a_request_without_a_pass_or_with_a_platforms_own_pass_is_refused(): void
    {
        $this->flushHeaders();
        $this->getJson(self::BASE)->assertUnauthorized();

        $own = $this->hub->pass(['azp' => 'sheet', 'scope' => 'documents.read']);
        $this->ask('GET', '/', pass: $own)->assertForbidden()->assertJsonPath('error', 'insufficient_scope');
    }

    public function test_the_scope_is_a_ceiling_reading_does_not_allow_writing(): void
    {
        $file = $this->fileIn($this->acme);
        $readOnly = $this->pass('documents.read');

        $this->ask('GET', '/'.$file->uuid, pass: $readOnly)->assertOk();
        $this->write('POST', '/', ['name' => 'a.txt', 'content_b64' => base64_encode('x')], $readOnly)->assertForbidden()->assertJsonPath('error', 'insufficient_scope');
        $this->write('PUT', '/'.$file->uuid.'/links', ['record_type' => 'workbook', 'record_uuid' => 'w-1', 'label' => 'Q4'], $readOnly)->assertForbidden();
    }

    public function test_a_person_who_is_not_in_the_company_here_gets_nothing(): void
    {
        $globex = $this->company(self::GLOBEX, 'Globex');
        $secret = $this->fileIn($globex, 'Payroll.pdf');
        $this->hub->people[self::PERSON] = ['person' => ['uuid' => self::PERSON, 'status' => 'active', 'name' => 'Ada'], 'active_company_uuid' => null, 'companies' => []];
        $pass = $this->pass(company: self::GLOBEX);

        $this->ask('GET', '/', pass: $pass)->assertForbidden()->assertJsonPath('error', 'no_access');
        $this->ask('GET', '/'.$secret->uuid.'/content', pass: $pass)->assertForbidden();
        $this->write('POST', '/', ['name' => 'a.txt', 'content_b64' => base64_encode('x')], $pass)->assertForbidden();
        $this->assertSame(0, DB::table('platform_file_events')->count());
    }

    public function test_a_person_infodot_has_since_added_is_let_in_after_one_look(): void
    {
        $globex = $this->company(self::GLOBEX, 'Globex');
        $this->fileIn($globex, 'Handbook.pdf');
        $this->hub->people[self::PERSON] = ['person' => ['uuid' => self::PERSON, 'status' => 'active', 'name' => 'Ada'], 'active_company_uuid' => self::GLOBEX, 'companies' => [
            ['uuid' => self::ACME, 'name' => 'Acme', 'personal' => false, 'role' => 'editor', 'infodot_role' => 'member', 'access' => ['allowed' => true, 'reason' => null]],
            ['uuid' => self::GLOBEX, 'name' => 'Globex', 'personal' => false, 'role' => 'editor', 'infodot_role' => 'member', 'access' => ['allowed' => true, 'reason' => null]],
        ]];

        $this->ask('GET', '/', pass: $this->pass(company: self::GLOBEX))->assertOk()->assertJsonPath('documents.0.name', 'Handbook.pdf');
        $this->assertTrue($this->user->fresh()->belongsToTeam($globex));
    }

    public function test_when_infodot_cannot_be_asked_about_someone_new_the_answer_is_not_yet(): void
    {
        $this->company(self::GLOBEX, 'Globex');
        $pass = $this->pass(company: self::GLOBEX);
        $this->ask('GET', '/', pass: $this->pass())->assertOk(); // the signing keys are known before InfoDot goes quiet
        $this->hub->down = true;

        $this->ask('GET', '/', pass: $pass)->assertStatus(503)->assertJsonPath('error', 'access_unconfirmed');
    }

    public function test_a_company_or_person_unknown_here_learns_nothing(): void
    {
        $this->ask('GET', '/', pass: $this->pass(company: (string) Str::uuid()))->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->ask('GET', '/', pass: $this->pass(person: (string) Str::uuid()))->assertForbidden();
    }

    // ---- browse and read -------------------------------------------------------------------------

    public function test_the_library_lists_the_companys_files_in_use_newest_first(): void
    {
        $old = $this->fileIn($this->acme, 'Lease 2027.pdf');
        $new = $this->fileIn($this->acme, 'Budget.csv');
        $trashed = $this->fileIn($this->acme, 'Old draft.txt');
        Obj::withoutGlobalScopes()->where('objectable_type', 'file')->where('objectable_id', $trashed->id)->firstOrFail()->trash(null);
        $this->fileIn($this->company(self::GLOBEX, 'Globex'), 'Rival plans.pdf');
        $this->fileIn($this->user->personalTeam(), 'My notes.txt');

        $response = $this->ask('GET', '/')->assertOk()->assertJsonPath('company_uuid', self::ACME)->assertJsonCount(2, 'documents');

        $this->assertSame([(string) $new->uuid, (string) $old->uuid], array_column($response->json('documents'), 'uuid'));
        $response->assertJsonPath('documents.0.kind', 'file')->assertJsonPath('documents.0.type', 'sheet')
            ->assertJsonPath('documents.1.open_url', url('/o/'.$old->uuid))->assertJsonPath('next_before', null);
        $this->assertStringNotContainsString('path', json_encode(array_keys($response->json('documents.0'))));
    }

    public function test_search_and_paging(): void
    {
        foreach (['Lease 2027.pdf', 'Lease 2026.pdf', 'Budget.csv'] as $name) {
            $this->fileIn($this->acme, $name);
        }

        $this->ask('GET', '/?search=lease')->assertOk()->assertJsonCount(2, 'documents');
        $this->ask('GET', '/?search='.urlencode('100%'))->assertOk()->assertJsonCount(0, 'documents');

        $first = $this->ask('GET', '/?limit=2')->assertOk()->assertJsonCount(2, 'documents');
        $this->assertNotNull($first->json('next_before'));
        $this->ask('GET', '/?limit=2&before='.$first->json('next_before'))->assertOk()->assertJsonCount(1, 'documents')->assertJsonPath('next_before', null);
    }

    public function test_one_document_and_its_content(): void
    {
        $file = $this->fileIn($this->acme, 'Lease 2027.pdf', 'the lease');

        $this->ask('GET', '/'.$file->uuid)->assertOk()->assertJsonPath('name', 'Lease 2027.pdf')->assertJsonPath('version', 1)->assertJsonPath('used_in', []);

        $content = $this->ask('GET', '/'.$file->uuid.'/content')->assertOk()->assertHeader('X-Dot-Document-Version', '1');
        $this->assertSame('the lease', $content->streamedContent() ?: file_get_contents($content->baseResponse->getFile()->getPathname()));
        $this->assertStringContainsString('no-store', (string) $content->headers->get('Cache-Control'));

        $event = DB::table('platform_file_events')->first();
        $this->assertSame(['sheet', 'fetched', $this->user->id], [$event->platform, $event->event, (int) $event->user_id]);
    }

    public function test_another_companys_document_a_trashed_one_and_a_made_up_one_all_look_the_same(): void
    {
        $theirs = $this->fileIn($this->company(self::GLOBEX, 'Globex'), 'Rival plans.pdf');
        $trashed = $this->fileIn($this->acme, 'Old draft.txt');
        Obj::withoutGlobalScopes()->where('objectable_type', 'file')->where('objectable_id', $trashed->id)->firstOrFail()->trash(null);

        foreach ([$theirs->uuid, $trashed->uuid, (string) Str::uuid()] as $uuid) {
            $this->ask('GET', '/'.$uuid)->assertNotFound()->assertExactJson(['error' => 'not_found']);
            $this->ask('GET', '/'.$uuid.'/content')->assertNotFound()->assertExactJson(['error' => 'not_found']);
            $this->write('POST', '/'.$uuid.'/versions', ['content_b64' => base64_encode('x')])->assertNotFound();
            $this->write('PUT', '/'.$uuid.'/links', ['record_type' => 'workbook', 'record_uuid' => 'w-1', 'label' => 'Q4'])->assertNotFound();
        }
    }

    // ---- file and add versions ---------------------------------------------------------------------

    public function test_a_platform_files_a_document_in_the_persons_name(): void
    {
        $response = $this->write('POST', '/', ['name' => '../Q4 export.csv', 'content_b64' => base64_encode("a,b\n1,2\n")])->assertCreated()
            ->assertJsonPath('name', 'Q4 export.csv')->assertJsonPath('filed_by', 'sheet');

        $file = File::withoutGlobalScopes()->where('uuid', $response->json('uuid'))->firstOrFail();
        $this->assertSame([$this->acme->id, $this->user->id, 'sheet'], [$file->team_id, (int) $file->uploaded_by, $file->origin_platform]);
        $this->assertSame("a,b\n1,2\n", Storage::disk('local')->get($file->path));

        $folder = Obj::withoutGlobalScopes()->where('objectable_type', 'file')->where('objectable_id', $file->id)->firstOrFail()->parent()->withoutGlobalScopes()->first();
        $this->assertSame('Dot.Sheet', $folder->objectable()->withoutGlobalScopes()->first()->name);
        $this->ask('GET', '/')->assertJsonPath('documents.0.uuid', (string) $file->uuid);
    }

    public function test_what_cannot_be_filed_is_refused_and_leaves_nothing_behind(): void
    {
        $this->write('POST', '/', ['name' => 'run.exe', 'content_b64' => base64_encode('x')])->assertStatus(422)->assertJsonPath('error', 'unsupported_format');
        $this->write('POST', '/', ['name' => 'a.txt', 'content_b64' => '***'])->assertStatus(422)->assertJsonPath('error', 'invalid_content');
        $this->write('POST', '/', ['content_b64' => base64_encode('x')])->assertStatus(422)->assertJsonPath('error', 'invalid_request');

        $this->assertSame(0, File::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('files'));
    }

    public function test_a_write_needs_an_idempotency_key_and_the_same_key_is_done_once(): void
    {
        $body = ['name' => 'Q4.csv', 'content_b64' => base64_encode('a,b')];

        $this->ask('POST', '/', $body)->assertStatus(400)->assertJsonPath('error', 'idempotency_key_required');

        $first = $this->write('POST', '/', $body, key: 'export-0001')->assertCreated();
        $again = $this->write('POST', '/', $body, key: 'export-0001')->assertCreated()->assertHeader('Idempotent-Replay', 'true');

        $this->assertSame($first->json('uuid'), $again->json('uuid'));
        $this->assertSame(1, File::withoutGlobalScopes()->count());

        // The same key from another platform, or for another person, is a different piece of work.
        $this->write('POST', '/', $body, $this->pass(caller: 'finance'), 'export-0001')->assertCreated()->assertHeaderMissing('Idempotent-Replay');
        $this->assertSame(2, File::withoutGlobalScopes()->count());
    }

    public function test_new_content_becomes_a_new_version_in_the_persons_name(): void
    {
        $file = $this->fileIn($this->acme, 'Budget.csv', 'v1');
        $filedByPerson = $file->origin_platform;

        $this->write('POST', '/'.$file->uuid.'/versions', ['content_b64' => base64_encode('v2'), 'base_version' => 1])->assertCreated()->assertJsonPath('version', 2);

        $latest = FileVersion::where('file_id', $file->id)->orderByDesc('version')->firstOrFail();
        $this->assertSame([2, $this->user->id, 'sheet', 'replaced'], [(int) $latest->version, (int) $latest->created_by, $latest->origin_platform, $latest->action]);
        $this->assertSame('v2', Storage::disk('local')->get($file->fresh()->path));
        $this->assertSame('v1', Storage::disk('local')->get(FileVersion::where('file_id', $file->id)->where('version', 1)->firstOrFail()->path), 'the earlier content stays');
        $this->assertSame($filedByPerson, $file->fresh()->origin_platform, 'who filed it does not change');
    }

    public function test_a_version_built_on_stale_content_is_refused(): void
    {
        $file = $this->fileIn($this->acme, 'Budget.csv', 'v1');
        $this->write('POST', '/'.$file->uuid.'/versions', ['content_b64' => base64_encode('v2'), 'base_version' => 1])->assertCreated();

        $this->write('POST', '/'.$file->uuid.'/versions', ['content_b64' => base64_encode('mine'), 'base_version' => 1])
            ->assertStatus(409)->assertJsonPath('error', 'version_conflict')->assertJsonPath('current_version', 2);
        $this->assertSame('v2', Storage::disk('local')->get($file->fresh()->path));
    }

    // ---- references and pointers -------------------------------------------------------------------

    public function test_a_record_elsewhere_can_say_it_uses_a_document_and_stop_saying_so(): void
    {
        $file = $this->fileIn($this->acme);
        $record = ['record_type' => 'workbook', 'record_uuid' => 'wb-1'];

        $this->write('PUT', '/'.$file->uuid.'/links', $record + ['label' => 'Q4 forecast'])->assertCreated()->assertJsonPath('relation', 'attached');
        $this->write('PUT', '/'.$file->uuid.'/links', $record + ['label' => 'Q4 forecast (final)'])->assertOk();
        $this->write('PUT', '/'.$file->uuid.'/links', ['record_type' => 'invoice', 'record_uuid' => 'inv-104', 'label' => 'Invoice 104'], $this->pass(caller: 'finance'))->assertCreated();

        $this->ask('GET', '/'.$file->uuid)->assertJsonCount(2, 'used_in')->assertJsonPath('used_in.0.label', 'Q4 forecast (final)')->assertJsonPath('used_in.1.platform', 'finance');

        // A platform removes only its own references.
        $this->write('DELETE', '/'.$file->uuid.'/links', ['record_type' => 'invoice', 'record_uuid' => 'inv-104'])->assertOk()->assertJsonPath('removed', 0);
        $this->write('DELETE', '/'.$file->uuid.'/links', $record)->assertOk()->assertJsonPath('removed', 1);
        $this->assertSame(['finance'], FileLink::pluck('platform')->all());
    }

    public function test_the_documents_page_shows_where_it_is_used(): void
    {
        $file = $this->fileIn($this->acme);
        $this->write('PUT', '/'.$file->uuid.'/links', ['record_type' => 'invoice', 'record_uuid' => 'inv-104', 'label' => 'Invoice 104'], $this->pass(caller: 'finance'))->assertCreated();
        $this->flushHeaders();
        config(['dotconnect.enabled' => false, 'ecosystem.entitlement_check' => false]);

        $this->actingAs($this->user->fresh())->get('/o/'.$file->uuid)->assertOk()->assertSee('Used in')->assertSee('Invoice 104')->assertSee('Dot.Finance');

        $plain = $this->fileIn($this->acme, 'Unused.txt');
        $this->actingAs($this->user->fresh())->get('/o/'.$plain->uuid)->assertOk()->assertDontSee('Used in');
    }

    public function test_references_go_when_the_document_goes(): void
    {
        $file = $this->fileIn($this->acme);
        $this->write('PUT', '/'.$file->uuid.'/links', ['record_type' => 'workbook', 'record_uuid' => 'wb-1', 'label' => 'Q4'])->assertCreated();

        Obj::withoutGlobalScopes()->where('objectable_type', 'file')->where('objectable_id', $file->id)->firstOrFail()->delete();

        $this->assertSame(0, FileLink::count());
    }

    public function test_a_document_that_lives_elsewhere_is_listed_by_title_and_place(): void
    {
        $pointer = ['type' => 'workbook', 'uuid' => 'wb-1', 'title' => 'Q4 forecast', 'path' => '/workbooks/wb-1'];

        $this->write('PUT', '/pointers', $pointer)->assertCreated()->assertJsonPath('kind', 'pointer')
            ->assertJsonPath('open_url', rtrim((string) config('ecosystem.platforms.sheet.url'), '/').'/workbooks/wb-1');
        $this->write('PUT', '/pointers', ['title' => 'Q4 forecast v2'] + $pointer)->assertOk();

        $this->assertSame(1, FilePointer::count());
        $this->ask('GET', '/?search=forecast')->assertOk()->assertJsonCount(0, 'documents')->assertJsonPath('pointers.0.name', 'Q4 forecast v2')->assertJsonPath('pointers.0.platform', 'sheet');

        // Another platform cannot remove it; the one that listed it can.
        $this->write('DELETE', '/pointers', ['type' => 'workbook', 'uuid' => 'wb-1'], $this->pass(caller: 'finance'))->assertJsonPath('removed', 0);
        $this->write('DELETE', '/pointers', ['type' => 'workbook', 'uuid' => 'wb-1'])->assertJsonPath('removed', 1);
    }

    public function test_a_pointer_never_carries_an_address_of_the_callers_choosing(): void
    {
        foreach (['https://evil.test/x', '//evil.test/x', '/a/../../b', 'workbooks/1', '/x?next=https://evil.test'] as $path) {
            $this->write('PUT', '/pointers', ['type' => 'workbook', 'uuid' => 'wb-1', 'title' => 'T', 'path' => $path])->assertStatus(422);
        }

        $this->assertSame(0, FilePointer::count());
    }

    // ---- the routes every platform shares ----------------------------------------------------------

    public function test_summary_gives_counts_only(): void
    {
        $this->fileIn($this->acme, 'Lease 2027.pdf', '12345');
        $this->fileIn($this->acme, 'Budget.csv', '123');
        $service = $this->hub->pass(['azp' => 'analytics', 'scope' => 'summary.read']);

        $this->flushHeaders();
        $response = $this->withToken($service)->getJson('/api/connect/v1/summary?company='.self::ACME)->assertOk()
            ->assertJsonPath('summary.documents', 2)->assertJsonPath('summary.bytes', 8);
        $this->assertStringNotContainsString('Lease', $response->getContent());

        $this->flushHeaders();
        $this->withToken($service)->getJson('/api/connect/v1/summary?company='.Str::uuid())->assertNotFound();
    }

    public function test_records_and_open_answer_for_the_person_only(): void
    {
        $file = $this->fileIn($this->acme, 'Lease 2027.pdf');
        $theirs = $this->fileIn($this->company(self::GLOBEX, 'Globex'), 'Rival plans.pdf');
        $pass = $this->pass('records.read');

        $this->flushHeaders();
        $this->withToken($pass)->getJson('/api/connect/v1/records?type=file&search=lease')->assertOk()
            ->assertExactJson(['company_uuid' => self::ACME, 'records' => [['uuid' => (string) $file->uuid, 'type' => 'file', 'label' => 'Lease 2027.pdf']]]);
        $this->withToken($pass)->getJson('/api/connect/v1/records?type=invoice')->assertStatus(400);

        $this->withToken($pass)->getJson('/api/connect/v1/open?type=file&uuid='.$file->uuid)->assertOk()->assertJsonPath('url', url('/o/'.$file->uuid));
        $this->withToken($pass)->getJson('/api/connect/v1/open?type=file&uuid='.$theirs->uuid)->assertNotFound();
    }

    public function test_the_older_platform_file_api_still_reaches_only_what_the_platform_filed(): void
    {
        $response = $this->write('POST', '/', ['name' => 'Q4.csv', 'content_b64' => base64_encode('a,b')])->assertCreated();
        $byPerson = $this->fileIn($this->acme, 'Lease 2027.pdf');

        $this->assertSame(['sheet'], File::withoutGlobalScopes()->whereNotNull('origin_platform')->pluck('origin_platform')->all());
        $this->assertNull($byPerson->origin_platform);
        $this->assertNotNull($response->json('uuid'));
    }
}
