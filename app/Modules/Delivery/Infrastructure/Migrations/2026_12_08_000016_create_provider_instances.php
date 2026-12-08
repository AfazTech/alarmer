<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_instances', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->string('channel', 16);
            $t->text('configuration');
            $t->unsignedInteger('revision')->default(1);
            $t->boolean('enabled')->default(true);
            $t->unsignedSmallInteger('interval_seconds');
            $t->timestamp('next_send_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'id']);
        });
        Schema::table('destinations', function (Blueprint $t): void {
            $t->ulid('provider_instance_id')->nullable();
            $t->foreign(['workspace_id', 'provider_instance_id'], 'destination_instance_fk')->references(['workspace_id', 'id'])->on('provider_instances')->restrictOnDelete();
        });
        Schema::table('delivery_attempts', function (Blueprint $t): void {
            $t->ulid('provider_instance_id')->nullable();
            $t->unsignedInteger('provider_revision')->nullable();
            $t->foreign(['workspace_id', 'provider_instance_id'], 'attempt_instance_fk')->references(['workspace_id', 'id'])->on('provider_instances')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('destinations')->whereNotNull('provider_instance_id')->exists()) {
            throw new RuntimeException('Cannot roll back while shared provider destinations exist.');
        }
        Schema::table('delivery_attempts', function (Blueprint $t): void {
            $t->dropForeign('attempt_instance_fk');
            $t->dropColumn(['provider_instance_id', 'provider_revision']);
        });
        Schema::table('destinations', function (Blueprint $t): void {
            $t->dropForeign('destination_instance_fk');
            $t->dropColumn('provider_instance_id');
        });
        Schema::dropIfExists('provider_instances');
    }
};
