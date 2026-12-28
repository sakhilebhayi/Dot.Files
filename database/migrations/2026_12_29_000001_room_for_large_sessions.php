<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** On MariaDB a "text" column holds 64 KB and refuses more, which would end a person's visit. SQLite has no such limit. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('sessions', fn (Blueprint $table) => $table->longText('payload')->change());
        }
    }

    public function down(): void
    {
        // Room does no harm, and taking it back could refuse rows that are there.
    }
};
