<?php

declare(strict_types=1);

namespace RoundlyConsulting\Purchases\Providers\Google;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use RoundlyConsulting\Crypto\Codec\Base64;
use RoundlyConsulting\Crypto\Codec\Base64Url;
use RoundlyConsulting\Crypto\Codec\InvalidEncodingException;
use RoundlyConsulting\PackageToolkit\Support\Config;
use RoundlyConsulting\Purchases\Contracts\ProviderResult;
use RoundlyConsulting\Purchases\Contracts\VerifiesConnectivity;
use RoundlyConsulting\Purchases\DataTransferObjects\ConnectivityResult;
use RoundlyConsulting\Purchases\Enum\ResultType;
use RoundlyConsulting\Purchases\Enum\Status;
use RoundlyConsulting\Purchases\Exceptions\VerificationException;
use RoundlyConsulting\Purchases\Providers\BaseProvider;
use RoundlyConsulting\Purchases\Providers\Google\Auth\PushAuthenticator;
use RoundlyConsulting\Purchases\Providers\Google\Auth\ServiceAccountCredentials;
use RoundlyConsulting\Purchases\Providers\Google\Enums\NotificationType;
use RoundlyConsulting\Purchases\Providers\Google\Enums\SubscriptionState;
use RoundlyConsulting\Purchases\Providers\Google\ValueObjects\DeveloperNotification;
use RoundlyConsulting\Purchases\Providers\Google\ValueObjects\ProductPurchase;
use RoundlyConsulting\Purchases\Providers\Google\ValueObjects\SubscriptionPurchase;
use RoundlyConsulting\Purchases\Providers\StoreApi;
use RoundlyConsulting\Purchases\Results\GenericResult;
use RoundlyConsulting\Purchases\Support\PurchasesConfig;
use Throwable;

class Google extends BaseProvider implements VerifiesConnectivity
{
    /** `voidedPurchaseNotification.refundType`: REFUND_TYPE_QUANTITY_BASED_PARTIAL_REFUND. */
    private const int PARTIAL_REFUND = 2;

    /**
     * Play Developer API error reasons (`error.errors[].reason`) about the host's own setup that
     * Google answers with a 4xx a callback lookup would otherwise blame on the client's token:
     * `applicationNotFound` (404) — no app under the configured `package_name`, or one Play
     * cannot resolve yet (nothing uploaded to a track). No client input can cause it. Reasons
     * about the service account (`permissionDenied`, `projectNotLinked`) or quota arrive as a
     * 401 / 403 / 429, which StoreApi already leaves as they are.
     */
    private const array APP_SETUP_REASONS = ['applicationNotFound'];

    /** @var array<string, mixed> */
    protected readonly array $config;

    private ?GoogleClient $client;

    private readonly PushAuthenticator $push;

    /**
     * Set while callback() runs product() / subscription(): their lookup then judges input a
     * client sent up (see get()). A flag, not a parameter, so a host subclass that overrides
     * either method keeps its signature and still sees every callback.
     */
    private bool $judgingCallback = false;

    public function __construct(?GoogleClient $client = null, ?PushAuthenticator $push = null)
    {
        /** @var array<string, mixed> $config */
        $config = config('purchases.settings.google');
        $this->config = $config;
        $this->client = $client;
        $this->push = $push ?? new PushAuthenticator;
    }

    /**
     * Verify a one-time in-app product purchase, optionally acknowledging it.
     */
    public function product(string $productId, string $token): ProductPurchase
    {
        return $this->acceptProduct($productId, $token, $this->readProduct($productId, $token));
    }

    /**
     * Read a one-time product purchase — verifying, refusing and acknowledging nothing.
     */
    private function readProduct(string $productId, string $token): ProductPurchase
    {
        return ProductPurchase::fromRaw($this->get(
            $this->productPath($productId, $token),
            $this->judgingCallback ? 'Google rejected the purchase token or product id.' : null,
        ));
    }

    /**
     * Refuse a product purchase that is not purchased, and acknowledge it when `acknowledge`
     * is on.
     */
    private function acceptProduct(string $productId, string $token, ProductPurchase $purchase): ProductPurchase
    {
        if (! $purchase->isPurchased()) {
            throw VerificationException::because('Google product purchase is not in a purchased state.');
        }

        if ($this->shouldAcknowledge() && ! $purchase->isAcknowledged()) {
            $this->acknowledge($this->productPath($productId, $token).':acknowledge');
        }

        return $purchase;
    }

