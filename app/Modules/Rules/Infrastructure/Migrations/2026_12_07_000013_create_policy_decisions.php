<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_decisions', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('alert_id');
            $t->foreign(['workspace_id', 'alert_id'], 'decision_alert_fk')->references(['workspace_id', 'id'])->on('alerts')->restrictOnDelete();
            $t->string('decision_key', 80);
            $t->json('guards');
            $t->json('expression');
            $t->json('event');
            $t->string('state', 16)->default('pending');
            $t->dateTime('due_at');
            $t->dateTime('decided_at')->nullable();
            $t->unique(['workspace_id', 'alert_id', 'decision_key'], 'decision_logical_unique');
            $t->index(['state', 'due_at']);
        });
        Schema::table('deliveries', function (Blueprint $t): void {
            $t->json('guards')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', fn (Blueprint $t) => $t->dropColumn('guards'));
        Schema::dropIfExists('policy_decisions');
    }
};
