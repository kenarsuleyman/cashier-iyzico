<?php

namespace CashierIyzico\Tests\Feature;

use CashierIyzico\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class PaymentMethodsTest extends TestCase
{
    protected const CARD = [
        'cardAlias' => 'Work card',
        'cardHolderName' => 'Ahmet Yilmaz',
        'cardNumber' => '5528790000000008',
        'expireMonth' => '12',
        'expireYear' => '2030',
    ];

    public function test_cards_can_be_stored_and_become_default(): void
    {
        Http::fake(['*/cardstorage/card' => Http::response([
            'status' => 'success',
            'cardUserKey' => 'user-key',
            'cardToken' => 'card-token',
            'cardAlias' => 'Work card',
            'binNumber' => '55287900',
            'lastFourDigits' => '0008',
            'cardType' => 'CREDIT_CARD',
            'cardAssociation' => 'MASTER_CARD',
        ])]);

        $user = $this->createCustomer();

        $card = $user->addPaymentMethod(self::CARD);

        $this->assertSame('card-token', $card->token());
        $this->assertSame('user-key', $user->fresh()->iyzico_card_user_key);
        $this->assertSame('card-token', $user->fresh()->iyzico_card_token);
        $this->assertSame('MASTER_CARD', $user->fresh()->pm_type);
        $this->assertSame('0008', $user->fresh()->pm_last_four);
        $this->assertTrue($user->hasDefaultPaymentMethod());

        Http::assertSent(fn (Request $request) => $request['email'] === 'ahmet@example.com'
            && $request['externalId'] === (string) $user->id
            && ! isset($request['cardUserKey']));
    }

    public function test_additional_cards_use_the_existing_card_user_key(): void
    {
        Http::fake(['*/cardstorage/card' => Http::response([
            'status' => 'success',
            'cardUserKey' => 'user-key',
            'cardToken' => 'card-token-2',
        ])]);

        $user = $this->createCustomer(['iyzico_card_user_key' => 'user-key']);

        $user->addPaymentMethod(self::CARD);

        Http::assertSent(fn (Request $request) => $request['cardUserKey'] === 'user-key' && ! isset($request['email']));
    }

    public function test_cards_can_be_listed_and_deleted(): void
    {
        Http::fake([
            '*/cardstorage/cards' => Http::response([
                'status' => 'success',
                'cardUserKey' => 'user-key',
                'cardDetails' => [
                    ['cardToken' => 'card-token', 'lastFourDigits' => '0008', 'cardAssociation' => 'MASTER_CARD'],
                    ['cardToken' => 'card-token-2', 'lastFourDigits' => '4561', 'cardAssociation' => 'VISA'],
                ],
            ]),
            '*/cardstorage/card' => Http::response(['status' => 'success']),
        ]);

        $user = $this->createCustomer([
            'iyzico_card_user_key' => 'user-key',
            'iyzico_card_token' => 'card-token',
            'pm_last_four' => '0008',
        ]);

        $cards = $user->paymentMethods();

        $this->assertCount(2, $cards);
        $this->assertSame('VISA', $cards[1]->association());
        $this->assertSame('0008', $user->defaultPaymentMethod()->lastFour());

        $user->deletePaymentMethod('card-token');

        $this->assertNull($user->fresh()->iyzico_card_token);
        $this->assertNull($user->fresh()->pm_last_four);

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && $request['cardUserKey'] === 'user-key'
            && $request['cardToken'] === 'card-token');
    }

    public function test_no_cards_without_card_user_key(): void
    {
        Http::fake();

        $this->assertTrue($this->createCustomer()->paymentMethods()->isEmpty());

        Http::assertNothingSent();
    }
}
