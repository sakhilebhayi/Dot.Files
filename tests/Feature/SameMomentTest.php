<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Models\File;
use App\Models\FileShare;
use App\Models\Obj;
use App\Models\Team;
use App\Models\User;
use App\Services\Connect\PlatformFiling;
use App\Services\FileShareService;
use App\Services\FolderTree;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\TestCase;

/**
 * What the second of two people in the same moment gets. The moment itself, with six processes, is tests/fixtures/files-race.php.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $company;

    private File $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = User::factory()->create();
        $this->company = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Northwind', 'personal_team' => false]);
        $this->owner->forceFill(['current_team_id' => $this->company->id])->save();
        $this->actingAs($this->owner->fresh());
        $this->file = app(PlatformFiling::class)->store($this->company, 'docs', 'Lease.txt', 'text', null, null);
    }

    public function test_the_limit_of_people_holds_and_renewing_does_not_count(): void
    {
        for ($i = 0; $i < FileShare::MAX_ACTIVE_PER_FILE; $i++) {
            app(FileShareService::class)->share($this->owner, $this->file, "p{$i}@example.test", 7);
        }

        app(FileShareService::class)->share($this->owner, $this->file, 'p3@example.test', 30);
        $this->assertThrows(fn () => app(FileShareService::class)->share($this->owner, $this->file, 'late@example.test', 7), ValidationException::class);

        $this->assertSame(FileShare::MAX_ACTIVE_PER_FILE, FileShare::where('file_id', $this->file->id)->active()->count());
    }

    public function test_openings_are_counted_from_what_is_saved_not_from_what_was_read(): void
    {
        $share = app(FileShareService::class)->share($this->owner, $this->file, 'one@example.test', 7);
        $stale = FileShare::findOrFail($share->id);
        app(FileShareService::class)->opened($this->owner, $share);
        $first = $share->fresh()->first_opened_at;
        $this->travel(5)->minutes();
        app(FileShareService::class)->opened($this->owner, $stale);

        $this->assertSame(2, (int) $share->fresh()->open_count);
        $this->assertEquals($first, $share->fresh()->first_opened_at);
    }

    public function test_an_account_made_on_another_screen_a_moment_ago_is_used(): void
    {
        $uuid = '11111111-1111-4111-8111-111111111111';
        $made = app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);

        $this->assertTrue($made->is(app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid)));
        // The same address with another InfoDot identity is not the same person.
        $this->assertThrows(fn () => app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'Someone', '22222222-2222-4222-8222-222222222222'));
    }

    public function test_a_name_with_an_accent_is_another_folder(): void
    {
        $root = Obj::withoutGlobalScopes()->where('team_id', $this->company->id)->whereNull('parent_id')->firstOrFail();
        app(FolderTree::class)->make($this->company, $root, [['name' => 'Résumés', 'children' => []]]);

        $made = app(FolderTree::class)->make($this->company, $root, [['name' => 'Resumes', 'children' => []], ['name' => 'résumés', 'children' => []]]);

        $this->assertSame(['created' => 1, 'reused' => 1], $made);
    }

    /** On a database of its own: inside another transaction, as every other test here is, nothing is tried again. */
    public function test_a_change_the_database_ends_starts_again_and_is_saved(): void
    {
        config(['database.connections.turns' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('turns');

        try {
            Schema::create('things', function ($table) {
                $table->id();
                $table->string('name');
            });
            $thing = new class extends Model
            {
                protected $table = 'things';

                protected $guarded = [];

                public $timestamps = false;
            };
            $thing->fill(['name' => 'old'])->save();
            $tries = 0;

            TakeTurns::on($thing, function () use ($thing, &$tries) {
                $thing->update(['name' => 'new']);
                if (++$tries === 1) {
                    throw new QueryException('turns', 'update things', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }
            }, $thing);

            $this->assertSame(2, $tries);
            $this->assertSame('new', DB::table('things')->value('name'));
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('turns');
        }
    }
}
