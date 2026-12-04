<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('global_runtime_settings', function (Blueprint $table): void {
            $table->string('setting_key', 120)->primary();
            $table->text('stored_value');
            $table->uuid('revision');
        });

        Schema::create('global_runtime_setting_audit', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('actor_id');
            $table->string('setting_key', 120);
            $table->string('action', 16);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('global_runtime_setting_audit');
        Schema::dropIfExists('global_runtime_settings');
    }
};
