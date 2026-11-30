<?php

namespace App\Mail;

use App\Models\File;
use App\Models\FileFlag;
use App\Models\Team;
use App\Notifications\FilesActivity;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The alert behind a governance flag (R-28 §29): what was seen, on which record, with a link to
 * the approvals desk where the owner decides. Worded as a question for review, never a verdict.
 */
class SuspiciousActivityAlert extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public FileFlag $flag,
        public File $file,
        public Team $team,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('Unusual activity to review').' — '.FilesActivity::plain((string) $this->file->name),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.suspicious-activity',
            // Names come from people (file names, company and person names): made Markdown-inert so none can become a
            // link or heading inside a mail sent from Dot.Files (EA-8, independent review N-01).
            with: [
                'ruleLabel' => $this->flag->ruleLabel(),
                'fileName' => FilesActivity::plain((string) $this->file->name),
                'teamName' => FilesActivity::plain((string) $this->team->name),
                'actorName' => FilesActivity::plain((string) ($this->flag->actor?->name ?? __('a member'))),
                'replacedBy' => isset($this->flag->evidence['replaced_by']) ? FilesActivity::plain((string) $this->flag->evidence['replaced_by']) : null,
                'url' => route('approvals'),
            ],
        );
    }
}
