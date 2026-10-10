<?php

namespace CashierIyzico\Tests\Unit;

use CashierIyzico\Iyzico\Signature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SignatureTest extends TestCase
{
    public static function trailingZeros(): array
    {
        // Examples from ek-servisler/imza-yanitinin-dogrulanmasi.md ("Ardıl Sıfırlar").
        return [
            ['10', '10'],
            ['10.0', '10'],
            ['10.5', '10.5'],
            ['10.50', '10.5'],
            ['10.510', '10.51'],
            ['10.5105', '10.5105'],
            ['10.51050', '10.5105'],
            [10.5, '10.5'],
            [100.0, '100'],
        ];
    }

    #[DataProvider('trailingZeros')]
    public function test_trailing_zeros_are_stripped(mixed $input, string $expected): void
    {
        $this->assertSame($expected, Signature::stripTrailingZeros($input));
    }

    public function test_payment_response_signature(): void
    {
        $signature = new Signature('secret');

        $response = [
            'paymentId' => '22416032',
            'currency' => 'TRY',
            'basketId' => 'basketId',
            'conversationId' => 'conversationId',
            'paidPrice' => 10.50,
            'price' => '10.5',
        ];

        $expected = hash_hmac('sha256', '22416032:TRY:basketId:conversationId:10.5:10.5', 'secret');

        $this->assertSame($expected, $signature->forResponse($response, Signature::PAYMENT));
        $this->assertTrue($signature->verifyResponse($response + ['signature' => $expected], Signature::PAYMENT));
        $this->assertFalse($signature->verifyResponse($response + ['signature' => str_repeat('0', 64)], Signature::PAYMENT));
        $this->assertFalse($signature->verifyResponse($response, Signature::PAYMENT));
    }

    public function test_direct_webhook_signature(): void
    {
        $signature = new Signature('secret');

        $payload = [
            'paymentConversationId' => 'conversationId',
            'merchantId' => 3404590,
            'paymentId' => 28157248,
            'status' => 'SUCCESS',
            'iyziReferenceCode' => '97f61d20-e66f-4120-82e9-92f4a183370a',
            'iyziEventType' => 'API_AUTH',
            'iyziEventTime' => 1766730778396,
            'iyziPaymentId' => 28157248,
        ];

        $expected = hash_hmac('sha256', 'secret'.'API_AUTH'.'28157248'.'conversationId'.'SUCCESS', 'secret');

        $this->assertTrue($signature->verifyWebhook($payload, $expected));
        $this->assertTrue($signature->verifyWebhook($payload, strtoupper($expected)));
        $this->assertFalse($signature->verifyWebhook($payload, null));
    }

    public function test_hosted_page_webhook_signature(): void
    {
        $signature = new Signature('secret');

        $payload = [
            'paymentConversationId' => '123456789',
            'merchantId' => 3404590,
            'status' => 'SUCCESS',
            'token' => '9895e0e6-cd7e-4635-9c33-fe52c337de09',
            'iyziEventType' => 'CHECKOUT_FORM_AUTH',
            'iyziPaymentId' => 28157797,
        ];

        $expected = hash_hmac('sha256', 'secret'.'CHECKOUT_FORM_AUTH'.'28157797'.'9895e0e6-cd7e-4635-9c33-fe52c337de09'.'123456789'.'SUCCESS', 'secret');

        $this->assertTrue($signature->verifyWebhook($payload, $expected));
    }

    /**
     * Real X-Iyz-Signature-V3 values from iyzipay-php samples/webhook_Signature_Validation.php.
     */
    public function test_official_v3_sample_signatures(): void
    {
        $signature = new Signature('sandbox-UuLnD7wZa0a3DmytfIrwHQqAMfqCNJrs');

        $this->assertTrue($signature->verifyWebhook([
            'paymentConversationId' => 'conversationId',
            'merchantId' => 3382172,
            'token' => 'e828c62d-fd12-4b1a-ad5a-380f15fe6596',
            'status' => 'SUCCESS',
            'iyziReferenceCode' => '77e1635c-6b39-475a-8b7b-ca15ad0cd4ac',
            'iyziEventType' => 'CHECKOUT_FORM_AUTH',
            'iyziEventTime' => 1721825036103,
            'iyziPaymentId' => 22483975,
        ], '4031c575763486a2d2bf3f7ace0baebfcd6bed65393ab4df3fe80c00d5fd6878'));

        $this->assertTrue($signature->verifyWebhook([
            'paymentConversationId' => 'conversationId',
            'merchantId' => 3382172,
            'paymentId' => 22484059,
            'status' => 'SUCCESS',
            'iyziReferenceCode' => 'a9af8e6b-4401-4928-b6b8-40419aaa3d0f',
            'iyziEventType' => 'API_AUTH',
            'iyziEventTime' => 1721825828467,
            'iyziPaymentId' => 22484059,
        ], '92c7a72b7741bc83eb696066605c894778c87297b2c88d6037670666230e18ae'));
    }

    public function test_subscription_webhook_signature_uses_merchant_id_first(): void
    {
        $signature = new Signature('secret');

        $payload = [
            'orderReferenceCode' => 'order-ref',
            'customerReferenceCode' => 'customer-ref',
            'subscriptionReferenceCode' => 'subscription-ref',
            'iyziReferenceCode' => 'iyzi-ref',
            'iyziEventType' => 'subscription.order.success',
            'iyziEventTime' => 1758704403161,
        ];

        $expected = hash_hmac('sha256', '3404590'.'secret'.'subscription.order.success'.'subscription-ref'.'order-ref'.'customer-ref', 'secret');

        $this->assertTrue($signature->verifyWebhook($payload, $expected, '3404590'));
        $this->assertFalse($signature->verifyWebhook($payload, $expected, '1111111'));
    }
}
