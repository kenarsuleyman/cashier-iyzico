<?php

namespace CashierIyzico;

use CashierIyzico\Events\SubscriptionCreated;
use CashierIyzico\Exceptions\InvalidCustomer;
use CashierIyzico\Iyzico\CallbackState;

/**
 * Starts iyzico subscriptions. All subscription charges at iyzico are NON3D.
 *
 * Trials come from the pricing plan's "trialPeriodDays": when a plan has a trial,
 * or the subscription starts as pending, iyzico only validates the card (1 TL
 * charge and refund) and charges the plan price later.
 */
class SubscriptionBuilder
{
    protected string $initialStatus = SubscriptionStatus::ACTIVE;

    /**
     * @param  mixed  $owner  The billable model.
     * @param  string  $type  The local subscription type (e.g. "default").
     * @param  string  $plan  The iyzico pricing plan reference code.
     */
    public function __construct(protected $owner, protected string $type, protected string $plan)
    {
    }

    /**
     * Start the subscription as PENDING: the card is validated but nothing is
     * charged until the subscription is activated.
     */
    public function pending(): static
    {
        $this->initialStatus = SubscriptionStatus::PENDING;

        return $this;
    }

    /**
     * Start the subscription with card details (NON3D).
     *
     * Without card details, the subscription is started for the existing iyzico
     * customer, which iyzico only allows while the customer has another active subscription.
     *
     * Note: sending raw card data from your server puts you in PCI scope; prefer checkout().
     *
     * @param  array{cardHolderName: string, cardNumber: string, expireMonth: string, expireYear: string, cvc: string}|null  $card
     */
    public function create(?array $card = null, array $customerOptions = []): Subscription
    {
        if ($card === null) {
            return $this->createForExistingCustomer();
        }

        $customer = array_replace_recursive($this->owner->iyzicoCustomerPayload(), $customerOptions);

        $this->owner->assertIyzicoCustomerDetails($customer);

        $response = Cashier::iyzico()->post('/v2/subscription/initialize', [
            'conversationId' => Cashier::conversationId(),
            'pricingPlanReferenceCode' => $this->plan,
            'subscriptionInitialStatus' => $this->initialStatus,
            'customer' => $customer,
            'paymentCard' => $card,
        ]);

        if (! empty($card['cardNumber'])) {
            $this->owner->forceFill(['pm_last_four' => substr(preg_replace('/\D/', '', $card['cardNumber']), -4)]);
        }

        return $this->storeSubscription($response['data'] ?? []);
    }

    /**
     * Start the subscription for the billable's existing iyzico customer.
     */
    public function add(): Subscription
    {
        return $this->createForExistingCustomer();
    }

    protected function createForExistingCustomer(): Subscription
    {
        if (! $this->owner->hasIyzicoId()) {
            throw InvalidCustomer::notYetCreated($this->owner);
        }

        $response = Cashier::iyzico()->post('/v2/subscription/initialize/with-customer', [
            'conversationId' => Cashier::conversationId(),
            'pricingPlanReferenceCode' => $this->plan,
            'subscriptionInitialStatus' => $this->initialStatus,
            'customerReferenceCode' => $this->owner->iyzicoId(),
        ]);

        return $this->storeSubscription($response['data'] ?? []);
    }

    /**
     * Start the subscription through iyzico's hosted checkout form.
     *
     * Options: success_url, failure_url, popup (bool), customer (overrides).
     */
    public function checkout(array $options = []): Checkout
    {
        $customer = array_replace_recursive($this->owner->iyzicoCustomerPayload(), $options['customer'] ?? []);

        $this->owner->assertIyzicoCustomerDetails($customer);

        $response = Cashier::iyzico()->post('/v2/subscription/checkoutform/initialize', [
            'conversationId' => Cashier::conversationId(),
            'callbackUrl' => route('cashier.callback.subscription'),
            'pricingPlanReferenceCode' => $this->plan,
            'subscriptionInitialStatus' => $this->initialStatus,
            'customer' => $customer,
        ]);

        CallbackState::put('subscription', $response['token'], [
            'owner' => CallbackState::owner($this->owner),
            'type' => $this->type,
            'plan' => $this->plan,
            'success_url' => $options['success_url'] ?? null,
            'failure_url' => $options['failure_url'] ?? $options['cancel_url'] ?? null,
        ], (int) ($response['tokenExpireTime'] ?? 1800) + 600);

        $checkout = new Checkout($response);

        return ! empty($options['popup']) ? $checkout->popup() : $checkout;
    }

    /**
     * Complete a subscription checkout form once iyzico posted its token back.
     */
    public static function completeCheckout(string $token, array $state): ?Subscription
    {
        $owner = CallbackState::resolveOwner($state['owner'] ?? null);

        if (! $owner) {
            return null;
        }

        $response = Cashier::iyzico()->get("/v2/subscription/checkoutform/{$token}");

        return (new static($owner, $state['type'], $state['plan']))->storeSubscription($response['data'] ?? []);
    }

    /**
     * Persist the subscription returned by iyzico and link the customer.
     */
    protected function storeSubscription(array $data): Subscription
    {
        if (! empty($data['customerReferenceCode']) && $this->owner->iyzico_id !== $data['customerReferenceCode']) {
            $this->owner->forceFill(['iyzico_id' => $data['customerReferenceCode']]);
        }

        if ($this->owner->isDirty()) {
            $this->owner->save();
        }

        $existing = $this->owner->subscriptions()->where('iyzico_id', $data['referenceCode'])->first();

        if ($existing) {
            return $existing;
        }

        /** @var \CashierIyzico\Subscription $subscription */
        $subscription = $this->owner->subscriptions()->make([
            'type' => $this->type,
            'iyzico_id' => $data['referenceCode'],
            'iyzico_status' => $data['subscriptionStatus'] ?? $this->initialStatus,
            'iyzico_plan' => $data['pricingPlanReferenceCode'] ?? $this->plan,
        ]);

        $subscription->trial_ends_at = Cashier::toCarbon($data['trialEndDate'] ?? null);

        if ($subscription->trial_ends_at?->isFuture()) {
            $subscription->current_period_ends_at = $subscription->trial_ends_at;
        }

        $subscription->save();

        // The initialize response has no billing periods; fetch them so current_period_ends_at is set right away.
        rescue(fn () => $subscription->syncIyzicoStatus(), report: false);

        if ($this->owner->onGenericTrial()) {
            $this->owner->forceFill(['trial_ends_at' => null])->save();
        }

        SubscriptionCreated::dispatch($subscription);

        return $subscription;
    }
}
