<?php

namespace App\Services\Connect;

use App\Models\File;
use App\Models\Obj;
use App\Models\Team;
use App\Support\TakeTurns;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * How a Dot platform files a document into a company's library: the same formats and size as before, the stored mime
 * taken from the bytes, the file row and its place in the tree written together. Used by the signed platform file API
 * (a platform acting as itself) and by the Connect document routes (a platform acting for a person).
 */
class PlatformFiling
{
    /** Same formats the workspace upload accepts. */
    public const EXTENSIONS = ['pdf', 'csv', 'txt', 'text', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'zip', 'tar', 'gz', 'mp4', 'mp3', 'mov', 'avi'];

    public const MAX_BYTES = 25 * 1024 * 1024;

    /** What is wrong with this name and content, as the API's error word, or null when it can be filed. */
    public function refusal(string $name, string|false $binary): ?string
    {
        if ($name === '' || ! in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true)) {
            return 'unsupported_format';
        }

        if ($binary === false || $binary === '') {
            return 'invalid_content';
        }

        return strlen($binary) > self::MAX_BYTES ? 'too_large' : null;
    }

    /** The stored mime is what the bytes actually are, not what the caller claims. */
    public function mime(string $binary, ?string $claimed = null): ?string
    {
        $sniffed = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($binary);

        return $sniffed !== '' ? $sniffed : $claimed;
    }

    /**
     * The file row, its folder and its place in the tree are written together (EA-2); if any of it fails, the stored
     * content is removed again, so nothing is left that no row points at.
     */
    public function store(Team $team, string $platform, string $name, string $binary, ?string $claimedMime, ?string $folder, ?int $userId = null): File
    {
        $mime = $this->mime($binary, $claimedMime);

        Storage::disk('local')->put($path = 'files/'.Str::random(40), $binary);

        try {
            // One at a time in a company, so that several documents at once share the platform's folder.
            return TakeTurns::on($team, function () use ($team, $platform, $name, $binary, $mime, $path, $folder, $userId) {
                $file = $team->files()->create([
                    'name' => $name,
                    'size' => strlen($binary),
                    'mime' => $mime,
                    'path' => $path,
                    'uploaded_by' => $userId,
                ]);
                $file->forceFill(['origin_platform' => $platform])->saveQuietly();

                $obj = $team->objects()->make(['parent_id' => $this->platformFolder($team, $platform, $folder)->id]);
                $obj->objectable()->associate($file);
                $obj->save();

                return $file;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }
    }

    /** The folder this platform files into, created at the company's root on first use. */
    public function platformFolder(Team $team, string $platform, ?string $folderName): Obj
    {
        $name = $this->cleanName($folderName ?? '') ?: (string) (config("ecosystem.platforms.{$platform}.name") ?: ucfirst($platform));
        $root = $team->objects()->withoutGlobalScope('team')->whereNull('parent_id')->firstOrFail();

        $existing = Obj::withoutGlobalScopes()
            ->where('team_id', $team->id)
            ->where('parent_id', $root->id)
            ->where('objectable_type', 'folder')
            ->whereNull('trashed_at')
            ->with('objectable')
            ->get()
            ->first(fn (Obj $o) => $o->objectable?->name === $name);

        if ($existing) {
            return $existing;
        }

        $obj = $team->objects()->make(['parent_id' => $root->id]);
        $obj->objectable()->associate($team->folders()->create(['name' => $name]));
        $obj->save();

        return $obj;
    }

    public function cleanName(string $name): string
    {
        $name = basename(trim(str_replace(["\0", '\\'], '', $name)));

        return mb_substr($name, 0, 255);
    }
}
