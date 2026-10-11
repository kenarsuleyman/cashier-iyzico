<?php

namespace CashierIyzico\Tests\Unit;

use CashierIyzico\Exceptions\IyzicoApiException;
use CashierIyzico\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class IyzicoClientTest extends TestCase
{
    public function test_requests_are_signed_with_iyzwsv2(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'binNumber' => '554960'])]);

        $this->client()->post('/payment/bin/check', ['binNumber' => '554960']);

        Http::assertSent(function (Request $request) {
            $this->assertSame('https://sandbox-api.iyzipay.com/payment/bin/check', $request->url());
            $this->assertStringStartsWith('IYZWSv2 ', $request->header('Authorization')[0]);

            $decoded = base64_decode(substr($request->header('Authorization')[0], 8));
            parse_str(str_replace(['&', ':'], ['&', '='], $decoded), $parts);

            $this->assertSame('sandbox-api-key', $parts['apiKey']);
            $this->assertSame($request->header('x-iyzi-rnd')[0], $parts['randomKey']);

            // signature = hex(HMACSHA256(randomKey + uriPath + body, secretKey))
            $expected = hash_hmac('sha256', $parts['randomKey'].'/payment/bin/check'.$request->body(), 'sandbox-secret-key');
            $this->assertSame($expected, $parts['signature']);

            $this->assertSame('554960', $request['binNumber']);
            $this->assertSame('tr', $request['locale']);

            return true;
        });
    }

    public function test_query_string_is_not_part_of_the_signature_and_empty_body_is_omitted(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success', 'data' => []])]);

        $this->client()->get('/v2/subscription/products', ['page' => 2, 'count' => 10]);

        Http::assertSent(function (Request $request) {
            $this->assertSame('GET', $request->method());
            $this->assertStringEndsWith('/v2/subscription/products?page=2&count=10', $request->url());

            $decoded = base64_decode(substr($request->header('Authorization')[0], 8));
            preg_match('/randomKey:(\d+)&signature:([a-f0-9]+)/', $decoded, $m);

            $this->assertSame(hash_hmac('sha256', $m[1].'/v2/subscription/products', 'sandbox-secret-key'), $m[2]);
            $this->assertSame('', $request->body());

            return true;
        });
    }

    public function test_failure_responses_are_returned_with_error_details(): void
    {
        Http::fake(['*' => Http::response([
            'status' => 'failure',
            'errorCode' => '10051',
            'errorMessage' => 'Kart limiti yetersiz',
            'errorGroup' => 'NOT_SUFFICIENT_FUNDS',
        ])]);

        // Business failures are data; only transport failures throw.
        $response = $this->client()->post('/payment/auth', ['price' => '1']);

        $this->assertTrue($response->failed());
        $this->assertTrue($response->isDecline());
        $this->assertSame('10051', $response->errorCode());
        $this->assertSame('NOT_SUFFICIENT_FUNDS', $response->errorGroup());
        $this->assertSame('Kart limiti yetersiz', $response->errorMessage());
    }

    public function test_non_json_responses_throw(): void
    {
        Http::fake(['*' => Http::response('<html>Bad gateway</html>', 502)]);

        $this->expectException(IyzicoApiException::class);

        $this->client()->get('/v2/subscription/products');
    }
}
