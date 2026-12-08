<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('destinations', function (Blueprint $t): void {
            $t->dateTime('verified_at')->nullable();
            $t->unsignedInteger('verified_provider_revision')->nullable();
        });
        Schema::create('destination_probes', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('destination_id');
            $t->foreign(['workspace_id', 'destination_id'], 'probe_destination_fk')->references(['workspace_id', 'id'])->on('destinations')->restrictOnDelete();
            $t->unsignedInteger('provider_revision')->nullable();
            $t->string('state', 24)->default('queued');
            $t->text('challenge_encrypted')->nullable();
            $t->char('challenge_hash', 64)->nullable();
            $t->unsignedTinyInteger('failed_checks')->default(0);
            $t->dateTime('expires_at');
            $t->dateTime('lease_until')->nullable();
            $t->timestamps();
            $t->index(['state', 'lease_until', 'expires_at']);
            $t->index(['workspace_id', 'destination_id', 'created_at'], 'probe_destination_created');
        });
        Schema::table('contacts', fn (Blueprint $t) => $t->boolean('require_verified')->default(false));
    }

    public function down(): void
    {
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn('require_verified'));
        Schema::dropIfExists('destination_probes');
        Schema::table('destinations', fn (Blueprint $t) => $t->dropColumn(['verified_at', 'verified_provider_revision']));
    }
};
