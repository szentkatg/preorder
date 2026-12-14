<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Separate explicit grants: never activate previously ignored legacy
        // address assignments when an account has the partner_admin role.
        Schema::create('partner_user_address_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_user_id')->constrained('partner_users')->cascadeOnDelete();
            $table->foreignId('partner_address_id')->constrained('partner_addresses')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['partner_user_id', 'partner_address_id'], 'partner_user_address_grants_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_user_address_grants');
    }
};
