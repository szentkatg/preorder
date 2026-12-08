<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erp_order_api_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('is_enabled')->default(false);
            $table->string('endpoint_url', 2048)->nullable();
            $table->text('authorization_header')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        DB::table('erp_order_api_settings')->insert(['id' => 1, 'is_enabled' => false, 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('erp_order_api_attempts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('request_id')->unique();
            // Audit snapshots survive deletion of the order or user, as with order_status_logs.
            $table->unsignedBigInteger('order_id');
            $table->string('reference_number');
            $table->string('partner_code');
            $table->string('address_code');
            $table->unsignedBigInteger('partner_user_id');
            $table->unsignedBigInteger('admin_user_id');
            $table->string('user_name');
            $table->string('user_email');
            $table->string('ip_address', 45)->nullable();
            $table->unsignedInteger('settings_revision');
            $table->char('payload_hash', 64);
            $table->boolean('resend_confirmed')->default(false);
            $table->string('status', 24)->index();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->integer('erp_sordid')->nullable();
            $table->string('message', 1000)->nullable();
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->index(['order_id', 'id']);
        });
        foreach (['View:ErpOrderApiSettings', 'Update:ErpOrderApiSettings'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('erp_order_api_attempts');
        Schema::dropIfExists('erp_order_api_settings');
        // Keep permission assignments, as other pricing/settings migrations do.
    }
};
