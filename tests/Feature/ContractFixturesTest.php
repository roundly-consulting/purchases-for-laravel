<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Crypto\Hash\HashAlgorithm;
use RoundlyConsulting\Crypto\Hash\Hmac;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\AddressData;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\CheckoutSubscriptionData;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\CreateSubscriptionData;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\CustomerData;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\ItemChange;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\MeterData;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\MeterEventData;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\SubscriptionChange;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\SubscriptionPrice;
use RoundlyConsulting\Purchases\DataTransferObjects\Stripe\TaxIdData;
use RoundlyConsulting\Purchases\Facades\Purchases;
use RoundlyConsulting\Purchases\Models\BillingCustomer;
use RoundlyConsulting\Purchases\Providers\Apple\Apple;
use RoundlyConsulting\Purchases\Providers\Apple\Enums\NotificationType;
use RoundlyConsulting\Purchases\Providers\Apple\ValueObjects\TransactionInfo;
use RoundlyConsulting\Purchases\Providers\Google\GoogleMoney;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\BillingMode;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\CancelAt;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\CollectionMethod;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\MeterAggregation;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\MissingPaymentMethod;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\PaymentBehavior;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\PaymentMethodCollection;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\ProrationBehavior;
use RoundlyConsulting\Purchases\Providers\Stripe\Enums\SaveDefaultPaymentMethod;
use RoundlyConsulting\Purchases\Providers\Stripe\StripeAmount;
use RoundlyConsulting\Purchases\Providers\Stripe\WebhookSignature;
use RoundlyConsulting\Purchases\Support\NotificationResultFactory;
use RoundlyConsulting\Purchases\Testing\PayloadFactory;
use RoundlyConsulting\Purchases\Tests\Fixtures\User;

/*
 * The contract fixtures the Rust twin (purchases-for-rust-laravel) copies byte-identical: the
 * SQLite schema of the seven tables, the Stripe-Signature verdicts, every Stripe billing request
 * as it goes over the wire (method, URL, form body, idempotency key), the Stripe and Google
 * webhook results as audit snapshots, the store money conversions and the meter event values.
 * Run with PURCHASES_WRITE_CONTRACT=1 to rewrite them. Only the default key type on SQLite
 * produces them.
 */

function purchasesContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('PURCHASES_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function purchasesContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/**
 * What a call returned, or the message of what it threw.
 *
 * @return array<string, mixed>
 */
function purchasesOutcome(Closure $call): array
{
    try {
        return ['ok' => $call()];
    } catch (Throwable $e) {
        return ['error' => $e->getMessage()];
    }
}

/**
 * The canned Stripe answers the billing requests fixture is recorded against.
 *
 * @return array<string, mixed>
 */
function purchasesContractStripeAnswer(HttpRequest $request): array
{
    $path = (string) parse_url($request->url(), PHP_URL_PATH);
    $subscription = stripeBillingSubscription();

    return match (true) {
        str_starts_with($path, '/v1/subscription_items/') => ['id' => 'si_x', 'object' => 'subscription_item', 'subscription' => 'sub_1'],
        str_starts_with($path, '/v1/subscriptions') => $subscription,
        str_contains($path, '/tax_ids/') => ['id' => 'txi_old', 'object' => 'tax_id', 'deleted' => true],
        str_ends_with($path, '/tax_ids') => ['id' => 'txi_new', 'object' => 'tax_id', 'type' => 'eu_vat', 'value' => 'DE123456789'],
        str_starts_with($path, '/v1/customers') => [
            'id' => $path === '/v1/customers' ? 'cus_new' : 'cus_1',
            'object' => 'customer',
            'name' => 'Acme',
            'email' => 'billing@acme.test',
            'metadata' => ['team' => '7'],
            'tax_ids' => ['object' => 'list', 'data' => [['id' => 'txi_old', 'type' => 'eu_vat', 'value' => 'DE999999999']]],
            'invoice_settings' => ['default_payment_method' => null],
        ],
        $path === '/v1/checkout/sessions' => ['id' => 'cs_1', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/cs_1'],
        $path === '/v1/billing_portal/sessions' => ['id' => 'bps_1', 'object' => 'billing_portal.session', 'url' => 'https://billing.stripe.com/p/bps_1', 'customer' => 'cus_1'],
        $path === '/v1/billing/meter_events' => ['object' => 'billing.meter_event', 'event_name' => 'storage', 'identifier' => 'id-1', 'payload' => [], 'timestamp' => 1_763_200_800],
        $path === '/v1/billing/meters' && $request->method() === 'GET' => ['object' => 'list', 'data' => [], 'has_more' => false],
        $path === '/v1/billing/meters' => ['id' => 'mtr_1', 'object' => 'billing.meter', 'event_name' => 'storage', 'status' => 'active'],
        $path === '/v1/invoices/create_preview' => ['object' => 'invoice', 'currency' => 'eur', 'amount_due' => 1200, 'lines' => ['data' => []]],
        default => ['object' => 'list', 'data' => [], 'has_more' => false],
    };
}

/**
 * A Google Pub/Sub push carrying a developer notification, as JSON.
 *
 * @param  array<string, mixed>  $notification
 */
function purchasesContractGooglePush(array $notification, string $messageId = 'msg-1'): Request
{
    $envelope = PayloadFactory::googleEnvelope($notification);
    $envelope['message']['messageId'] = $messageId;

    return Request::create('/purchases/webhooks/google', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($envelope));
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || KeyType::fromConfig('purchases.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['purchases', 'purchase_items', 'subscriptions', 'subscription_items', 'purchase_refunds', 'purchase_notifications', 'billing_customers'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    purchasesContract('schema.sqlite.json', purchasesContractJson($tables));
});

it('matches the stripe signature contract fixture', function (): void {
    $now = 1_700_000_000;
    Carbon::setTestNow(Carbon::createFromTimestamp($now, 'UTC'));
    $secret = 'whsec_contract';
    $payload = '{"id":"evt_1","object":"event"}';
    $sign = static fn (int $t, string $body = '{"id":"evt_1","object":"event"}'): string => (new Hmac(HashAlgorithm::Sha256))->signHex("{$t}.{$body}", $secret);

    $cases = [
        'valid' => "t={$now},v1=".$sign($now),
        'second v1 matches' => "t={$now},v1=".str_repeat('0', 64).',v0=abc,v1='.$sign($now),
        'missing timestamp' => 'v1='.$sign($now),
        'non-digit timestamp' => 't=17a,v1='.$sign($now),
        'negative timestamp' => 't=-5,v1='.$sign($now),
        'no v1' => "t={$now},v0=".$sign($now),
        'empty header' => '',
        'spaces after commas' => "t={$now}, v1=".$sign($now),
        'wrong signature' => "t={$now},v1=".str_repeat('a', 64),
        'upper-case hex' => "t={$now},v1=".strtoupper($sign($now)),
        'other payload' => "t={$now},v1=".$sign($now, '{}'),
        'stale by 301' => 't='.($now - 301).',v1='.$sign($now - 301),
        'stale by 300' => 't='.($now - 300).',v1='.$sign($now - 300),
        'future by 301' => 't='.($now + 301).',v1='.$sign($now + 301),
        'wrong and stale' => 't='.($now - 1000).',v1='.str_repeat('b', 64),
        'pair without value' => "t={$now},v1",
        'value with equals' => "t={$now},v1=".$sign($now).'=x',
    ];

    $vectors = [];
    foreach ($cases as $name => $header) {
        $vectors[] = [
            'name' => $name,
            'header' => $header,
            'verdict' => purchasesOutcome(function () use ($payload, $header, $secret): string {
                (new WebhookSignature)->verify($payload, $header, $secret, 300);

                return 'verified';
            }),
        ];
    }

    purchasesContract('stripe-signatures.json', purchasesContractJson([
        'now' => $now,
        'secret' => $secret,
        'payload' => $payload,
        'tolerance' => 300,
        'vectors' => $vectors,
    ]));
});

it('matches the stripe requests contract fixture', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-11-15 10:00:00', 'UTC'));
    config([
        'purchases.settings.stripe.secret' => 'sk_test_contract',
        'purchases.settings.stripe.currency' => 'EUR',
    ]);
    Http::fake(static fn (HttpRequest $request) => Http::response(purchasesContractStripeAnswer($request), 200, ['Date' => 'Sun, 15 Nov 2026 10:00:00 GMT']));

    $fresh = User::query()->create(['name' => 'Fresh']);
    $owner = User::query()->create(['name' => 'Acme']);
    BillingCustomer::query()->create(['owner_type' => $owner->getMorphClass(), 'owner_id' => $owner->getKey(), 'provider' => 'stripe', 'provider_id' => 'cus_1']);
    $stripe = Purchases::stripe();

    $calls = [
        'customers.sync create' => fn () => $stripe->customers()->sync($fresh, new CustomerData(
            name: 'Fresh & Co',
            email: 'a+b@fresh.test',
            address: new AddressData(line1: 'Main St 1', city: 'Bratislava', postalCode: '811 01', country: 'sk'),
            taxIds: [new TaxIdData('eu_vat', 'SK 2020 1234 56')],
            metadata: ['team' => '7', 'note' => 'x y/z'],
            preferredLocale: 'sk',
        ), 'key-customer-create'),
        'customers.sync update' => fn () => $stripe->customers()->sync($owner, new CustomerData(name: 'Acme', taxIds: [new TaxIdData('eu_vat', 'DE123456789')]), 'key-customer-update'),
        'customers.defaultPaymentMethod' => fn () => $stripe->customers()->defaultPaymentMethod($owner),
        'subscriptions.create' => fn () => $stripe->subscriptions()->create($owner, new CreateSubscriptionData(
            prices: [SubscriptionPrice::licensed('price_seats', 10), new SubscriptionPrice('price_storage', metadata: ['kind' => 'metered'])],
            name: 'pro',
            trialDays: 14,
            automaticTax: true,
            collectionMethod: CollectionMethod::SendInvoice,
            daysUntilDue: 30,
            paymentBehavior: PaymentBehavior::DefaultIncomplete,
            metadata: ['plan' => 'pro'],
            billingMode: BillingMode::Flexible,
            trialEndBehavior: MissingPaymentMethod::Pause,
            saveDefaultPaymentMethod: SaveDefaultPaymentMethod::OnSubscription,
        ), 'key-create'),
        'subscriptions.start' => fn () => $stripe->subscriptions()->start($owner, new CreateSubscriptionData([SubscriptionPrice::licensed('price_seats')], automaticTax: false), 'key-start'),
        'subscriptions.checkout' => fn () => $stripe->subscriptions()->checkout($owner, new CheckoutSubscriptionData(
            prices: [SubscriptionPrice::licensed('price_seats', 3), SubscriptionPrice::metered('price_storage')],
            successUrl: 'https://app.test/done?session={CHECKOUT_SESSION_ID}',
            cancelUrl: 'https://app.test/cancel',
            trialDays: 7,
            automaticTax: true,
            metadata: ['plan' => 'pro'],
            clientReferenceId: 'ref 1',
            trialEndBehavior: MissingPaymentMethod::Cancel,
            paymentMethodCollection: PaymentMethodCollection::IfRequired,
        ), 'key-checkout'),
        'subscriptions.updateQuantity' => fn () => $stripe->subscriptions()->updateQuantity('si_seats', 12, ProrationBehavior::AlwaysInvoice, 'key-quantity'),
        'subscriptions.swap' => fn () => $stripe->subscriptions()->swap('si_seats', 'price_annual', 12, idempotencyKey: 'key-swap'),
        'subscriptions.addItem' => fn () => $stripe->subscriptions()->addItem('sub_1', 'price_storage', null, ProrationBehavior::None, 'key-add'),
        'subscriptions.removeItem' => fn () => $stripe->subscriptions()->removeItem('si_storage', clearUsage: true, idempotencyKey: 'key-remove'),
        'subscriptions.change' => fn () => $stripe->subscriptions()->change('sub_1', new SubscriptionChange(
            [ItemChange::quantity('si_seats', 0), ItemChange::add('price_extra', 2), ItemChange::remove('si_storage')],
            ProrationBehavior::CreateProrations,
            Carbon::parse('2026-11-16 00:00:00', 'UTC'),
            PaymentBehavior::PendingIfIncomplete,
        ), 'key-change'),
        'subscriptions.cancel' => fn () => $stripe->subscriptions()->cancel('sub_1', invoiceNow: true, prorate: true, idempotencyKey: 'key-cancel'),
        'subscriptions.cancel plain' => fn () => $stripe->subscriptions()->cancel('sub_1', idempotencyKey: 'key-cancel-plain'),
        'subscriptions.cancelAtPeriodEnd' => fn () => $stripe->subscriptions()->cancelAtPeriodEnd('sub_1', 'key-period-end'),
        'subscriptions.cancelAt date' => fn () => $stripe->subscriptions()->cancelAt('sub_1', Carbon::parse('2026-12-24 12:00:00', 'UTC'), ProrationBehavior::None, 'key-cancel-at'),
        'subscriptions.cancelAt helper' => fn () => $stripe->subscriptions()->cancelAt('sub_1', CancelAt::MaxPeriodEnd, idempotencyKey: 'key-cancel-at-helper'),
        'subscriptions.resume' => fn () => $stripe->subscriptions()->resume('sub_1', 'key-resume'),
        'subscriptions.refresh' => fn () => $stripe->subscriptions()->refresh('sub a/b?c'),
        'subscriptions.preview' => fn () => $stripe->subscriptions()->preview('sub_1', new SubscriptionChange([ItemChange::swap('si_seats', 'price_annual')], prorationDate: Carbon::parse('2026-11-16 00:00:00', 'UTC'))),
        'subscriptions.swap unknown item' => fn () => $stripe->subscriptions()->swap('si_x', 'price_annual', idempotencyKey: 'key-swap-unknown'),
        'meters.create' => fn () => $stripe->meters()->create(new MeterData('storage', 'Storage (GB)', MeterAggregation::Last, valuePayloadKey: 'gb'), 'key-meter'),
        'meters.create count' => fn () => $stripe->meters()->create(new MeterData('api_calls', 'API calls', MeterAggregation::Count), 'key-meter-count'),
        'meters.find' => fn () => $stripe->meters()->find('storage'),
        'meters.report' => fn () => $stripe->meters()->report($owner, 'storage', 1.5, Carbon::parse('2026-11-15 09:00:00', 'UTC'), 'storage-7-2026-11-15'),
        'meters.report id' => fn () => $stripe->meters()->report('cus_9', 'storage', '-0', null, 'id-2'),
        'invoices.list' => fn () => $stripe->invoices()->list($owner, 25, 'in_9'),
        'invoices.list default' => fn () => $stripe->invoices()->list($owner),
        'invoices.lastPaymentFailure' => fn () => $stripe->invoices()->lastPaymentFailure($owner),
        'checkout.setup' => fn () => $stripe->checkout()->setup($owner, 'https://app.test/ok', 'https://app.test/back', null, 'key-setup'),
        'portal' => fn () => $stripe->portal($owner, 'https://app.test/billing', null, 'key-portal'),
    ];

    $requests = [];
    foreach ($calls as $name => $call) {
        $before = count(Http::recorded());
        $call();
        foreach (array_slice(Http::recorded()->all(), $before) as [$request]) {
            /** @var HttpRequest $request */
            $requests[] = [
                'call' => $name,
                'method' => $request->method(),
                'url' => $request->url(),
                'body' => $request->body(),
                'idempotency_key' => $request->header('Idempotency-Key')[0] ?? null,
                'stripe_version' => $request->header('Stripe-Version')[0] ?? null,
            ];
        }
    }

    purchasesContract('stripe-requests.json', purchasesContractJson($requests));
});

it('matches the stripe results contract fixture', function (): void {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_763_200_800, 'UTC'));
    config(['purchases.settings.stripe.webhook_secret' => 'whsec_test', 'purchases.settings.stripe.secret' => null]);

    $events = [
        'payment intent succeeded' => ['payment_intent.succeeded', ['id' => 'pi_1', 'object' => 'payment_intent', 'amount' => 1999, 'currency' => 'usd', 'status' => 'succeeded', 'customer' => 'cus_1', 'invoice' => null]],
        'payment intent paying an invoice' => ['payment_intent.succeeded', ['id' => 'pi_2', 'amount' => 1999, 'currency' => 'usd', 'status' => 'succeeded', 'invoice' => 'in_1']],
        'payment intent failed' => ['payment_intent.payment_failed', ['id' => 'pi_3', 'amount' => '500', 'currency' => 'isk', 'status' => 'requires_payment_method', 'customer' => ['id' => 'cus_2'], 'invoice' => null]],
        'payment intent float amount' => ['payment_intent.succeeded', ['id' => 'pi_4', 'amount' => 12.5, 'currency' => 'usd', 'status' => 'processing', 'invoice' => null]],
        'checkout paid' => ['checkout.session.completed', ['id' => 'cs_1', 'mode' => 'payment', 'payment_status' => 'paid', 'payment_intent' => 'pi_9', 'amount_total' => 5000, 'currency' => 'eur', 'customer' => 'cus_1']],
        'checkout delayed' => ['checkout.session.completed', ['id' => 'cs_2', 'mode' => 'payment', 'payment_status' => 'unpaid', 'amount_total' => 5000, 'currency' => 'mga']],
        'checkout setup' => ['checkout.session.completed', ['id' => 'cs_3', 'mode' => 'setup', 'customer' => 'cus_1', 'setup_intent' => 'seti_1', 'metadata' => ['purchases_default_payment_method' => 'true']]],
        'checkout subscription' => ['checkout.session.completed', ['id' => 'cs_4', 'mode' => 'subscription', 'customer' => 'cus_1']],
        'invoice paid one-off' => ['invoice.paid', ['id' => 'in_2', 'amount_paid' => 2500, 'currency' => 'ugx', 'payment_intent' => 'pi_5', 'customer' => 'cus_1', 'billing_reason' => 'manual']],
        'invoice paid subscription' => ['invoice.paid', ['id' => 'in_3', 'amount_paid' => 2500, 'currency' => 'eur', 'parent' => ['subscription_details' => ['subscription' => 'sub_1']]]],
        'invoice payment failed' => ['invoice.payment_failed', ['id' => 'in_4', 'amount_due' => 900, 'currency' => 'jpy', 'payment_intent' => ['id' => 'pi_6'], 'billing_reason' => 'manual']],
        'invoice action required' => ['invoice.payment_action_required', ['id' => 'in_5', 'amount_due' => 1200, 'currency' => 'eur', 'customer' => 'cus_1', 'hosted_invoice_url' => 'https://invoice.stripe.com/i/1', 'parent' => ['subscription_details' => ['subscription' => ['id' => 'sub_1']]]]],
        'subscription updated' => ['customer.subscription.updated', stripeBillingSubscription(['status' => 'past_due', 'cancel_at_period_end' => true, 'cancel_at' => 1_764_547_200, 'trial_end' => 1_762_000_000])],
        'subscription legacy period' => ['customer.subscription.created', ['id' => 'sub_2', 'status' => 'trialing', 'customer' => 'cus_3', 'current_period_start' => 1_762_000_000, 'current_period_end' => '1764592000', 'items' => ['data' => [['id' => 'si_1', 'quantity' => '2', 'price' => ['id' => 'price_1', 'nickname' => 'Gold', 'product' => ['id' => 'prod_1'], 'unit_amount' => 999, 'currency' => 'usd']]]]]],
        'subscription unknown status' => ['customer.subscription.deleted', ['id' => 'sub_3', 'status' => 'mystery', 'items' => ['data' => ['not an item', ['id' => 'si_2', 'price' => ['lookup_key' => 'basic']]]]]],
        'trial will end' => ['customer.subscription.trial_will_end', stripeBillingSubscription(['status' => 'trialing'])],
        'charge refunded' => ['charge.refunded', ['id' => 'ch_1', 'payment_intent' => 'pi_1', 'amount_refunded' => 1999, 'currency' => 'usd', 'refunded' => true, 'reason' => 'requested_by_customer', 'customer' => 'cus_1']],
        'charge partly refunded' => ['charge.refunded', ['id' => 'ch_2', 'payment_intent' => '', 'amount_refunded' => 500, 'currency' => 'usd', 'refunded' => false]],
        'dispute created' => ['charge.dispute.created', ['id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount' => 1999, 'currency' => 'usd', 'status' => 'needs_response', 'reason' => 'fraudulent', 'charge' => ['id' => 'ch_1', 'customer' => 'cus_7']]],
        'dispute warning' => ['charge.dispute.created', ['id' => 'dp_2', 'payment_intent' => 'pi_1', 'amount' => 1999, 'currency' => 'usd', 'status' => 'warning_needs_response', 'customer' => 'cus_1']],
        'dispute updated' => ['charge.dispute.updated', ['id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount' => 1999, 'currency' => 'usd', 'status' => 'under_review', 'charge' => 'ch_1']],
        'dispute won' => ['charge.dispute.closed', ['id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount' => 1999, 'currency' => 'usd', 'status' => 'won', 'reason' => 'fraudulent', 'customer' => 'cus_1']],
        'dispute lost' => ['charge.dispute.closed', ['id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount' => 1999, 'currency' => 'usd', 'status' => 'lost', 'reason' => 'fraudulent']],
        'dispute closed otherwise' => ['charge.dispute.closed', ['id' => 'dp_3', 'amount' => 1999, 'currency' => 'usd', 'status' => 'warning_closed']],
        'unknown event' => ['customer.created', ['id' => 'cus_1', 'object' => 'customer']],
    ];

    $results = [];
    foreach ($events as $name => [$type, $object]) {
        $result = Purchases::provider('stripe')->result(stripeSignedRequest([
            'id' => 'evt_'.str_replace(' ', '_', $name),
            'type' => $type,
            'created' => 1_763_200_000,
            'data' => ['object' => $object],
        ]));
        $results[] = ['name' => $name, 'type' => $type, 'object' => $object, 'snapshot' => NotificationResultFactory::snapshot($result)];
    }

    purchasesContract('stripe-results.json', purchasesContractJson($results));
});

