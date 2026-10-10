<?php

namespace CashierIyzico;

use Carbon\CarbonImmutable;
use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\SupportsInstallments;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\WebhookType;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\Capabilities;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\Iyzico\IyzicoClient;
use CashierIyzico\Iyzico\PaymentPayload;
use CashierIyzico\Iyzico\Signature;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * iyzico driver for cashier-core.
 *
 * Idempotency: our idempotency key is sent as conversationId and payments are looked up
 * with /payment/detail?paymentConversationId. iyzico does NOT reject a reused
 * conversationId (it would charge twice), which is why the engine never re-sends a
 * charge whose outcome is unknown.
 */
class IyzicoGateway implements Gateway, SupportsInstallments
{
    /** Bank decline codes after which retrying with the same card is pointless. */
    protected const HARD_DECLINES = ['10012', '10034', '10041', '10043', '10054', '10057', '10093'];

    /** Bank codes that mean the payment needs 3D Secure. */
    protected const AUTHENTICATION_REQUIRED = ['10217'];

    /** /payment/detail: "no payment record found for the merchant". */
    protected const PAYMENT_NOT_FOUND = '5087';

    public function __construct(protected IyzicoClient $client, protected Signature $signature)
    {
    }

    public function name(): string
    {
        return 'iyzico';
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            saveCardWithoutCharge: true,
            hostedCheckout: true,
            // The checkout form returns cardUserKey/cardToken only when the customer ticks "save card".
            hostedCheckoutReturnsToken: true,
            partialRefunds: true,
            idempotentCharges: false,
            lookupByIdempotencyKey: true,
            signedWebhooks: true,
            currencies: ['TRY', 'USD', 'EUR', 'GBP', 'NOK', 'CHF'],
            minimumCharge: 100,
        );
    }

    // ----------------------------------------------------------------- cards

    public function saveCard(CustomerProfile $customer, CardData $card): CardToken
    {
        $body = [
            'conversationId' => (string) Str::uuid(),
            'card' => array_filter([
                'cardAlias' => $card->alias,
                'cardHolderName' => $card->holderName,
                'cardNumber' => $card->digits(),
                'expireMonth' => $card->expiryMonth,
                'expireYear' => $card->expiryYear,
            ]),
        ];

        if ($customer->gatewayReference) {
            $body['cardUserKey'] = $customer->gatewayReference;
        } else {
            $body['email'] = $customer->email;
            $body['externalId'] = Str::limit($customer->billableKey, 50, '');
        }

        $response = $this->request('/cardstorage/card', $body);

        return $this->cardToken($response + ['expireMonth' => $card->expiryMonth, 'expireYear' => $card->expiryYear]);
    }

    public function listCards(CustomerProfile $customer): array
    {
        if (! $customer->gatewayReference) {
            return [];
        }

        $response = $this->request('/cardstorage/cards', [
            'conversationId' => (string) Str::uuid(),
            'cardUserKey' => $customer->gatewayReference,
        ]);

        return array_map(
            fn (array $card) => $this->cardToken($card + ['cardUserKey' => $customer->gatewayReference]),
            $response['cardDetails'] ?? [],
        );
    }

    public function deleteCard(CardToken $card): void
    {
        $this->request('/cardstorage/card', [
            'conversationId' => (string) Str::uuid(),
            'cardUserKey' => $card->customerReference,
            'cardToken' => $card->token,
        ], 'DELETE');
    }

    // --------------------------------------------------------------- charges

    public function charge(ChargeRequest $request): ChargeResult
    {
        $body = PaymentPayload::make($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->recurring, $request->installments);
        $body['paymentCard'] = [
            'cardUserKey' => $request->card->customerReference,
            'cardToken' => $request->card->token,
        ];

        return $this->sendPayment('/payment/auth', $body, $request->idempotencyKey, Signature::PAYMENT);
    }

    public function beginOnSession(OnSessionChargeRequest $request): PendingAction
    {
        $body = PaymentPayload::make($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->recurring, $request->installments);
        $body['callbackUrl'] = $request->returnUrl;

        // No card: iyzico's hosted checkout form.
        if ($request->source === null) {
            if ($request->customer->gatewayReference) {
                $body['cardUserKey'] = $request->customer->gatewayReference;
            }

            $response = $this->request('/payment/iyzipos/checkoutform/initialize/auth/ecom', $body);
            $this->assertSigned($response, Signature::CHECKOUT_FORM_INITIALIZE, 'checkout form initialize');

            $expires = isset($response['tokenExpireTime']) ? CarbonImmutable::now()->addSeconds((int) $response['tokenExpireTime']) : null;

            return isset($response['paymentPageUrl'])
                ? PendingAction::redirect($response['paymentPageUrl'], 'cf:'.$response['token'], $expires, $response)
                : PendingAction::embed('<div id="iyzipay-checkout-form" class="responsive"></div>'.$response['checkoutFormContent'], 'cf:'.$response['token'], $expires, $response);
        }

        // A card (raw or stored): 3D Secure with the bank's page.
        $body['paymentCard'] = $request->source instanceof CardData
            ? [
                'cardHolderName' => $request->source->holderName,
                'cardNumber' => $request->source->digits(),
                'expireMonth' => $request->source->expiryMonth,
                'expireYear' => $request->source->expiryYear,
                'cvc' => $request->source->cvc,
                'registerCard' => $request->saveCard ? 1 : 0,
            ]
            : ['cardUserKey' => $request->source->customerReference, 'cardToken' => $request->source->token];

        $response = $this->request('/payment/3dsecure/initialize', $body);
        $this->assertSigned($response, Signature::THREEDS_INITIALIZE, '3DS initialize');

        return PendingAction::html((string) base64_decode($response['threeDSHtmlContent'] ?? '', true), '3ds:'.$request->idempotencyKey, $response);
    }

    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        $reference = (string) $context->gatewayReference;

        if (str_starts_with($reference, 'cf:')) {
            return $this->completeCheckoutForm($callback, $context, substr($reference, 3));
        }

        return $this->completeThreeds($callback, $context);
    }

    protected function completeCheckoutForm(Request $callback, PendingPaymentContext $context, string $token): ChargeResult
    {
        if ($callback->input('token') && ! hash_equals($token, (string) $callback->input('token'))) {
            throw InvalidSignature::callback('iyzico');
        }

        try {
            $response = $this->client->post('/payment/iyzipos/checkoutform/auth/ecom/detail', [
                'conversationId' => $context->idempotencyKey,
                'token' => $token,
            ]);
        } catch (IyzicoApiException $e) {
            return $this->resultFromException($e, $context->idempotencyKey);
        }

        if (! $this->signatureValid($response, Signature::CHECKOUT_FORM_RESULT)) {
            throw InvalidSignature::response('iyzico', 'checkout form result');
        }

        if (($response['paymentStatus'] ?? null) !== 'SUCCESS') {
            return $this->failure($context->idempotencyKey, $response);
        }

        return $this->success($context->idempotencyKey, $response);
    }

    protected function completeThreeds(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        $data = $callback->only(['status', 'paymentId', 'conversationData', 'conversationId', 'mdStatus', 'signature']);

        if (isset($data['signature']) && config('cashier-iyzico.verify_response_signatures')
            && ! $this->signature->verifyResponse($data, Signature::THREEDS_CALLBACK)) {
            throw InvalidSignature::callback('iyzico');
        }

        if (($data['conversationId'] ?? null) !== $context->idempotencyKey) {
            throw InvalidSignature::callback('iyzico');
        }

        if (($data['status'] ?? null) !== 'success' || (string) ($data['mdStatus'] ?? '') !== '1') {
            return ChargeResult::failed($context->idempotencyKey, 'mdStatus_'.($data['mdStatus'] ?? 'unknown'), '3D Secure verification failed.', DeclineType::Authentication, $data['paymentId'] ?? null, $data);
        }

        // 3DS v2 completion: paidPrice, basketId and currency must match the initialization.
        return $this->sendPayment('/payment/v2/3dsecure/auth', [
            'conversationId' => $context->idempotencyKey,
            'paymentId' => (string) $data['paymentId'],
            'paidPrice' => $context->amount->toDecimalString(),
            'basketId' => PaymentPayload::basketId($context->idempotencyKey),
            'currency' => $context->amount->currency,
        ], $context->idempotencyKey, Signature::PAYMENT);
    }

    // ---------------------------------------------------------------- refunds

    public function refund(RefundRequest $request): RefundResult
    {
        try {
            $response = $this->client->post('/v2/payment/refund', [
                'conversationId' => $request->idempotencyKey,
                'paymentId' => $request->gatewayPaymentId,
                'price' => $request->amount->toDecimalString(),
                'currency' => $request->amount->currency,
            ]);
        } catch (IyzicoApiException $e) {
            return new RefundResult(false, $request->amount, null, $e->errorCode, $e->getMessage(), $e->response);
        }

        $this->assertSigned($response, Signature::REFUND, 'refund');

        return new RefundResult(true, $request->amount, isset($response['paymentId']) ? (string) $response['paymentId'] : null, raw: $response);
    }

    // ----------------------------------------------------------------- lookup

    public function findPayment(PaymentLookup $lookup): ?ChargeResult
    {
        $key = $lookup->idempotencyKey ?? '';
        $body = ['conversationId' => (string) Str::uuid()];

        if ($lookup->idempotencyKey) {
            $body['paymentConversationId'] = $lookup->idempotencyKey;
        } else {
            $body['paymentId'] = $lookup->gatewayPaymentId;
        }

        try {
            $response = $this->client->post('/payment/detail', $body);
        } catch (IyzicoApiException $e) {
            if ($e->errorCode === self::PAYMENT_NOT_FOUND) {
                return null;
            }

            if ($e->errorCode !== null && ($e->response['paymentStatus'] ?? null) === 'FAILURE') {
                return $this->failure($key, $e->response);
            }

            throw $e;
        }

        return ($response['paymentStatus'] ?? null) === 'SUCCESS'
            ? $this->success($key, $response)
            : $this->failure($key, $response);
    }

    // ---------------------------------------------------------------- webhooks

    public function parseWebhook(Request $request): WebhookEvent
    {
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            throw InvalidSignature::webhook('iyzico');
        }

        if (config('cashier-iyzico.webhook.verify', true) && ! $this->signature->verifyWebhook(
            $payload,
            $request->header('X-IYZ-SIGNATURE-V3'),
            config('cashier-iyzico.merchant_id') !== null ? (string) config('cashier-iyzico.merchant_id') : null,
        )) {
            throw InvalidSignature::webhook('iyzico');
        }

        $event = (string) ($payload['iyziEventType'] ?? '');
        $status = (string) ($payload['status'] ?? '');

        $type = match (true) {
            Signature::isSubscriptionWebhook($payload) => WebhookType::Other,
            $status === 'SUCCESS' && ! str_contains($event, 'CALLBACK') && ! str_starts_with($event, 'INIT') => WebhookType::PaymentSucceeded,
            $status === 'FAILURE' => WebhookType::PaymentFailed,
            default => WebhookType::Other,
        };

        $paymentId = $payload['iyziPaymentId'] ?? $payload['paymentId'] ?? null;

        return new WebhookEvent($type, $paymentId !== null ? (string) $paymentId : null, $payload['paymentConversationId'] ?? null, null, $payload);
    }

    // ----------------------------------------------------------------- extras

    public function installmentOptions(Money $amount, ?string $bin = null): array
    {
        return $this->request('/payment/iyzipos/installment', array_filter([
            'conversationId' => (string) Str::uuid(),
            'price' => $amount->toDecimalString(),
            'binNumber' => $bin,
        ]))['installmentDetails'] ?? [];
    }

    public function binCheck(string $bin): array
    {
        return $this->request('/payment/bin/check', ['conversationId' => (string) Str::uuid(), 'binNumber' => $bin]);
    }

    public function client(): IyzicoClient
    {
        return $this->client;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Send a payment request and turn every outcome into a ChargeResult.
     */
    protected function sendPayment(string $path, array $body, string $key, array $signatureFields): ChargeResult
    {
        try {
            $response = $this->client->post($path, $body);
        } catch (IyzicoApiException $e) {
            return $this->resultFromException($e, $key);
        }

        if (! $this->signatureValid($response, $signatureFields)) {
            // We cannot trust a success we cannot verify: reconcile it through /payment/detail.
            return ChargeResult::unknown($key, 'Response signature mismatch.', $response);
        }

        return $this->success($key, $response);
    }

    protected function resultFromException(IyzicoApiException $e, string $key): ChargeResult
    {
        // Transport errors and 5xx: we do not know whether iyzico charged the card.
        if ($e->errorCode === null || $e->httpStatus >= 500) {
            return ChargeResult::unknown($key, $e->getMessage(), $e->response);
        }

        // Card / bank declines are 5-digit codes; anything else is a rejected request.
        if (strlen($e->errorCode) < 5) {
            throw InvalidGatewayRequest::fromResponse('iyzico', $e->errorCode, $e->getMessage(), $e->response);
        }

        return $this->failure($key, $e->response);
    }

    protected function success(string $key, array $response): ChargeResult
    {
        $saved = ! empty($response['cardToken']) && ! empty($response['cardUserKey']) ? $this->cardToken($response) : null;

        return ChargeResult::succeeded(
            $key,
            isset($response['paymentId']) ? (string) $response['paymentId'] : null,
            Money::fromDecimal($response['paidPrice'] ?? $response['price'] ?? 0, $response['currency'] ?? 'TRY'),
            $saved,
            $response,
        );
    }

    protected function failure(string $key, array $response): ChargeResult
    {
        $code = isset($response['errorCode']) ? (string) $response['errorCode'] : null;

        if (in_array($code, self::AUTHENTICATION_REQUIRED, true)) {
            return ChargeResult::requiresAction($key, $code, $response['errorMessage'] ?? null, $response);
        }

        return ChargeResult::failed(
            $key,
            $code,
            $response['errorMessage'] ?? 'The payment was declined.',
            in_array($code, self::HARD_DECLINES, true) ? DeclineType::Hard : DeclineType::Soft,
            isset($response['paymentId']) ? (string) $response['paymentId'] : null,
            $response,
        );
    }

    protected function cardToken(array $card): CardToken
    {
        return new CardToken(
            gateway: 'iyzico',
            customerReference: (string) $card['cardUserKey'],
            token: (string) $card['cardToken'],
            brand: $card['cardAssociation'] ?? null,
            type: match ($card['cardType'] ?? null) {
                'CREDIT_CARD' => 'credit',
                'DEBIT_CARD' => 'debit',
                'PREPAID_CARD' => 'prepaid',
                default => null,
            },
            lastFour: $card['lastFourDigits'] ?? null,
            expiryMonth: isset($card['expireMonth']) ? (int) $card['expireMonth'] : null,
            expiryYear: isset($card['expireYear']) ? (int) $card['expireYear'] : null,
            bin: isset($card['binNumber']) ? substr((string) $card['binNumber'], 0, 8) : null,
            bankName: $card['cardBankName'] ?? null,
            alias: $card['cardAlias'] ?? null,
            raw: array_intersect_key($card, array_flip(['cardFamily', 'cardBankCode'])),
        );
    }

    /**
     * A non-payment request; iyzico errors become InvalidGatewayRequest.
     */
    protected function request(string $path, array $body, string $method = 'POST'): array
    {
        try {
            return $method === 'DELETE' ? $this->client->delete($path, $body) : $this->client->post($path, $body);
        } catch (IyzicoApiException $e) {
            throw InvalidGatewayRequest::fromResponse('iyzico', $e->errorCode, $e->getMessage(), $e->response);
        }
    }

    protected function signatureValid(array $response, array $fields): bool
    {
        if (! config('cashier-iyzico.verify_response_signatures', true) || ! isset($response['signature'])) {
            return true;
        }

        return $this->signature->verifyResponse($response, $fields);
    }

    protected function assertSigned(array $response, array $fields, string $endpoint): void
    {
        if (! $this->signatureValid($response, $fields)) {
            throw InvalidSignature::response('iyzico', $endpoint);
        }
    }
}
