<?php

namespace CashierIyzico\Operations;

use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Exceptions\InvalidSignature;
use CashierIyzico\Api\IyzicoClient;
use CashierIyzico\Api\Requests\PaymentPayload;
use CashierIyzico\Api\Responses\IyzicoResponse;
use CashierIyzico\Api\Signature;
use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\IyzicoConfig;
use CashierIyzico\Mapping\ResultMapper;
use Illuminate\Support\Str;

/**
 * Off-session charges with stored cards, refunds and payment lookups.
 *
 * Idempotency: our key is the conversationId. iyzico does NOT reject a reused conversationId
 * (it would charge twice), which is why the engine never re-sends a charge whose outcome is
 * unknown; payments are looked up with /payment/detail?paymentConversationId.
 */
final class Payments
{
    public function __construct(
        private IyzicoConfig $config,
        private IyzicoClient $client,
        private Signature $signature,
        private PaymentPayload $payload,
        private ResultMapper $mapper,
    ) {
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        $body = $this->payload->make($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->recurring, $request->installments);
        $body['paymentCard'] = [
            'cardUserKey' => $request->card->customerReference,
            'cardToken' => $request->card->token,
        ];

        return $this->send('/payment/auth', $body, $request->idempotencyKey, Signature::PAYMENT);
    }

    /**
     * Send a payment request and turn every outcome into a ChargeResult.
     *
     * @param  list<string>  $signatureFields
     */
    public function send(string $path, array $body, string $key, array $signatureFields): ChargeResult
    {
        try {
            $response = $this->client->post($path, $body);
        } catch (IyzicoApiException $e) {
            return ChargeResult::unknown($key, $e->getMessage(), $e->response);
        }

        return $this->mapper->payment($key, $response, $this->signatureValid($response, $signatureFields));
    }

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
            return new RefundResult(false, $request->amount, null, null, $e->getMessage(), $e->response);
        }

        if ($response->failed()) {
            return new RefundResult(false, $request->amount, null, $response->errorCode(), $response->errorMessage(), $response->toArray());
        }

        $this->assertSigned($response, Signature::REFUND, 'refund');

        return new RefundResult(true, $request->amount, $response->paymentId(), raw: $response->toArray());
    }

    public function find(PaymentLookup $lookup): ?ChargeResult
    {
        $key = $lookup->idempotencyKey ?? '';
        $body = ['conversationId' => (string) Str::uuid()];

        if ($lookup->idempotencyKey) {
            $body['paymentConversationId'] = $lookup->idempotencyKey;
        } else {
            $body['paymentId'] = $lookup->gatewayPaymentId;
        }

        $response = $this->client->post('/payment/detail', $body);

        if ($response->failed()) {
            if ($response->errorCode() === IyzicoResponse::PAYMENT_NOT_FOUND) {
                return null;
            }

            if ($response->errorCode() !== null && $response->paymentStatus() === 'FAILURE') {
                return $this->mapper->failure($key, $response);
            }

            throw $this->mapper->invalidRequest($response);
        }

        return $response->paymentStatus() === 'SUCCESS'
            ? $this->mapper->success($key, $response)
            : $this->mapper->failure($key, $response);
    }

    /**
     * @param  list<string>  $fields
     */
    public function signatureValid(IyzicoResponse $response, array $fields): bool
    {
        return ! $this->config->verifyResponseSignatures || $response->signatureValid($this->signature, $fields);
    }

    /**
     * @param  list<string>  $fields
     */
    public function assertSigned(IyzicoResponse $response, array $fields, string $endpoint): void
    {
        if (! $this->signatureValid($response, $fields)) {
            throw InvalidSignature::response('iyzico', $endpoint);
        }
    }
}
