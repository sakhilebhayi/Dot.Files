<?php

namespace App\Services;

use App\Exceptions\VersionConflictException;
use App\Models\File;
use App\Models\FileVersion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The one writer of file history (R-28 Part F). Rules it enforces:
 *
 * - Append-only: versions are only ever created, each owning its own blob; nothing edits or
 *   removes a version while its file exists.
 * - The file row always points at the LATEST blob; replacing content stores a new blob and a
 *   new version row, leaving every earlier blob untouched.
 * - Restoring an old version COPIES its blob forward as a new version (action `restored`),
 *   so the intervening history survives — exactly what the brief demands.
 * - Every version carries who, when, from which platform, what kind of change, and the
 *   content's sha-256, so a dispute can be settled from the record.
 */
class FileVersions
{
    /** The baseline row for a file that predates version history, created lazily and once. */
    public function ensureBaseline(File $file): void
    {
        if (FileVersion::where('file_id', $file->id)->exists()) {
            return;
        }

        // EA-2: two requests can both find no baseline (the upload's after-response work and a first open); the unique
        // (file_id, version) index lets exactly one write it, and the other simply finds it written.
        try {
            $this->createBaseline($file);
        } catch (UniqueConstraintViolationException) {
            return;
        }

        if ($file->checksum === null) {
            $file->forceFill(['checksum' => $this->checksum($file->path)])->saveQuietly();
        }
    }

    private function createBaseline(File $file): void
    {
        FileVersion::create([
            'file_id' => $file->id,
            'version' => (int) $file->current_version ?: 1,
            'name' => $file->name,
            'size' => (int) $file->size,
            'mime' => $file->mime,
            'path' => $file->path,
            'checksum' => $this->checksum($file->path),
            'created_by' => $file->uploaded_by,
            'origin_platform' => $file->origin_platform,
            'action' => 'uploaded',
            'created_at' => $file->created_at ?? now(),
        ]);
    }

    /**
     * New content for an existing file: a new blob, a new version, the file row moved forward.
     *
     * $expectedBase, when given, is the version the caller read before editing: if the trail
     * has moved past it, the save is refused with a VersionConflictException before any blob
     * or row is written (R-28 §31 — detect conflicts, never silently overwrite).
     */
    public function replace(File $file, string|\SplFileInfo $content, ?string $mime, ?int $userId, ?string $platform, string $action = 'replaced', ?string $newName = null, ?int $expectedBase = null): FileVersion
    {
        $this->ensureBaseline($file);

        // EA-2: the blob is written first and removed again if the database work does not commit, so a refused or
        // failed save never leaves content on disk that no row points at. EA-6: content given as a file (an upload,
        // an older version) is streamed to disk and hashed from disk, never held whole in memory.
        $path = 'files/'.Str::random(40);
        $content instanceof \SplFileInfo
            ? Storage::disk('local')->putFileAs('files', new \Illuminate\Http\File($content->getPathname()), basename($path))
            : Storage::disk('local')->put($path, $content);
        $full = Storage::disk('local')->path($path);
        $size = (int) filesize($full);
        $checksum = (string) hash_file('sha256', $full);

        try {
            $version = DB::transaction(fn () => $this->recordVersion($file, $path, $size, $checksum, $mime, $userId, $platform, $action, $newName, $expectedBase));
        } catch (UniqueConstraintViolationException) {
            // Another save took this version number between our read and our write: report it as the conflict it is.
            Storage::disk('local')->delete($path);

            throw new VersionConflictException((int) FileVersion::where('file_id', $file->id)->max('version'));
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }

        // Governance watches people, not platforms (R-28 §29, owner policy): a human saving
        // content is what the hide-the-evidence rules look at, once the response is out.
        if ($userId !== null && in_array($action, ['replaced', 'restored'], true)) {
            $fileId = $file->id;
            dispatch(fn () => app(FileGovernance::class)->afterReplace($fileId, $userId))->afterResponse();
        }

        return $version;
    }

    private function recordVersion(File $file, string $path, int $size, string $checksum, ?string $mime, ?int $userId, ?string $platform, string $action, ?string $newName, ?int $expectedBase): FileVersion
    {
        // Hold the file row for the rest of this transaction, so two saves are numbered one after the other.
        File::withoutGlobalScopes()->whereKey($file->id)->lockForUpdate()->first();

        // The trail itself is the authority on numbering — never an in-memory attribute.
        $next = ((int) FileVersion::where('file_id', $file->id)->max('version')) + 1;

        if ($expectedBase !== null && $expectedBase !== $next - 1) {
            throw new VersionConflictException($next - 1);
        }

        $version = FileVersion::create([
            'file_id' => $file->id,
            'version' => $next,
            'name' => $newName ?? $file->name,
            'size' => $size,
            'mime' => $mime ?? $file->mime,
            'path' => $path,
            'checksum' => $checksum,
            'created_by' => $userId,
            'origin_platform' => $platform,
            'action' => $action,
            'created_at' => now(),
        ]);

        $file->forceFill([
            'name' => $newName ?? $file->name,
            'size' => $size,
            'mime' => $mime ?? $file->mime,
            'path' => $path,
            'checksum' => $version->checksum,
            'current_version' => $next,
            'preview_status' => 'pending',
        ])->save();

        // The snapshot follows the content: regenerate after the response so the preview
        // always shows the version people will actually open (R-28 §10).
        $fileId = $file->id;
        dispatch(function () use ($fileId) {
            $fresh = File::withoutGlobalScope('team')->find($fileId);

            if ($fresh !== null && $fresh->preview_status === 'pending') {
                app(FilePreviewService::class)->generate($fresh);
            }
        })->afterResponse();

        return $version;
    }

    /** From an UploadedFile (the document page's "Replace content" flow). */
    public function replaceFromUpload(File $file, UploadedFile $upload, ?int $userId, ?int $expectedBase = null): FileVersion
    {
        return $this->replace($file, new \SplFileInfo((string) $upload->getRealPath()), $upload->getMimeType(), $userId, null, 'replaced', basename($upload->getClientOriginalName()), $expectedBase);
    }

    /**
     * Bring an old version's content forward as the newest version. The old row and every row
     * in between stay exactly as they were.
     */
    public function restore(File $file, FileVersion $old, ?int $userId): FileVersion
    {
        abort_unless($old->file_id === $file->id, 404);
        abort_unless(Storage::disk('local')->exists($old->path), 410, 'That version\'s content is no longer on disk.');

        $this->ensureBaseline($file);

        $version = $this->replace($file, new \SplFileInfo(Storage::disk('local')->path($old->path)), $old->mime, $userId, null, 'restored', $old->name);
        $version->forceFill(['restored_from_version' => $old->version])->saveQuietly();

        return $version;
    }

    /** The full trail, newest first, for the document page. */
    public function trail(File $file)
    {
        $this->ensureBaseline($file);

        return FileVersion::with('author')->where('file_id', $file->id)->orderByDesc('version')->get();
    }

    private function checksum(string $path): ?string
    {
        $full = Storage::disk('local')->path($path);

        return is_file($full) ? hash_file('sha256', $full) : null;
    }
}
