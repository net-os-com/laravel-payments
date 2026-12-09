# Testing

[Home](Home.md) › Testing

## Setup

| Part | What it is |
| --- | --- |
| Runner | Pest (`pestphp/pest: ^3.8\|^4.0`), configured in `phpunit.xml` with two suites, `Unit` (`tests/Unit`) and `Feature` (`tests/Feature`). |
| Application | Orchestra Testbench (`orchestra/testbench: ^10.0\|^11.0`). `tests/TestCase.php` boots `LaravelDataServiceProvider` and `PaymentsServiceProvider`. |
| Database | In-memory SQLite (the `testing` connection). `tests/Pest.php` applies `RefreshDatabase` to both suites, and `TestCase` loads both `database/migrations` and `database/migrations/tenant`, so the central and tenant tables live in one database. |
| Config | A fixed `app.key`, `payments.stripe.secret = sk_test_package`, and snapshot and thin webhook secrets (`whsec_snapshot`, `whsec_thin`). |
| Stripe | `tests/Support/FakeStripe.php`, see below. No network access or Stripe keys are needed. |
| Contexts | `TestCase::context(?string $accountId = 'acct_test')` returns `new PaymentContext(Provider::STRIPE, $accountId)`. |

### FakeStripe

`NetOS\Payments\Tests\Support\FakeStripe` implements Stripe's `Stripe\HttpClient\ClientInterface`. `TestCase::setUp()` registers it with `Stripe\ApiRequestor::setHttpClient()` and `tearDown()` removes it again, so the real `StripeClient` and the real drivers run, and only the HTTP layer is replaced.

| Method | Purpose |
| --- | --- |
| `on(string $route, array $body, int $status = 200)` | Queues a response for `"METHOD /path"`, e.g. `'POST /v1/checkout/sessions'`. `*` matches one path segment. Responses for a route are returned in order; the last one repeats. |
| `$requests` | Every request made: method, path, params (body and query) and headers. |
| `last(string $method, string $pathPattern)` | The most recent request matching the method and a path regex; throws when there is none. |
| `count(string $method, string $pathPattern)` | How many requests matched. |

A request without a registered response throws `RuntimeException('No fake Stripe response for ...')`, so a test fails on any Stripe call it did not expect.

The fake answers with what the test registers. It does not validate requests the way Stripe does, so the suite proves what the package sends, not that Stripe accepts it.

## Running the tests

```bash
composer install
composer test
```

`composer test` runs `pest`. Run one file or test with `vendor/bin/pest tests/Feature/WebhookTest.php` or `vendor/bin/pest --filter="rejects a body"`.

## CI

`.github/workflows/run-tests.yml` (workflow `run-tests`) runs on pushes and pull requests that change PHP files, `composer.json`, `phpunit.xml` or the workflow itself. The matrix is PHP 8.4 and 8.5 with Laravel 12 (`orchestra/testbench: 10.*`) and Laravel 13 (`orchestra/testbench: 11.*`). It installs with `--prefer-stable` and runs `vendor/bin/pest --ci`.

## Test files

### Unit

| File | Covers |
| --- | --- |
| `tests/Unit/PaymentContextTest.php` | `withAccount()` keeps the provider, and `requireAccount()` throws without an account. |

### Feature

| File | Covers |
| --- | --- |
| `tests/Feature/StripeCheckoutDriverTest.php` | The session parameters (Stripe Tax, inclusive prices, promotion code, invoice creation, billing details, receipt email, no Stripe code field), `InvalidArgumentException` for an expiry outside Stripe's window, and mapping paid and expired sessions. |
| `tests/Feature/StripeDriversTest.php` | Invoice statuses after credit notes, creating a code as coupon plus promotion code, removing the coupon when the promotion code fails, validating per account, the test dashboard URL, refusing a logo URL, replacing a driver with `extend()` and config, requirements without a minimum deadline, and the Stripe Tax status with registrations over several pages. |
| `tests/Feature/WebhookTest.php` | `400` for a non-JSON body or a bad signature, `404` for an unknown provider, storing and queuing an event once, queuing a redelivery of an unprocessed event, `PaymentCheckoutUpdated` for a checkout event, and `payments:retry-webhooks`. |

Not covered by a test: `charge.refunded` and `PaymentRefunded`, a checkout for a returning customer (`providerCustomerId`), and `setActive()` and `syncRedemptions()`.
