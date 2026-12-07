<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sources', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('transport', 16);
            $table->char('token_hash', 64)->unique();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['workspace_id', 'id']);
        });
        Schema::create('ingress_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $table->ulid('source_id');
            $table->foreign(['workspace_id', 'source_id'])->references(['workspace_id', 'id'])->on('sources')->restrictOnDelete();
            $table->string('external_event_id', 200);
            $table->char('event_key', 64);
            $table->char('payload_hash', 64);
            $table->longText('raw_encrypted')->nullable();
            $table->json('canonical');
            $table->string('adapter_revision', 32);
            $table->string('state', 16)->default('accepted');
            $table->timestamp('received_at');
            $table->timestamp('normalized_at')->nullable();
            $table->unique(['workspace_id', 'source_id', 'event_key']);
            $table->unique(['workspace_id', 'id']);
            $table->index(['workspace_id', 'received_at']);
        });
        Schema::create('outbox_messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $table->ulid('event_id');
            $table->foreign(['workspace_id', 'event_id'])->references(['workspace_id', 'id'])->on('ingress_events')->restrictOnDelete();
            $table->string('kind', 40);
            $table->timestamp('available_at');
            $table->timestamp('completed_at')->nullable();
            $table->unsignedInteger('dispatch_count')->default(0);
            $table->unique(['workspace_id', 'event_id', 'kind']);
            $table->index(['completed_at', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_messages');
        Schema::dropIfExists('ingress_events');
        Schema::dropIfExists('sources');
    }
};
