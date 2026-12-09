<?php

namespace NetOS\Payments\Tests;

use NetOS\Payments\Enums\Provider;
use NetOS\Payments\PaymentContext;
use NetOS\Payments\PaymentsServiceProvider;
use NetOS\Payments\Tests\Support\FakeStripe;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Stripe\ApiRequestor;

abstract class TestCase extends Orchestra
{
    protected FakeStripe $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = new FakeStripe();
        ApiRequestor::setHttpClient($this->stripe);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [
            LaravelDataServiceProvider::class,
            PaymentsServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('payments.stripe.secret', 'sk_test_package');
        $app['config']->set('payments.stripe.webhook_secrets', ['snapshot' => 'whsec_snapshot', 'thin' => 'whsec_thin']);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/tenant');
    }

    protected function context(?string $accountId = 'acct_test'): PaymentContext
    {
        return new PaymentContext(Provider::STRIPE, $accountId);
    }
}
