<?php

namespace CashierIyzico\Operations;

use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierIyzico\Api\IyzicoClient;
use CashierIyzico\Api\Responses\IyzicoResponse;
use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\Mapping\ResultMapper;
use Illuminate\Support\Str;

/**
 * Card storage: cards live under the customer's cardUserKey.
 */
final class Cards
{
    public function __construct(private IyzicoClient $client, private ResultMapper $mapper)
    {
    }

    public function save(CustomerProfile $customer, CardData $card): CardToken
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

        return $this->mapper->cardToken($response->toArray() + ['expireMonth' => $card->expiryMonth, 'expireYear' => $card->expiryYear]);
    }

    /**
     * @return list<CardToken>
     */
    public function list(CustomerProfile $customer): array
    {
        if (! $customer->gatewayReference) {
            return [];
        }

        $response = $this->request('/cardstorage/cards', [
            'conversationId' => (string) Str::uuid(),
            'cardUserKey' => $customer->gatewayReference,
        ]);

        return array_map(
            fn (array $card) => $this->mapper->cardToken($card + ['cardUserKey' => $customer->gatewayReference]),
            $response->get('cardDetails', []),
        );
    }

    public function delete(CardToken $card): void
    {
        $this->request('/cardstorage/card', [
            'conversationId' => (string) Str::uuid(),
            'cardUserKey' => $card->customerReference,
            'cardToken' => $card->token,
        ], 'DELETE');
    }

    /**
     * Remove a card stored for a 3DS payment that did not go through. iyzico issues a new token
     * every time a card is stored, so this never touches a card saved earlier.
     */
    public function forget(?CardToken $card): void
    {
        if ($card) {
            rescue(fn () => $this->delete($card), report: false); // best effort: an orphaned token is harmless
        }
    }

    /**
     * The customer's stored card a payment was made with, matched on BIN and last four digits.
     */
    public function findUsedIn(CustomerProfile $customer, IyzicoResponse $payment): ?CardToken
    {
        $bin = substr((string) $payment->get('binNumber', ''), 0, 6);
        $lastFour = (string) $payment->get('lastFourDigits', '');

        if ($bin === '' || $lastFour === '' || ! $customer->gatewayReference) {
            return null;
        }

        $cards = rescue(fn () => $this->list($customer), [], false);

        foreach ($cards as $card) {
            if ($card->lastFour === $lastFour && str_starts_with((string) $card->bin, $bin)) {
                return $card;
            }
        }

        return null;
    }

    /**
     * A non-payment request; failures become InvalidGatewayRequest.
     */
    public function request(string $path, array $body, string $method = 'POST'): IyzicoResponse
    {
        try {
            $response = $method === 'DELETE' ? $this->client->delete($path, $body) : $this->client->post($path, $body);
        } catch (IyzicoApiException $e) {
            throw InvalidGatewayRequest::fromResponse('iyzico', null, $e->getMessage(), $e->response);
        }

        return $response->successful() ? $response : throw $this->mapper->invalidRequest($response);
    }
}
