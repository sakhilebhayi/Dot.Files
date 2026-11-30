<?php

namespace Tests\Feature;

use App\Http\Livewire\FileBrowser;
use App\Models\FileVersion;
use App\Models\Obj;
use App\Models\Team;
use App\Models\User;
use App\Services\FileVersions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * EA-6: the measured fixes stay in place. Large folders are drawn a page at a time over the whole sorted folder, the
 * lookup columns are indexed, and version content is streamed and hashed from disk. Response times themselves are
 * measured by tests/Performance/ResponseTimeBenchmarkTest.php, run on purpose.
 */
class PerformanceGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_large_folder_is_drawn_a_page_at_a_time_over_the_whole_folder(): void
    {
        Storage::fake('local');
        $owner = User::factory()->withPersonalTeam()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme', 'personal_team' => false]);
        $owner->switchTeam($team);
        $root = Obj::withoutGlobalScopes()->where('team_id', $team->id)->whereNull('parent_id')->firstOrFail();

        foreach (range(1, 150) as $i) {
            $obj = $team->objects()->make(['parent_id' => $root->id]);
            $obj->objectable()->associate($team->files()->create(['name' => sprintf('Doc %03d.txt', $i), 'size' => 1, 'path' => 'files/x'.$i]));
            $obj->save();
        }

        $this->actingAs($owner);
        $browser = Livewire::test(FileBrowser::class, ['object' => $root, 'ancestors' => collect()])->call('setView', 'list');

        $this->assertCount(150, $browser->instance()->results);
        $this->assertCount(100, $browser->instance()->visibleResults);
        $this->assertSame('Doc 001.txt', $browser->instance()->visibleResults->first()->objectable->name, 'sorted over the whole folder');
        $browser->assertSee('Showing 100 of 150 records.')->assertDontSee('Doc 101.txt');

        $browser->call('showMore')->assertSee('Doc 150.txt')->assertDontSee('Showing 100 of 150');
        $this->assertCount(150, $browser->instance()->visibleResults);
    }

    public function test_the_lookup_columns_are_indexed(): void
    {
        $indexes = fn (string $table) => collect(Schema::getIndexes($table))->pluck('columns')->map(fn ($c) => implode(',', $c))->all();

        $this->assertContains('uuid', $indexes('objects'));
        $this->assertContains('team_id,parent_id,trashed_at', $indexes('objects'));
        $this->assertContains('uuid', $indexes('files'));
        $this->assertContains('team_id,origin_platform,id', $indexes('files'));
        $this->assertContains('uuid', $indexes('folders'));
    }

    public function test_a_replaced_version_is_streamed_and_hashed_from_disk(): void
    {
        Storage::fake('local');
        $owner = User::factory()->withPersonalTeam()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme', 'personal_team' => false]);
        Storage::disk('local')->put($path = 'files/'.Str::random(8), 'first');
        $file = $team->files()->create(['name' => 'Plan.txt', 'size' => 5, 'path' => $path, 'mime' => 'text/plain']);

        $upload = UploadedFile::fake()->createWithContent('Plan v2.txt', str_repeat('second draft ', 1000));
        $version = app(FileVersions::class)->replaceFromUpload($file, $upload, $owner->id);

        $this->assertSame(strlen(str_repeat('second draft ', 1000)), (int) $version->size);
        $this->assertSame(hash('sha256', str_repeat('second draft ', 1000)), $version->checksum);
        $this->assertSame(str_repeat('second draft ', 1000), Storage::disk('local')->get($version->path));

        $restored = app(FileVersions::class)->restore($file->fresh(), FileVersion::where('file_id', $file->id)->where('version', 1)->firstOrFail(), $owner->id);
        $this->assertSame('first', Storage::disk('local')->get($restored->path));
        $this->assertSame(hash('sha256', 'first'), $restored->checksum);
    }
}
