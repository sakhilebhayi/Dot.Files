<?php

namespace App\Models;

use App\Models\Concerns\HasTeamScope;
use App\Services\FilePreviewService;
use App\Services\FileShareService;
use App\Services\FileVersions;
use App\Services\InfoDot\ResourceRegistry;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class File extends Model
{
    use HasFactory, HasTeamScope;

    protected $fillable = ['name', 'size', 'path', 'team_id', 'mime', 'uploaded_by'];

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    /** The tree row this file hangs off (carries its place and its trash state). */
    /** @return MorphOne<Obj, $this> */
    public function obj()
    {
        return $this->morphOne(Obj::class, 'objectable');
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isTrashed(): bool
    {
        $obj = $this->obj()->withoutGlobalScope('team')->first();

        // EA-2: a file inside a trashed folder is in the trash too, for shares, downloads and search alike.
        return $obj !== null && $obj->ancestorsAndSelf()->withoutGlobalScope('team')->whereNotNull('trashed_at')->exists();
    }

    /** The Dot platform that filed this document, by display name — null when a person did. */
    public function originLabel(): ?string
    {
        if ($this->origin_platform === null) {
            return null;
        }

        return (string) (config("ecosystem.platforms.{$this->origin_platform}.name") ?: ucfirst($this->origin_platform));
    }

    public function isPinnedBy(User $user): bool
    {
        return FilePin::where('user_id', $user->id)->where('file_id', $this->id)->exists();
    }

    /**
     * The document's kind, for the type glyph and the meta line (R-26). From the stored mime
     * first, the extension second — display only, never used for an access decision.
     */
    public function kind(): string
    {
        $mime = (string) $this->mime;
        $ext = strtolower(pathinfo((string) $this->name, PATHINFO_EXTENSION));

        return match (true) {
            $mime === 'application/pdf' || $ext === 'pdf' => 'pdf',
            str_starts_with($mime, 'image/') || in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'], true) => 'image',
            in_array($ext, ['csv', 'xls', 'xlsx', 'ods'], true) => 'sheet',
            in_array($ext, ['zip', 'tar', 'gz', '7z', 'rar'], true) => 'archive',
            str_starts_with($mime, 'video/') || in_array($ext, ['mp4', 'mov', 'avi', 'webm'], true) => 'media',
            str_starts_with($mime, 'audio/') || in_array($ext, ['mp3', 'wav', 'ogg', 'm4a'], true) => 'audio',
            in_array($ext, ['doc', 'docx', 'txt', 'text', 'rtf', 'md', 'ppt', 'pptx'], true) => 'doc',
            default => 'file',
        };
    }

    public function kindLabel(): string
    {
        return match ($this->kind()) {
            'pdf' => 'PDF',
            'image' => 'Image',
            'sheet' => 'Spreadsheet',
            'archive' => 'Archive',
            'media' => 'Video',
            'audio' => 'Audio',
            'doc' => 'Document',
            default => 'File',
        };
    }

    public function hasPreview(): bool
    {
        return $this->preview_status === 'ready' && $this->preview_path !== null;
    }

    public function sizeForHumans()
    {
        return static::bytesForHumans((int) $this->size);
    }

    public static function bytesForHumans(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

        for ($i = 0; $bytes > 1024; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, 2).' '.$units[$i];
    }

    public static function booted()
    {
        static::creating(function ($model) {
            $model->uuid = Str::uuid();
        });

        // A new file in a linked company gets a pointer in InfoDot. After the response, so an
        // upload never waits for (or fails because of) InfoDot.
        static::created(function ($model) {
            $uuid = (string) $model->uuid;
            $teamId = $model->team_id;

            dispatch(fn () => app(ResourceRegistry::class)->registerPointer($uuid, $teamId))->afterResponse();

            // The document snapshot renders after the response too: an upload never waits on
            // image work, and a host that can't render simply leaves the type glyph (R-26).
            // The baseline version row (R-28) is written in the same breath, so history
            // starts at version 1 for every file.
            $fileId = $model->id;
            dispatch(function () use ($fileId) {
                $file = File::withoutGlobalScope('team')->find($fileId);

                if ($file === null) {
                    return;
                }

                app(FileVersions::class)->ensureBaseline($file);

                if ($file->preview_status === 'pending') {
                    app(FilePreviewService::class)->generate($file);
                }
            })->afterResponse();
        });

        // EA-2: a rename changes what search finds, for the file itself.
        static::updated(function (File $model) {
            if ($model->wasChanged('name')) {
                Obj::withoutGlobalScopes()->where('objectable_type', 'file')->where('objectable_id', $model->id)->first()?->refreshSearchText();
            }
        });

        static::deleting(function ($model) {
            // History leaves only with the file itself: every version row goes too. The blobs (content, versions,
            // snapshot) are removed only once the deletion has committed (EA-2): a deletion that fails part-way
            // never leaves rows pointing at content that is already gone.
            $blobs = FileVersion::where('file_id', $model->id)->pluck('path')->push($model->path)->filter()->unique()->values()->all();
            $preview = $model->preview_path;
            FileVersion::where('file_id', $model->id)->delete();
            FilePin::where('file_id', $model->id)->delete();

            DB::afterCommit(function () use ($blobs, $preview) {
                Storage::disk('local')->delete($preview !== null ? [...$blobs, $preview] : $blobs);
            });

            // Anyone it was shared with loses access now, and the audit trail says why.
            app(FileShareService::class)->revokeMany(FileShare::where('file_id', $model->id)->active()->get(), 'file deleted');

            if ($model->infodot_resource_uuid !== null) {
                $uuid = (string) $model->uuid;
                dispatch(fn () => app(ResourceRegistry::class)->remove($uuid))->afterResponse();
            }
        });
    }
}
