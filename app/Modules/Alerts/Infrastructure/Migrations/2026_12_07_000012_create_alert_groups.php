<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_groups', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('rule_version_id');
            $t->foreign(['workspace_id', 'rule_version_id'], 'group_version_fk')->references(['workspace_id', 'id'])->on('rule_versions')->restrictOnDelete();
            $t->char('group_key', 64);
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->json('labels');
            $t->unique(['workspace_id', 'id']);
            $t->unique(['workspace_id', 'rule_version_id', 'group_key'], 'group_bucket_unique');
        });
        Schema::table('alerts', function (Blueprint $t): void {
            $t->ulid('group_id')->nullable();
            $t->foreign(['workspace_id', 'group_id'], 'alerts_group_fk')->references(['workspace_id', 'id'])->on('alert_groups')->restrictOnDelete();
        });
        Schema::table('delivery_attempts', function (Blueprint $t): void {
            $t->string('batch_key', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('delivery_attempts', fn (Blueprint $t) => $t->dropColumn('batch_key'));
        Schema::table('alerts', function (Blueprint $t): void {
            $t->dropForeign('alerts_group_fk');
            $t->dropColumn('group_id');
        });
        Schema::dropIfExists('alert_groups');
    }
};
