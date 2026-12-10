<?php

namespace Tests\Unit;

use App\Services\Partner\ErpOrderApiFailure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ErpOrderApiFailureTest extends TestCase
{
    #[DataProvider('curlFailures')]
    public function test_handler_context_is_classified_without_disclosing_request_or_exception_details(int $errno, string $error, string $reason): void
    {
        app()->setLocale('hu');
        $request = new Request('POST', 'https://erp.example.test/create?token=query-secret', ['Authorization' => 'Bearer private-test-token']);
        $inner = new ConnectException('Request contains Bearer private-test-token and query-secret', $request, null,
            ['errno' => $errno, 'error' => $error]);
        $exception = new ConnectionException($inner->getMessage(), 0, $inner);
        $result = app(ErpOrderApiFailure::class)->describe($exception, 'Bearer private-test-token');
        $this->assertSame($reason, $result['reason']);
        $this->assertSame($errno, $result['curl_errno']);
        $this->assertStringContainsString('cURL '.$errno, $result['message']);
        $this->assertStringNotContainsString('private-test-token', json_encode($result));
        $this->assertStringNotContainsString('query-secret', json_encode($result));
        $this->assertStringNotContainsString('erp.example.test', json_encode($result));
    }

    public static function curlFailures(): array
    {
        return [
            [7, 'Failed to connect: Connection refused', 'refused'],
            [7, 'Failed to connect to the server', 'connect'],
            [28, 'Operation timed out', 'timeout'],
            [5, 'Could not resolve proxy', 'proxy_dns'],
            [6, 'Could not resolve host', 'dns'],
            [35, 'SSL connect error', 'tls'],
            [60, 'SSL certificate problem: self-signed certificate', 'certificate'],
            [77, 'Error setting certificate file', 'ca_certificate'],
            [52, 'Empty reply from server', 'empty_reply'],
            [55, 'Failed sending network data', 'send'],
            [56, 'Failure receiving network data', 'receive'],
            [999, 'Unrecognized opaque failure', 'network'],
        ];
    }

    #[DataProvider('messageOnlyFailures')]
    public function test_message_only_failures_get_a_safe_allowlisted_description(string $message, string $reason, ?int $errno): void
    {
        app()->setLocale('hu');
        $result = app(ErpOrderApiFailure::class)->describe(new ConnectionException($message), 'Bearer private-test-token');
        $this->assertSame($reason, $result['reason']);
        $this->assertSame($errno, $result['curl_errno']);
        $this->assertStringNotContainsString('private-test-token', json_encode($result));
    }

    public static function messageOnlyFailures(): array
    {
        return [
            ['cURL error 7: Connection refused for https://erp.example.test/create?key=private-test-token', 'refused', 7],
            ['cURL error 7: Failed to connect', 'connect', 7],
            ['cURL error 28: Operation timed out', 'timeout', 28],
            ['Connection refused', 'refused', null],
            ['Connection timed out', 'timeout', null],
            ['getaddrinfo failed', 'dns', null],
            ['certificate verify failed', 'certificate', null],
            ['Authorization: Bearer private-test-token', 'network', null],
        ];
    }

    public function test_secrets_and_urls_cannot_supply_a_fake_refusal_reason(): void
    {
        $exception = new ConnectionException('Authorization: Bearer connection refused; URL https://example.test/connection refused');
        $result = app(ErpOrderApiFailure::class)->describe($exception, 'Bearer connection refused');
        $this->assertSame('network', $result['reason']);
        $this->assertStringNotContainsString('Bearer', $result['message']);
    }

    public function test_unknown_runtime_failures_never_expose_their_raw_message(): void
    {
        $result = app(ErpOrderApiFailure::class)->describe(new RuntimeException('Unexpected failure with SECRET and database password'), 'Bearer token');
        $this->assertSame('processing', $result['reason']);
        $this->assertNull($result['curl_errno']);
        $this->assertStringNotContainsString('SECRET', $result['message']);
    }

    public function test_handler_code_takes_priority_over_outer_message_and_english_is_translated(): void
    {
        app()->setLocale('en');
        $inner = new ConnectException('Connection timed out', new Request('POST', 'https://erp.example.test'), null, ['errno' => 28]);
        $result = app(ErpOrderApiFailure::class)->describe(new ConnectionException('cURL error 7: wrapper', 0, $inner), 'Bearer token');
        $this->assertSame('timeout', $result['reason']);
        $this->assertSame(28, $result['curl_errno']);
        $this->assertStringContainsString('timed out', $result['message']);
        $this->assertStringContainsString('No automatic retry', $result['message']);
    }
}