it('matches the google results contract fixture', function (): void {
    config([
        'purchases.settings.google.package_name' => 'com.example.app',
        'purchases.settings.google.push.authenticate' => false,
    ]);

    $notifications = [
        'voided full refund' => ['version' => '1.0', 'packageName' => 'com.example.app', 'eventTimeMillis' => '1763200000123', 'voidedPurchaseNotification' => ['purchaseToken' => 'tok-1', 'orderId' => 'GPA.1', 'productType' => 1, 'refundType' => 1]],
        'voided partial refund' => ['version' => '1.0', 'packageName' => 'com.example.app', 'eventTimeMillis' => 1_763_200_000_999, 'voidedPurchaseNotification' => ['purchaseToken' => 'tok-2', 'productType' => 2, 'refundType' => 2]],
        'foreign package' => ['version' => '1.0', 'packageName' => 'com.other.app', 'eventTimeMillis' => '1763200000000', 'subscriptionNotification' => ['version' => '1.0', 'notificationType' => 4, 'purchaseToken' => 'tok-3', 'subscriptionId' => 'gold']],
        'informational type' => ['version' => '1.0', 'packageName' => 'com.example.app', 'eventTimeMillis' => '1763200000000', 'subscriptionNotification' => ['version' => '1.0', 'notificationType' => 9, 'purchaseToken' => 'tok-4', 'subscriptionId' => 'gold']],
        'revoked' => ['version' => '1.0', 'packageName' => 'com.example.app', 'eventTimeMillis' => '1763200000000', 'subscriptionNotification' => ['version' => '1.0', 'notificationType' => 12, 'purchaseToken' => 'tok-5', 'subscriptionId' => 'gold']],
        'unknown type' => ['version' => '1.0', 'packageName' => 'com.example.app', 'eventTimeMillis' => '1763200000000', 'subscriptionNotification' => ['version' => '1.0', 'notificationType' => 99, 'purchaseToken' => 'tok-6']],
        'test notification' => ['version' => '1.0', 'packageName' => 'com.example.app', 'eventTimeMillis' => '1763200000000', 'testNotification' => ['version' => '1.0']],
        'one-time product' => ['version' => '1.0', 'packageName' => 'com.example.app', 'eventTimeMillis' => '1763200000000', 'oneTimeProductNotification' => ['version' => '1.0', 'notificationType' => 1, 'purchaseToken' => 'tok-7', 'sku' => 'coins']],
    ];

    $results = [];
    foreach ($notifications as $name => $notification) {
        $result = Purchases::provider('google')->result(purchasesContractGooglePush($notification));
        $results[] = ['name' => $name, 'notification' => $notification, 'snapshot' => NotificationResultFactory::snapshot($result)];
    }

    purchasesContract('google-results.json', purchasesContractJson($results));
});

