<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service remote (docs/self-service-remote.md).
 *
 * devices.remote_enabled: the per-device switch. Off by default.
 *
 * device_remote_owners: the people who may reach a device from /my. Owners
 * are matched by Entra object ID (entra_oid) and nothing else; email, upn,
 * mail and display_name are labels only, so a row without an object ID
 * grants nothing. Owners are not console accounts.
 *
 * self_service_sessions: one row per connect from /my, like a share link's
 * viewer session. Only a sha256 of the session key is stored.
 *
 * Every NOT NULL timestamp has ->useCurrent() (MariaDB, see the share links
 * migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->boolean('remote_enabled')->default(false);
        });

        Schema::create('device_remote_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->char('entra_oid', 36)->nullable();
            $table->string('email', 254);
            $table->string('upn', 254)->nullable();
            $table->string('mail', 254)->nullable();
            $table->string('display_name', 255)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['device_id', 'email']);
            $table->unique(['device_id', 'entra_oid']);
            $table->index('email');
            $table->index('entra_oid');
        });

        Schema::create('self_service_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('email', 254);
            $table->char('entra_oid', 36)->nullable();
            $table->string('key_hash', 64)->unique();
            $table->string('ip', 64)->nullable();
            $table->string('country', 8)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();
            $table->timestamp('expires_at')->useCurrent();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 40)->nullable();
            $table->index(['email', 'device_id', 'ended_at']);
            $table->index(['entra_oid', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('self_service_sessions');
        Schema::dropIfExists('device_remote_owners');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('remote_enabled');
        });
    }
};
