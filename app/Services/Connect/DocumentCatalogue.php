<?php

namespace App\Services\Connect;

use App\Models\File;
use App\Models\FilePointer;
use App\Models\Obj;
use App\Models\Team;
use Illuminate\Support\Collection;

/**
 * A company's library as other platforms see it (R-81): the files in use (never the trash), newest first, and the
 * pointers to documents that live in other platforms. Every query names the company, because no session is in play.
 */
class DocumentCatalogue
{
    /** @return Collection<int, File> newest first; each carries `catalogue_id`, the cursor for the next page */
    public function files(Team $team, string $search = '', int $limit = 20, ?int $before = null): Collection
    {
        $objects = Obj::withoutGlobalScopes()
            ->where('objects.team_id', $team->id)
            ->where('objectable_type', 'file')
            ->live()
            ->when($search !== '', fn ($q) => $q->matching($search))
            ->when($before !== null, fn ($q) => $q->where('objects.id', '<', $before))
            ->orderByDesc('objects.id')
            ->limit($limit)
            ->get(['id', 'objectable_id']);

        $files = File::withoutGlobalScopes()->where('team_id', $team->id)->whereIn('id', $objects->pluck('objectable_id'))->get()->keyBy('id');

        return $objects->map(function (Obj $object) use ($files) {
            $file = $files->get($object->objectable_id);
            $file?->setAttribute('catalogue_id', $object->id);

            return $file;
        })->filter()->values();
    }

    /** The company's file in use with this uuid, or null with no reason given. */
    public function file(Team $team, string $uuid): ?File
    {
        $file = File::withoutGlobalScopes()->where('team_id', $team->id)->where('uuid', $uuid)->first();

        return $file === null || $file->isTrashed() ? null : $file;
    }

    /** @return Collection<int, FilePointer> */
    public function pointers(Team $team, string $search = '', int $limit = 20): Collection
    {
        return FilePointer::query()
            ->where('team_id', $team->id)
            ->when($search !== '', function ($q) use ($search) {
                foreach (preg_split('/\s+/', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                    $q->whereRaw("lower(title) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%']);
                }
            })
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /** @return array<string, mixed> */
    public function shape(File $file): array
    {
        return [
            'uuid' => (string) $file->uuid,
            'kind' => 'file',
            'name' => $file->name,
            'type' => $file->kind(),
            'size' => (int) $file->size,
            'mime' => $file->mime,
            'version' => (int) ($file->current_version ?: 1),
            'checksum' => $file->checksum,
            'filed_by' => $file->origin_platform,
            'open_url' => url('/o/'.$file->uuid),
            'filed_at' => $file->created_at?->toIso8601String(),
            'updated_at' => $file->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function shapePointer(FilePointer $pointer): array
    {
        return [
            'uuid' => (string) $pointer->uuid,
            'kind' => 'pointer',
            'name' => $pointer->title,
            'type' => $pointer->type,
            'platform' => $pointer->platform,
            'remote_uuid' => $pointer->remote_uuid,
            'open_url' => $pointer->openUrl(),
            'updated_at' => $pointer->updated_at?->toIso8601String(),
        ];
    }
}
