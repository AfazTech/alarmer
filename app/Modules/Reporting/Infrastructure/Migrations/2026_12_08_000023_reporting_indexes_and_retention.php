<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('retention_settings', function (Blueprint $t): void {
            $t->foreignUlid('workspace_id')->primary()->constrained()->restrictOnDelete();
            $t->unsignedSmallInteger('raw_days');
            $t->timestamp('updated_at');
        });
        Schema::table('alerts', fn (Blueprint $t) => $t->index(['workspace_id', 'created_at', 'id'], 'report_alert_time'));
        Schema::table('deliveries', fn (Blueprint $t) => $t->index(['workspace_id', 'created_at', 'id'], 'report_delivery_time'));
        Schema::table('delivery_attempts', fn (Blueprint $t) => $t->index(['workspace_id', 'started_at', 'id'], 'report_attempt_time'));
    }

    public function down(): void
    {
        Schema::table('delivery_attempts', fn (Blueprint $t) => $t->dropIndex('report_attempt_time'));
        Schema::table('deliveries', fn (Blueprint $t) => $t->dropIndex('report_delivery_time'));
        Schema::table('alerts', fn (Blueprint $t) => $t->dropIndex('report_alert_time'));
        Schema::dropIfExists('retention_settings');
    }
};
