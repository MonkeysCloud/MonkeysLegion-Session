<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Tests\Middleware;

use MonkeysLegion\Http\Factory\HttpFactory;
use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Session\Contracts\SessionDriverInterface;
use MonkeysLegion\Session\Drivers\FileDriver;
use MonkeysLegion\Session\Drivers\RedisDriver;
use MonkeysLegion\Session\Middleware\SessionMiddleware;
use MonkeysLegion\Session\NativeSerializer;
use MonkeysLegion\Session\SessionManager;
use MonkeysLegion\Testing\WorkerTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Redis;
use RuntimeException;

final class WorkerIsolationTest extends WorkerTestCase
{
    /** @var list<string> */
    private array $directories = [];

    /** @var list<array{Redis, string, string}> */
    private array $redisFixtures = [];

    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
        foreach ($this->redisFixtures as [$redis, $prefix, $id]) {
            $redis->del([$prefix . $id, $prefix . 'lock:' . $id]);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function scenarios(): iterable
    {
        foreach (['file', 'redis'] as $backend) {
            foreach (['success', 'endpoint failure', 'save failure'] as $outcome) {
                yield "$backend: $outcome" => [$backend, $outcome];
            }
        }
    }

    #[DataProvider('scenarios')]
    public function testSessionIsolationAcrossWorkerRequests(string $backend, string $outcome): void
    {
        $aliceId = bin2hex(random_bytes(20));
        $bobId = bin2hex(random_bytes(20));
        $failure = new RuntimeException($outcome);
        $http = new HttpFactory();

        $boot = function () use ($backend, $outcome, $failure, $aliceId, $bobId): RequestHandlerInterface {
            [$driver, $observer] = $this->drivers($backend, $aliceId, $bobId);
            $serializer = new class ($failure) extends NativeSerializer {
                public function __construct(private readonly RuntimeException $failure) {}

                public function prepare(mixed $data): string
                {
                    if (is_array($data) && isset($data['fail-save'])) {
                        throw $this->failure;
                    }
                    return parent::prepare($data);
                }
            };
            self::assertTrue($driver->write($aliceId, $serializer->prepare(['owner' => 'alice', '_token' => 'alice-csrf']), [
                'user_id' => 1,
                'flash_data' => '{"notice":"alice-flash"}',
            ]));
            self::assertTrue($driver->write($bobId, $serializer->prepare(['owner' => 'bob', '_token' => 'bob-csrf']), [
                'user_id' => 2,
                'flash_data' => '{"notice":"bob-flash"}',
            ]));
            $session = new SessionManager($driver, $serializer);
            $middleware = new SessionMiddleware($session);
            $endpoint = $this->createStub(RequestHandlerInterface::class);
            $endpoint->method('handle')->willReturnCallback(
                static function (ServerRequestInterface $request) use ($session, $outcome, $failure, $aliceId, $bobId): ResponseInterface {
                    $warmup = $request->getUri()->getPath() === '/warmup';
                    $owner = $warmup ? 'alice' : 'bob';
                    self::assertSame($session, $request->getAttribute('session'));
                    self::assertTrue($session->isStarted());
                    self::assertSame($warmup ? $aliceId : $bobId, $session->getId());
                    self::assertSame($owner, $session->get('owner'));
                    self::assertSame("$owner-csrf", $session->token());
                    self::assertSame("$owner-flash", $session->getFlash('notice'));
                    self::assertFalse($session->has('warmup-only'));

                    if ($warmup) {
                        $session->set('warmup-only', true);
                        $session->flash('notice', 'new-alice-flash');
                        $session->setUserId(101);
                        if ($outcome === 'save failure') {
                            $session->set('fail-save', true);
                        }
                        if ($outcome === 'endpoint failure') {
                            throw $failure;
                        }
                    }
                    return Response::json(['owner' => $session->get('owner')]);
                },
            );

            $worker = $this->createStub(RequestHandlerInterface::class);
            $worker->method('handle')->willReturnCallback(
                static function (ServerRequestInterface $request) use ($middleware, $endpoint, $session, $outcome, $failure, $observer, $serializer, $aliceId, $bobId): ResponseInterface {
                    $warmup = $request->getUri()->getPath() === '/warmup';
                    try {
                        try {
                            $response = $middleware->process($request, $endpoint);
                            self::assertTrue(!$warmup || $outcome === 'success', 'The requested failure did not occur.');
                        } finally {
                            // Model the worker reset even when middleware cannot complete its save.
                            $session->reset();
                            self::assertFalse($session->isStarted());
                            self::assertSame('', $session->getId());
                        }
                    } catch (RuntimeException $error) {
                        self::assertTrue($warmup && $outcome !== 'success');
                        self::assertSame($failure, $error);
                        $response = Response::json(['error' => $outcome], 500);
                    }

                    $id = $warmup ? $aliceId : $bobId;
                    self::assertTrue($observer->lock($id, 1), 'Another driver must be able to take the session lock.');
                    try {
                        $data = $observer->read($id);
                        self::assertIsArray($data);
                        self::assertIsString($data['payload']);
                        $payload = $serializer->restore($data['payload']);
                        self::assertIsArray($payload);
                        self::assertArrayNotHasKey('fail-save', $payload);
                        if ($warmup) {
                            $saved = $outcome !== 'save failure';
                            self::assertSame($saved, $payload['warmup-only'] ?? false);
                            self::assertSame($saved ? '101' : '1', (string) $data['user_id']);
                            self::assertSame($saved ? '{"notice":"new-alice-flash"}' : '{"notice":"alice-flash"}', $data['flash_data']);
                            self::assertSame($outcome === 'success' ? 200 : 500, $response->getStatusCode());
                        } else {
                            self::assertSame(['owner' => 'bob', '_token' => 'bob-csrf'], $payload);
                            self::assertSame('2', (string) $data['user_id']);
                            self::assertSame('192.0.2.2', $data['ip_address']);
                            self::assertSame('Bob test agent', $data['user_agent']);
                            self::assertSame('[]', $data['flash_data']);
                        }
                    } finally {
                        $observer->unlock($id);
                    }
                    return $response;
                },
            );
            return $worker;
        };

        $this->assertRequestIsolation(
            $boot,
            static fn(): ServerRequestInterface => $http->createServerRequest('GET', '/warmup', ['REMOTE_ADDR' => '192.0.2.1'])
                ->withCookieParams(['ml_session' => $aliceId])->withHeader('User-Agent', 'Alice test agent'),
            static fn(): ServerRequestInterface => $http->createServerRequest('GET', '/probe', ['REMOTE_ADDR' => '192.0.2.2'])
                ->withCookieParams(['ml_session' => $bobId])->withHeader('User-Agent', 'Bob test agent'),
            static function (ResponseInterface $response) use ($bobId): array {
                self::assertSame(200, $response->getStatusCode());
                self::assertSame('{"owner":"bob"}', (string) $response->getBody());
                self::assertSame(["ml_session=$bobId; Path=/; Max-Age=7200; Secure; HttpOnly; SameSite=Lax"], $response->getHeader('Set-Cookie'));
                return ['status' => $response->getStatusCode(), 'headers' => $response->getHeaders(), 'body' => (string) $response->getBody()];
            },
        );
    }

    /** @return array{SessionDriverInterface, SessionDriverInterface} */
    private function drivers(string $backend, string ...$ids): array
    {
        if ($backend === 'file') {
            $directory = sys_get_temp_dir() . '/ml-session-worker-' . bin2hex(random_bytes(8));
            $driver = new FileDriver($directory);
            $this->directories[] = $directory;
            return [$driver, new FileDriver($directory)];
        }

        $port = getenv('ML_SESSION_TEST_REDIS_PORT');
        if (!extension_loaded('redis') || $port === false || $port === '') {
            self::markTestSkipped('Requires ext-redis and ML_SESSION_TEST_REDIS_PORT.');
        }
        $redis = new Redis();
        $independent = new Redis();
        self::assertTrue($redis->connect('127.0.0.1', (int) $port, 2.0));
        self::assertTrue($independent->connect('127.0.0.1', (int) $port, 2.0));
        $prefix = 'ml-session-worker:' . bin2hex(random_bytes(12)) . ':';
        foreach ($ids as $id) {
            $this->redisFixtures[] = [$redis, $prefix, $id];
        }
        return [new RedisDriver($redis, $prefix), new RedisDriver($independent, $prefix)];
    }
}
