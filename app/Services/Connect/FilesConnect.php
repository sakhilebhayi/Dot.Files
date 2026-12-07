<?php

namespace App\Services\Connect;

use App\Models\File;
use App\Models\Obj;
use App\Models\Team;
use Dot\Connect\Contracts\RecordsProvider;
use Dot\Connect\Contracts\ReferenceOpener;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;
use Illuminate\Support\Carbon;

/**
 * What Dot.Files answers on the routes every platform shares (R-81): counts for a company's overview, a label look-up
 * for a reference picker, and where a referenced file opens. For a person, only what that person may see here.
 */
class FilesConnect implements RecordsProvider, ReferenceOpener, SummaryProvider
{
    public function __construct(private DocumentCatalogue $catalogue) {}

    /** Totals only: how much is filed, and when something last changed. Never a name. */
    public function summary(string $companyUuid, Pass $pass): ?array
    {
        $team = $this->team($companyUuid, $pass);

        if ($team === null) {
            return null;
        }

        $inTrash = Obj::withoutGlobalScopes()->where('team_id', $team->id)->where('objectable_type', 'file')->inTrash()->select('objectable_id');
        $files = File::withoutGlobalScopes()->where('team_id', $team->id)->whereNotIn('id', $inTrash);

        return [
            'documents' => (clone $files)->count(),
            'bytes' => (int) (clone $files)->sum('size'),
            'last_change_at' => ($latest = (clone $files)->max('updated_at')) ? Carbon::parse($latest)->toIso8601String() : null,
        ];
    }

    public function records(string $companyUuid, array $query, Pass $pass): ?array
    {
        if ($query['type'] !== 'file') {
            return null;
        }

        $team = $this->team($companyUuid, $pass);

        if ($team === null) {
            return [];
        }

        return $this->catalogue->files($team, $query['search'], $query['limit'])
            ->map(fn (File $file) => ['uuid' => (string) $file->uuid, 'type' => 'file', 'label' => (string) $file->name])->all();
    }

    public function open(string $type, string $uuid, Pass $pass): ?array
    {
        $acting = $type === 'file' ? ActingPerson::from($pass) : null;
        $file = $acting?->ok() ? $this->catalogue->file($acting->team, $uuid) : null;

        return $file === null ? null : ['url' => url('/o/'.$file->uuid), 'label' => (string) $file->name];
    }

    /** The company's library; for a person, only when they are in it. */
    private function team(string $companyUuid, Pass $pass): ?Team
    {
        if ($pass->isForPerson()) {
            $acting = ActingPerson::from($pass);

            return $acting->ok() ? $acting->team : null;
        }

        return Team::query()->where('infodot_team_uuid', $companyUuid)->first();
    }
}
