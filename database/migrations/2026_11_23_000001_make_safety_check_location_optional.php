<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_safety_checks', function (Blueprint $table) {
            $table->dropForeign(['event_location_area_id']);
            $table->unsignedBigInteger('event_location_area_id')->nullable()->change();
            $table->string('location_code')->nullable()->change();
            $table->foreign('event_location_area_id')
                ->references('id')
                ->on('event_location_areas')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('event_safety_checks', function (Blueprint $table) {
            $table->dropForeign(['event_location_area_id']);
            $table->unsignedBigInteger('event_location_area_id')->nullable(false)->change();
            $table->string('location_code')->nullable(false)->change();
            $table->foreign('event_location_area_id')
                ->references('id')
                ->on('event_location_areas')
                ->cascadeOnDelete();
        });
    }
};
