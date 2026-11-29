<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('entitlements-revenuecat.customers_table', 'revenuecat_customers'), function (Blueprint $table) {
            $table->id();
            $table->morphs('owner');
            $table->string('app_user_id')->unique();
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('entitlements-revenuecat.customers_table', 'revenuecat_customers'));
    }
};
