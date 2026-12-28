<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxi_driver_availability', function (Blueprint $table) {
            $table->unsignedBigInteger('rider_id')->primary();
            $table->boolean('online');
            $table->timestamp('updated_at');
        });

        Schema::create('taxi_quotes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('customer_id');
            $table->json('route');
            $table->unsignedInteger('fare_centavos');
            $table->unsignedInteger('earnings_centavos');
            $table->timestamp('expires_at')->index();
        });

        Schema::create('taxi_trips', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('quote_id')->unique()->constrained('taxi_quotes');
            $table->unsignedBigInteger('customer_id')->index();
            $table->unsignedBigInteger('active_customer_id')->nullable()->unique();
            $table->unsignedBigInteger('rider_id')->nullable()->index();
            $table->unsignedBigInteger('active_rider_id')->nullable()->unique();
            $table->string('status');
            $table->text('pickup_pin')->nullable();
            $table->unsignedTinyInteger('failed_pin_attempts')->default(0);
            $table->timestamp('search_deadline')->index();
            $table->timestamps();
        });

        Schema::create('taxi_offers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('trip_id')->constrained('taxi_trips');
            $table->unsignedBigInteger('rider_id')->index();
            $table->string('status');
            $table->unique(['trip_id', 'rider_id']);
        });

        Schema::create('taxi_trip_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('trip_id')->constrained('taxi_trips');
            $table->string('status');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taxi_trip_events');
        Schema::dropIfExists('taxi_offers');
        Schema::dropIfExists('taxi_trips');
        Schema::dropIfExists('taxi_quotes');
        Schema::dropIfExists('taxi_driver_availability');
    }
};
