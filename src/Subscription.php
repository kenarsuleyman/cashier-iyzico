<?php

namespace CashierIyzico;

use Carbon\CarbonInterface;
use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\Exceptions\SubscriptionUpdateFailure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $type
 * @property string $iyzico_id  Subscription reference code (changes on plan upgrade).
 * @property string $iyzico_status
 * @property string|null $iyzico_plan  Pricing plan reference code.
 * @property \Illuminate\Support\Carbon|null $trial_ends_at
 * @property \Illuminate\Support\Carbon|null $current_period_ends_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 */
class Subscription extends Model
{
    protected $guarded = [];

    protected $casts = [
        'trial_ends_at' => 'datetime',
        'current_period_ends_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    /**
     * Get the model related to the subscription.
     */
    public function owner()
    {
        $model = Cashier::$customerModel;

        return $this->belongsTo($model, (new $model)->getForeignKey());
    }

    public function user()
    {
        return $this->owner();
    }

    /**
     * Determine if the subscription has a specific plan.
     */
    public function hasPlan(string $plan): bool
    {
        return $this->iyzico_plan === $plan;
    }

    /**
     * Determine if the subscription is active, on trial, or within its grace period.
     */
    public function valid(): bool
    {
        return $this->active() || $this->onTrial() || $this->onGracePeriod();
    }

    /**
     * Determine if the subscription is active.
     */
    public function active(): bool
    {
        return (is_null($this->ends_at) || $this->onGracePeriod())
            && $this->iyzico_status !== SubscriptionStatus::UPGRADED
            && (! Cashier::$deactivatePending || $this->iyzico_status !== SubscriptionStatus::PENDING)
            && (! Cashier::$deactivateUnpaid || $this->iyzico_status !== SubscriptionStatus::UNPAID);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where(function ($query) {
            $query->whereNull('ends_at')
                ->orWhere(function ($query) {
                    $query->onGracePeriod();
                });
        })->where('iyzico_status', '!=', SubscriptionStatus::UPGRADED);

        if (Cashier::$deactivatePending) {
            $query->where('iyzico_status', '!=', SubscriptionStatus::PENDING);
        }

        if (Cashier::$deactivateUnpaid) {
            $query->where('iyzico_status', '!=', SubscriptionStatus::UNPAID);
        }
    }

    /**
     * Determine if the subscription is pending (not charging until activated).
     */
    public function pending(): bool
    {
        return $this->iyzico_status === SubscriptionStatus::PENDING;
    }

    public function scopePending(Builder $query): void
    {
        $query->where('iyzico_status', SubscriptionStatus::PENDING);
    }

    /**
     * Determine if the latest recurring payment failed.
     */
    public function unpaid(): bool
    {
        return $this->iyzico_status === SubscriptionStatus::UNPAID;
    }

    public function scopeUnpaid(Builder $query): void
    {
        $query->where('iyzico_status', SubscriptionStatus::UNPAID);
    }

    /**
     * Alias of unpaid() for parity with Laravel Cashier.
     */
    public function pastDue(): bool
    {
        return $this->unpaid();
    }

    /**
     * Determine if the subscription is recurring and not on trial.
     */
    public function recurring(): bool
    {
        return ! $this->onTrial() && ! $this->canceled();
    }

    public function scopeRecurring(Builder $query): void
    {
        $query->notOnTrial()->notCanceled();
    }

    /**
     * Determine if the subscription is no longer active (locally canceled).
     */
    public function canceled(): bool
    {
        return ! is_null($this->ends_at);
    }

    public function scopeCanceled(Builder $query): void
    {
        $query->whereNotNull('ends_at');
    }

    public function scopeNotCanceled(Builder $query): void
    {
        $query->whereNull('ends_at');
    }

    /**
     * Determine if the subscription has ended and the grace period has expired.
     */
    public function ended(): bool
    {
        return $this->canceled() && ! $this->onGracePeriod();
    }

    public function scopeEnded(Builder $query): void
    {
        $query->canceled()->notOnGracePeriod();
    }

    /**
     * Determine if the subscription is within its plan trial period.
     */
    public function onTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isFuture();
    }

