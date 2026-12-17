<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Tests\Middleware;

use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Http\Message\ServerRequest;
use MonkeysLegion\Http\Message\Stream;
use MonkeysLegion\Http\Message\Uri;
use MonkeysLegion\Session\Middleware\VerifyCsrfToken;
use MonkeysLegion\Session\SessionManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class VerifyCsrfTokenTest extends TestCase
{
    #[DataProvider('safeMethods')]
    public function testSafeMethodsDoNotReadTheSession(string $method): void
    {
        $manager = $this->createMock(SessionManager::class);
        $manager->expects(self::never())->method('isStarted');
        $manager->expects(self::never())->method('token');
        $request = self::request($method);

        $response = new VerifyCsrfToken($manager)->process($request, $this->acceptingHandler($request));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    /** @return iterable<string, array{string}> */
    public static function safeMethods(): iterable
    {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            yield $method => [$method];
        }
    }

    #[DataProvider('validTokens')]
    public function testAcceptsCanonicalTokenSources(ServerRequestInterface $request): void
    {
        $middleware = new VerifyCsrfToken($this->activeSession(), origin: 'https://app.example.test');
        $request = $request->withHeader('Origin', 'https://app.example.test');

        $response = $middleware->process($request, $this->acceptingHandler($request));

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    /** @return iterable<string, array{ServerRequestInterface}> */
    public static function validTokens(): iterable
    {
        $request = self::request();
        yield 'form' => [$request->withParsedBody(['_csrf' => 'session-token'])];
        yield 'primary header' => [$request->withHeader('X-CSRF-TOKEN', 'session-token')];
        yield 'fallback header' => [$request->withHeader('X-XSRF-TOKEN', 'session-token')];
    }

    #[DataProvider('invalidTokens')]
    public function testInvalidTokenReturnsCanonicalProblem(ServerRequestInterface $request): void
    {
        $response = new VerifyCsrfToken($this->activeSession())->process($request, $this->rejectingHandler());

        self::assertRejected($response);
    }

    /** @return iterable<string, array{ServerRequestInterface}> */
    public static function invalidTokens(): iterable
    {
        $request = self::request();
        yield 'missing' => [$request];
        yield 'mismatched' => [$request->withParsedBody(['_csrf' => 'wrong-token'])];
    }

    public function testValidationDoesNotStartASession(): void
    {
        $manager = $this->createMock(SessionManager::class);
        $manager->expects(self::once())->method('isStarted')->willReturn(false);
        $manager->expects(self::never())->method('token');

        $response = new VerifyCsrfToken($manager)->process(self::request(), $this->rejectingHandler());

        self::assertRejected($response);
    }

    public function testAnOriginRequiresExplicitConfiguration(): void
    {
        $manager = $this->createMock(SessionManager::class);
        $manager->expects(self::never())->method('isStarted');
        $manager->expects(self::never())->method('token');
        $request = self::request()->withHeader('Origin', 'https://app.example.test');

        $response = new VerifyCsrfToken($manager)->process($request, $this->rejectingHandler());

        self::assertRejected($response);
    }

    public function testSubclassExclusionsCanBeConfiguredAfterConstruction(): void
    {
        $manager = $this->createMock(SessionManager::class);
        $manager->expects(self::never())->method('isStarted');
        $manager->expects(self::never())->method('token');
        $middleware = new class ($manager) extends VerifyCsrfToken {
            protected array $except = ['/webhook'];

            public function excludeApi(): void
            {
                $this->except[] = '/api/';
            }
        };

        $request = self::request(path: '/webhook');
        self::assertSame('', $middleware->process($request, $this->acceptingHandler($request))->getHeaderLine('Cache-Control'));

        $middleware->excludeApi();
        $request = self::request(path: '/api/items');
        $response = $middleware->process($request, $this->acceptingHandler($request));
        self::assertSame(204, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Cache-Control'));
    }

    private static function request(string $method = 'POST', string $path = '/form'): ServerRequestInterface
    {
        return new ServerRequest(method: $method, uri: new Uri('https://app.example.test' . $path), body: Stream::empty());
    }

    private function activeSession(): SessionManager
    {
        $manager = $this->createStub(SessionManager::class);
        $manager->method('isStarted')->willReturn(true);
        $manager->method('token')->willReturn('session-token');

        return $manager;
    }

    private function acceptingHandler(ServerRequestInterface $request): RequestHandlerInterface
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::once())->method('handle')->with(self::identicalTo($request))->willReturn(Response::noContent());

        return $handler;
    }

    private function rejectingHandler(): RequestHandlerInterface
    {
        $handler = $this->createMock(RequestHandlerInterface::class);
        $handler->expects(self::never())->method('handle');

        return $handler;
    }

    private static function assertRejected(ResponseInterface $response): void
    {
        self::assertSame(419, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }
}
