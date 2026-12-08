<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_instances', function (Blueprint $t): void {
            $t->string('managed_key', 64)->nullable();
            $t->unsignedInteger('managed_version')->nullable();
        });
        Schema::create('managed_provider_slots', function (Blueprint $t): void {
            $t->string('profile_key', 64)->primary();
            $t->dateTime('next_send_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('provider_instances')->whereNotNull('managed_key')->exists()) {
            throw new RuntimeException('Managed provider instances must be migrated before rollback.');
        }
        Schema::dropIfExists('managed_provider_slots');
        Schema::table('provider_instances', fn (Blueprint $t) => $t->dropColumn(['managed_key', 'managed_version']));
    }
};
