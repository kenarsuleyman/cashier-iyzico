<?php

namespace CashierIyzico\Http\Middleware;

use CashierIyzico\Cashier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Verifies the X-IYZ-SIGNATURE-V3 header of iyzico webhooks.
 */
class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next)
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload) || ! Cashier::signature()->verifyWebhook(
            $payload,
            $request->header('X-IYZ-SIGNATURE-V3'),
            config('cashier.merchant_id') !== null ? (string) config('cashier.merchant_id') : null,
        )) {
            throw new AccessDeniedHttpException('Invalid iyzico webhook signature.');
        }

        return $next($request);
    }
}
