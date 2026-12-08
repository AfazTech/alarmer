<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_retention_settings', function (Blueprint $t): void {
            $t->foreignUlid('workspace_id')->primary()->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('content_days');
            $t->timestamp('updated_at');
        });
        Schema::table('alerts', function (Blueprint $t): void {
            $t->dateTime('content_pruned_at')->nullable();
            $t->index(['workspace_id', 'content_pruned_at', 'state'], 'alert_content_retention');
        });
        Schema::table('ingress_events', function (Blueprint $t): void {
            $t->dateTime('content_pruned_at')->nullable();
            $t->index(['workspace_id', 'content_pruned_at', 'state', 'received_at'], 'event_content_retention');
        });
        Schema::create('report_rollups', function (Blueprint $t): void {
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->date('day');
            $t->json('summary');
            $t->timestamp('generated_at');
            $t->primary(['workspace_id', 'day']);
        });
    }

    public function down(): void
    {
        // A rollback must not hide irreversible history redaction.
        if (DB::table('ingress_events')->whereNotNull('content_pruned_at')->exists()
            || DB::table('alerts')->whereNotNull('content_pruned_at')->exists()) {
            throw new RuntimeException('Cannot roll back content retention after pruning.');
        }
        Schema::dropIfExists('report_rollups');
        Schema::table('ingress_events', function (Blueprint $t): void {
            $t->dropIndex('event_content_retention');
            $t->dropColumn('content_pruned_at');
        });
        Schema::table('alerts', function (Blueprint $t): void {
            $t->dropIndex('alert_content_retention');
            $t->dropColumn('content_pruned_at');
        });
        Schema::dropIfExists('content_retention_settings');
    }
};
