# Changelog

All notable changes to `purchases-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 3.0.0 - 2026-12-16

### Upgrading

- `Apple::callback()` (verifyReceipt) now needs `purchases.settings.apple.bundle_id`; a receipt for another app or environment is refused.
- Set `PURCHASES_APPLE_ACCEPT_SANDBOX_RECEIPTS=true` only while an app is in App Review or TestFlight on a production host; leave it off otherwise.
- `Purchases::sync()` (and `PurchasesManager::sync()`) takes an optional second `$owner` argument; a subclass overriding `sync()` adds it to its signature.
- `Receipt::$adamId` is now `?string` (Apple sends it as a number and marks it optional); read it as nullable text.
- `JwsVerifier` no longer takes a `Jws` instance in its constructor; construct it without arguments.

### Added

- `Purchases::sync($result, $owner)`: an optional owner links a synced purchase or subscription that has none yet, so an Apple or Google receipt verified for a signed-in user is owned without setting `owner_type`/`owner_id` by hand. An owner already linked is never replaced; the audit row does not keep it, so a replay links only through a billing customer.
- `purchases.settings.apple.accept_sandbox_receipts` (`PURCHASES_APPLE_ACCEPT_SANDBOX_RECEIPTS`, default off): lets a production host retry a `21007` verifyReceipt answer in the sandbox and accept it, for App Review and TestFlight.

### Fixed

- **Security:** `Apple::callback()` (verifyReceipt) accepted a valid receipt from any app, and a production host accepted every sandbox receipt through the `21007` retry. A free sandbox purchase in another app, with a look-alike product id, read as paid. A receipt must now name the configured `bundle_id` ("Apple receipt is for another app.") and environment ("Apple receipt is for another environment."), as notifications and transactions already must, and the sandbox retry is opt-in. Breaking: `callback()` now needs `bundle_id`, and a production host that relied on the retry sets `PURCHASES_APPLE_ACCEPT_SANDBOX_RECEIPTS=true`.
- An App Store signed payload is decoded only up to 64 KiB (`JwsManager::MAX_ENCODED_BYTES`); a larger one is refused before decoding.
- An App Store notification larger than 8 KiB (every real one: three certificates in each JWS header, and the signed transaction and renewal info nested inside) failed verification with "Payload verification failed.". The ES256 signature is now checked over the token's own segments instead of through crypto's size-capped `Jws::verify()`.
- An App Store verifyReceipt answer threw a `TypeError`: Apple sends `auto_renew_status`, `expiration_intent`, `is_in_billing_retry_period`, `price_consent_status` and `cancellation_reason` as strings, and an int-backed enum's `tryFrom()` refuses a string under strict types. An integer string now reads as its int enum case (and an integer as a string enum's), anything else as the default.
- A verifyReceipt answer with a `receipt` block threw a `TypeError`: Apple sends `adam_id`, `app_item_id` and `download_id` as int64 numbers. They now read as text, as the Rust twin reads them, and `Receipt::$adamId` is nullable (Apple marks it optional).

## 2.3.0 - 2026-11-14

### Added

- `Purchases::stripe()->customers()->defaultPaymentMethod($owner)`: the customer's default payment method for invoices as the new `ValueObjects\PaymentMethod` (`id`, `type`, `brand`, `last4`, `expMonth`, `expYear`, `raw`; `isCard()`, `isExpired(?CarbonInterface $at = null)`, `expiresAt()`), read in one expanded `GET /v1/customers/{id}`. A card fills brand, last4 and expiry; another type takes `last4` from its own object (`sepa_debit.last4`). Null when the owner has no customer (Stripe is not asked), no default is set, or the customer was deleted. Nothing is stored and no event fires; failures throw the typed `StripeException`s.
- `Purchases::stripe()->invoices()->lastPaymentFailure($owner)`: the newest unpaid PaymentIntent of the customer with a `last_payment_error`, as the new `ValueObjects\PaymentFailure` (`at`, `code`, `declineCode`, `message`, `paymentIntent`, `raw`) — for "Payment failed on Nov 3: card_declined". Null without a customer or a recent failure.
- `Invoice::$dueDate` (`due_date`, for `send_invoice` invoices).
- `PurchasesFake::fakeDefaultPaymentMethod()` and `fakeLastPaymentFailure()` answer the two reads without Stripe (a value, null, or a closure receiving the owner); both reads are logged (`customers.defaultPaymentMethod`, `invoices.lastPaymentFailure`) for `assertBilled()`.

## 2.2.0 - 2026-11-13

Upgrade: to store scheduled cancellation dates, republish and run the migrations
(`php artisan vendor:publish --tag=purchases-migrations`, then `php artisan migrate`). One
additive migration adds the nullable `subscriptions.cancels_at`. Until it has run, subscriptions
are recorded as before without it; restart queue workers after migrating.

### Added

- Setup Checkout: `Purchases::stripe()->checkout()->setup($owner, $successUrl, $cancelUrl, ?$currency)`
  opens a Stripe Checkout Session in `setup` mode for the owner's customer, collecting a payment
  method without charging or subscribing. When its `checkout.session.completed` webhook is
  processed, the collected method becomes the customer's `invoice_settings.default_payment_method`
  and the new `DefaultPaymentMethodUpdated` event fires (with the customer's owner). Only sessions
  opened by `setup()` are touched; nothing happens without a secret key. A Stripe failure fails the
  webhook so Stripe delivers it again. New `Signal::PaymentMethodCollected`.
- `purchases.settings.stripe.currency` (`PURCHASES_STRIPE_CURRENCY`): the currency of a setup
  Checkout that passes none. With neither, `setup()` throws `BillingException` before Stripe is
  asked.
- `CreateSubscriptionData` takes `saveDefaultPaymentMethod: SaveDefaultPaymentMethod::OnSubscription|Off`
  (`payment_settings[save_default_payment_method]`).
- `Purchases::stripe()->subscriptions()->start()`: starts a subscription like `create()` and
  returns a `StartedSubscription` — the stored `Subscription`, plus the first invoice's id,
  `hostedInvoiceUrl` and the payment's `clientSecret` while Stripe still waits for that payment
  (`incomplete`). The client secret is never stored. Needs API version 2025-03-31.basil or later.
  `create()` is unchanged.
- `Purchases::stripe()->subscriptions()->cancelAt($subscription, $date|CancelAt::MaxPeriodEnd|MinPeriodEnd, ?ProrationBehavior $proration)`
  schedules a cancellation at a chosen moment (Stripe `cancel_at`) — `MaxPeriodEnd` ends a
  mixed-interval flexible subscription once every item has run out its paid period. `proration` is
  sent as `proration_behavior` only when given.
- `Subscription::$cancels_at` (new column, `GenericResult::cancelsAt()`): when a scheduled
  cancellation takes effect, synced from every Stripe subscription answer and webhook — including
  the date `cancelAtPeriodEnd()` resolves to — and kept in audit snapshots.
- `Purchases::stripe()->subscriptions()->refresh($subscription)`: re-reads a subscription from
  Stripe and records it through the webhook pipeline, ordered at Stripe's answer time, so a newer
  webhook is never overwritten — for a nightly reconcile.
- `Purchases::stripe()->invoices()->list($owner, $limit = 10, $startingAfter = null)`: one page of
  the owner's Stripe invoices as an `InvoiceList` of `Invoice` value objects (number, created,
  status, total and amount due as `Money`, currency, hosted invoice URL, PDF), with `hasMore` and
  `nextCursor()`. Nothing is stored.
- `ValueObjects\Invoice` gains `number`, `created`, `total`, `amountDue`, `currency`,
  `hostedInvoiceUrl` and `invoicePdf`.
- Stripe disputes name their customer: `charge.dispute.*` results carry `customerId()`, read from
  the payload or, with a secret key, from the disputed charge (`GET /v1/charges/{id}`; a failed
  lookup fails the webhook so Stripe retries). `ChargebackReceived` gains a nullable `$owner` — the
  customer's owner, else the disputed purchase's owner. `charge.refunded` results carry the
  charge's customer too.

### Changed

- `subscriptions()->resume()` also takes back a cancellation scheduled for a chosen date. It now
  reads the subscription first (one extra `GET /v1/subscriptions/{id}`) and sends exactly one
  parameter: `cancel_at_period_end=false` when a period-end cancellation is scheduled (the same
  request as before), an empty `cancel_at` when a date is, and `cancel_at_period_end=false` when
  nothing is. A failed read throws before anything is written.

## 2.1.0 - 2026-11-09

Upgrade: to use event deduplication, republish and run the migrations
(`php artisan vendor:publish --tag=purchases-migrations`, then `php artisan migrate`). One
additive migration adds `purchase_notifications.event_id` (unique per provider) and
`claimed_at`. Nothing writes them until `purchases.audit.deduplicate` is on.

### Added

- Opt-in event deduplication (`purchases.audit.deduplicate`, `PURCHASES_AUDIT_DEDUPLICATE`):
  `Purchases::handle()` processes each provider event once. The event id (a Stripe `evt_…`, an
  Apple `notificationUUID`, a Google Pub/Sub `messageId`) is stored on its audit row under a
  unique index, so racing deliveries store it once. A repeat returns the first audit row and
  records and fires nothing. A redelivery that arrives while the first is still processing
  throws `EventInProgressException`, which the webhook route answers with 409 so the store
  retries. A claim older than `purchases.audit.claim_timeout` seconds (default 300), or one a
  failed delivery released, is taken over by the next delivery. Needs the audit log.
- `GenericResult::eventId()`, set by all three providers, and kept in audit snapshots
  (`PurchaseNotification::eventId()`) whether or not deduplication is on.
- Opt-in limit of one subscription per owner (`purchases.subscriptions.one_per_owner`):
  `Purchases::stripe()->subscriptions()->create()` and `->checkout()` throw a `BillingException`
  while the owner holds a subscription that is not over (pending, active, in grace, on hold, of
  any provider). The check and the start run under an atomic cache lock per owner
  (`purchases.subscriptions.lock.store`, `lock.wait`), so two concurrent starts cannot both pass.
  `Subscription::ongoing()` and `Purchases::for($owner)->hasOngoingSubscription()` expose the same
  check.
- Stripe flexible billing mode: `CreateSubscriptionData` and `CheckoutSubscriptionData` take
  `billingMode: BillingMode::Flexible|Classic` (`billing_mode[type]`), with a default in
  `purchases.settings.stripe.billing_mode`. Flexible mode lets an annual licensed price and a
  monthly metered price share one subscription. A billing mode on an API version older than
  2025-06-30.basil is refused before Stripe is called.
- Free trials without a payment method: `trialEndBehavior: MissingPaymentMethod::Cancel|Pause|CreateInvoice`
  on both DTOs (`trial_settings[end_behavior][missing_payment_method]`), defaulting to
  `purchases.settings.stripe.missing_payment_method`, and
  `paymentMethodCollection: PaymentMethodCollection::IfRequired` on Checkout
  (`payment_method_collection=if_required`).
- `SubscriptionOnHold` event, for every provider: a subscription moved to on hold (Stripe
  `unpaid` or `paused`, Apple's billing retry after its grace period, Google's account hold).
- `SubscriptionResumed` event: a subscription on hold is active again. `SubscriptionRenewed`
  still fires with it.
- `purchases.settings.stripe.past_due`: `in_grace` (default, access kept) or `on_hold`
  (a `past_due` subscription loses access at once and fires `SubscriptionOnHold`).
- Stripe `customer.subscription.trial_will_end`, `customer.subscription.paused` and
  `customer.subscription.resumed` are now recorded as subscription updates (they were only
  audited), and `trial_will_end` fires the new `SubscriptionTrialWillEnd` event.
- Stripe `invoice.payment_action_required` fires the new `PaymentActionRequired` event, with the
  stored subscription the invoice bills, its owner and the invoice's `hosted_invoice_url`. It
  records nothing.
- `Enum\Signal`, and `GenericResult::signal()` / `subscriptionId()`, for results that announce
  something besides the state they record. A replay of an already processed notification does
  not fire its signal again.

### Planned for the next major

- `purchases.audit.deduplicate` will default to on.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.2.0 - 2026-11-07

Upgrade: republish and run the migrations (`php artisan vendor:publish --tag=purchases-migrations`,
then `php artisan migrate`). Three additive migrations add the `billing_customers` table,
`subscriptions.cancel_at_period_end`, and `subscription_items.price_id` + `quantity`.

### Added

- Outbound Stripe billing through `Purchases::stripe()`, with no SDK. It uses the same raw HTTP
  as the inbound side, and the same API three ways: facade, injected `PurchasesManager`, and
  the `Actions\Stripe\*` actions.
  - `customers()->sync($owner, CustomerData)`: one Stripe customer per owner model (a company,
    a team, a user), with name, email, address, metadata and tax ids (`eu_vat`, …) reconciled.
    `customers()->id($owner)` / `->owner($customerId)` read the link.
  - `subscriptions()->create($owner, CreateSubscriptionData)`: one or more prices, each with an
    optional quantity (none for a metered price). Optional trial days, automatic tax, collection
    method, payment behaviour and metadata. `->checkout()` opens a Checkout Session in
    subscription mode instead.
  - `subscriptions()->updateQuantity()`, `->swap()`, `->addItem()`, `->removeItem()` and
    `->change()`, with `ProrationBehavior` `create_prorations`, `always_invoice` or `none`.
  - `subscriptions()->cancel()` (immediately, optionally invoicing pending usage or prorating),
    `->cancelAtPeriodEnd()` and `->resume()`.
  - `subscriptions()->preview($subscription, ?SubscriptionChange)`: the next invoice with a
    planned change applied (`POST /v1/invoices/create_preview`), as `InvoicePreview` with
    `Money` amounts and proration lines.
  - `meters()->create()` / `->find()` / `->findOrCreate()` for Billing Meters, exposing the
    meter's `MeterAggregation` (`count`, `sum`, `last`).
  - `meters()->report()` sends usage events (customer, value, timestamp, identifier).
    `meters()->queue()` sends them through the `ReportStripeMeterEvent` job on the package's
    queue settings.
  - `portal($owner, $returnUrl)`: a Customer Portal session URL.
- Every billing write sends an `Idempotency-Key`: the one given, or a generated UUID. Failures
  throw typed `Exceptions\Stripe\StripeException`s: `StripeCardException`,
  `StripeInvalidRequestException`, `StripeAuthenticationException`, `StripeRateLimitException`,
  `StripeIdempotencyException`, `StripeApiException` and `StripeConnectionException`. Each
  carries the HTTP status, Stripe's error type and code, the request id and the idempotency key.
  The secret key is never in a message or in a stack-trace frame of the package.
- `Purchases::canBill($id)`, and the `Contracts\SupportsBilling` capability that only the Stripe
  provider implements. Calling `Purchases::stripe()` without one throws
  `UnsupportedCapabilityException`.
- `Contracts\BillingCustomers`, kept in the new `BillingCustomer` model (`billing_customers`,
  swappable at `purchases.models.billing-customer`, keyed by `purchases.key_type`). Bind your own
  implementation to keep the customer id elsewhere.
- A Stripe subscription or one-off payment recorded without an owner is linked to the owner of
  its Stripe customer, so webhook listeners no longer have to link it themselves. An owner that
  is already linked is never replaced.
- Subscription items now record their Stripe item id, price id, unit price and `quantity` (null
  for a metered price). They are kept in sync from `customer.subscription.*` webhooks and from
  every billing call. `Subscription::itemFor($priceId)` finds an item, and
  `subscriptions.cancel_at_period_end` is kept in sync as well.
- A `SubscriptionUpdated` event, fired when stored items change what a subscription bills: a
  quantity, a price, or an item added or removed.
- `ResultItem` takes `metered` and `priceId`, `GenericResult` takes `customerId` and
  `cancelAtPeriodEnd`, `CheckoutSession` exposes `url`, and audit snapshots keep the items, the
  customer and the cancellation flag, so a replay restores them.

### Changed

- With `PURCHASES_STRIPE_SECRET` set, an `invoice.paid` / `invoice.payment_failed` of a
  subscription invoice now syncs that subscription from Stripe (`GET /v1/subscriptions/{id}`).
  A renewal moves its period, and a failed payment moves it into the grace period. Before, the
  event was only informational. Without the secret it still is.
- Subscription items are updated in place by their provider id instead of being deleted and
  recreated on each sync.

## 1.1.9 - 2026-10-20

### Changed

- Maintenance: requires package-toolkit `^1.4.0`.

### Fixed

- The opt-in API stays off when its switch is not set (missing from a published config, `null`,
  or an unset env var); it used to load.

## 1.1.8 - 2026-10-17

### Fixed

- Factories build the configured model when a host swaps it.

## 1.1.7 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — crypto `^1.1.2`, enums `^1.1.0`, money
  `^1.0.1`, package-toolkit `^1.3.0`; dev: testing `^1.2.1`.

## 1.1.6 - 2026-10-10

### Fixed

- Google `callback()` and `callbackResult()` no longer report a wrong `package_name` as "Google
  rejected the purchase token." Google answers it with a 404 whose error reason is
  `applicationNotFound` (also its answer for an app with nothing uploaded to a track yet). That is
  the host's setup, not the client's token, so it now stays the HTTP client's `RequestException`,
  like refused credentials. Google's error reason decides, not the status: a 404 for an unknown
  token, or a 404 whose body is not Google's error envelope, is still a `VerificationException`.

## 1.1.5 - 2026-10-10

Upgrade: a host that catches `RequestException` from Google `callback()` / `callbackResult()` or
Apple `callback()` to handle a bad purchase token or receipt now gets a `VerificationException`
instead, the same as Stripe `callback()` since 1.1.4. Catch that (the `RequestException` is its
`getPrevious()`).

### Fixed

- Google `product()`, `subscription()`, `acknowledgeSubscription()`, `callback()`,
  `callbackResult()` and the subscription read behind a webhook refuse an empty, `.` or `..` id
  (purchase token, product id, subscription id, and the configured package name) with a
  `VerificationException` ("Malformed Google id.") before Google is called, as Stripe does since
  1.1.4. The id was already percent-encoded, but no encoding keeps a dot segment one path segment:
  the HTTP client resolved a token `..` onto `/purchases/products/<product>`, another endpoint
  than the purchase. A valid id is sent unchanged.
- Google `callback()` and `callbackResult()` throw a `VerificationException` ("Google rejected the
  purchase token." / "Google rejected the purchase token or product id.") when Google answers the
  lookup with a 4xx about the input, such as a 400 for an unknown token or a 410 for one that is no
  longer valid. Google's `RequestException` is kept as its previous exception. It used to escape as
  the `RequestException`, so a host catching only `VerificationException` answered a client's bad
  token with a 500. A 5xx, a 429, a 401 / 403 (the service account is refused), Google's OAuth
  token endpoint refusing the service account (such as a 400 `invalid_grant`), a connection failure
  and an acknowledgement Google refuses after a good lookup are not about the token: they still
  throw the HTTP client's `RequestException` / `ConnectionException`. Upgrade: catch
  `VerificationException` where you caught `RequestException` for a bad token. Direct `product()`
  and `subscription()` calls and webhook reads still throw the `RequestException`.
- Apple `AppStoreServerApi::transaction()` refuses an empty, `.` or `..` transaction id with a
  `VerificationException` ("Malformed Apple transaction id.") before Apple is called. The id was
  already percent-encoded, but the HTTP client resolved `..` onto `/inApps/v1/`, another endpoint
  than the transaction. A valid id is sent unchanged.
- Apple `callback()` throws a `VerificationException` ("Apple rejected the receipt.") when
  verifyReceipt answers with an HTTP 4xx about the receipt, such as a 400 or a 404, on the
  production host or the sandbox retry. Apple's `RequestException` is kept as its previous
  exception. Apple documents a bad receipt as a 200 with a `status` (already a
  `VerificationException`), so this is a guard: such an answer used to escape as the
  `RequestException`, and a host catching only `VerificationException` answered it with a 500. A
  5xx, a 429, a 401 / 403 and a connection failure still throw the HTTP client's
  `RequestException` / `ConnectionException`. `AppStoreServerApi::transaction()` still throws the
  `RequestException` for a 404 (an unknown transaction id).

## 1.1.4 - 2026-10-10

### Fixed

- Stripe `callback()` throws a `VerificationException` ("Stripe rejected the session id." /
  "Stripe rejected the payment intent id.") when Stripe answers the lookup with a 4xx about the id,
  such as a 404 for an unknown session or a 400. Stripe's `RequestException` is kept as its
  previous exception. It used to escape as the `RequestException`, so a host catching only
  `VerificationException` answered a client's bad id with a 500. A 5xx, a 429 (rate limited), a
  401 / 403 (the secret key is refused) and a connection failure are not about the id: they still
  throw the HTTP client's `RequestException` / `ConnectionException`. Upgrade: a host that catches
  `RequestException` from `callback()` to handle a bad id now gets a `VerificationException`
  instead, so catch that (the `RequestException` is its `getPrevious()`). Direct `session()`,
  `paymentIntent()`, `subscription()` and `invoice()` calls still throw the `RequestException`.

### Security

- This is a security fix: update if a client-supplied id reaches Stripe `callback()` or a Stripe
  lookup. Stripe `session()`, `paymentIntent()`, `subscription()` and `invoice()`, and so
  `callback()`, percent-encode the id they put into the API path (`rawurlencode`, as Google and
  Apple already do). A client's `session_id=cs_1?expand[]=customer` used to add a query string to
  the request sent to Stripe with the host's secret key, and `../` walked the path to another
  endpoint. An empty, `.` or `..` id is refused with a `VerificationException` ("Malformed Stripe
  id.") before Stripe is called: no encoding keeps it one path segment, so it would land on a list
  or parent endpoint. A valid id (`cs_test_a1B2`) is sent unchanged.

## 1.1.3 - 2026-10-10

### Fixed

- Stripe `callback()` refuses a `session_id` or `payment_intent` that is present but not a string
  (`session_id[]=x`, a number, a boolean) with a `VerificationException` ("Malformed Stripe session
  id." / "Malformed Stripe payment intent id."), before calling Stripe. A malformed `session_id`
  used to be skipped, so a `payment_intent` sent next to it was verified instead, and one sent alone
  was answered "No Stripe session or payment intent id provided.". A missing, null or empty id still
  means "not sent", and a `session_id` still wins over a `payment_intent`.

## 1.1.2 - 2026-10-10

### Fixed

- Google `callback()` and `callbackResult()` refuse a `productId` that is present but not a
  string (`productId[]=x`, a number, a boolean) with a `VerificationException` ("Malformed Google
  product id."), before calling Google. It used to be read as "no product", so a one-time
  purchase was verified as a subscription. A missing, null or empty `productId` still means a
  subscription.

## 1.1.1 - 2026-10-10

### Changed

- Maintenance: CI also runs the test suite against MySQL 8, alongside SQLite and PostgreSQL.

### Fixed

- Google `callback()` and `callbackResult()` refuse a `purchaseToken` that is not a string
  (`purchaseToken[]=x`, a number) with a `VerificationException`, before calling Google. An array
  used to fail with a 500 ("Array to string conversion") on the host's own route, and a number was
  looked up as a token. The exception message for a missing or empty token now reads "Missing or
  malformed Google purchase token." (it was "Missing Google purchase token.").

## 1.1.0 - 2026-10-10

### Added

- `Purchases::assertSubscriptionRecorded()` on the fake: a subscription result arrived through
  `handle()`, `sync()` or `replay()`, whatever it did — what `assertSubscriptionStarted()` used to
  check.
- `FakeResult::purchase()`, `subscription()` and `refund()` take an optional `occurredAt`, so a
  test can order fake deliveries.

### Changed

- Maintenance: `composer.json` `homepage` and `support.docs` point at the package documentation
  on roundly-consulting.com.
- Documentation: the README hero image loads from an absolute URL, so it renders on Packagist and
  other sites.

### Fixed

- **Behaviour change:** a subscription created before it was paid for (Stripe `incomplete`,
  Google `SUBSCRIPTION_STATE_PENDING`) now fires `SubscriptionStarted` when it first becomes
  active, instead of `SubscriptionRenewed` — so the owner-linking listener runs for 3D Secure and
  `default_incomplete` Stripe subscriptions. A paused Google subscription that resumes still
  fires `SubscriptionRenewed`.
- Provider dates (`active_from`, `trial_ends_at`, `ends_at`, `refunded_at`) are stored on their
  real instant when `app.timezone` is not UTC. They used to shift by the timezone offset, so on a
  Central European host a subscription expired an hour or two early (and west of UTC, late).
- Google Play acknowledgements send a JSON object (`{}`) as the request body. They sent `[]`,
  which Google rejects with 400, so `product()`, `subscription()` and `callbackResult()` threw
  after a successful verification and purchases stayed unacknowledged (Google refunds those after
  three days).
- **Behaviour change:** a one-off Stripe invoice recorded from `invoice.paid` now carries the
  PaymentIntent that paid it as its `transaction_id` (still keyed on the invoice), so its
  `charge.refunded` and `charge.dispute.*` link to it and flip it to `Refunded`. They used to be
  recorded unlinked and leave the purchase `Completed`. On API versions since 2025-03-31 the
  PaymentIntent is read from Stripe's Invoice Payments API, which needs
  `PURCHASES_STRIPE_SECRET`.
- Re-running `purchases:install --providers` no longer appends a key the `.env` already defines.
  Its blank copy came later in the file and won, so a second run wiped configured secrets (for
  example `PURCHASES_STRIPE_WEBHOOK_SECRET`) and flipped `PURCHASES_APPLE_SANDBOX` back to
  `false`.
- `purchases:providers` reports Stripe as configured only when both `PURCHASES_STRIPE_SECRET` and
  `PURCHASES_STRIPE_WEBHOOK_SECRET` are set, and the README names both. With the webhook secret
  alone, every `payment_intent.*` webhook on a current API version was refused (the secret key
  answers which invoice a payment belongs to) while the command said "yes".
- Two first deliveries of the same purchase, subscription or refund arriving at once no longer
  fail one of them on MySQL. Its key lock takes a gap lock on a row that does not exist yet, so
  both inserts deadlocked (error 1213) and one webhook — or queued job — failed until the store
  redelivered it or you ran `purchases:replay`. The recording transaction is now retried.
- Stripe and Google refunds record a `refunded_at`: when the provider names no refund date (only
  Apple does), it is the time of the refund event. It was always `NULL` for them.
- **Behaviour change:** `FakeResult` builds results the way the real providers do — one id as
  both the provider and the transaction id (they were two different `uniqid()`s), and an
  `occurredAt` (now, unless given), so event ordering applies to faked deliveries too.
- **Behaviour change:** `Purchases::assertSubscriptionStarted()` now passes only when the
  recording pipeline really fired `SubscriptionStarted` (with or without `Event::fake()`). It
  used to pass for any subscription result — a canceled one or a renewal included. Tests that
  meant "a subscription result arrived" should switch to `assertSubscriptionRecorded()`.
- **Behaviour change:** a Google Real-time Developer Notification for another app (its
  `packageName` is not `purchases.settings.google.package_name`, as on a shared Pub/Sub topic) is
  audited as information and answered 2xx — never applied. Another app's voided purchase used to
  be recorded as a refund here, and its subscription RTDNs were looked up under this app and failed
  with a 500 that Pub/Sub redelivered for days. `PayloadFactory`'s Google RTDNs now name the
  configured package.
- `purchases:install --providers` appends Google's push authentication keys
  (`PURCHASES_GOOGLE_PUSH_AUDIENCE`, `PURCHASES_GOOGLE_PUSH_SERVICE_ACCOUNT`,
  `PURCHASES_GOOGLE_PUSH_TOKEN`), and `purchases:providers` reports Google as configured only once
  its pushes can be authenticated (a URL token, the OIDC pair, or authentication switched off).
  Push authentication is fail-closed, so every RTDN was refused while the command said "yes".
- Apple's `verifyReceipt` callback retries against the sandbox when the production host answers
  21007, as Apple prescribes, so App Review and TestFlight receipts verify on a production
  configuration.
- Apple's deprecated `verifyReceipt` callback refuses an invalid or malformed response with a
  `VerificationException` (status first), instead of a `TypeError` when Apple leaves out the
  optional `environment` — and a valid receipt without one takes the environment of the host that
  verified it.
- `purchases:verify` checks Google credentials by exchanging them for a fresh access token. A
  cached token answered the check, so it stayed green for up to an hour after the private key
  broke.
- An Apple webhook whose `signedPayload` is not a string (`signedPayload[]=x`) is refused with 400
  instead of failing with a 500 ("Array to string conversion").

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- One API for Apple App Store, Google Play and Stripe purchases and subscriptions through the
  `Purchases` facade: `result()` verifies and decodes, `handle()` also persists and fires events.
- `Purchases::sync($result)` persists a `ProviderResult` you already hold (a receipt your app
  verified, a backfill) exactly like a webhook — audited, recorded, events fired — always
  synchronously. Its audit row is truthful: `signature_verified = false` with origin `host`
  (`NotificationOrigin`, read with `PurchaseNotification::origin()`).
- `Purchases::replay($notification)` re-runs one stored audit notification (model or id) and
  marks it processed; `purchases:replay` now replays through it. Host-synced rows replay;
  provider notifications that failed verification, deleted and unrebuildable ones are refused
  with `InvalidProviderNotificationException`.
- `Purchases::for($owner)` — one owner's `purchases()`, `subscriptions()`,
  `activeSubscription()` and `subscribedTo()`, scoped to that owner's morph type and key, no
  trait needed.
- The facade root `PurchasesManager` for dependency injection, and the actions behind it
  (`HandleProviderResultAction`, `SyncProviderResultAction`, `ReplayProviderNotificationAction`).
- A provider-agnostic `ProviderResult` contract, so host code never branches on the store.
- Native verification with no third-party SDKs: Apple signed notifications and the App Store
  Server API, Google Play products and subscriptionsv2 with authenticated Pub/Sub pushes, and
  Stripe webhook signatures.
- Eloquent models for purchases, items, subscriptions, refunds and a raw notification audit log —
  all swappable, with prices as exact money-for-laravel `Money`.
- Refunds and chargebacks as a first-class `PurchaseRefund`, linked to the original purchase.
- Idempotent lifecycle events — `PurchaseRecorded`, `PurchaseCompleted`, `PurchaseFailed`,
  `PurchaseRefunded`, `ChargebackReceived` and `Subscription*` — that fire only when something
  changed.
- Subscription scopes and helpers (`active()`, `expiring()`, `onTrial()`,
  `daysUntilRenewal()`) and the `HasPurchases` owner trait (`subscribedTo()`,
  `activeSubscription()`, delegating to `Purchases::for()`).
- Optional webhook routes and queued webhook processing.
- The `purchases:install`, `purchases:providers`, `purchases:verify` and `purchases:replay`
  commands.
- `Purchases::fake()` — a `PurchasesManager` subtype, so injected managers get it too — recording
  `handle()`, `sync()` and `replay()` with `assertHandled()`, `assertSynced()`,
  `assertReplayed()` (each with an `assertNothing…()` twin), `assertHandledCount()` and
  `assertPurchaseRecorded()` / `assertSubscriptionStarted()` / `assertRefundRecorded()` over all
  three, plus `FakeResult` and `PayloadFactory` for tests.
