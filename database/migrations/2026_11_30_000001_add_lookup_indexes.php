<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EA-6 (P-01): the lookups every page and every platform call makes. Deep links, folder pages and the platform API find
 * records by uuid, and every listing filters by company, parent folder and trash. None of these columns had an index,
 * so each lookup read the whole table. Additive; uuids are generated per row, so the unique indexes hold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('objects', function (Blueprint $table) {
            $table->unique('uuid', 'objects_uuid_unique');
            $table->index(['team_id', 'parent_id', 'trashed_at'], 'objects_team_parent_trash_index');
        });

        Schema::table('files', function (Blueprint $table) {
            $table->unique('uuid', 'files_uuid_unique');
            $table->index(['team_id', 'origin_platform', 'id'], 'files_team_platform_id_index');
            $table->index('uploaded_by', 'files_uploaded_by_index');
        });

        Schema::table('folders', function (Blueprint $table) {
            $table->unique('uuid', 'folders_uuid_unique');
            $table->index('team_id', 'folders_team_id_index');
        });

        Schema::table('file_shares', function (Blueprint $table) {
            $table->index(['status', 'file_id'], 'file_shares_status_file_index');
        });
    }

    public function down(): void
    {
        // MariaDB keeps an index behind every reference, and here it is one of those that go.
        if (DB::getDriverName() !== 'sqlite') {
            foreach (['objects', 'files', 'folders'] as $name) {
                Schema::table($name, fn (Blueprint $table) => $table->index('team_id', $name.'_team_id_foreign'));
            }
        }

        Schema::table('objects', function (Blueprint $table) {
            $table->dropUnique('objects_uuid_unique');
            $table->dropIndex('objects_team_parent_trash_index');
        });

        Schema::table('files', function (Blueprint $table) {
            $table->dropUnique('files_uuid_unique');
            $table->dropIndex('files_team_platform_id_index');
            $table->dropIndex('files_uploaded_by_index');
        });

        Schema::table('folders', function (Blueprint $table) {
            $table->dropUnique('folders_uuid_unique');
            $table->dropIndex('folders_team_id_index');
        });

        Schema::table('file_shares', function (Blueprint $table) {
            $table->dropIndex('file_shares_status_file_index');
        });
    }
};
