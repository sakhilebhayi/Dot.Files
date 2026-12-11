<?php

namespace App\Console\Commands;

use App\Models\File;
use App\Models\FileFlag;
use App\Models\FileShare;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, what on its Dot.Files approvals desk waits for an owner or
 * administrator, and the figures for its Dot.Files card. Two things wait there: requests to share a file outside the company
 * (members ask, owners and administrators decide) and unusual activity flagged for review. Both are decided by the company's
 * owners and administrators, so every item goes to them ("approvers").
 *
 * The person a file would be shared with is outside the company: their address is never sent, only the file's name. Each report is the
 * company's whole current set ("complete"), so anything decided drops out on the next run. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'files:report-activity';

    protected $description = 'Send each linked company\'s share requests and flags to review to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team),
                        'complete' => true,
                        'summary' => $this->summary($team),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Files on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Files card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team): array
    {
        $waiting = $this->shares($team)->pending()->count();
        $flags = FileFlag::query()->open()->where('team_id', $team->id)->count();
        $outside = $this->shares($team)->active()->count();
        $expiring = $this->shares($team)->active()->where('expires_at', '<=', now()->addDays(7))->count();

        return [
            ['label' => 'Share requests waiting', 'count' => $waiting, 'tone' => $waiting > 0 ? 'attention' : 'normal', 'url' => route('approvals')],
            ['label' => 'Activity to review', 'count' => $flags, 'tone' => $flags > 0 ? 'warning' : 'normal', 'url' => route('approvals')],
            ['label' => 'Shared outside the company', 'count' => $outside, 'tone' => 'normal', 'url' => route('approvals')],
            ['label' => 'Shares ending this week', 'count' => $expiring, 'tone' => 'normal', 'url' => route('approvals')],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $names = fn (array $ids) => File::query()->withoutGlobalScopes()->whereIn('id', $ids)->pluck('name', 'id');

        $shares = $this->shares($team)->pending()->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get();
        $shareNames = $names($shares->pluck('file_id')->all());
        $items = $shares->map(fn (FileShare $share) => $this->item('share-'.$share->id,
            'Share request: '.($shareNames->get($share->file_id) ?? 'a file'), 'Asked on '.$share->created_at->format('j M'),
            'approval', 'high', CarbonImmutable::instance($share->created_at)));

        $flags = FileFlag::query()->open()->where('team_id', $team->id)->orderBy('created_at')->orderBy('id')->limit(self::LIMIT)->get();
        $flagNames = $names($flags->pluck('file_id')->all());
        $items = $items->concat($flags->map(fn (FileFlag $flag) => $this->item('flag-'.$flag->id,
            $flag->ruleLabel().': '.($flagNames->get($flag->file_id) ?? 'a file'), 'Flagged on '.$flag->created_at->format('j M'),
            'review', 'normal', CarbonImmutable::instance($flag->created_at))));

        return $items->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)->values()->all();
    }

    /**
     * Shares of the company's own files. File carries a team scope that only applies to a signed-in person, so the team is named here.
     *
     * @return Builder<FileShare>
     */
    private function shares(Team $team): Builder
    {
        return FileShare::query()->whereIn('file_id', File::query()->withoutGlobalScopes()->where('team_id', $team->id)->select('id'));
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $kind, string $priority, CarbonImmutable $at): array
    {
        return [
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => route('approvals'),
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => 'approvers',
        ];
    }
}