it('matches the money contract fixture', function (): void {
    $money = static fn (?Money $value): ?array => $value?->toArray();

    $stripe = [];
    foreach ([[1999, 'usd'], [500, 'isk'], [1, 'isk'], [5, 'mga'], [50_000, 'UGX'], [1234, 'jpy'], [12_345, 'kwd'], [-250, 'eur'], ['0012', 'usd'], [100, 'xyz']] as [$amount, $currency]) {
        $stripe[] = ['amount' => $amount, 'currency' => $currency, 'money' => purchasesOutcome(static fn (): ?array => $money(StripeAmount::toMoney($amount, $currency)))];
    }

    config(['purchases.settings.apple.bundle_id' => 'com.example.app']);
    $price = new ReflectionMethod(Apple::class, 'price');
    $apple = [];
    foreach ([
        ['type' => 'SUBSCRIBED', 'transaction' => ['price' => 1990, 'currency' => 'USD']],
        ['type' => 'DID_RENEW', 'transaction' => ['price' => 1995, 'currency' => 'USD']],
        ['type' => 'DID_RENEW', 'transaction' => ['price' => 1994, 'currency' => 'USD']],
        ['type' => 'ONE_TIME_CHARGE', 'transaction' => ['price' => 120_000, 'currency' => 'JPY']],
        ['type' => 'ONE_TIME_CHARGE', 'transaction' => ['price' => 1234, 'currency' => 'KWD']],
        ['type' => 'REFUND', 'transaction' => ['price' => 1990, 'currency' => 'USD', 'revocationType' => 'REFUND_PRORATED', 'revocationPercentage' => 67_932]],
        ['type' => 'REFUND', 'transaction' => ['price' => 1990, 'currency' => 'USD', 'revocationType' => 'REFUND_FULL', 'revocationPercentage' => 100_000]],
        ['type' => 'REFUND', 'transaction' => ['price' => 1990, 'currency' => 'USD', 'revocationPercentage' => 100_001]],
        ['type' => 'REFUND', 'transaction' => ['price' => 1990, 'currency' => 'USD', 'revocationType' => 'FAMILY_REVOKE']],
        ['type' => 'REVOKE', 'transaction' => ['price' => 1990, 'currency' => 'USD']],
        ['type' => 'DID_RENEW', 'transaction' => ['price' => 1990, 'currency' => 'USD', 'inAppOwnershipType' => 'FAMILY_SHARED']],
        ['type' => 'DID_RENEW', 'transaction' => ['price' => '1990', 'currency' => 'USD']],
        ['type' => 'DID_RENEW', 'transaction' => ['price' => 1990, 'currency' => 'ZZZ']],
        ['type' => 'DID_RENEW', 'transaction' => ['price' => -1990, 'currency' => 'USD']],
    ] as $case) {
        $transaction = TransactionInfo::fromRaw($case['transaction'] + ['environment' => 'Production']);
        $apple[] = $case + ['money' => $money($price->invoke(new Apple, $transaction, NotificationType::from($case['type'])))];
    }

    $google = [];
    foreach ([
        ['units' => '1', 'nanos' => 990_000_000, 'currencyCode' => 'USD'],
        ['units' => '1', 'nanos' => 995_000_000, 'currencyCode' => 'USD'],
        ['units' => '1', 'nanos' => 994_999_999, 'currencyCode' => 'USD'],
        ['units' => '-1', 'nanos' => -500_000_000, 'currencyCode' => 'USD'],
        ['nanos' => 500_000_000, 'currencyCode' => 'JPY'],
        ['units' => '1500', 'nanos' => 500_000_000, 'currencyCode' => 'JPY'],
        ['units' => 3, 'currencyCode' => 'EUR'],
        ['currencyCode' => 'EUR'],
        ['units' => '1', 'nanos' => 1_000_000_000, 'currencyCode' => 'USD'],
        ['units' => '1.5', 'currencyCode' => 'USD'],
        ['units' => 1.5, 'currencyCode' => 'USD'],
        ['units' => '1', 'nanos' => 1.0, 'currencyCode' => 'USD'],
        ['units' => '1', 'currencyCode' => ''],
        ['units' => '1', 'currencyCode' => 'ZZZ'],
        'not an object',
    ] as $value) {
        $google[] = ['value' => $value, 'money' => $money(GoogleMoney::fromMoney($value))];
    }

    purchasesContract('money.json', purchasesContractJson(['stripe' => $stripe, 'apple' => $apple, 'google' => $google]));
});

it('matches the meter values contract fixture', function (): void {
    $values = [];
    foreach ([1, 0, -7, '12.50', '-0', '007', 1.5, 0.1, -2.5, 1.0E-13, 123_456_789.123_456_79, 1.0E20, 0.000_000_000_001, 2.0 / 3.0, 'abc', '1e5', '.5', '', NAN, INF] as $value) {
        $values[] = [
            'input' => is_float($value) ? ['float' => is_finite($value) ? $value : (is_nan($value) ? 'NAN' : 'INF')] : $value,
            'value' => purchasesOutcome(static fn (): string => (new MeterEventData('storage', 'cus_1', $value, identifier: 'id-1'))->value),
        ];
    }

    purchasesContract('meter-values.json', purchasesContractJson($values));
});
