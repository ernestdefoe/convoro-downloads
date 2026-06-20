<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * convoro-downloads — screenshots (an ordered list of image URLs) per download.
 * The first screenshot doubles as the card cover.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dl_downloads') && ! Schema::hasColumn('dl_downloads', 'screenshots')) {
            Schema::table('dl_downloads', function (Blueprint $t) {
                $t->json('screenshots')->nullable()->after('image');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('dl_downloads') && Schema::hasColumn('dl_downloads', 'screenshots')) {
            Schema::table('dl_downloads', function (Blueprint $t) {
                $t->dropColumn('screenshots');
            });
        }
    }
};
