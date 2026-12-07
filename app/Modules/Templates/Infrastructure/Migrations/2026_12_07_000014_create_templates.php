<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('templates', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->string('name', 100);
            $t->timestamps();
            $t->unique(['workspace_id', 'id']);
        });
        Schema::create('template_versions', function (Blueprint $t): void {
            $t->ulid('id')->primary();
            $t->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $t->ulid('template_id');
            $t->foreign(['workspace_id', 'template_id'], 'template_family_fk')->references(['workspace_id', 'id'])->on('templates')->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->json('definition');
            $t->timestamp('created_at');
            $t->unique(['workspace_id', 'id']);
            $t->unique(['workspace_id', 'template_id', 'revision'], 'template_revision_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('template_versions');
        Schema::dropIfExists('templates');
    }
};
