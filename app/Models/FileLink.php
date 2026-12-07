<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A record in another Dot platform that uses a file here (R-81): "Used in: Invoice 104, Dot.Finance". The other
 * platform keeps only the file's uuid, never a copy.
 */
class FileLink extends Model
{
    protected $fillable = ['team_id', 'file_id', 'platform', 'record_type', 'record_uuid', 'label', 'relation', 'linked_by'];

    /** @return BelongsTo<File, $this> */
    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class)->withoutGlobalScope('team');
    }

    public function platformLabel(): string
    {
        return (string) (config("ecosystem.platforms.{$this->platform}.name") ?: ucfirst($this->platform));
    }

    /** "invoice" for `invoice`, "journal entry" for `journal_entry`. */
    public function recordTypeLabel(): string
    {
        return str_replace('_', ' ', $this->record_type);
    }
}
