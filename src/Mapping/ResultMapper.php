<?php

namespace CashierIyzico\Mapping;

use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\Money;
use CashierIyzico\Api\Responses\IyzicoResponse;
use CashierIyzico\IyzicoConfig;

/**
 * iyzico responses => cashier-core ChargeResults and CardTokens.
 */
final class ResultMapper
{
    /** Bank decline codes after which retrying with the same card is pointless. */
    public const HARD_DECLINES = ['10012', '10034', '10041', '10043', '10054', '10057', '10093'];

    /** Bank codes that mean the payment needs 3D Secure. */
    public const AUTHENTICATION_REQUIRED = ['10217'];

    public function __construct(private IyzicoConfig $config)
    {
    }

    /**
     * A payment response (/payment/auth, /payment/v2/3dsecure/auth…).
     *
     * @param  bool  $signatureValid  false: a success we cannot verify is reconciled, never trusted
     *
     * @throws InvalidGatewayRequest when iyzico rejected the request itself (not a decline)
     */
    public function payment(string $key, IyzicoResponse $response, bool $signatureValid = true): ChargeResult
    {
        if ($response->failed()) {
            return $this->failedResponse($key, $response);
        }

        // We cannot trust a success we cannot verify: reconcile it through /payment/detail.
        return $signatureValid
            ? $this->success($key, $response)
            : ChargeResult::unknown($key, 'Response signature mismatch.', $response->toArray());
    }

    /**
     * A "status": "failure" response: unknown (5xx, no code), rejected request, or decline.
     */
    public function failedResponse(string $key, IyzicoResponse $response): ChargeResult
    {
        // Transport errors and 5xx: we do not know whether iyzico charged the card.
        if ($response->outcomeUnknown()) {
            return ChargeResult::unknown($key, $response->errorMessage() ?? 'Unknown outcome.', $response->toArray());
        }

        // Card / bank declines are 5-digit codes; anything else is a rejected request.
        if (! $response->isDecline()) {
            throw $this->invalidRequest($response);
        }

        return $this->failure($key, $response);
    }

    public function success(string $key, IyzicoResponse $response): ChargeResult
    {
        $data = $response->toArray();
        $saved = ! empty($data['cardToken']) && ! empty($data['cardUserKey']) ? $this->cardToken($data) : null;

        return ChargeResult::succeeded(
            $key,
            $response->paymentId(),
            Money::fromDecimal($data['paidPrice'] ?? $data['price'] ?? 0, $data['currency'] ?? 'TRY'),
            $saved,
            $data,
        );
    }

    public function failure(string $key, IyzicoResponse $response): ChargeResult
    {
        $code = $response->errorCode();

        if (in_array($code, self::AUTHENTICATION_REQUIRED, true)) {
            return ChargeResult::requiresAction($key, $code, $response->errorMessage(), $response->toArray());
        }

        return ChargeResult::failed(
            $key,
            $code,
            $response->errorMessage() ?? 'The payment was declined.',
            in_array($code, self::HARD_DECLINES, true) ? DeclineType::Hard : DeclineType::Soft,
            $response->paymentId(),
            $response->toArray(),
        );
    }

    /**
     * A card from card storage or a payment response (cardUserKey + cardToken + card details).
     */
    public function cardToken(array $card): CardToken
    {
        return new CardToken(
            gateway: $this->config->gateway,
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
            expiryMonth: isset($card['expireMonth']) && $card['expireMonth'] !== '' ? (int) $card['expireMonth'] : null,
            expiryYear: isset($card['expireYear']) && $card['expireYear'] !== '' ? (int) $card['expireYear'] : null,
            bin: isset($card['binNumber']) ? substr((string) $card['binNumber'], 0, 8) : null,
            bankName: $card['cardBankName'] ?? null,
            alias: $card['cardAlias'] ?? null,
            raw: array_intersect_key($card, array_flip(['cardFamily', 'cardBankCode'])),
        );
    }

    public function withSavedCard(ChargeResult $result, ?CardToken $card): ChargeResult
    {
        if ($card === null || ! $result->successful()) {
            return $result;
        }

        return new ChargeResult($result->status, $result->idempotencyKey, $result->gatewayPaymentId, $result->charged, $card,
            $result->failureCode, $result->failureMessage, $result->declineType, $result->raw);
    }

    public function invalidRequest(IyzicoResponse $response): InvalidGatewayRequest
    {
        return InvalidGatewayRequest::fromResponse('iyzico', $response->errorCode(), $response->errorMessage(), $response->toArray());
    }
}
