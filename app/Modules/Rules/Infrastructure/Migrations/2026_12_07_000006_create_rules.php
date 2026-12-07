<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rules', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('source_id');
            $t->foreign(['workspace_id', 'source_id'], 'rules_source_fk')->references(['workspace_id', 'id'])->on('sources')->restrictOnDelete();
            $t->string('name', 100);
            $t->json('identity');
            $t->unsignedInteger('active_revision');
            $t->boolean('enabled')->default(true);
            $t->timestamps();
            $t->unique(['workspace_id', 'id']);
            $t->index(['workspace_id', 'source_id']);
        });
        Schema::create('rule_versions', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('rule_id');
            $t->foreign(['workspace_id', 'rule_id'], 'rule_versions_rule_fk')->references(['workspace_id', 'id'])->on('rules')->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->json('definition');
            $t->timestamp('created_at');
            $t->unique(['workspace_id', 'id']);
            $t->unique(['workspace_id', 'rule_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_versions');
        Schema::dropIfExists('rules');
    }
};
