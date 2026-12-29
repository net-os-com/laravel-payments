<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NetOS\Payments\Enums\PaymentAccountStatus;
use NetOS\Payments\Events\PaymentCheckoutUpdated;
use NetOS\Payments\Events\PaymentDiscountCodeChanged;
use NetOS\Payments\Jobs\ProcessWebhookEventJob;
use NetOS\Payments\Models\PaymentAccount;
use NetOS\Payments\Models\PaymentWebhookEvent;

function signedStripeHeader(string $payload, string $secret): string
{
    $timestamp = time();

    return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $payload, $secret));
}

function checkoutEvent(string $id = 'evt_1'): string
{
    return json_encode([
        'id' => $id,
        'object' => 'event',
        'type' => 'checkout.session.completed',
        'account' => 'acct_test',
        'data' => ['object' => ['id' => 'cs_test_1', 'object' => 'checkout.session']],
    ], JSON_THROW_ON_ERROR);
}

function postWebhook(object $test, string $payload, ?string $signature = null): Illuminate\Testing\TestResponse
{
    return $test->call('POST', '/payments/webhooks/stripe', [], [], [], [
        'HTTP_STRIPE_SIGNATURE' => $signature ?? signedStripeHeader($payload, 'whsec_snapshot'),
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $payload);
}

it('rejects a body that is not JSON with 400', function (): void {
    postWebhook($this, 'not json', 't=1,v1=x')->assertStatus(400);
});

it('rejects an invalid signature with 400', function (): void {
    postWebhook($this, checkoutEvent(), 't=1,v1=bad')->assertStatus(400);
    expect(PaymentWebhookEvent::query()->count())->toBe(0);
});

it('returns 404 for an unknown provider', function (): void {
    $this->postJson('/payments/webhooks/other', [])->assertNotFound();
});

it('stores a signed event once and queues it', function (): void {
    Queue::fake();

    postWebhook($this, checkoutEvent())->assertNoContent();

    $this->assertDatabaseHas('payment_webhook_events', ['provider_event_id' => 'evt_1', 'provider_account_id' => 'acct_test']);
    Queue::assertPushed(ProcessWebhookEventJob::class, 1);
});

it('queues a redelivery of an unprocessed event again but not of a processed one', function (): void {
    Queue::fake();
    postWebhook($this, checkoutEvent())->assertNoContent();
    postWebhook($this, checkoutEvent())->assertNoContent();

    Queue::assertPushed(ProcessWebhookEventJob::class, 2);
    expect(PaymentWebhookEvent::query()->count())->toBe(1);

    PaymentWebhookEvent::query()->update(['processed_at' => now()]);
    postWebhook($this, checkoutEvent())->assertNoContent();
    Queue::assertPushed(ProcessWebhookEventJob::class, 2);
});

it('turns a checkout event into PaymentCheckoutUpdated and marks it processed', function (): void {
    Event::fake([PaymentCheckoutUpdated::class]);
    Queue::fake();
    postWebhook($this, checkoutEvent());
    $event = PaymentWebhookEvent::query()->sole();

    (new ProcessWebhookEventJob($event->id))->handle();

    Event::assertDispatched(PaymentCheckoutUpdated::class, fn (PaymentCheckoutUpdated $updated): bool => $updated->providerCheckoutId === 'cs_test_1'
        && $updated->providerAccountId === 'acct_test');
    expect($event->refresh()->processed_at)->not->toBeNull()
        ->and($event->attempts)->toBe(1);

    (new ProcessWebhookEventJob($event->id))->handle();
    Event::assertDispatchedTimes(PaymentCheckoutUpdated::class, 1);
});

function deauthorizedEvent(string $accountId = 'acct_test'): string
{
    return json_encode([
        'id' => 'evt_deauthorized',
        'object' => 'event',
        'type' => 'account.application.deauthorized',
        'account' => $accountId,
        'data' => ['object' => ['id' => 'ca_test', 'object' => 'application', 'name' => 'Platform']],
    ], JSON_THROW_ON_ERROR);
}

it('deactivates the account when its holder disconnects the platform, without calling Stripe', function (): void {
    Queue::fake();
    $account = PaymentAccount::query()->create([
        'owner_type' => 'tenant',
        'owner_id' => 'tenant-1',
        'provider' => 'stripe',
        'provider_account_id' => 'acct_test',
        'status' => PaymentAccountStatus::ACTIVE,
    ]);
    postWebhook($this, deauthorizedEvent())->assertNoContent();
    $event = PaymentWebhookEvent::query()->sole();

    (new ProcessWebhookEventJob($event->id))->handle();

    $this->assertDatabaseHas('payment_accounts', ['id' => $account->id, 'status' => 'deactivated']);
    $this->assertDatabaseMissing('payment_accounts', ['id' => $account->id, 'deactivated_at' => null]);
    $this->assertDatabaseMissing('payment_webhook_events', ['id' => $event->id, 'processed_at' => null]);
    expect($this->stripe->requests)->toBeEmpty();
});

it('marks a disconnect of an unknown account as processed', function (): void {
    Queue::fake();
    postWebhook($this, deauthorizedEvent('acct_unknown'))->assertNoContent();
    $event = PaymentWebhookEvent::query()->sole();

    (new ProcessWebhookEventJob($event->id))->handle();

    $this->assertDatabaseMissing('payment_webhook_events', ['id' => $event->id, 'processed_at' => null]);
    expect(PaymentAccount::query()->count())->toBe(0);
});

it('queues stored unprocessed events again with the retry command', function (): void {
    Queue::fake();
    postWebhook($this, checkoutEvent('evt_old'));
    postWebhook($this, checkoutEvent('evt_done'));
    PaymentWebhookEvent::query()->update(['created_at' => now()->subHour()]);
    PaymentWebhookEvent::query()->where('provider_event_id', 'evt_done')->update(['processed_at' => now()]);
    Queue::fake();

    $this->artisan('payments:retry-webhooks')->expectsOutput('Queued 1 webhook event.')->assertSuccessful();

    Queue::assertPushed(ProcessWebhookEventJob::class, 1);
});

it('syncs the account when its tax settings or invoice settings change', function (string $type): void {
    Queue::fake();
    $this->stripe->on('GET /v2/core/accounts/acct_test', ['id' => 'acct_test', 'object' => 'v2.core.account', 'display_name' => 'Operator']);
    $this->stripe->on('GET /v1/tax/settings', ['object' => 'tax.settings', 'status' => 'active']);
    $this->stripe->on('GET /v1/tax/registrations', ['object' => 'list', 'url' => '/v1/tax/registrations', 'has_more' => false, 'data' => []]);
    $this->stripe->on('GET /v1/accounts/acct_test', ['id' => 'acct_test', 'object' => 'account']);
    $account = PaymentAccount::query()->create([
        'owner_type' => 'tenant',
        'owner_id' => 'tenant-1',
        'provider' => 'stripe',
        'provider_account_id' => 'acct_test',
        'status' => PaymentAccountStatus::ONBOARDING,
    ]);
    postWebhook($this, json_encode([
        'id' => 'evt_settings',
        'object' => 'event',
        'type' => $type,
        'account' => 'acct_test',
        'data' => ['object' => ['object' => 'tax.settings']],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    (new ProcessWebhookEventJob(PaymentWebhookEvent::query()->sole()->id))->handle();

    expect($account->fresh()->synced_at)->not->toBeNull()
        ->and($account->fresh()->configuration->taxStatus)->toBe('active');
})->with(['tax.settings.updated', 'account.updated']);

it('announces a changed discount code', function (string $type, string $id, ?string $couponId, ?string $promotionCodeId, bool $isDeleted): void {
    Event::fake([PaymentDiscountCodeChanged::class]);

    postWebhook($this, json_encode([
        'id' => 'evt_1', 'object' => 'event', 'type' => $type, 'account' => 'acct_test', 'created' => 1_798_000_000,
        'data' => ['object' => ['id' => $id]],
    ], JSON_THROW_ON_ERROR))->assertNoContent();

    Event::assertDispatched(
        PaymentDiscountCodeChanged::class,
        fn (PaymentDiscountCodeChanged $event): bool => $event->providerAccountId === 'acct_test'
            && $event->change->providerCouponId === $couponId
            && $event->change->providerPromotionCodeId === $promotionCodeId
            && $event->change->isDeleted === $isDeleted
            && $event->change->occurredAt->getTimestamp() === 1_798_000_000,
    );
})->with([
    ['coupon.created', 'co_1', 'co_1', null, false],
    ['coupon.updated', 'co_1', 'co_1', null, false],
    ['coupon.deleted', 'co_1', 'co_1', null, true],
    ['promotion_code.created', 'promo_1', null, 'promo_1', false],
    ['promotion_code.updated', 'promo_1', null, 'promo_1', false],
]);
