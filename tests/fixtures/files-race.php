<?php

/*
 * Six processes share, file, open and save in the same company at the same moment. Everybody gets an answer they can understand, no limit is passed,
 * nothing happens twice and nothing is lost. The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Exceptions\VersionConflictException;
use App\Models\File;
use App\Models\FileShare;
use App\Models\Team;
use App\Models\User;
use App\Services\Connect\PlatformFiling;
use App\Services\FileShareService;
use App\Services\FileVersions;
use App\Services\FolderTree;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');
config(['filesystems.disks.local.root' => sys_get_temp_dir().'/files-race']);

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $owner = User::findOrFail($id['owner']);
    Auth::setUser($owner);
    $team = Team::findOrFail($id['team']);
    $file = File::withoutGlobalScopes()->findOrFail($id['file']);
    $share = isset($id['share']) ? FileShare::findOrFail($id['share']) : null;
    $shares = app(FileShareService::class);
    $run = match ($argv[1]) {
        'one' => fn () => $shares->share($owner, $file, 'one@example.test', 7),
        'limit' => fn () => $shares->share($owner, $file, "more{$n}@example.test", 7),
        'ask' => fn () => $shares->requestShare(User::findOrFail($id['member']), $file, 'asked@example.test', 7),
        'approve' => fn () => $shares->approve($owner, $share),
        'open' => fn () => $shares->opened($owner, $share),
        'save' => fn () => app(FileVersions::class)->replace($file, "text {$n}", 'text/plain', null, 'docs'),
        'based' => fn () => app(FileVersions::class)->replace($file, "text {$n}", 'text/plain', null, 'docs', expectedBase: $id['base']),
        'filed' => fn () => app(PlatformFiling::class)->store($team, 'docs', "Letter {$n}.txt", "Dear {$n}", null, null),
        'tree' => fn () => app(FolderTree::class)->make($team, $team->objects()->withoutGlobalScopes()->whereNull('parent_id')->firstOrFail(), [['name' => 'Staff', 'children' => ['Contracts', 'Leave']]]),
        'company' => fn () => app(SyncTeamsFromInfoDot::class)(User::findOrFail($id['people'][$n]), ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin', 'entitled' => true]], 'current_team_uuid' => $id['uuid']]),
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create("new{$id['team']}@example.test", 'New Person', $id['uuid']),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $run();
        echo 'fine';
    } catch (ValidationException|VersionConflictException|HttpException) {
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.2);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 260))), $all));
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said, string $found, array $want = ['fine' => 6]) use (&$bad): void {
    ksort($said);
    $ok = $ok && $said === $want;
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};

for ($round = 1; $round <= 3; $round++) {
    $owner = User::factory()->create(['email' => 'race-'.str()->uuid().'@example.test']);
    $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Race', 'personal_team' => false]);
    $owner->forceFill(['current_team_id' => $team->id])->save();
    $member = User::factory()->create(['email' => 'race-'.str()->uuid().'@example.test']);
    $team->users()->attach($member, ['role' => 'viewer']);
    Auth::setUser($owner->fresh());
    Storage::disk('local')->put($path = 'files/race-'.uniqid(), 'first');
    $file = $team->files()->create(['name' => 'Race.txt', 'size' => 5, 'mime' => 'text/plain', 'path' => $path, 'uploaded_by' => $owner->id]);
    $ids = ['owner' => $owner->id, 'member' => $member->id, 'team' => $team->id, 'file' => $file->id];
    $live = fn () => FileShare::where('file_id', $file->id)->active();

    $said = six('one', $ids);
    $say('one person given the file six times', $round, $live()->count() === 1, $said, $live()->count().' share');

    $said = six('ask', $ids);
    $found = FileShare::where('file_id', $file->id)->pending()->count();
    $say('one request made six times', $round, $found === 1, $said, "{$found} request");

    $share = FileShare::where('file_id', $file->id)->pending()->firstOrFail();
    $said = six('approve', $ids + ['share' => $share->id]);
    $found = DB::table('file_share_events')->where('share_id', $share->id)->where('event', 'approved')->count();
    $say('one request approved six times', $round, $found === 1, $said, "{$found} approval", ['fine' => 1, 'refused' => 5]);

    $said = six('open', $ids + ['share' => $share->id]);
    $found = (int) $share->fresh()->open_count;
    $say('opened by six', $round, $found === 6, $said, "counted {$found}");

    for ($i = $live()->count(); $i < FileShare::MAX_ACTIVE_PER_FILE - 2; $i++) {
        FileShare::create(['file_id' => $file->id, 'email' => "full{$i}@example.test", 'created_by' => $owner->id, 'expires_at' => now()->addDays(7)]);
    }
    $said = six('limit', $ids);
    $say('six more people with two places left', $round, $live()->count() === FileShare::MAX_ACTIVE_PER_FILE, $said, $live()->count().' people', ['fine' => 2, 'refused' => 4]);

    $said = six('save', $ids);
    $trail = DB::table('file_versions')->where('file_id', $file->id)->orderBy('version')->pluck('version')->map(fn ($v) => (int) $v)->all();
    $now = $file->fresh();
    $same = $now->path === DB::table('file_versions')->where('file_id', $file->id)->orderByDesc('version')->value('path') && Storage::disk('local')->exists($now->path);
    $say('six new versions of one file', $round, $trail === range(1, 7) && $same, $said, 'versions '.implode(' ', $trail).($same ? ', the file is the last one' : ', THE FILE IS NOT THE LAST ONE'));

    $said = six('based', $ids + ['base' => 7]);
    $found = (int) DB::table('file_versions')->where('file_id', $file->id)->max('version');
    $say('six changes made to the same version', $round, $found === 8, $said, "version {$found}", ['fine' => 1, 'refused' => 5]);

    $said = six('filed', $ids);
    $found = [DB::table('folders')->where('team_id', $team->id)->count() - 1, DB::table('files')->where('team_id', $team->id)->count() - 1];
    $say('six documents filed by another platform', $round, $found === [1, 6], $said, "{$found[1]} documents in {$found[0]} folder");

    $before = DB::table('folders')->where('team_id', $team->id)->count();
    $said = six('tree', $ids);
    $found = DB::table('folders')->where('team_id', $team->id)->count() - $before;
    $say('the same folders made by six', $round, $found === 3, $said, "{$found} folders");

    $people = array_map(fn () => User::factory()->create(['email' => 'race-'.str()->uuid().'@example.test'])->id, range(0, 5));
    $uuid = (string) str()->uuid();
    $said = six('company', $ids + ['people' => $people, 'uuid' => $uuid]);
    $new = DB::table('teams')->where('infodot_team_uuid', $uuid)->get();
    $found = $new->count() === 1 ? 1 + DB::table('team_user')->where('team_id', $new[0]->id)->count() : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $new->count()." company, {$found} people");

    $said = six('person', $ids + ['uuid' => (string) str()->uuid()]);
    $found = DB::table('users')->where('email', "new{$team->id}@example.test")->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account");
}
exit($bad === 0 ? 0 : 1);
