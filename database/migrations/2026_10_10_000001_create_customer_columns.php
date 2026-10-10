<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Subscription customer reference code (customerReferenceCode).
            $table->string('iyzico_id')->nullable()->index();
            // Card storage user key (cardUserKey) and the default stored card (cardToken).
            $table->string('iyzico_card_user_key')->nullable();
            $table->string('iyzico_card_token')->nullable();
            $table->string('pm_type')->nullable();
            $table->string('pm_last_four', 4)->nullable();
            $table->timestamp('trial_ends_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex([
                'iyzico_id',
            ]);

            $table->dropColumn([
                'iyzico_id',
                'iyzico_card_user_key',
                'iyzico_card_token',
                'pm_type',
                'pm_last_four',
                'trial_ends_at',
            ]);
        });
    }
};
