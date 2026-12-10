<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installation_state', function (Blueprint $table) {
            // Set only on a database that was empty when it was claimed for the
            // demo; the destructive reset refuses to run without it.
            $table->boolean('is_demo_database')->default(false);
            $table->timestamp('demo_reset_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('installation_state', function (Blueprint $table) {
            $table->dropColumn(['is_demo_database', 'demo_reset_at']);
        });
    }
};
