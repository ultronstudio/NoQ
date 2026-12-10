<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_entry_status_changes', function (Blueprint $table) {
            $table->string('reason', 500)->nullable();
        });

        // Separate from the objects it describes: those may be deleted.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name');
            $table->string('action', 64);
            $table->string('subject', 255);
            $table->string('reason', 500);
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::table('queue_entry_status_changes', function (Blueprint $table) {
            $table->dropColumn('reason');
        });
    }
};
