<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R-81 Phase 2b: Dot.Files as the document service for the other platforms.
 *
 * - `file_links`: a record in another platform uses this file ("Used in: Invoice 104"). The other platform holds only
 *   the file's uuid; nobody holds a copy, so access ends everywhere when it ends here. Removed with the file.
 * - `file_pointers`: a catalogue entry for a document that lives in another platform (a workbook in Dot.Sheet). Title
 *   and where it opens in its own platform (a path, never a full address); the content stays where it is edited.
 * - `platform_file_events.user_id`: the person a platform was acting for, when there was one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('file_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 32);
            $table->string('record_type', 40);
            $table->string('record_uuid', 64);
            $table->string('label', 255);
            $table->string('relation', 32)->default('attached');
            $table->foreignId('linked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['file_id', 'platform', 'record_type', 'record_uuid', 'relation'], 'file_links_one_per_record');
            $table->index(['team_id', 'platform', 'record_type', 'record_uuid'], 'file_links_by_record');
        });

        Schema::create('file_pointers', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 32);
            $table->string('type', 40);
            $table->string('remote_uuid', 64);
            $table->string('title', 255);
            $table->string('path', 500);
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['team_id', 'platform', 'type', 'remote_uuid'], 'file_pointers_one_per_document');
        });

        Schema::table('platform_file_events', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('team_id');
        });
    }

    public function down(): void
    {
        Schema::table('platform_file_events', function (Blueprint $table) {
            $table->dropColumn('user_id');
        });

        Schema::dropIfExists('file_pointers');
        Schema::dropIfExists('file_links');
    }
};
