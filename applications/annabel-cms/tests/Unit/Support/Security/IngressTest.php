<?php

namespace Codemonster\Cms\Tests\Unit\Support\Security;

use Codemonster\Cms\Support\Ingress;
use Codemonster\Cms\Support\Installation\SetupFailure;
use Codemonster\Http\Request;
use PHPUnit\Framework\TestCase;

final class IngressTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([]);
    }

    public function testDirectAndProxiedHttpsUseTheSelectedAuthority(): void
    {
        $origin = 'https://cms.example.test:8443';
        $direct = new Request('GET', '/', server: [
            'HTTP_HOST' => 'cms.example.test:8443', 'HTTPS' => 'on', 'REMOTE_ADDR' => '192.0.2.20',
        ]);
        Ingress::accept($direct, $origin, '');
        self::assertTrue($direct->isSecure());
        self::assertSame('192.0.2.20', $direct->ip());

        $viaProxy = new Request('GET', '/', server: [
            'HTTP_HOST' => 'cms.example.test:8443', 'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '192.0.2.20',
        ]);
        Ingress::accept($viaProxy, $origin, '192.0.2.10');
        self::assertTrue($viaProxy->isSecure());
        self::assertSame('192.0.2.20', $viaProxy->ip());
    }

    public function testPlainHttpIsRejectedWithoutATrustedPeer(): void
    {
        $request = new Request('GET', '/', server: [
            'HTTP_HOST' => 'cms.example.test', 'REMOTE_ADDR' => '192.0.2.20',
            'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => '192.0.2.30',
        ]);
        $this->expectException(SetupFailure::class);
        Ingress::accept($request, 'https://cms.example.test', '192.0.2.10');
    }

    public function testOriginMustBeExactAndHaveAValidPort(): void
    {
        self::assertNull(Ingress::authority('http://cms.example.test'));
        self::assertNull(Ingress::authority('https://cms.example.test/path'));
        self::assertNull(Ingress::authority('https://cms.example.test:65536'));
        self::assertSame('[::1]:8443', Ingress::authority('https://[::1]:8443'));
    }
}
