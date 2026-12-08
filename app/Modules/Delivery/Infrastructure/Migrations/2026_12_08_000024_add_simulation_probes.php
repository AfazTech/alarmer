<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('destination_probes', function (Blueprint $t): void {
            $t->string('purpose', 16)->default('verification');
            $t->longText('simulation_encrypted')->nullable();
            $t->ulid('expected_provider_id')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('destination_probes')->where('purpose', 'simulation')->exists()) {
            throw new RuntimeException('Cannot roll back while simulation probe history exists.');
        }
        Schema::table('destination_probes', fn (Blueprint $t) => $t->dropColumn(['purpose', 'simulation_encrypted', 'expected_provider_id']));
    }
};
