<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileLink;
use App\Models\Folder;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * InfoDot knowledge to execution, Phase 3 (Files): InfoDot saves an approved business process as a procedure document in
 * the company's library, in the approver's name, through the existing document service. This is the contract InfoDot's
 * ProcessDocuments relies on: one document per key, later approvals as new versions, "Used in" naming the process, and
 * a person without a place in the company refused.
 */
class InfoDotProcedureDocumentTest extends TestCase
{
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const PROCESS = '33333333-3333-4333-8333-333333333333';

    private const BASE = '/api/connect/v1/documents';

    private FakeHub $hub;

    private User $user;

    private Team $acme;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Cache::flush();
        config(['scout.driver' => 'collection', 'dotconnect.enabled' => true, 'dotconnect.platform' => 'files', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => 'files-test-secret']);

        $this->hub = (new FakeHub)->install();
        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        $this->acme = Team::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->acme->users()->attach($this->user->id, ['role' => 'editor']);
    }

    /** The pass InfoDot signs for the person who approved the version: InfoDot itself is the caller. */
    private function pass(string $person = self::PERSON): string
    {
        return $this->hub->pass(['azp' => 'infodot', 'use' => 'on_behalf', 'sub' => $person, 'company' => self::ACME, 'role' => 'owner', 'infodot_role' => 'owner', 'scope' => 'documents.write']);
    }

    private function send(string $method, string $path, array $body, ?string $key, ?string $pass = null): TestResponse
    {
        $this->flushHeaders();

        return $this->withHeaders(['Authorization' => 'Bearer '.($pass ?? $this->pass())] + ($key ? ['Idempotency-Key' => $key] : []))
            ->json($method, self::BASE.$path, $body);
    }

    private function procedure(string $text = "Taking on a new client\n\n1. Send the welcome letter\n"): array
    {
        return ['name' => 'Taking on a new client (procedure).txt', 'folder' => 'Procedures', 'content_b64' => base64_encode($text)];
    }

    public function test_infodot_files_a_procedure_once_in_the_approvers_name_and_shows_where_it_came_from(): void
    {
        $key = 'infodot:process:'.self::PROCESS.':v1:new';

        $first = $this->send('POST', '', $this->procedure(), $key)->assertCreated()->assertJsonPath('version', 1)->assertJsonPath('filed_by', 'infodot');
        $this->send('POST', '', $this->procedure(), $key)->assertCreated()->assertHeader('Idempotent-Replay', 'true')->assertJsonPath('uuid', $first->json('uuid'));

        $file = File::query()->sole();
        $this->assertSame('Taking on a new client (procedure).txt', $file->name);
        $this->assertSame('text/plain', $file->mime);
        $this->assertSame('Procedures', Folder::query()->where('team_id', $this->acme->id)->where('name', 'Procedures')->value('name'));

        $this->send('PUT', '/'.$file->uuid.'/links', ['record_type' => 'business_process', 'record_uuid' => self::PROCESS, 'relation' => 'procedure', 'label' => 'Taking on a new client'], null)->assertCreated();
        $this->send('PUT', '/'.$file->uuid.'/links', ['record_type' => 'business_process', 'record_uuid' => self::PROCESS, 'relation' => 'procedure', 'label' => 'Taking on a new client'], null)->assertOk();
        $this->assertSame(1, FileLink::query()->count());

        $this->actingAs($this->user)->get('/o/'.$file->uuid)->assertOk()
            ->assertSee('Used in')->assertSee('InfoDot')->assertSee('business process')->assertSee('Send the welcome letter');
    }

    public function test_a_later_approval_is_the_next_version_of_the_same_document(): void
    {
        $uuid = $this->send('POST', '', $this->procedure(), 'infodot:process:'.self::PROCESS.':v1:new')->assertCreated()->json('uuid');

        $this->send('POST', '/'.$uuid.'/versions', ['content_b64' => base64_encode("Version 2\n")], 'infodot:process:'.self::PROCESS.':v2:next')
            ->assertCreated()->assertJsonPath('version', 2)->assertJsonPath('uuid', $uuid);

        $this->assertSame(1, File::query()->count());
        $this->assertSame("Version 2\n", Storage::disk('local')->get(File::query()->sole()->path));
    }

    public function test_someone_without_a_place_in_the_company_is_refused(): void
    {
        $stranger = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        User::factory()->create(['infodot_user_uuid' => $stranger]);
        $this->hub->people[$stranger] = ['person' => ['uuid' => $stranger, 'status' => 'active', 'name' => 'Sam'], 'active_company_uuid' => null, 'companies' => []];

        $this->send('POST', '', $this->procedure(), 'infodot:process:'.self::PROCESS.':v1:new', $this->pass($stranger))
            ->assertForbidden()->assertJsonPath('error', 'no_access');
        $this->assertSame(0, File::query()->count());
    }
}
