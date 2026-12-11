<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Single-database multi-tenancy. Everything that existed before belongs to one
 * default organization: its queues, runs, tickets, public links and audit
 * records stay exactly as they were.
 *
 * Ownership is stored once, on virtual_queues. Runs, service points, tickets,
 * opening hours and role assignments belong to their queue's organization.
 */
return new class extends Migration
{
    /**
     * SQLite adds the constraint by rebuilding virtual_queues. Foreign key
     * enforcement can only be switched off outside a transaction; without
     * this, dropping the old table would cascade-delete every run and ticket.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->string('name', 120);
            $table->string('slug', 60)->unique();
            $table->string('status', 16)->default('active');
            $table->string('contact_name', 120)->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('timezone', 64)->default('Europe/Prague');
            $table->string('locale', 8)->default('cs');
            $table->timestamp('pilot_ends_at')->nullable();
            $table->string('brand_color', 7)->nullable();
            $table->json('settings')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        // Kept apart so that listing organizations never loads images.
        Schema::create('organization_logos', function (Blueprint $table) {
            $table->foreignId('organization_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('mime', 32);
            $table->mediumText('data');
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('organization_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16)->default('member');
            $table->timestamps();

            $table->unique(['organization_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::table('virtual_queues', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->nullable();
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            // NULL organization: an event of the platform itself. No foreign key,
            // history must outlive whatever it describes.
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->boolean('is_platform')->default(false);

            $table->index(['organization_id', 'id']);
            $table->index(['is_platform', 'id']);
        });

        DB::transaction(function (): void {
            $this->adoptExistingData();
        });

        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('virtual_queues', function (Blueprint $table) {
                $table->unsignedBigInteger('organization_id')->nullable(false)->change();
                $table->foreign('organization_id')->references('id')->on('organizations')->restrictOnDelete();
                $table->index(['organization_id', 'archived_at']);
            });
        });
    }

    private function adoptExistingData(): void
    {
        // A fresh installation gets its first organization from first setup instead.
        if (! DB::table('users')->exists()) {
            return;
        }

        $now = now();
        $organizationId = DB::table('organizations')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'name' => 'Výchozí organizace',
            'slug' => 'default',
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Every account, deactivated ones too, so reactivating them restores their access.
        // Super admins keep full control of the existing data as organization admins.
        foreach (DB::table('users')->orderBy('id')->get(['id', 'is_super_admin']) as $user) {
            DB::table('organization_user')->insert([
                'organization_id' => $organizationId,
                'user_id' => $user->id,
                'role' => $user->is_super_admin ? 'admin' : 'member',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('virtual_queues')->update(['organization_id' => $organizationId]);
        DB::table('audit_logs')->update(['organization_id' => $organizationId]);
        DB::table('audit_logs')->where('action', 'super_admin_revoked')->update(['organization_id' => null, 'is_platform' => true]);
    }

    /**
     * Merges every organization back into one installation: no data is lost,
     * but the separation between organizations is.
     */
    public function down(): void
    {
        Schema::withoutForeignKeyConstraints(function (): void {
            Schema::table('virtual_queues', function (Blueprint $table) {
                $table->dropForeign(['organization_id']);
                $table->dropIndex(['organization_id', 'archived_at']);
                $table->dropColumn('organization_id');
            });
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'id']);
            $table->dropIndex(['is_platform', 'id']);
            $table->dropColumn(['organization_id', 'is_platform']);
        });

        Schema::dropIfExists('organization_user');
        Schema::dropIfExists('organization_logos');
        Schema::dropIfExists('organizations');
    }
};
