<?php

namespace CashierIyzico\Http\Controllers;

use CashierIyzico\Events\PaymentFailed;
use CashierIyzico\Events\PaymentSucceeded;
use CashierIyzico\Events\SubscriptionCardUpdated;
use CashierIyzico\Exceptions\IncompletePayment;
use CashierIyzico\Exceptions\InvalidSignature;
use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\Iyzico\CallbackState;
use CashierIyzico\Payments;
use CashierIyzico\SubscriptionBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Receives the browser POSTs iyzico makes after 3DS and checkout form flows,
 * completes them and redirects the customer to your success or failure URL.
 *
 * Only flows started by this application (tracked in the cache) are accepted.
 */
class CallbackController extends Controller
{
    /**
     * 3D Secure callback: complete the payment with /payment/v2/3dsecure/auth.
     */
    public function threeds(Request $request): RedirectResponse
    {
        $state = $this->pullState('3ds', (string) $request->input('conversationId'));

        try {
            $payment = Payments::completeThreeds($request->all(), $state);
        } catch (IncompletePayment|InvalidSignature $e) {
            $exception = $e instanceof IyzicoApiException ? $e : IncompletePayment::threedsFailed($request->all());

            PaymentFailed::dispatch($exception, CallbackState::resolveOwner($state['owner'] ?? null), $state['metadata'] ?? []);

            return $this->failure($state, $e->getMessage());
        }

        PaymentSucceeded::dispatch($payment, $state['metadata'] ?? []);

        return $this->success($state, ['payment_id' => $payment->id()]);
    }

    /**
     * Payment checkout form callback: retrieve the result by token.
     */
    public function checkout(Request $request): RedirectResponse
    {
        $token = (string) $request->input('token');
        $state = $this->pullState('checkout', $token);
        $owner = CallbackState::resolveOwner($state['owner'] ?? null);

        try {
            $payment = Payments::retrieveCheckout($token, $owner);

            if (! $payment->isSucceeded()) {
                throw IncompletePayment::failed($payment);
            }
        } catch (IyzicoApiException|InvalidSignature $e) {
            $exception = $e instanceof IyzicoApiException ? $e : IyzicoApiException::fromResponse(['errorMessage' => $e->getMessage()]);

            PaymentFailed::dispatch($exception, $owner, $state['metadata'] ?? []);

            return $this->failure($state, $e->getMessage());
        }

        PaymentSucceeded::dispatch($payment, $state['metadata'] ?? []);

        return $this->success($state, ['payment_id' => $payment->id()]);
    }

    /**
     * Subscription checkout form callback: create the local subscription.
     */
    public function subscription(Request $request): RedirectResponse
    {
        $token = (string) $request->input('token');
        $state = $this->pullState('subscription', $token);

        try {
            $subscription = SubscriptionBuilder::completeCheckout($token, $state);
        } catch (IyzicoApiException $e) {
            return $this->failure($state, $e->getMessage());
        }

        if (! $subscription) {
            return $this->failure($state, 'The subscription owner could not be found.');
        }

        return $this->success($state, ['subscription_id' => $subscription->iyzico_id]);
    }

    /**
     * Card update form callback. iyzico only posts the token when the update succeeded.
     */
    public function cardUpdate(Request $request): RedirectResponse
    {
        $state = $this->pullState('card-update', (string) $request->input('token'));
        $owner = CallbackState::resolveOwner($state['owner'] ?? null);

        $subscription = $owner && ! empty($state['subscription'])
            ? $owner->subscriptions()->find($state['subscription'])
            : null;

        SubscriptionCardUpdated::dispatch($owner, $subscription);

        return $this->success($state);
    }

    protected function pullState(string $flow, string $key): array
    {
        $state = $key !== '' ? CallbackState::pull($flow, $key) : null;

        if (! $state) {
            throw new NotFoundHttpException('Unknown or expired iyzico callback.');
        }

        return $state;
    }

    protected function success(array $state, array $query = []): RedirectResponse
    {
        return $this->redirectTo($state['success_url'] ?? url('/'), $query + ['success' => 1]);
    }

    protected function failure(array $state, string $message): RedirectResponse
    {
        return $this->redirectTo(
            $state['failure_url'] ?? $state['success_url'] ?? url('/'),
            ['success' => 0, 'message' => $message],
        );
    }

    protected function redirectTo(string $url, array $query): RedirectResponse
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return new RedirectResponse($url.$separator.http_build_query($query), 303);
    }
}
