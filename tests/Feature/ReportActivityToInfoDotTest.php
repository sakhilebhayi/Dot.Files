<?php

namespace Tests\Feature;

use App\Models\File;
use App\Models\FileFlag;
use App\Models\Team;
use App\Models\User;
use App\Services\FileShareService;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of what waits on its Dot.Files approvals desk (share
 * requests and activity flagged for review) with its card figures, for its owners and administrators. No outside address is sent.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '55555555-5555-4555-8555-555555555555';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    private User $owner;

    private User $editor;

    private Team $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['scout.driver' => 'collection']);
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'files', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->acme = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->switchTeam($this->acme);
        $this->editor = User::factory()->withPersonalTeam()->create();
        $this->acme->users()->attach($this->editor, ['role' => 'editor']);
        $this->editor->switchTeam($this->acme);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function file(Team $team, string $name): File
    {
        Storage::disk('local')->put($path = 'files/'.Str::random(8), 'content');

        return $team->files()->create(['name' => $name, 'size' => 7, 'path' => $path]);
    }

    public function test_share_requests_and_flags_go_to_the_owners_without_the_outside_address(): void
    {
        $service = app(FileShareService::class);
        $contract = $this->file($this->acme, 'Contract.pdf');
        $plan = $this->file($this->acme, 'Plan.xlsx');
        Carbon::setTestNow('2026-12-07 09:00');
        $asked = $service->requestShare($this->editor, $contract, 'pat@rival.test', 14);
        $live = $service->share($this->owner, $plan, 'sam@partner.test', 3);
        $flag = FileFlag::create(['team_id' => $this->acme->id, 'file_id' => $plan->id, 'rule' => 'version-churn', 'evidence' => ['versions' => 12]]);
        FileFlag::create(['team_id' => $this->acme->id, 'file_id' => $plan->id, 'rule' => 'replace-then-trash', 'evidence' => [], 'status' => 'dismissed']);

        // Another company's request and flag never reach Acme's report.
        $boss = User::factory()->withPersonalTeam()->create();
        $rival = Team::forceCreate(['user_id' => $boss->id, 'name' => 'Rival', 'personal_team' => false]);
        $boss->switchTeam($rival);
        $theirs = $this->file($rival, 'Theirs.pdf');
        $clerk = User::factory()->withPersonalTeam()->create();
        $rival->users()->attach($clerk, ['role' => 'editor']);
        $clerk->switchTeam($rival);
        $service->requestShare($clerk->fresh(), $theirs, 'x@y.test', 7);
        FileFlag::create(['team_id' => $rival->id, 'file_id' => $theirs->id, 'rule' => 'version-churn', 'evidence' => []]);

        Carbon::setTestNow('2026-12-08 10:00');
        $this->artisan('files:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports, 'Only the linked company is reported');
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);
        $this->assertSame(['share-'.$asked->id, 'flag-'.$flag->id], array_column($report['items'], 'id'), 'The share request first, then the open flag');

        [$share, $review] = $report['items'];
        $this->assertSame(['Share request: Contract.pdf', 'approval', 'high', 'approvers'], [$share['title'], $share['kind'], $share['priority'], $share['audience']]);
        $this->assertSame(['Rapid content changes: Plan.xlsx', 'review'], [$review['title'], $review['kind']]);
        $this->assertSame(route('approvals'), $share['url']);
        $this->assertStringNotContainsString('rival.test', json_encode($report), 'No outside address is sent');
        $this->assertStringNotContainsString('partner.test', json_encode($report));

        $this->assertSame(['Share requests waiting' => 1, 'Activity to review' => 1, 'Shared outside the company' => 1, 'Shares ending this week' => 1],
            collect($report['summary'])->pluck('count', 'label')->all());
        $this->assertNotNull($live);
    }

    public function test_a_company_with_nothing_waiting_still_reports_its_figures(): void
    {
        $this->artisan('files:report-activity')->assertSuccessful();

        $this->assertSame([], $this->reports[0]['items']);
        $this->assertSame([0, 0, 0, 0], collect($this->reports[0]['summary'])->pluck('count')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        config(['dotconnect.enabled' => false]);
        $this->artisan('files:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('files:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'files:report-activity'));
        $this->assertNotNull($event, 'files:report-activity is scheduled');
        $this->assertSame('27 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
