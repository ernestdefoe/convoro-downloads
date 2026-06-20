<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * convoro-downloads — a chosen icon (emoji) per category.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dl_categories') && ! Schema::hasColumn('dl_categories', 'icon')) {
            Schema::table('dl_categories', function (Blueprint $t) {
                $t->string('icon', 16)->nullable()->after('name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('dl_categories') && Schema::hasColumn('dl_categories', 'icon')) {
            Schema::table('dl_categories', function (Blueprint $t) {
                $t->dropColumn('icon');
            });
        }
    }
};
