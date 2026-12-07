<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('alert_id');
            $t->ulid('destination_id');
            $t->foreign(['workspace_id', 'alert_id'], 'delivery_alert_fk')->references(['workspace_id', 'id'])->on('alerts')->restrictOnDelete();
            $t->foreign(['workspace_id', 'destination_id'], 'delivery_destination_fk')->references(['workspace_id', 'id'])->on('destinations')->restrictOnDelete();
            $t->string('state', 24);
            $t->json('payload');
            $t->unsignedTinyInteger('max_attempts');
            $t->unsignedTinyInteger('attempt_count')->default(0);
            $t->unsignedSmallInteger('backoff_seconds');
            $t->timestamp('due_at');
            $t->timestamp('lease_until')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'alert_id', 'destination_id']);
            $t->unique(['workspace_id', 'id']);
            $t->index(['state', 'due_at']);
            $t->index(['state', 'lease_until']);
        });
        Schema::create('delivery_attempts', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('delivery_id');
            $t->foreign(['workspace_id', 'delivery_id'], 'attempt_delivery_fk')->references(['workspace_id', 'id'])->on('deliveries')->restrictOnDelete();
            $t->unsignedTinyInteger('number');
            $t->string('state', 24);
            $t->string('error_code', 64)->nullable();
            $t->string('provider_id', 200)->nullable();
            $t->timestamp('started_at');
            $t->timestamp('finished_at')->nullable();
            $t->unique(['workspace_id', 'delivery_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_attempts');
        Schema::dropIfExists('deliveries');
    }
};
