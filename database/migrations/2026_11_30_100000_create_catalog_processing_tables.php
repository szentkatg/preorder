<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_processing_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('pdf_path');
            $table->string('pdf_sha256', 64);
            $table->json('context');
            $table->json('images');
            $table->timestamps();
        });
        Schema::create('catalog_processing_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('catalog_processing_batches')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('operation', 20);
            $table->string('status', 20)->default('queued')->index();
            $table->json('settings');
            $table->json('summary')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });
        Schema::create('catalog_processing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('catalog_processing_runs')->cascadeOnDelete();
            // Keep the audit even if a master record is removed later.
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('color_id')->nullable();
            $table->string('kind', 20);
            $table->string('label');
            $table->string('state', 30);
            $table->json('before');
            $table->json('proposal');
            $table->json('evidence');
            $table->json('applied')->nullable();
            $table->timestamps();
            $table->index(['run_id', 'state']);
        });
        foreach (['Process:Catalog', 'Apply:Catalog'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_processing_items');
        Schema::dropIfExists('catalog_processing_runs');
        Schema::dropIfExists('catalog_processing_batches');
        Permission::where('guard_name', 'web')->whereIn('name', ['Process:Catalog', 'Apply:Catalog'])->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
