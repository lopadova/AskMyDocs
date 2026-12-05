<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kb_analysis_settings', function (Blueprint $table): void {
            $table->boolean('project_manual_enabled')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kb_analysis_settings', function (Blueprint $table): void {
            $table->dropColumn('project_manual_enabled');
        });
    }
};
