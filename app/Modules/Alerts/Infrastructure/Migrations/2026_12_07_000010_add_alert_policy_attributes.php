<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alerts', function (Blueprint $t): void {
            $t->timestamp('acknowledged_at')->nullable();
            $t->unsignedBigInteger('acknowledged_by')->nullable();
            $t->timestamp('silenced_until')->nullable();
        });
        Schema::table('deliveries', function (Blueprint $t): void {
            $t->string('step_key', 80)->default('notify:0');
            $t->boolean('stop_on_ack')->default(false);
            $t->boolean('respect_silence')->default(true);
            $t->unique(['workspace_id', 'alert_id', 'destination_id', 'step_key'], 'deliveries_logical_step_unique');
        });
        Schema::table('deliveries', function (Blueprint $t): void {
            $t->dropUnique(['workspace_id', 'alert_id', 'destination_id']);
        });
    }

    public function down(): void
    {
        // Refuse to collapse distinct logical deliveries if repeated steps exist.
        Schema::table('deliveries', function (Blueprint $t): void {
            $t->unique(['workspace_id', 'alert_id', 'destination_id']);
        });
        Schema::table('deliveries', function (Blueprint $t): void {
            $t->dropUnique('deliveries_logical_step_unique');
            $t->dropColumn(['step_key', 'stop_on_ack', 'respect_silence']);
        });
        Schema::table('alerts', function (Blueprint $t): void {
            $t->dropColumn(['acknowledged_at', 'acknowledged_by', 'silenced_until']);
        });
    }
};
