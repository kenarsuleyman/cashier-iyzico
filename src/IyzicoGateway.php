<?php

namespace CashierIyzico;

use CashierCore\Contracts\ChecksHealth;
use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\SupportsInstallments;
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
use CashierIyzico\Api\IyzicoClient;
use CashierIyzico\Api\Requests\PaymentPayload;
use CashierIyzico\Api\Signature;
use CashierIyzico\Mapping\ResultMapper;
use CashierIyzico\Operations\Cards;
use CashierIyzico\Operations\Health;
use CashierIyzico\Operations\OnSessionPayments;
use CashierIyzico\Operations\Payments;
use CashierIyzico\Operations\Webhooks;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * iyzico driver for cashier-core.
 *
 * This class only implements the contract; the work is done by the operations:
 * Cards (card storage), Payments (stored-card charges, refunds, lookups),
 * OnSessionPayments (3D Secure and the checkout form) and Webhooks.
 *
 * Idempotency: our idempotency key is sent as conversationId and payments are looked up
 * with /payment/detail?paymentConversationId. iyzico does NOT reject a reused
 * conversationId (it would charge twice), which is why the engine never re-sends a
 * charge whose outcome is unknown.
 */
class IyzicoGateway implements ChecksHealth, Gateway, SupportsInstallments
{
    public function __construct(
        protected IyzicoConfig $config,
        protected IyzicoClient $client,
        protected Cards $cards,
        protected Payments $payments,
        protected OnSessionPayments $onSession,
        protected Webhooks $webhooks,
        protected Health $health,
    ) {
    }

    public static function make(IyzicoConfig $config, ?HttpFactory $http = null): static
    {
        $client = new IyzicoClient($http ?? app(HttpFactory::class), $config);
        $signature = new Signature($config->secretKey);
        $mapper = new ResultMapper($config);
        $payload = new PaymentPayload($config);
        $cards = new Cards($client, $mapper);
        $payments = new Payments($config, $client, $signature, $payload, $mapper);

        return new static(
            $config,
            $client,
            $cards,
            $payments,
            new OnSessionPayments($config, $client, $signature, $payload, $cards, $payments, $mapper),
            new Webhooks($config, $signature),
            new Health($config, $client),
        );
    }

    public function name(): string
    {
        return $this->config->gateway;
    }

    public function config(): IyzicoConfig
    {
        return $this->config;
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
            // docs: ek-servisler/iptal-ve-iade
            refundWindowDays: 365,
        );
    }

    // ----------------------------------------------------------------- cards

    public function saveCard(CustomerProfile $customer, CardData $card): CardToken
    {
        return $this->cards->save($customer, $card);
    }

    public function listCards(CustomerProfile $customer): array
    {
        return $this->cards->list($customer);
    }

    public function deleteCard(CardToken $card): void
    {
        $this->cards->delete($card);
    }

    // -------------------------------------------------------------- payments

    public function charge(ChargeRequest $request): ChargeResult
    {
        return $this->payments->charge($request);
    }

    public function beginOnSession(OnSessionChargeRequest $request): PendingAction
    {
        return $this->onSession->begin($request);
    }

    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        return $this->onSession->complete($callback, $context);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return $this->payments->refund($request);
    }

    public function findPayment(PaymentLookup $lookup): ?ChargeResult
    {
        return $this->payments->find($lookup);
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        return $this->webhooks->parse($request);
    }

    public function healthCheck(): array
    {
        return $this->health->check();
    }

    // ----------------------------------------------------------------- extras

    public function installmentOptions(Money $amount, ?string $bin = null): array
    {
        return $this->cards->request('/payment/iyzipos/installment', array_filter([
            'conversationId' => (string) Str::uuid(),
            'price' => $amount->toDecimalString(),
            'binNumber' => $bin,
        ]))->get('installmentDetails', []);
    }

    public function binCheck(string $bin): array
    {
        return $this->cards->request('/payment/bin/check', ['conversationId' => (string) Str::uuid(), 'binNumber' => $bin])->toArray();
    }

    public function client(): IyzicoClient
    {
        return $this->client;
    }
}
