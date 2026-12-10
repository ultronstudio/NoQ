<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * SQLite changes a column by rebuilding the table. Foreign key
     * enforcement can only be switched off outside a transaction; without
     * this, dropping the old table would cascade-delete every ticket.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('queue_sessions', function (Blueprint $table) {
            // Prefix snapshot: later settings changes must not relabel issued tickets.
            $table->string('ticket_prefix', 5)->nullable();
        });

        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('queue_sessions', function (Blueprint $table) {
                // NULL = the run was opened automatically by the queue schedule.
                $table->foreignId('opened_by_user_id')->nullable()->change();
            });
        });

        // MariaDB (and MySQL without explicit_defaults_for_timestamp) gives the first
        // NOT NULL TIMESTAMP of a table "ON UPDATE CURRENT_TIMESTAMP", which rewrote
        // the opening time on every ticket issued. An explicit default removes that.
        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('queue_sessions', function (Blueprint $table) {
                $table->timestamp('opened_at')->useCurrent()->change();
            });
        }
    }

    public function down(): void
    {
        Schema::table('queue_sessions', function (Blueprint $table) {
            // opened_by_user_id stays nullable: automatically opened runs have no author to restore.
            $table->dropColumn('ticket_prefix');
        });
    }
};
