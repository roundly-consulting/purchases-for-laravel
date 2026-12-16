<?php

declare(strict_types=1);

namespace RoundlyConsulting\Purchases\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use RoundlyConsulting\Purchases\Contracts\ProviderResult;
use RoundlyConsulting\Purchases\Enum\NotificationOrigin;

/**
 * Persists a result you already hold — a receipt verified on the device side, a
 * `GenericResult` built for a backfill — exactly the way a webhook is persisted: the
 * snapshot goes to the audit log, the result is reduced to purchase / subscription /
 * refund state with its lifecycle events, and the audit row is marked processed.
 *
 * Always synchronous: `purchases.queue.enabled` governs `handle()` only. It trusts its
 * input — nothing is re-verified here, so never feed it an unverified client payload. The
 * audit row says so truthfully: `signature_verified = false`, origin `host`.
 * Returns the persisted Purchase, Subscription or PurchaseRefund, or null for an
 * informational result (which records nothing but is still audited).
 *
 * `$owner` links a purchase or subscription that has no owner yet — the user an Apple or
 * Google receipt came from, which the stores never name. An owner already linked is never
 * replaced, and the audit row does not keep it: a replay links only through a billing customer.
 */
final readonly class SyncProviderResultAction
{
    public function __construct(
        private RecordProviderNotificationAction $audit,
        private RecordProviderResultAction $record,
    ) {}

    public function execute(ProviderResult $result, ?Model $owner = null): ?Model
    {
        $notification = $this->audit->execute($result, NotificationOrigin::Host);

        $model = $this->record->execute($result, $owner);

        $notification?->update(['processed_at' => Carbon::now()]);

        return $model;
    }
}
