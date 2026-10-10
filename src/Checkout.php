<?php

namespace CashierIyzico;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\View;

/**
 * An initialized iyzico checkout form (payment, subscription or card update).
 *
 * Returning it from a controller renders a page embedding the form. For
 * payment checkouts you may also redirect() to iyzico's hosted payment page.
 */
class Checkout implements Responsable
{
    public function __construct(protected array $response, protected string $layout = 'responsive')
    {
    }

    public function token(): string
    {
        return $this->response['token'];
    }

    /**
     * The checkout form <script> snippet to print on your page.
     */
    public function content(): string
    {
        return (string) ($this->response['checkoutFormContent'] ?? '');
    }

    /**
     * The URL of iyzico's hosted payment page (payment checkouts only).
     */
    public function url(): ?string
    {
        return $this->response['paymentPageUrl'] ?? null;
    }

    /**
     * Seconds until the checkout form token expires.
     */
    public function expiresIn(): ?int
    {
        return isset($this->response['tokenExpireTime']) ? (int) $this->response['tokenExpireTime'] : null;
    }

    /**
     * Render the form as a popup instead of embedding it responsively.
     */
    public function popup(): static
    {
        $this->layout = 'popup';

        return $this;
    }

    /**
     * Redirect to iyzico's hosted payment page, when available.
     */
    public function redirect(): RedirectResponse
    {
        return new RedirectResponse($this->url() ?? throw new \LogicException('This checkout has no hosted payment page URL; render it instead.'), 303);
    }

    public function asIyzicoResponse(): array
    {
        return $this->response;
    }

    public function toResponse($request)
    {
        return response(View::make('cashier::checkout', [
            'checkout' => $this,
            'layout' => $this->layout,
        ]));
    }
}
