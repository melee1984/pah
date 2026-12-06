<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_item_details') && ! Schema::hasColumn('product_item_details', 'is_default')) {
            Schema::table('product_item_details', function (Blueprint $table) {
                $table->boolean('is_default')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_item_details', 'is_default')) {
            Schema::table('product_item_details', function (Blueprint $table) {
                $table->dropColumn('is_default');
            });
        }
    }
};
