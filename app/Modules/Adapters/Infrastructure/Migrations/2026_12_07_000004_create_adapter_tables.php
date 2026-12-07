<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('adapters', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['workspace_id', 'id']);
        });
        Schema::create('adapter_versions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $table->ulid('adapter_id');
            $table->foreign(['workspace_id', 'adapter_id'], 'adapter_versions_family_fk')->references(['workspace_id', 'id'])->on('adapters')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->json('definition');
            $table->timestamp('created_at');
            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'adapter_id', 'revision'], 'adapter_versions_revision_unique');
        });
        Schema::create('source_adapter_bindings', function (Blueprint $table): void {
            $table->foreignUlid('workspace_id')->constrained()->restrictOnDelete();
            $table->ulid('source_id');
            $table->ulid('adapter_version_id');
            $table->primary(['workspace_id', 'source_id']);
            $table->foreign(['workspace_id', 'source_id'], 'source_adapter_source_fk')->references(['workspace_id', 'id'])->on('sources')->restrictOnDelete();
            $table->foreign(['workspace_id', 'adapter_version_id'], 'source_adapter_version_fk')->references(['workspace_id', 'id'])->on('adapter_versions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_adapter_bindings');
        Schema::dropIfExists('adapter_versions');
        Schema::dropIfExists('adapters');
    }
};
