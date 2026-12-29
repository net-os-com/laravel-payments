<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function getConnection(): ?string
    {
        return config('payments.connections.tenant');
    }

    public function up(): void
    {
        Schema::table('payment_discount_codes', function (Blueprint $table): void {
            $table->string('source')->default('app')->after('provider_promotion_code_id');
            $table->timestamp('deleted_at')->nullable()->after('deactivated_by');

            // Stripe accepts a code again once the earlier one is inactive.
            $table->dropUnique(['code']);
            $table->index('code');
            $table->unique(['provider_account_id', 'provider_promotion_code_id'], 'payment_discount_codes_provider_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payment_discount_codes', function (Blueprint $table): void {
            $table->dropUnique('payment_discount_codes_provider_unique');
            $table->dropIndex(['code']);
            $table->unique('code');
            $table->dropColumn(['source', 'deleted_at']);
        });
    }
};
