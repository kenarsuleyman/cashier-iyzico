<?php

namespace CashierIyzico\Concerns;

use CashierIyzico\Cashier;
use CashierIyzico\Checkout;
use CashierIyzico\Iyzico\CallbackState;
use CashierIyzico\Subscription;
use CashierIyzico\SubscriptionBuilder;
use Illuminate\Database\Eloquent\Builder;

trait ManagesSubscriptions
{
    /**
     * Begin creating a new subscription.
     *
     * @param  string  $plan  The iyzico pricing plan reference code.
     */
    public function newSubscription(string $type, string $plan): SubscriptionBuilder
    {
        return new SubscriptionBuilder($this, $type, $plan);
    }

    /**
     * Determine if the billable is on trial (generic or plan trial).
     */
    public function onTrial(string $type = 'default', ?string $plan = null): bool
    {
        if (func_num_args() === 0 && $this->onGenericTrial()) {
            return true;
        }

        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->onTrial()) {
            return false;
        }

        return ! $plan || $subscription->hasPlan($plan);
    }

    /**
     * Determine if the billable's trial has ended.
     */
    public function hasExpiredTrial(string $type = 'default', ?string $plan = null): bool
    {
        if (func_num_args() === 0 && $this->hasExpiredGenericTrial()) {
            return true;
        }

        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->hasExpiredTrial()) {
            return false;
        }

        return ! $plan || $subscription->hasPlan($plan);
    }

    /**
     * Determine if the billable is on a "generic" trial at the model level (no card needed).
     */
    public function onGenericTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isFuture();
    }

    public function scopeOnGenericTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '>', now());
    }

    public function hasExpiredGenericTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isPast();
    }

    public function scopeHasExpiredGenericTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '<', now());
    }

    /**
     * Get the ending date of the trial.
     */
    public function trialEndsAt(string $type = 'default')
    {
        if (func_num_args() === 0 && $this->onGenericTrial()) {
            return $this->trial_ends_at;
        }

        if ($subscription = $this->subscription($type)) {
            return $subscription->trial_ends_at;
        }

        return $this->trial_ends_at;
    }

    /**
     * Determine if the billable has a valid subscription of the given type (optionally on a plan).
     */
    public function subscribed(string $type = 'default', ?string $plan = null): bool
    {
        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->valid()) {
            return false;
        }

        return ! $plan || $subscription->hasPlan($plan);
    }

    /**
     * Get a subscription instance by type.
     */
    public function subscription(string $type = 'default'): ?Subscription
    {
        return $this->subscriptions->where('type', $type)->first();
    }

    /**
     * Get all of the subscriptions for the billable model.
     */
    public function subscriptions()
    {
        return $this->hasMany(Cashier::$subscriptionModel, $this->getForeignKey())->orderBy('created_at', 'desc');
    }

    /**
     * Determine if the subscription of the given type has a failed (unpaid) payment.
     */
    public function hasIncompletePayment(string $type = 'default'): bool
    {
        return (bool) $this->subscription($type)?->unpaid();
    }

    /**
     * Determine if the billable is subscribed to one of the given plans.
     */
    public function subscribedToPlan(string|array $plans, string $type = 'default'): bool
    {
        $subscription = $this->subscription($type);

        if (! $subscription || ! $subscription->valid()) {
            return false;
        }

        return in_array($subscription->iyzico_plan, (array) $plans, true);
    }

    /**
     * Determine if the billable has a valid subscription on the given plan.
     */
    public function onPlan(string $plan): bool
    {
        return ! is_null($this->subscriptions->first(
            fn (Subscription $subscription) => $subscription->valid() && $subscription->hasPlan($plan)
        ));
    }

    /**
     * Create an iyzico checkout form to update the card used by the customer's
     * subscriptions (or only the given subscription).
     *
     * Options: success_url, failure_url, popup (bool).
     */
    public function updateSubscriptionCard(array $options = [], ?Subscription $subscription = null): Checkout
    {
        $this->assertCustomerExists();

        $response = Cashier::iyzico()->post('/v2/subscription/card-update/checkoutform/initialize', array_filter([
            'conversationId' => Cashier::conversationId(),
            'callbackUrl' => route('cashier.callback.card-update'),
            'customerReferenceCode' => $this->iyzicoId(),
            'subscriptionReferenceCode' => $subscription?->iyzico_id,
        ]));

        CallbackState::put('card-update', $response['token'], [
            'owner' => CallbackState::owner($this),
            'subscription' => $subscription?->getKey(),
            'success_url' => $options['success_url'] ?? null,
            'failure_url' => $options['failure_url'] ?? $options['cancel_url'] ?? null,
        ], (int) ($response['tokenExpireTime'] ?? 1800) + 600);

        $checkout = new Checkout($response);

        return ! empty($options['popup']) ? $checkout->popup() : $checkout;
    }
}
