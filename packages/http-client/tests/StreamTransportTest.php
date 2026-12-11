<?php

namespace Codemonster\HttpClient\Tests;

use Codemonster\HttpClient\HttpClient;
use Codemonster\HttpClient\HttpClientException;
use PHPUnit\Framework\TestCase;

class StreamTransportTest extends TestCase
{
    public function test_default_transport_rejects_non_http_or_incomplete_targets(): void
    {
        $client = new HttpClient();

        foreach (['fixture://example.test/illustration', '/relative', 'https:///missing-host'] as $url) {
            try {
                $client->get($url);
                self::fail('The default transport accepted an unsupported URL.');
            } catch (HttpClientException $e) {
                self::assertSame('The default HTTP transport requires an absolute HTTP or HTTPS URL.', $e->getMessage());
            }
        }
    }

    public function test_default_transport_returns_the_original_redirect_response(): void
    {
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/fixtures/server.php'],
            [2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($server);

        try {
            stream_set_timeout($pipes[2], 5);
            $startup = (string) fgets($pipes[2]);
            if (preg_match('~http://127\.0\.0\.1:[0-9]+~', $startup, $address) !== 1) {
                self::fail('The local HTTP server did not start: ' . $startup);
            }

            $client = (new HttpClient())->baseUrl($address[0])->timeout(5);
            $redirect = $client->get('/redirect');

            self::assertSame(302, $redirect->status());
            self::assertSame('/direct', $redirect->header('Location'));
            self::assertSame(['one', 'two'], $redirect->headers()['x-test-value'] ?? null);
            self::assertNull($redirect->header('X-Test-Direct'));
            self::assertSame('Continue at the new location.', $redirect->body());
            self::assertSame($redirect, $redirect->throw());

            $direct = $client->get(str_replace('http://', 'HTTP://', $address[0]) . '/direct');
            self::assertSame(200, $direct->status());
            self::assertSame('reached', $direct->header('X-Test-Direct'));
            self::assertSame('Direct response.', $direct->body());

            $missing = $client->get('/missing');
            self::assertSame(404, $missing->status());
            self::assertSame('Missing page.', $missing->body());
        } finally {
            proc_terminate($server);
            fclose($pipes[2]);
            proc_close($server);
        }
    }
}
