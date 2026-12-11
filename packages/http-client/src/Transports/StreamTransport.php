<?php

namespace Codemonster\HttpClient\Transports;

use Codemonster\HttpClient\Contracts\TransportInterface;
use Codemonster\HttpClient\HttpClientException;
use Codemonster\HttpClient\HttpResponse;
use Codemonster\HttpClient\RequestData;

class StreamTransport implements TransportInterface
{
    public function send(RequestData $request): HttpResponse
    {
        $url = $request->url();
        if (preg_match('#^https?://#i', $url) !== 1 || !is_string(parse_url($url, PHP_URL_HOST))) {
            throw new HttpClientException('The default HTTP transport requires an absolute HTTP or HTTPS URL.');
        }

        $headers = [];
        foreach ($request->headers() as $name => $value) {
            $headers[] = $name . ': ' . str_replace(["\r", "\n"], '', $value);
        }

        $context = stream_context_create([
            'http' => [
                'method' => $request->method(),
                'header' => implode("\r\n", $headers),
                'content' => $request->body() ?? '',
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => $request->timeout(),
            ],
        ]);

        $stream = @fopen($url, 'rb', false, $context);

        if ($stream === false) {
            throw new HttpClientException('HTTP request failed.');
        }

        try {
            $body = @stream_get_contents($stream);
            /** @var list<string> $responseHeaders */
            $responseHeaders = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        } finally {
            fclose($stream);
        }

        if ($body === false) {
            throw new HttpClientException('HTTP request failed.');
        }

        // If informational responses are present, keep only the block for the returned body.
        for ($index = count($responseHeaders) - 1; $index > 0; --$index) {
            if (str_starts_with($responseHeaders[$index], 'HTTP/')) {
                $responseHeaders = array_slice($responseHeaders, $index);

                break;
            }
        }

        return new HttpResponse(
            $this->status($responseHeaders),
            $body,
            $this->headers($responseHeaders),
        );
    }

    /**
     * @param list<string> $headers
     */
    protected function status(array $headers): int
    {
        $line = $headers[0] ?? '';

        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * @param list<string> $headers
     * @return array<string, list<string>>
     */
    protected function headers(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $line) {
            if (str_starts_with($line, 'HTTP/') || !str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $normalized[strtolower(trim($name))][] = trim($value);
        }

        return $normalized;
    }
}
