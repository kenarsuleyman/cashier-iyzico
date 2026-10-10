<?php

namespace CashierIyzico;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Response;

/**
 * The bank's 3D Secure page returned by /payment/3dsecure/initialize.
 *
 * Return it from a controller to send the customer to their bank. After
 * verification iyzico POSTs to Cashier's 3DS callback route, which completes
 * the payment and redirects to your success / failure URL.
 */
class ThreeDsChallenge implements Responsable
{
    public function __construct(protected array $response)
    {
    }

    public function paymentId(): ?string
    {
        return isset($this->response['paymentId']) ? (string) $this->response['paymentId'] : null;
    }

    public function conversationId(): ?string
    {
        return $this->response['conversationId'] ?? null;
    }

    /**
     * The decoded HTML of the bank's 3DS page.
     */
    public function html(): string
    {
        return (string) base64_decode($this->response['threeDSHtmlContent'] ?? '', true);
    }

    public function asIyzicoResponse(): array
    {
        return $this->response;
    }

    public function toResponse($request): Response
    {
        return new Response($this->html(), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
