<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_column_presets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('table_key', 64)->index();
            $table->string('name', 100);
            $table->string('name_key', 64);
            $table->text('notes')->nullable();
            $table->json('settings');
            $table->timestamps();
            $table->unique(['user_id', 'table_key', 'name_key'], 'admin_column_presets_owner_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_column_presets');
    }
};
