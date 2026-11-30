<?php

namespace Tests\Performance;

use App\Http\Livewire\FileBrowser;
use App\Http\Livewire\FileSearch;
use App\Models\Obj;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * EA-6 (M-01): measured response times at 1k, 10k and 50k documents in one company, on SQLite (the production
 * engine). Not part of the default suite; run on purpose:
 *
 *   php -d memory_limit=-1 vendor/bin/phpunit tests/Performance --filter benchmark
 *
 * Requests run in-process (no network, no web server), so the figures are the application's own cost: database work,
 * rendering and framework overhead. Each figure is the median of 5 runs after one warm-up, with the query count.
 * 20% of the documents sit in one folder, the worst case for a folder listing; the rest are spread over 50 folders.
 */
class ResponseTimeBenchmark extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    /** @var array<string, string> */
    private array $refs = [];

    /** @return array<string, array{0: int}> */
    public static function sizes(): array
    {
        return ['1k documents' => [1000], '10k documents' => [10000], '50k documents' => [50000]];
    }

    #[DataProvider('sizes')]
    public function test_benchmark(int $documents): void
    {
        $this->seedCompany($documents);
        $this->actingAs($this->owner);
        config(['ecosystem.platform_secrets' => ['docs' => 'bench-secret']]);

        $rows = [
            'GET /files (root: 50 folders)' => fn () => $this->get('/files')->assertOk(),
            'GET /files?uuid= (folder with 20%)' => fn () => $this->get('/files?uuid='.$this->refs['big'])->assertOk(),
            'workspace search "invoice"' => fn () => Livewire::test(FileBrowser::class, ['object' => Obj::whereKey($this->refs['root_id'])->first(), 'ancestors' => collect()])->set('query', 'invoice'),
            'top-bar search "invoice 4"' => fn () => Livewire::test(FileSearch::class)->set('query', 'invoice 4'),
            'GET /o/{uuid} (document page)' => fn () => $this->get('/o/'.$this->refs['file'])->assertOk(),
            'GET /approvals' => fn () => $this->get('/approvals')->assertOk(),
            'GET /trash' => fn () => $this->get('/trash')->assertOk(),
            'platform API meta' => fn () => $this->signed('/api/platform/files/meta', ['team_uuid' => $this->team->infodot_team_uuid, 'uuid' => $this->refs['file']])->assertOk(),
            'platform API list (first page)' => fn () => $this->signed('/api/platform/files/list', ['team_uuid' => $this->team->infodot_team_uuid])->assertOk(),
        ];

        $report = [];
        foreach ($rows as $label => $call) {
            $call();
            $times = [];
            $queries = 0;
            foreach (range(1, 5) as $i) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $start = hrtime(true);
                $call();
                $times[] = (hrtime(true) - $start) / 1e6;
                $queries = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
            sort($times);
            $report[] = sprintf('| %s | %s | %.1f ms | %d |', number_format($documents), $label, $times[2], $queries);
        }

        fwrite(STDERR, "\n".implode("\n", $report)."\n");
        $this->assertTrue(true);
    }

    private function signed(string $path, array $payload)
    {
        $body = json_encode($payload);
        $at = time();

        return $this->call('POST', $path, [], [], [], [
            'HTTP_X-DOT-PLATFORM' => 'docs', 'HTTP_X-DOT-TIMESTAMP' => (string) $at,
            'HTTP_X-DOT-SIGNATURE' => 'sha256='.hash_hmac('sha256', $at.'.'.$body, 'bench-secret'), 'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    private function seedCompany(int $documents): void
    {
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->team = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Bench Co', 'personal_team' => false, 'infodot_team_uuid' => (string) Str::uuid()]);
        $this->owner->switchTeam($this->team);
        $root = Obj::withoutGlobalScopes()->where('team_id', $this->team->id)->whereNull('parent_id')->firstOrFail();
        $this->refs['root_id'] = (string) $root->id;
        $now = now()->toDateTimeString();

        $folderIds = [];
        foreach (range(0, 50) as $n) {
            $folderId = DB::table('folders')->insertGetId(['team_id' => $this->team->id, 'name' => $n === 0 ? 'Archive' : "Folder $n", 'uuid' => (string) Str::uuid(), 'created_at' => $now, 'updated_at' => $now]);
            $uuid = (string) Str::uuid();
            $folderIds[] = DB::table('objects')->insertGetId(['team_id' => $this->team->id, 'parent_id' => $root->id, 'objectable_type' => 'folder', 'objectable_id' => $folderId, 'uuid' => $uuid, 'search_text' => 'bench co / '.($n === 0 ? 'archive' : "folder $n"), 'created_at' => $now, 'updated_at' => $now]);
            if ($n === 0) {
                $this->refs['big'] = $uuid;
            }
        }

        foreach (array_chunk(range(1, $documents), 500) as $chunk) {
            $files = [];
            foreach ($chunk as $i) {
                $files[] = ['team_id' => $this->team->id, 'name' => ($i % 10 === 0 ? 'Invoice ' : 'Report ').$i.'.pdf', 'size' => 1000 + $i, 'mime' => 'application/pdf', 'path' => 'files/bench-'.$i, 'uuid' => (string) Str::uuid(), 'uploaded_by' => $this->owner->id, 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('files')->insert($files);
            $ids = DB::table('files')->where('team_id', $this->team->id)->orderByDesc('id')->limit(count($files))->pluck('name', 'id')->all();
            $objects = [];
            foreach ($ids as $id => $name) {
                $parent = $id % 5 === 0 ? $folderIds[0] : $folderIds[1 + ($id % 50)];
                $objects[] = ['team_id' => $this->team->id, 'parent_id' => $parent, 'objectable_type' => 'file', 'objectable_id' => $id, 'uuid' => (string) Str::uuid(), 'search_text' => 'bench co / folder / '.mb_strtolower($name), 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('objects')->insert($objects);
        }

        // Every tenth document was filed by a platform, so the platform API has a realistic share to page through.
        DB::table('files')->where('team_id', $this->team->id)->whereRaw('id % 10 = 3')->update(['origin_platform' => 'docs']);
        $this->refs['file'] = (string) DB::table('files')->where('team_id', $this->team->id)->where('origin_platform', 'docs')->orderBy('id')->value('uuid');
    }
}
