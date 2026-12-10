<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every default reproduces the behaviour queues had before these settings
 * existed: recurring, always available, numbering from 1 per run, FIFO.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_queues', function (Blueprint $table) {
            $table->string('operation_mode', 16)->default('recurring');
            $table->string('timezone', 64)->default('Europe/Prague');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('auto_session')->default(false);
            $table->unsignedInteger('start_number')->default(1);
            $table->string('number_reset', 16)->default('per_session');
            $table->string('ticket_prefix', 5)->nullable();
            $table->string('service_strategy', 16)->default('fifo');
        });
    }

    public function down(): void
    {
        Schema::table('virtual_queues', function (Blueprint $table) {
            $table->dropColumn([
                'operation_mode', 'timezone', 'starts_at', 'ends_at', 'auto_session',
                'start_number', 'number_reset', 'ticket_prefix', 'service_strategy',
            ]);
        });
    }
};
