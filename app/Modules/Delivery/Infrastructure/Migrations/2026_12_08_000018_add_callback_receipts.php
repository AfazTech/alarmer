<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_instances', fn (Blueprint $t) => $t->char('receipt_token_hash', 64)->nullable());
        Schema::table('delivery_attempts', function (Blueprint $t): void {
            $t->string('receipt_state', 16)->nullable();
            $t->dateTime('receipt_at')->nullable();
        });
        Schema::create('provider_receipts', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('provider_instance_id');
            $t->foreign(['workspace_id', 'provider_instance_id'], 'receipt_provider_fk')->references(['workspace_id', 'id'])->on('provider_instances')->restrictOnDelete();
            $t->char('event_key', 64);
            $t->char('payload_hash', 64);
            $t->dateTime('created_at');
            $t->unique(['workspace_id', 'provider_instance_id', 'event_key'], 'receipt_event_unique');
        });
        Schema::create('used_action_links', function (Blueprint $t): void {
            $t->char('nonce_hash', 64)->primary();
            $t->dateTime('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('used_action_links');
        Schema::dropIfExists('provider_receipts');
        Schema::table('delivery_attempts', fn (Blueprint $t) => $t->dropColumn(['receipt_state', 'receipt_at']));
        Schema::table('provider_instances', fn (Blueprint $t) => $t->dropColumn('receipt_token_hash'));
    }
};
