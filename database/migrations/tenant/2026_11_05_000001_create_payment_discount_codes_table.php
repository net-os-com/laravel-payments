<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function getConnection(): ?string
    {
        return config('payments.connections.tenant');
    }

    /**
     * The mirror of a discount code at the provider: for Stripe, a coupon with its promotion code.
     */
    public function up(): void
    {
        Schema::create('payment_discount_codes', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('code')->unique();
            $table->string('type');
            $table->unsignedTinyInteger('percent_off');
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            $table->string('provider');
            $table->string('provider_account_id');
            $table->string('provider_coupon_id');
            $table->string('provider_promotion_code_id');
            $table->unsignedInteger('times_redeemed')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->unsignedBigInteger('deactivated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_discount_codes');
    }
};
