<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invitations replace temporary passwords. Every default describes an existing
 * account correctly: activated, no reset pending. Accounts that still have a
 * temporary password keep it (must_change_password is left alone).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('activation_pending')->default(false);
            $table->boolean('password_reset_required')->default(false);
            // The current one-time link was shown to a person, so using it proves nothing about the mailbox.
            $table->boolean('account_link_handed_over')->default(false);
            $table->string('account_mail_status', 16)->nullable();
            $table->timestamp('account_mail_at')->nullable();
        });

        // Same shape as password_reset_tokens, used by the "invitations" password broker.
        Schema::create('invitation_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_tokens');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'activation_pending', 'password_reset_required', 'account_link_handed_over',
                'account_mail_status', 'account_mail_at',
            ]);
        });
    }
};