    public function scopeOnTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '>', Carbon::now());
    }

    public function hasExpiredTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isPast();
    }

    public function scopeExpiredTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '<', Carbon::now());
    }

    public function scopeNotOnTrial(Builder $query): void
    {
        $query->whereNull('trial_ends_at')->orWhere('trial_ends_at', '<=', Carbon::now());
    }

    /**
     * Determine if the subscription is within its grace period after cancellation.
     */
    public function onGracePeriod(): bool
    {
        return $this->ends_at && $this->ends_at->isFuture();
    }

    public function scopeOnGracePeriod(Builder $query): void
    {
        $query->whereNotNull('ends_at')->where('ends_at', '>', Carbon::now());
    }

    public function scopeNotOnGracePeriod(Builder $query): void
    {
        $query->whereNull('ends_at')->orWhere('ends_at', '<=', Carbon::now());
    }

    /**
     * Determine if the subscription has been canceled at iyzico (no further charges).
     */
    public function canceledAtIyzico(): bool
    {
        return in_array($this->iyzico_status, SubscriptionStatus::TERMINAL, true);
    }

    /**
     * Change the subscription's pricing plan (iyzico "upgrade").
     *
     * iyzico only allows plans of the same product with the same payment interval,
     * and creates a new subscription reference code, which is stored on this model.
     *
     * @param  string  $upgradePeriod  "NOW" or "NEXT_PERIOD"
     */
    public function swap(string $plan, string $upgradePeriod = 'NOW', bool $useTrial = false, bool $resetRecurrenceCount = false): static
    {
        if ($this->ended() || $this->canceledAtIyzico()) {
            throw SubscriptionUpdateFailure::ended($this);
        }

        $response = Cashier::iyzico()->post("/v2/subscription/subscriptions/{$this->iyzico_id}/upgrade", [
            'newPricingPlanReferenceCode' => $plan,
            'upgradePeriod' => $upgradePeriod,
            'useTrial' => $useTrial,
            'resetRecurrenceCount' => $resetRecurrenceCount,
        ]);

        $data = $response['data'] ?? [];

        $this->fill([
            'iyzico_id' => $data['referenceCode'] ?? $this->iyzico_id,
            'iyzico_plan' => $data['pricingPlanReferenceCode'] ?? $plan,
            'iyzico_status' => $data['subscriptionStatus'] ?? $this->iyzico_status,
            'ends_at' => null,
        ]);

        if ($useTrial && isset($data['trialDays']) && (int) $data['trialDays'] > 0) {
            $this->trial_ends_at = Carbon::now()->addDays((int) $data['trialDays']);
        } elseif (! $useTrial && $upgradePeriod === 'NOW') {
            $this->trial_ends_at = null;
        }

        $this->save();

        // An upgrade with "NOW" starts a new billing period at iyzico; refresh the period end.
        rescue(fn () => $this->syncIyzicoStatus(), report: false);

        return $this;
    }

    /**
     * Change the plan starting from the next billing period.
     */
    public function swapNextPeriod(string $plan, bool $resetRecurrenceCount = false): static
    {
        return $this->swap($plan, 'NEXT_PERIOD', false, $resetRecurrenceCount);
    }

    /**
     * Cancel the subscription at the end of the billing period.
     *
     * iyzico has no "cancel at period end", so the subscription is canceled at
     * iyzico by the scheduled `cashier:sync` command shortly before the next charge.
     * Pending and unpaid subscriptions are canceled immediately.
     */
    public function cancel(): static
    {
        if ($this->pending() || $this->unpaid()) {
            return $this->cancelNow();
        }

        if ($this->onTrial()) {
            $endsAt = $this->trial_ends_at;
        } else {
            if (! $this->current_period_ends_at || $this->current_period_ends_at->isPast()) {
                $this->syncIyzicoStatus();
            }

            $endsAt = $this->current_period_ends_at;
        }

        if (! $endsAt || $endsAt->isPast()) {
            return $this->cancelNow();
        }

        $this->forceFill(['ends_at' => $endsAt])->save();

        if ($this->dueForIyzicoCancellation()) {
            $this->cancelAtIyzico();
        }

        return $this;
    }

    /**
     * Cancel the subscription immediately.
     */
    public function cancelNow(): static
    {
        if (! $this->canceledAtIyzico()) {
            $this->cancelAtIyzico();
        }

        $this->markAsCanceled();

        return $this;
    }

    /**
     * Cancel the subscription at iyzico without ending the local grace period.
     */
    public function cancelAtIyzico(): static
    {
        try {
            Cashier::iyzico()->post("/v2/subscription/subscriptions/{$this->iyzico_id}/cancel", [
                'subscriptionReferenceCode' => $this->iyzico_id,
            ]);
        } catch (IyzicoApiException $e) {
            // If iyzico already considers it canceled or expired, sync instead of failing.
            $details = $this->asIyzicoSubscription();

            if (! in_array($details['subscriptionStatus'] ?? null, SubscriptionStatus::TERMINAL, true)) {
                throw $e;
            }
        }

        $this->forceFill(['iyzico_status' => SubscriptionStatus::CANCELED])->save();

        return $this;
    }

    /**
     * Determine if a locally canceled subscription must now be canceled at iyzico.
     */
    public function dueForIyzicoCancellation(?CarbonInterface $now = null): bool
    {
        $now ??= Carbon::now();

        return $this->ends_at
            && ! $this->canceledAtIyzico()
            && $this->ends_at->lte($now->copy()->addHours((int) config('cashier.cancel_buffer_hours', 24)));
    }

    /**
     * Mark the subscription as canceled locally.
     */
    public function markAsCanceled(): void
    {
        $this->forceFill([
            'iyzico_status' => SubscriptionStatus::CANCELED,
            'ends_at' => Carbon::now(),
        ])->save();
    }

    /**
     * Resume a subscription canceled with cancel() that is still on its grace period.
     *
     * Only possible before `cashier:sync` canceled it at iyzico.
     */
    public function resume(): static
    {
        if (! $this->onGracePeriod() || $this->canceledAtIyzico()) {
            throw SubscriptionUpdateFailure::cannotResume($this);
        }

        $this->forceFill(['ends_at' => null])->save();

        return $this;
    }

    /**
     * Activate a subscription started as pending.
     */
    public function activate(): static
    {
        if (! $this->pending()) {
            throw SubscriptionUpdateFailure::notPending($this);
        }

        Cashier::iyzico()->post("/v2/subscription/subscriptions/{$this->iyzico_id}/activate", [
            'subscriptionReferenceCode' => $this->iyzico_id,
        ]);

        $this->forceFill(['iyzico_status' => SubscriptionStatus::ACTIVE])->save();

        return $this;
    }

    /**
     * Retry the latest failed recurring payment (possible for 160 days after the failure).
     */
    public function retryPayment(?string $orderReferenceCode = null): static
    {
        $orderReferenceCode ??= collect($this->orders())
            ->where('orderStatus', 'FAILED')
            ->sortByDesc('startPeriod')
            ->first()['referenceCode'] ?? null;

        if (! $orderReferenceCode) {
            throw SubscriptionUpdateFailure::noFailedPayment($this);
        }

        Cashier::iyzico()->post('/v2/subscription/operation/retry', [
            'referenceCode' => $orderReferenceCode,
        ]);

        return $this->syncIyzicoStatus();
    }

    /**
     * Create an iyzico card update form for this subscription.
     *
     * Options: success_url, failure_url.
     */
    public function updateCard(array $options = []): Checkout
    {
        return $this->owner->updateSubscriptionCard($options, $this);
    }

    /**
     * Get the subscription's periods ("orders") and their payment attempts.
     */
    public function orders(): array
    {
        return $this->asIyzicoSubscription()['orders'] ?? [];
    }

    /**
     * Get the subscription details from iyzico.
     */
    public function asIyzicoSubscription(): array
    {
        $response = Cashier::iyzico()->get("/v2/subscription/subscriptions/{$this->iyzico_id}");

        $data = $response['data'] ?? [];

        // The sandbox returns the subscription directly under "data"; the docs show a paginated "data.items" list.
        return isset($data['items']) ? ($data['items'][0] ?? []) : $data;
    }

    /**
     * Refresh the local status, plan and periods from iyzico.
     */
    public function syncIyzicoStatus(): static
    {
        $details = $this->asIyzicoSubscription();

        if (($details['subscriptionStatus'] ?? null) === SubscriptionStatus::UPGRADED) {
            $successor = $this->findUpgradedSuccessor();

            if ($successor) {
                $this->iyzico_id = $successor['referenceCode'];
                $details = $successor;
            }
        }

        $this->fillFromIyzico($details)->save();

        return $this;
    }

    /**
     * Apply an iyzico subscription payload to the model (without saving).
     */
    public function fillFromIyzico(array $details): static
    {
        if ($details === []) {
            return $this;
        }

        $status = $details['subscriptionStatus'] ?? $this->iyzico_status;

        $this->fill(array_filter([
            'iyzico_id' => $details['referenceCode'] ?? null,
            'iyzico_status' => $status,
            'iyzico_plan' => $details['pricingPlanReferenceCode'] ?? null,
        ]));

        if (array_key_exists('trialEndDate', $details)) {
            $this->trial_ends_at = Cashier::toCarbon($details['trialEndDate']);
        }

        if (isset($details['orders'])) {
            $this->current_period_ends_at = static::currentPeriodEnd($details['orders'], $this->trial_ends_at);
        }

        if (in_array($status, [SubscriptionStatus::CANCELED, SubscriptionStatus::EXPIRED], true) && is_null($this->ends_at)) {
            $this->ends_at = $status === SubscriptionStatus::EXPIRED
                ? (Cashier::toCarbon($details['endDate'] ?? null) ?? Carbon::now())
                : Carbon::now();
        }

        return $this;
    }

    /**
     * Determine the end of the current billing period from the subscription orders.
     */
    public static function currentPeriodEnd(array $orders, ?CarbonInterface $trialEndsAt = null): ?Carbon
    {
        $now = Carbon::now();

        foreach ($orders as $order) {
            $start = Cashier::toCarbon($order['startPeriod'] ?? null);
            $end = Cashier::toCarbon($order['endPeriod'] ?? null);

            if ($start && $end && $start->lte($now) && $end->gt($now)) {
                return $end;
            }
        }

        // No period covering "now" (e.g. still on trial): the next scheduled charge starts the next period.
        $next = collect($orders)
            ->map(fn ($order) => Cashier::toCarbon($order['startPeriod'] ?? null))
            ->filter(fn ($start) => $start && $start->gt($now))
            ->sort()
            ->first();

        if ($next) {
            return $next;
        }

        return $trialEndsAt && $trialEndsAt->isFuture() ? Carbon::instance($trialEndsAt) : null;
    }

    /**
     * Find the subscription that replaced this one after an upgrade made outside Cashier.
     */
    protected function findUpgradedSuccessor(): ?array
    {
        $response = Cashier::iyzico()->get('/v2/subscription/subscriptions', [
            'parent' => $this->iyzico_id,
            'page' => 1,
            'count' => 10,
        ]);

        return collect($response['data']['items'] ?? [])
            ->reject(fn ($item) => ($item['referenceCode'] ?? null) === $this->iyzico_id)
            ->sortByDesc('createdDate')
            ->first();
    }
}
