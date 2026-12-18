<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::connection(config('payments.connections.central'))->table('payment_accounts', function (Blueprint $table): void {
            $table->json('configuration')->nullable()->after('requirements_due');
            $table->json('metadata')->nullable()->after('configuration');
        });
    }

    public function down(): void
    {
        Schema::connection(config('payments.connections.central'))->table('payment_accounts', function (Blueprint $table): void {
            $table->dropColumn(['configuration', 'metadata']);
        });
    }
};