    private function productPath(string $productId, string $token): string
    {
        return $this->path('purchases', 'products', $productId, 'tokens', $token);
    }

    /**
     * Verify a subscriptionsv2 purchase, optionally acknowledging it.
     */
    public function subscription(string $token): SubscriptionPurchase
    {
        return $this->acceptSubscription($token, $this->readSubscription($token));
    }

    /**
     * Refuse a subscription that is over, and acknowledge it when `acknowledge` is on.
     */
    private function acceptSubscription(string $token, SubscriptionPurchase $purchase): SubscriptionPurchase
    {
        // A canceled subscription with paid time left is still the customer's: only one that
        // has run out (or that Google reports no state for) is refused.
        if ($purchase->subscriptionState === null
            || $purchase->subscriptionState->isTerminal()
            || ($purchase->subscriptionState === SubscriptionState::Canceled && ! $purchase->isEntitled())) {
            throw VerificationException::because('Google subscription has expired.');
        }

        if ($this->shouldAcknowledge() && ! $purchase->isAcknowledged()) {
            $this->acknowledgeSubscription(
                $token,
                $purchase->productId() ?? throw VerificationException::because('Google subscription names no product to acknowledge.'),
            );
        }

        return $purchase;
    }

    /**
     * Read a subscription's current state from subscriptionsv2 — verifying, refusing and
     * acknowledging nothing.
     */
    private function readSubscription(string $token): SubscriptionPurchase
    {
        return SubscriptionPurchase::fromRaw($this->get(
            $this->path('purchases', 'subscriptionsv2', 'tokens', $token),
            $this->judgingCallback ? 'Google rejected the purchase token.' : null,
        ));
    }

    /**
     * GET a Play Developer API path and decode the answer. With $rejected — a lookup callback()
     * makes for input a client sent up — a 4xx about that input is a VerificationException
     * with that message (see StoreApi::lookUp()); a 4xx about the app (see APP_SETUP_REASONS)
     * is not. The acknowledgement after it never is. Only Google's answer to the GET is judged:
     * the access token is fetched first, so a service account the OAuth endpoint refuses (400
     * invalid_grant) is never reported as a rejected token.
     */
    private function get(string $path, ?string $rejected): mixed
    {
        $request = $this->client()->request();

        if ($rejected === null) {
            return $request->get($path)->json();
        }

        return StoreApi::lookUp(fn (): mixed => $request->get($path)->json(), $rejected, self::aboutTheApp(...));
    }

