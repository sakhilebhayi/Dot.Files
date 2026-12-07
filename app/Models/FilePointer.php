<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A catalogue entry for a document that lives in another Dot platform (R-81): a workbook in Dot.Sheet, say. Title and
 * address only. The content, and who may open it, stay with the platform it is edited in.
 */
class FilePointer extends Model
{
    protected $fillable = ['team_id', 'platform', 'type', 'remote_uuid', 'title', 'path', 'registered_by'];

    protected static function booted(): void
    {
        static::creating(function (FilePointer $pointer) {
            $pointer->uuid = (string) Str::uuid();
        });
    }

    /** Where it opens: this app's own record of the platform's address plus the stored path. Null for a platform not listed here. */
    public function openUrl(): ?string
    {
        $base = rtrim((string) config("ecosystem.platforms.{$this->platform}.url"), '/');

        return $base === '' ? null : $base.$this->path;
    }

    public function platformLabel(): string
    {
        return (string) (config("ecosystem.platforms.{$this->platform}.name") ?: ucfirst($this->platform));
    }
}
