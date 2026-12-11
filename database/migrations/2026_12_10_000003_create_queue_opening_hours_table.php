<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queue_opening_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('virtual_queue_id');
            // ISO-8601 day of week: 1 = Monday ... 7 = Sunday.
            $table->unsignedTinyInteger('weekday');
            // Local wall-clock time "HH:MM" in the queue's own timezone.
            $table->char('opens_at', 5);
            $table->char('closes_at', 5);

            $table->unique(['virtual_queue_id', 'weekday']);
            $table->foreign('virtual_queue_id')->references('id')->on('virtual_queues')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_opening_hours');
    }
};