    /**
     * Whether Google's error answer names one of APP_SETUP_REASONS. Google's reason decides,
     * not the status: a 404 means an unknown token as often as an unknown app. A body that is
     * not Google's error envelope names no reason, so the answer stays about the input.
     */
    private static function aboutTheApp(Response $response): bool
    {
        $errors = $response->json('error.errors');

        if (! is_array($errors)) {
            return false;
        }

        foreach ($errors as $error) {
            if (is_array($error) && in_array($error['reason'] ?? null, self::APP_SETUP_REASONS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Acknowledge a subscription purchase. subscriptionsv2 has no acknowledge method: the
     * Play Developer API acknowledges through `purchases.subscriptions.acknowledge`, which
     * takes the subscription (product) id — a subscriptionsv2 line item's `productId`.
     */
    public function acknowledgeSubscription(string $token, string $subscriptionId): void
    {
        $this->acknowledge($this->path('purchases', 'subscriptions', $subscriptionId, 'tokens', $token).':acknowledge');
    }

    /**
     * An acknowledge request is a message (`developerPayload` is its only, optional, field):
     * Google refuses a JSON root that is not an object with 400 "Root element must be a
     * message" — and an empty PHP array encodes to `[]` — so the body is sent as `{}`.
     */
    private function acknowledge(string $path): void
    {
        $this->client()->request()->withBody('{}', 'application/json')->post($path);
    }

    /**
     * Decode a Real-time Developer Notification delivered through Cloud Pub/Sub.
     */
    public function notification(Request $request): DeveloperNotification
    {
        // Prove the push came from Google Pub/Sub before trusting a byte of it.
        /** @var array<string, mixed> $push */
        $push = is_array($this->config['push'] ?? null) ? $this->config['push'] : [];
        $this->push->authenticate($request, $push);

        $data = $request->input('message.data');

        if (! is_string($data) || $data === '') {
            throw VerificationException::because('Missing Google Pub/Sub message data.');
        }

        $decoded = json_decode($this->decodeMessageData($data), true);

        if (! is_array($decoded)) {
            throw VerificationException::because('Malformed Google developer notification payload.');
        }

        /** @var array<string, mixed> $decoded */
        return DeveloperNotification::fromRaw($decoded);
    }

    /**
     * Decode a Pub/Sub `message.data` body.
     *
     * This is wire format, not a signature: Cloud Pub/Sub delivers the payload as
     * padded standard base64, so that is tried first, with the URL-safe alphabet
     * as a fallback for hosts (and our own PayloadFactory) that forward the
     * envelope base64url-encoded. Both codecs are strict — a value outside either
     * alphabet is rejected rather than silently decoding to different bytes.
     */
    private function decodeMessageData(string $data): string
    {
        try {
            return Base64::decode($data);
        } catch (InvalidEncodingException) {
            //
        }

        try {
            return Base64Url::decode($data);
        } catch (InvalidEncodingException $e) {
            throw new VerificationException('Malformed Google developer notification payload.', previous: $e);
        }
    }

    /**
     * Verify a purchase token your app sent up. Pass productId for one-time products;
     * subscriptions are looked up directly from the token. Both must be strings — anything
     * else is refused before Google is called. A token Google rejects is refused too (see
     * StoreApi::lookUp()); an acknowledgement Google refuses afterwards is not about the token
     * and stays a RequestException. Nothing about the request is authenticated — call it from
     * your own (authenticated) route, never the webhook.
     *
     * @throws VerificationException a malformed, missing or rejected token or product id
     * @throws RequestException a Google outage, a rate limit, refused credentials, an app Google does not know (a wrong `package_name`) or a refused acknowledgement
     * @throws ConnectionException Google could not be reached
     */
    public function callback(Request $request): ProductPurchase|SubscriptionPurchase
    {
        $token = $this->purchaseToken($request);
        $productId = $this->productId($request);

        // Through the public methods, so a host subclass overriding them sees the call.
        $judging = $this->judgingCallback;
        $this->judgingCallback = true;

        try {
            return $productId !== null
                ? $this->product($productId, $token)
                : $this->subscription($token);
        } finally {
            $this->judgingCallback = $judging;
        }
    }

    /**
     * The client's product id, or null for a subscription. Missing, null and an empty
     * string all mean "no product" (an empty string is what a blank form field sends, and
     * Laravel's ConvertEmptyStringsToNull middleware makes it null on the host's route
     * anyway). Anything else that is not a string is refused: read as "no product", a
     * one-time purchase would be verified as a subscription.
     */
    private function productId(Request $request): ?string
    {
        $productId = $request->input('productId');

        if ($productId === null || $productId === '') {
            return null;
        }

        if (! is_string($productId)) {
            throw VerificationException::because('Malformed Google product id.');
        }

        return $productId;
    }

    /**
     * The client's purchase token. It arrives on the host's own route, so anything but a
     * non-empty string is refused, never cast: an array would be "Array to string
     * conversion" (a 500), and a number would be looked up as if it were a token.
     */
    private function purchaseToken(Request $request): string
    {
        $token = $request->input('purchaseToken');

        if (! is_string($token) || $token === '') {
            throw VerificationException::because('Missing or malformed Google purchase token.');
        }

        return $token;
    }

    /**
     * A Real-time Developer Notification, delivered as a Cloud Pub/Sub push — the only
     * request Google itself sends, so the only one `result()` (and therefore `handle()` and
     * the webhook route) accepts. Every request is authenticated as a push first, whatever
     * it carries: a client's purchase token goes through callbackResult() instead.
     */
    public function result(Request $request): ProviderResult
    {
        return $this->notificationResult($request);
    }

    /**
     * Verify a purchase token your app sent up (see callback()) and map it into a result —
     * record it with `Purchases::sync($result, $user)`, which links it to that owner. Call it
     * from your own authenticated route: the package's webhook route only takes authenticated
     * Pub/Sub pushes.
     */
    public function callbackResult(Request $request): ProviderResult
    {
        $purchase = $this->callback($request);
        $token = $this->purchaseToken($request);

        if ($purchase instanceof ProductPurchase) {
            return new GenericResult(
                provider: $this->id(),
                type: ResultType::Purchase,
                providerId: $purchase->orderId ?? $token,
                status: Status::Completed,
                transactionId: $purchase->orderId,
                name: $purchase->productId,
                productId: $purchase->productId,
                // The one-time products resource carries no price.
                price: null,
                activeFrom: $purchase->purchaseTime,
                trialEndsAt: null,
                endsAt: null,
                items: [],
                raw: $purchase->raw,
                // The Play Developer API reports the state as of now.
                occurredAt: Carbon::now(),
            );
        }

        return $this->subscriptionResult($token, $purchase);
    }

    /**
     * A subscription as subscriptionsv2 reports it now. For an RTDN, the raw payload keeps
     * the notification, with the subscription read for it under `subscriptionPurchase`, and
     * the result is ordered by the RTDN's own event time — the clock its refund and void
     * notifications run on, so a revocation after it still applies.
     *
     * @param  array<string, mixed>|null  $notification
     */
    private function subscriptionResult(string $token, SubscriptionPurchase $purchase, ?array $notification = null, ?CarbonInterface $eventTime = null, ?string $eventId = null): GenericResult
    {
        return new GenericResult(
            provider: $this->id(),
            type: ResultType::Subscription,
            // The purchase token is the subscription's stable identity (and what its RTDNs
            // carry); the order id changes with every renewal, so it is the transaction.
            providerId: $token,
            status: $purchase->status(),
            transactionId: $purchase->latestOrderId,
            name: $purchase->productId(),
            productId: $purchase->productId(),
            price: $purchase->price(),
            activeFrom: $purchase->startTime,
            trialEndsAt: null,
            endsAt: $purchase->expiryTime(),
            items: [],
            raw: $notification === null ? $purchase->raw : $notification + ['subscriptionPurchase' => $purchase->raw],
            // An RTDN orders by its event time; a callback by when the API reported the state.
            occurredAt: $eventTime ?? Carbon::now(),
            eventId: $eventId,
        );
    }

    /**
     * Map a Real-time Developer Notification (voided purchase or subscription
     * lifecycle change) into a provider-agnostic result.
     */
    private function notificationResult(Request $request): ProviderResult
    {
        $notification = $this->notification($request);
        $eventId = self::messageId($request);

        // Push auth proves Google sent it, not that it is about this app: a Pub/Sub topic can
        // be shared. Another app's notification is audited, never applied — and answered 2xx,
        // or Pub/Sub would redeliver it until its retention runs out.
        if ($notification->packageName !== $this->packageName()) {
            return new GenericResult(
                provider: $this->id(),
                type: ResultType::Notification,
                providerId: $notification->subscriptionNotification->purchaseToken
                    ?? $notification->voidedPurchaseNotification->orderId
                    ?? $notification->voidedPurchaseNotification->purchaseToken
                    ?? $notification->oneTimeProductNotification->purchaseToken
                    ?? '',
                status: Status::Processing,
                raw: $notification->raw,
                occurredAt: $notification->eventTime,
                eventId: $eventId,
            );
        }

        $voided = $notification->voidedPurchaseNotification;

        if ($voided !== null) {
            return new GenericResult(
                provider: $this->id(),
                type: ResultType::Refund,
                providerId: $voided->orderId ?? $voided->purchaseToken ?? '',
                // refundType 2 is a quantity-based partial refund of a multi-quantity
                // purchase: recorded, but the purchase itself stays completed.
                status: $voided->refundType === self::PARTIAL_REFUND ? Status::Completed : Status::Refunded,
                transactionId: $voided->orderId,
                raw: $notification->raw,
                refundReason: $voided->refundType !== null ? (string) $voided->refundType : null,
                chargeback: false,
                occurredAt: $notification->eventTime,
                eventId: $eventId,
            );
        }

        $subscription = $notification->subscriptionNotification;
        $type = $subscription?->notificationType;
        $token = $subscription?->purchaseToken;
        $subscriptionId = $subscription?->subscriptionId;
        $resultType = $this->notificationResultType($type);

        // An RTDN says only THAT a subscription changed — no expiry, no order, no price. Its
        // state is read from subscriptionsv2, as Google recommends, so a renewal moves
        // `ends_at` forward instead of leaving the subscription to lapse.
        if ($resultType === ResultType::Subscription && is_string($token) && $token !== '') {
            try {
                return $this->subscriptionResult($token, $this->readSubscription($token), $notification->raw, $notification->eventTime, $eventId);
            } catch (RequestException $e) {
                // 410 Gone: expired too long ago for Google to keep — the RTDN is all there is.
                if ($e->response->status() !== 410) {
                    throw $e;
                }
            }
        }

        return new GenericResult(
            provider: $this->id(),
            type: $resultType,
            providerId: $token ?? '',
            status: $type?->status() ?? Status::Processing,
            transactionId: null,
            name: $subscriptionId,
            productId: $subscriptionId,
            raw: $notification->raw,
            refundReason: $type?->isRefund() === true ? $type->name : null,
            occurredAt: $notification->eventTime,
            eventId: $eventId,
        );
    }

    /**
     * The Pub/Sub message id of a push (`message.messageId`, or the `message_id` spelling it
     * also carries) — Pub/Sub redelivers a message under the same id.
     */
    private static function messageId(Request $request): ?string
    {
        foreach (['message.messageId', 'message.message_id'] as $key) {
            $id = $request->input($key);

            if (is_string($id) && $id !== '') {
                return $id;
            }
        }

        return null;
    }

    /**
     * A subscription RTDN of a known, state-changing type is applied to the subscription.
     * A test notification, a one-time product RTDN (it carries no order or price — verify
     * the token through callback() instead), an informational type and a type this
     * version does not know are audited as a Notification and never applied.
     */
    private function notificationResultType(?NotificationType $type): ResultType
    {
        return match (true) {
            $type === null, $type->isInformational() => ResultType::Notification,
            $type->isRefund() => ResultType::Refund,
            default => ResultType::Subscription,
        };
    }

    /**
     * Confirm the service-account credentials work by exchanging them for a fresh
     * OAuth2 access token (the JWT-bearer grant) — a cached one proves nothing about now.
     */
    public function verifyConnectivity(): ConnectivityResult
    {
        try {
            $this->client()->refreshToken();
        } catch (Throwable $e) {
            return ConnectivityResult::failed($e->getMessage());
        }

        return ConnectivityResult::ok('Google service-account credentials are valid.');
    }

    public function id(): string
    {
        return 'google';
    }

    private function shouldAcknowledge(): bool
    {
        return Config::for(['purchases.settings.google.acknowledge' => $this->config['acknowledge'] ?? null])
            ->boolean('purchases.settings.google.acknowledge', true);
    }

    /**
     * A Play Developer API path under this app. Every segment is percent-encoded: a token or
     * product id comes from a client, and unescaped it could walk the path (`../`) to another
     * endpoint, or cut it short with `?` or `#`. An empty, `.` or `..` segment is refused
     * before Google is called (see StoreApi::segments()).
     */
    private function path(string ...$segments): string
    {
        return '/androidpublisher/v3/applications/'.StoreApi::segments('Malformed Google id.', $this->packageName(), ...$segments);
    }

    private function packageName(): string
    {
        $packageName = $this->config['package_name'] ?? null;

        if (! is_string($packageName) || PurchasesConfig::blank($packageName)) {
            throw VerificationException::because('Google package name is not configured.');
        }

        return $packageName;
    }

    private function client(): GoogleClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        /** @var array<string, mixed> $serviceAccount */
        $serviceAccount = $this->config['service_account'] ?? [];

        return $this->client = new GoogleClient(
            credentials: ServiceAccountCredentials::fromConfig($serviceAccount),
            baseUrl: PurchasesConfig::string($this->config['base_url'] ?? null, 'purchases.settings.google.base_url', 'https://androidpublisher.googleapis.com'),
        );
    }
}
