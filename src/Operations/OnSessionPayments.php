<?php

namespace CashierIyzico\Operations;

use Carbon\CarbonImmutable;
use CashierCore\Enums\ChargeStatus;
use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierIyzico\Api\IyzicoClient;
use CashierIyzico\Api\Requests\PaymentPayload;
use CashierIyzico\Api\Signature;
use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\IyzicoConfig;
use CashierIyzico\Mapping\ResultMapper;
use Illuminate\Http\Request;
use Throwable;

/**
 * Payments the customer completes in the browser: 3D Secure (v2) and the hosted checkout form.
 */
final class OnSessionPayments
{
    public const FLOW_3DS = '3ds';

    public const FLOW_CHECKOUT_FORM = 'checkout_form';

    public function __construct(
        private IyzicoConfig $config,
        private IyzicoClient $client,
        private Signature $signature,
        private PaymentPayload $payload,
        private Cards $cards,
        private Payments $payments,
        private ResultMapper $mapper,
    ) {
    }

    public function begin(OnSessionChargeRequest $request): PendingAction
    {
        $body = $this->payload->make($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->recurring, $request->installments);
        $body['callbackUrl'] = $request->returnUrl;

        return $request->source === null ? $this->checkoutForm($request, $body) : $this->threeDs($request, $body);
    }

    public function complete(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        // Payments started before the gateway state existed carried "cf:<token>" references.
        $flow = $context->state('flow') ?? (str_starts_with((string) $context->gatewayReference, 'cf:') ? self::FLOW_CHECKOUT_FORM : self::FLOW_3DS);

        return $flow === self::FLOW_CHECKOUT_FORM
            ? $this->completeCheckoutForm($callback, $context, (string) ($context->state('token') ?? substr((string) $context->gatewayReference, 3)))
            : $this->completeThreeDs($callback, $context);
    }

    /**
     * No card: iyzico's hosted checkout form. It shows the customer's stored cards (cardUserKey)
     * and stores a new card when the customer ticks "save card".
     */
    private function checkoutForm(OnSessionChargeRequest $request, array $body): PendingAction
    {
        if ($request->customer->gatewayReference) {
            $body['cardUserKey'] = $request->customer->gatewayReference;
        }

        $response = $this->cards->request('/payment/iyzipos/checkoutform/initialize/auth/ecom', $body);
        $this->payments->assertSigned($response, Signature::CHECKOUT_FORM_INITIALIZE, 'checkout form initialize');

        $token = (string) $response->get('token');
        $expires = $response->get('tokenExpireTime') ? CarbonImmutable::now()->addSeconds((int) $response->get('tokenExpireTime')) : null;
        $state = ['flow' => self::FLOW_CHECKOUT_FORM, 'token' => $token];

        return $response->get('paymentPageUrl')
            ? PendingAction::redirect($response->get('paymentPageUrl'), $token, $expires, $response->toArray(), $state)
            : PendingAction::embed('<div id="iyzipay-checkout-form" class="responsive"></div>'.$response->get('checkoutFormContent'), $token, $expires, $response->toArray(), $state);
    }

    /**
     * A card (raw or stored): 3D Secure with the bank's page.
     */
    private function threeDs(OnSessionChargeRequest $request, array $body): PendingAction
    {
        $card = $request->source;
        $state = ['flow' => self::FLOW_3DS];

        // registerCard=1 on 3DS neither returns the token from /payment/v2/3dsecure/auth nor attaches
        // the card to the customer's cardUserKey (sandbox, 2026-10-11). Store the card first, then
        // run 3DS with the token; the token is kept in the payment state for completion.
        if ($card instanceof CardData && $request->saveCard) {
            $card = $this->cards->save($request->customer, $card);
            $state['savedCard'] = $card->toArray();
        }

        $body['paymentCard'] = $card instanceof CardToken
            ? ['cardUserKey' => $card->customerReference, 'cardToken' => $card->token]
            : [
                'cardHolderName' => $card->holderName,
                'cardNumber' => $card->digits(),
                'expireMonth' => $card->expiryMonth,
                'expireYear' => $card->expiryYear,
                'cvc' => $card->cvc,
            ];

        try {
            $response = $this->cards->request('/payment/3dsecure/initialize', $body);
            $this->payments->assertSigned($response, Signature::THREEDS_INITIALIZE, '3DS initialize');
        } catch (Throwable $e) {
            $this->cards->forget(isset($state['savedCard']) ? $card : null);

            throw $e;
        }

        return PendingAction::html((string) base64_decode((string) $response->get('threeDSHtmlContent', ''), true), $request->idempotencyKey, $response->toArray(), $state);
    }

