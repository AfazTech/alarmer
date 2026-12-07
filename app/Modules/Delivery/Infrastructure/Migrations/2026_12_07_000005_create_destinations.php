<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('destinations', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->string('channel', 16);
            $t->text('configuration');
            $t->boolean('enabled')->default(true);
            $t->unsignedSmallInteger('interval_seconds');
            $t->timestamp('next_send_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('destinations');
    }
};
