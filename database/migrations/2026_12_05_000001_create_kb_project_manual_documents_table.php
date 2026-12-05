<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kb_project_manual_documents', function (Blueprint $table): void {
            $table->foreignId('document_id')->primary()->constrained('knowledge_documents')->cascadeOnDelete();
            $table->string('tenant_id', 50);
            $table->string('project_key', 120);
            $table->string('source_revision', 64);
            $table->string('version_hash')->nullable();
            $table->string('document_hash')->nullable();
            $table->timestamp('indexed_at')->nullable();
            $table->unsignedBigInteger('extraction_id')->nullable();
            $table->json('payload');
            $table->timestamps();
            $table->index(['tenant_id', 'project_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kb_project_manual_documents');
    }
};
