<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Until now "called" also meant "being served". "called" now means "expected
 * to arrive" and expires after a few minutes, so tickets that were being
 * served during the upgrade become "serving", with a history record.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('queue_entries')->where('status', 'called')->get(['id', 'service_point_id']) as $entry) {
            DB::table('queue_entries')->where('id', $entry->id)->update(['status' => 'serving']);
            DB::table('queue_entry_status_changes')->insert([
                'queue_entry_id' => $entry->id,
                'from_status' => 'called',
                'to_status' => 'serving',
                'actor' => 'system',
                'created_at' => now(),
                'service_point_id' => $entry->service_point_id,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('queue_entries')->where('status', 'serving')->update(['status' => 'called']);
    }
};
