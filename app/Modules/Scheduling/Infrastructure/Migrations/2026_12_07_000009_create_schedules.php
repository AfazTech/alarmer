<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedules', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('source_id');
            $t->foreign(['workspace_id', 'source_id'], 'schedules_source_fk')->references(['workspace_id', 'id'])->on('sources')->restrictOnDelete();
            $t->string('name', 100);
            $t->string('kind', 16);
            $t->string('timezone', 64);
            $t->json('definition');
            $t->json('event');
            $t->string('missed_policy', 16);
            $t->boolean('enabled')->default(true);
            $t->dateTime('next_at')->nullable();
            $t->timestamps();
            $t->unique(['workspace_id', 'id']);
            $t->index(['enabled', 'next_at']);
        });
        Schema::create('schedule_occurrences', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('schedule_id');
            $t->foreign(['workspace_id', 'schedule_id'], 'occurrences_schedule_fk')->references(['workspace_id', 'id'])->on('schedules')->restrictOnDelete();
            $t->dateTime('scheduled_at');
            $t->string('state', 16);
            $t->ulid('event_id')->nullable();
            $t->foreign(['workspace_id', 'event_id'], 'occurrences_event_fk')->references(['workspace_id', 'id'])->on('ingress_events')->restrictOnDelete();
            $t->timestamp('created_at');
            $t->unique(['workspace_id', 'schedule_id', 'scheduled_at'], 'schedule_occurrence_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_occurrences');
        Schema::dropIfExists('schedules');
    }
};
