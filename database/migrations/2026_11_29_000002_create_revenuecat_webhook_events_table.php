<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('entitlements-revenuecat.webhook_events_table', 'revenuecat_webhook_events'), function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('type');
            $table->string('app_user_id')->nullable()->index();
            $table->string('environment')->nullable();
            $table->json('payload');
            $table->timestamp('processed_at')->nullable();
            $table->string('outcome')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('entitlements-revenuecat.webhook_events_table', 'revenuecat_webhook_events'));
    }
};
