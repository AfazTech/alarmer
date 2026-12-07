<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('rule_id');
            $t->ulid('rule_version_id');
            $t->foreign(['workspace_id', 'rule_id'], 'alerts_rule_fk')->references(['workspace_id', 'id'])->on('rules')->restrictOnDelete();
            $t->foreign(['workspace_id', 'rule_version_id'], 'alerts_version_fk')->references(['workspace_id', 'id'])->on('rule_versions')->restrictOnDelete();
            $t->char('identity_key', 64);
            $t->string('state', 16);
            $t->string('title', 255);
            $t->string('severity', 16);
            $t->unsignedInteger('occurrences')->default(1);
            $t->string('last_occurred_at', 32);
            $t->timestamp('created_at');
            $t->timestamp('resolved_at')->nullable();
            $t->unique(['workspace_id', 'id']);
            $t->index(['workspace_id', 'state', 'created_at']);
        });
        Schema::create('alert_identities', function (Blueprint $t): void {
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('rule_id');
            $t->char('identity_key', 64);
            $t->ulid('active_alert_id')->nullable();
            $t->string('watermark', 32);
            $t->primary(['workspace_id', 'rule_id', 'identity_key']);
            $t->foreign(['workspace_id', 'rule_id'], 'alert_identity_rule_fk')->references(['workspace_id', 'id'])->on('rules')->restrictOnDelete();
            $t->foreign(['workspace_id', 'active_alert_id'], 'alert_identity_active_fk')->references(['workspace_id', 'id'])->on('alerts')->restrictOnDelete();
        });
        Schema::create('alert_timeline', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('alert_id');
            $t->foreign(['workspace_id', 'alert_id'], 'timeline_alert_fk')->references(['workspace_id', 'id'])->on('alerts')->restrictOnDelete();
            $t->ulid('event_id')->nullable();
            $t->foreign(['workspace_id', 'event_id'], 'timeline_event_fk')->references(['workspace_id', 'id'])->on('ingress_events')->restrictOnDelete();
            $t->string('action', 40);
            $t->json('details');
            $t->timestamp('created_at');
            $t->index(['workspace_id', 'alert_id', 'created_at']);
        });
        Schema::create('rule_evaluations', function (Blueprint $t): void {
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('event_id');
            $t->ulid('rule_id');
            $t->ulid('rule_version_id');
            $t->string('outcome', 32);
            $t->timestamp('created_at');
            $t->primary(['workspace_id', 'event_id', 'rule_id']);
            $t->foreign(['workspace_id', 'event_id'], 'eval_event_fk')->references(['workspace_id', 'id'])->on('ingress_events')->restrictOnDelete();
            $t->foreign(['workspace_id', 'rule_id'], 'eval_rule_fk')->references(['workspace_id', 'id'])->on('rules')->restrictOnDelete();
            $t->foreign(['workspace_id', 'rule_version_id'], 'eval_version_fk')->references(['workspace_id', 'id'])->on('rule_versions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_evaluations');
        Schema::dropIfExists('alert_timeline');
        Schema::dropIfExists('alert_identities');
        Schema::dropIfExists('alerts');
    }
};
