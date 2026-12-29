<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rider')) {
            Schema::table('rider', function (Blueprint $table) {
                $table->json('taxi_service_areas')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('rider', 'taxi_service_areas')) {
            Schema::table('rider', function (Blueprint $table) {
                $table->dropColumn('taxi_service_areas');
            });
        }
    }
};
