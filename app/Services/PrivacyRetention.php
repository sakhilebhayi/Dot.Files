<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Removes personal information that has outlived its purpose (EA-4, POPIA s14), by the periods in config/privacy.php.
 * Like the trash purge it needs no cron: it runs at most once a day from the app's own traffic, after a response, and
 * files:prune-records runs the same code by hand. Each table is pruned in bounded batches.
 */
class PrivacyRetention
{
    private const SWEEP_KEY = 'files:privacy-retention:last-sweep';

    private const SWEEP_EVERY = 86400;

    private const BATCH = 1000;

    /** @return array<string, int> rows removed per record type */
    public function prune(): array
    {
        $months = (array) config('privacy.retention_months');
        $before = fn (string $key) => now()->subMonths(max(1, (int) ($months[$key] ?? 24)));
        $removed = [];

        $removed['share_events'] = $this->deleteWhere('file_share_events', fn ($q) => $q->where('created_at', '<', $before('share_events')));

        // A share has ended once it was revoked, declined, or expired; the clock runs from the end, not the start.
        $removed['ended_shares'] = $this->deleteWhere('file_shares', fn ($q) => $q->where(function ($q) use ($before) {
            $cutoff = $before('ended_shares');
            $q->where('revoked_at', '<', $cutoff)
                ->orWhere(fn ($q) => $q->where('status', 'declined')->where('updated_at', '<', $cutoff))
                ->orWhere(fn ($q) => $q->whereNull('revoked_at')->where('expires_at', '<', $cutoff));
        }));

        $removed['decided_flags'] = $this->deleteWhere('file_flags', fn ($q) => $q->where('status', '!=', 'open')->where('decided_at', '<', $before('decided_flags')));
        $removed['platform_events'] = $this->deleteWhere('platform_file_events', fn ($q) => $q->where('created_at', '<', $before('platform_events')));
        $removed['read_notifications'] = $this->deleteWhere('notifications', fn ($q) => $q->whereNotNull('read_at')->where('read_at', '<', $before('read_notifications')));
        $removed['unread_notifications'] = $this->deleteWhere('notifications', fn ($q) => $q->whereNull('read_at')->where('created_at', '<', $before('unread_notifications')));
        $removed['claims'] = $this->deleteWhere('dotsso_claims', fn ($q) => $q->where('expires_at', '<', now()->subDays(max(1, (int) config('privacy.claim_days', 7)))));

        return $removed;
    }

    /** Called after a response: prunes once a day. Never throws. */
    public function sweepIfDue(): void
    {
        try {
            if (! Cache::add(self::SWEEP_KEY, now()->toIso8601String(), self::SWEEP_EVERY)) {
                return;
            }

            $removed = array_filter($this->prune());

            if ($removed !== []) {
                Log::info('Privacy retention removed expired records.', $removed);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function deleteWhere(string $table, callable $where): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        $total = 0;

        do {
            $ids = $where(DB::table($table))->orderBy('id')->limit(self::BATCH)->pluck('id');
            $total += $ids->isEmpty() ? 0 : DB::table($table)->whereIn('id', $ids)->delete();
        } while ($ids->count() === self::BATCH);

        return $total;
    }
}
