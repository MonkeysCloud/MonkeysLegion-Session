<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Tests\Middleware;

use MonkeysLegion\Session\Middleware\SessionMiddleware;
use MonkeysLegion\Session\SessionManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class SessionMiddlewareTest extends TestCase
{
    #[DataProvider('requestMetadata')]
    public function testProcessStartsAndSavesSession(
        array $cookies,
        string $expectedCandidate,
        mixed $clientIp,
        array $serverParams,
        ?string $expectedIp,
    ): void {
        /** @var SessionManager&MockObject $manager */
        $manager = $this->createMock(SessionManager::class);
        /** @var ServerRequestInterface&MockObject $request */
        $request = $this->createMock(ServerRequestInterface::class);
        /** @var RequestHandlerInterface&MockObject $handler */
        $handler = $this->createMock(RequestHandlerInterface::class);
        /** @var ResponseInterface&MockObject $response */
        $response = $this->createMock(ResponseInterface::class);

        $manager->method('getName')->willReturn('ml_session');
        $middleware = new SessionMiddleware($manager);

        // 1. Cookie Extraction
        $request->method('withAttribute')->willReturnSelf();
        $request->expects($this->once())
            ->method('getCookieParams')
            ->willReturn($cookies);

        // 2. Start Session
        $manager->expects($this->once())
            ->method('start')
            ->with($expectedCandidate);

        // Reading any raw forwarding header would fail these expectations.
        $request->expects($this->once())->method('getAttribute')->with('client_ip')->willReturn($clientIp);
        $request->method('getServerParams')->willReturn($serverParams);
        $request->expects($this->once())->method('getHeaderLine')->with('User-Agent')->willReturn('TestAgent');
        $request->expects($this->once())->method('hasHeader')->with('User-Agent')->willReturn(true);

        $manager->expects($this->once())->method('setIpAddress')->with($expectedIp);
        $manager->expects($this->once())->method('setUserAgent')->with('TestAgent');

        // 4. Handle Request
        $handler->expects($this->once())
            ->method('handle')
            ->with($request)
            ->willReturn($response);

        // 5. Save Session
        $manager->expects($this->once())->method('save');

        // 6. Cookie Setting
        $sessionId = str_repeat('a', 40);
        $manager->expects($this->atLeastOnce())->method('getId')->willReturn($sessionId);

        $response->expects($this->once())
            ->method('withAddedHeader')
            ->with('Set-Cookie', $this->stringStartsWith("ml_session={$sessionId};"))
            ->willReturn($response);

        $this->assertSame($response, $middleware->process($request, $handler));
    }

    public function testSessionCookiePreservesOtherSetCookieHeaders(): void
    {
        $id = str_repeat('b', 40);
        $manager = $this->createStub(SessionManager::class);
        $manager->method('getName')->willReturn('__Host-ml_session');
        $manager->method('getId')->willReturn($id);
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('withAttribute')->willReturnSelf();
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(\MonkeysLegion\Http\Message\Response::noContent()
            ->withAddedHeader('Set-Cookie', 'preference=dark; Path=/'));

        $response = new SessionMiddleware($manager, [
            'cookie_lifetime' => 600,
            'cookie_samesite' => 'strict',
        ])->process($request, $handler);

        self::assertSame([
            'preference=dark; Path=/',
            '__Host-ml_session=' . $id . '; Path=/; Max-Age=600; Secure; HttpOnly; SameSite=Strict',
        ], $response->getHeader('Set-Cookie'));
    }

    public function testHostCookieRejectsDomainConfiguration(): void
    {
        $manager = $this->createStub(SessionManager::class);
        $manager->method('getName')->willReturn('__Host-ml_session');
        $this->expectException(\InvalidArgumentException::class);
        new SessionMiddleware($manager, ['cookie_domain' => 'example.test']);
    }

    public function testSameSiteNoneRequiresSecure(): void
    {
        $manager = $this->createStub(SessionManager::class);
        $manager->method('getName')->willReturn('ml_session');
        $this->expectException(\InvalidArgumentException::class);
        new SessionMiddleware($manager, ['cookie_secure' => false, 'cookie_samesite' => 'none']);
    }

    public static function requestMetadata(): iterable
    {
        $id = str_repeat('a', 40);
        $peer = ['REMOTE_ADDR' => '192.0.2.10'];

        yield 'valid cookie and resolved client IP' => [
            ['ml_session' => $id], $id, '2001:db8::1', $peer, '2001:db8::1',
        ];
        yield 'missing cookie and direct peer' => [[], '', null, $peer, '192.0.2.10'];
        yield 'overlong cookie and invalid attribute' => [
            ['ml_session' => str_repeat('a', 10_000)], '', 'not-an-ip', $peer, '192.0.2.10',
        ];
        yield 'non-string cookie and no peer' => [['ml_session' => [$id]], '', null, [], null];
        yield 'invalid cookie and invalid peer' => [
            ['ml_session' => 'not-a-session-id'], '', [], ['REMOTE_ADDR' => []], null,
        ];
    }
}