    private function completeCheckoutForm(Request $callback, PendingPaymentContext $context, string $token): ChargeResult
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
            return ChargeResult::unknown($context->idempotencyKey, $e->getMessage(), $e->response);
        }

        if ($response->failed()) {
            return $this->mapper->failedResponse($context->idempotencyKey, $response);
        }

        if (! $this->payments->signatureValid($response, Signature::CHECKOUT_FORM_RESULT)) {
            throw InvalidSignature::response('iyzico', 'checkout form result');
        }

        if ($response->paymentStatus() !== 'SUCCESS') {
            return $this->mapper->failure($context->idempotencyKey, $response);
        }

        $result = $this->mapper->success($context->idempotencyKey, $response);

        // Paid with a card the customer had already stored: the form returns no token, so link
        // the stored card the payment was made with.
        if ($context->saveCard && $result->savedCard === null) {
            return $this->mapper->withSavedCard($result, $this->cards->findUsedIn($context->customer, $response));
        }

        return $result;
    }

    private function completeThreeDs(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        $data = $callback->only(['status', 'paymentId', 'conversationData', 'conversationId', 'mdStatus', 'signature']);
        $saved = $context->state('savedCard') ? CardToken::fromArray($context->state('savedCard')) : null;

        if (isset($data['signature']) && $this->config->verifyResponseSignatures
            && ! $this->signature->verifyResponse($data, Signature::THREEDS_CALLBACK)) {
            throw InvalidSignature::callback('iyzico');
        }

        if (($data['conversationId'] ?? null) !== $context->idempotencyKey) {
            throw InvalidSignature::callback('iyzico');
        }

        if (($data['status'] ?? null) !== 'success' || (string) ($data['mdStatus'] ?? '') !== '1') {
            $this->cards->forget($saved);

            return ChargeResult::failed($context->idempotencyKey, 'mdStatus_'.($data['mdStatus'] ?? 'unknown'), '3D Secure verification failed.',
                DeclineType::Authentication, $data['paymentId'] ?? null, $data);
        }

        // 3DS v2 completion: paidPrice, basketId and currency must match the initialization.
        $result = $this->payments->send('/payment/v2/3dsecure/auth', [
            'conversationId' => $context->idempotencyKey,
            'paymentId' => (string) $data['paymentId'],
            'paidPrice' => $context->amount->toDecimalString(),
            'basketId' => PaymentPayload::basketId($context->idempotencyKey),
            'currency' => $context->amount->currency,
        ], $context->idempotencyKey, Signature::PAYMENT);

        return match ($result->status) {
            ChargeStatus::Succeeded => $this->mapper->withSavedCard($result, $saved ? $this->withPaymentDetails($saved, $result->raw) : null),
            ChargeStatus::Failed => tap($result, fn () => $this->cards->forget($saved)),
            default => $result,
        };
    }

    /**
     * The stored card, completed with what the payment response tells about it (brand, type…).
     */
    private function withPaymentDetails(CardToken $card, array $payment): CardToken
    {
        return $this->mapper->cardToken([
            'cardUserKey' => $card->customerReference,
            'cardToken' => $card->token,
            'expireMonth' => $card->expiryMonth,
            'expireYear' => $card->expiryYear,
            'cardAssociation' => $payment['cardAssociation'] ?? $card->brand,
            'cardType' => $payment['cardType'] ?? null,
            'lastFourDigits' => $payment['lastFourDigits'] ?? $card->lastFour,
            'binNumber' => $payment['binNumber'] ?? $card->bin,
            'cardBankName' => $card->bankName,
            'cardAlias' => $card->alias,
        ] + array_intersect_key($payment, array_flip(['cardFamily'])));
    }
}
