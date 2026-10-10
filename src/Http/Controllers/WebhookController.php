<?php

namespace CashierIyzico\Http\Controllers;

use CashierIyzico\Cashier;
use CashierIyzico\Events\SubscriptionPaymentFailed;
use CashierIyzico\Events\SubscriptionRenewed;
use CashierIyzico\Events\WebhookHandled;
use CashierIyzico\Events\WebhookReceived;
use CashierIyzico\Http\Middleware\VerifyWebhookSignature;
use CashierIyzico\Subscription;
use CashierIyzico\SubscriptionStatus;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Handles iyzico webhooks.
 *
 * Handler methods are resolved from "iyziEventType":
 *   subscription.order.success => handleSubscriptionOrderSuccess
 *   CHECKOUT_FORM_AUTH         => handleCheckoutFormAuth
 *   API_AUTH                   => handleApiAuth
 *
 * Extend this controller and register your own route to handle more events.
 */
class WebhookController extends Controller
{
    public function __construct()
    {
        if (config('cashier.webhook.verify')) {
            $this->middleware(VerifyWebhookSignature::class);
        }
    }

    public function handleWebhook(Request $request): Response
    {
        $payload = json_decode($request->getContent(), true) ?: [];

        $method = 'handle'.Str::studly(str_replace('.', '_', strtolower((string) ($payload['iyziEventType'] ?? ''))));

        WebhookReceived::dispatch($payload);

        if ($method !== 'handle' && method_exists($this, $method)) {
            $response = $this->{$method}($payload);

            WebhookHandled::dispatch($payload);

            return $response;
        }

        return $this->missingMethod($payload);
    }

    /**
     * A recurring subscription payment succeeded (also sent after a successful retry).
     */
    protected function handleSubscriptionOrderSuccess(array $payload): Response
    {
        if ($subscription = $this->findSubscription($payload)) {
            $subscription->forceFill(['iyzico_status' => SubscriptionStatus::ACTIVE])->save();

            $this->syncSubscription($subscription);

            SubscriptionRenewed::dispatch($subscription, $payload);
        }

        return $this->successMethod();
    }

    /**
     * A recurring subscription payment failed. The subscription is now UNPAID.
     */
    protected function handleSubscriptionOrderFailure(array $payload): Response
    {
        if ($subscription = $this->findSubscription($payload)) {
            $subscription->forceFill(['iyzico_status' => SubscriptionStatus::UNPAID])->save();

            $this->syncSubscription($subscription);

            SubscriptionPaymentFailed::dispatch($subscription, $payload);
        }

        return $this->successMethod();
    }

    protected function findSubscription(array $payload): ?Subscription
    {
        if (empty($payload['subscriptionReferenceCode'])) {
            return null;
        }

        return (new Cashier::$subscriptionModel)
            ->where('iyzico_id', $payload['subscriptionReferenceCode'])
            ->first();
    }

    /**
     * Refresh periods and status from iyzico; the webhook alone does not carry them.
     */
    protected function syncSubscription(Subscription $subscription): void
    {
        try {
            $subscription->syncIyzicoStatus();
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function successMethod(array $parameters = []): Response
    {
        return new Response('Webhook Handled', 200);
    }

    protected function missingMethod(array $parameters = []): Response
    {
        return new Response;
    }
}
