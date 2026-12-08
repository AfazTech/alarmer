<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->json('destination_ids');
            $t->timestamps();
            $t->unique(['workspace_id', 'id']);
        });
        Schema::create('contact_groups', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->json('contact_ids');
            $t->timestamps();
            $t->unique(['workspace_id', 'id']);
        });
        Schema::create('on_call_rotations', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->json('contact_ids');
            $t->dateTime('starts_at');
            $t->unsignedInteger('shift_seconds');
            $t->string('timezone', 64);
            $t->timestamps();
            $t->unique(['workspace_id', 'id']);
        });
        Schema::create('on_call_overrides', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('rotation_id');
            $t->ulid('contact_id');
            $t->foreign(['workspace_id', 'rotation_id'], 'override_rotation_fk')->references(['workspace_id', 'id'])->on('on_call_rotations')->restrictOnDelete();
            $t->foreign(['workspace_id', 'contact_id'], 'override_contact_fk')->references(['workspace_id', 'id'])->on('contacts')->restrictOnDelete();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->timestamps();
            $t->index(['workspace_id', 'rotation_id', 'starts_at', 'ends_at'], 'override_interval_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('on_call_overrides');
        Schema::dropIfExists('on_call_rotations');
        Schema::dropIfExists('contact_groups');
        Schema::dropIfExists('contacts');
    }
};
