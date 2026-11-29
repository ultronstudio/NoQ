<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installation_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('completed_at')->nullable();
        });

        DB::table('installation_state')->insert([
            'id' => 1,
            'completed_at' => DB::table('users')->where('is_super_admin', true)->exists() ? now() : null,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('installation_state');
    }
};
