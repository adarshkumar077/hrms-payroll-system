<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Baseline = the Prisma-generated schema (database/schema.sql, from `prisma migrate diff`).
 * No-op on an existing HRMS database (companies table already there); builds a fresh/test DB.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('companies')) {
            return;
        }
        DB::unprepared(file_get_contents(database_path('schema.sql')));
    }

    public function down(): void
    {
        // Intentionally empty: never drop HRMS data from a Laravel rollback.
    }
};
