<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alerts', function (Blueprint $t): void {
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('expired_at')->nullable();
            $t->boolean('storm_suppressed')->default(false);
            $t->index(['state', 'expires_at']);
            $t->index(['workspace_id', 'rule_id', 'created_at'], 'alerts_storm_window_idx');
        });
        Schema::table('deliveries', function (Blueprint $t): void {
            $t->unsignedTinyInteger('priority')->default(0);
            $t->ulid('fallback_destination_id')->nullable();
            $t->foreign(['workspace_id', 'fallback_destination_id'], 'deliveries_fallback_fk')->references(['workspace_id', 'id'])->on('destinations')->restrictOnDelete();
        });
        Schema::create('maintenance_windows', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->index(['workspace_id', 'enabled', 'starts_at', 'ends_at'], 'maintenance_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_windows');
        Schema::table('deliveries', function (Blueprint $t): void {
            $t->dropForeign('deliveries_fallback_fk');
            $t->dropColumn(['priority', 'fallback_destination_id']);
        });
        Schema::table('alerts', function (Blueprint $t): void {
            $t->dropIndex(['state', 'expires_at']);
            $t->dropIndex('alerts_storm_window_idx');
            $t->dropColumn(['expires_at', 'expired_at', 'storm_suppressed']);
        });
    }
};
