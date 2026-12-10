<?php

declare(strict_types=1);
/**
 * This file is part of tgkw-adc.
 *
 * @link     https://www.tgkw.com
 * @document https://hyperf.wiki
 */

namespace HyperfTest\Cases;

use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Hyperf\Context\ApplicationContext;
use Hyperf\Context\Context;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\ContainerInterface as HyperfContainerInterface;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\HttpServer\Contract\ResponseInterface as HttpResponseInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use TgkwAdc\Constants\Code\AuthCode;
use TgkwAdc\Constants\GlobalConstants;
use TgkwAdc\Helper\EnumStore;
use TgkwAdc\Middleware\ServerAuthMiddleware;

use function base64_encode;
use function json_decode;
use function json_encode;
use function server_client;

/**
 * @internal
 * @covers \TgkwAdc\Middleware\ServerAuthMiddleware
 */
class ServerAuthMiddlewareTest extends AbstractTestCase
{
    private const NOW = 1700000000;

    private ?ContainerInterface $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = ApplicationContext::hasContainer()
            ? ApplicationContext::getContainer()
            : null;
        Context::destroy(GlobalConstants::SERVER_CLIENT_CONTEXT);
        Context::destroy('trace_id');
        Context::destroy('client_ip');
        Context::destroy('locale');
        EnumStore::clear(AuthCode::class);
        Context::set('trace_id', 'trace-server-auth-001');
        Context::set('client_ip', '10.0.0.8');
    }

    protected function tearDown(): void
    {
        Context::destroy(GlobalConstants::SERVER_CLIENT_CONTEXT);
        Context::destroy('trace_id');
        Context::destroy('client_ip');
        Context::destroy('locale');
        EnumStore::clear(AuthCode::class);
        if ($this->previousContainer instanceof ContainerInterface) {
            ApplicationContext::setContainer($this->previousContainer);
        }
        parent::tearDown();
    }

    public function testValidRequestWithMultiClientArraySucceedsAndPreservesBodyStream(): void
    {
        $clientId = 'idp-service';
        $secret = 'super-secret-key';
        $rawBody = '{"event":"user.sync","user_id":101}';
        $timestamp = (string) self::NOW;

        $this->setTestContainer([
            'IDP_SERVER_CLIENTS' => [
                $clientId => $secret,
            ],
        ]);

        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $expected = new Response(200, [], 'ok');
        $capturedAttribute = null;
        $capturedBodyInHandler = null;

        $handler = new ServerAuthTestHandler(function (ServerRequestInterface $request) use ($expected, &$capturedAttribute, &$capturedBodyInHandler): ResponseInterface {
            $capturedAttribute = $request->getAttribute(GlobalConstants::SERVER_CLIENT_CONTEXT);
            $capturedBodyInHandler = $request->getBody()->getContents();

            return $expected;
        });

        $request = $this->createSignedRequest(
            $clientId,
            $secret,
            $timestamp,
            $rawBody,
            ServerAuthMiddleware::sign($timestamp, $rawBody, $secret)
        );
        // Simulate stream cursor not at 0 before middleware runs.
        $request->getBody()->read(5);

        $actual = $middleware->process($request, $handler);

        $this->assertSame($expected, $actual);
        $this->assertSame(['client_id' => $clientId, 'timestamp' => self::NOW], $capturedAttribute);
        $this->assertSame(['client_id' => $clientId, 'timestamp' => self::NOW], server_client());
        $this->assertSame($rawBody, $capturedBodyInHandler);
        $this->assertCount(1, $middleware->authLogs);
        $this->assertSame('info', $middleware->authLogs[0]['level']);
        $this->assertSame('completed', $middleware->authLogs[0]['context']['stage']);
        $this->assertSame('authenticated', $middleware->authLogs[0]['context']['reason']);
    }

    public function testValidRequestWithJsonStringSystemConfigAndJsonStringClientsSucceeds(): void
    {
        $clientId = 'idp-json-client';
        $secret = 'json-secret-value';
        $rawBody = '{"ok":true}';
        $timestamp = (string) self::NOW;

        $this->setTestContainer(json_encode([
            'IDP_SERVER_CLIENTS' => json_encode([
                $clientId => $secret,
            ], JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR));

        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $handler = new ServerAuthTestHandler(static fn (): ResponseInterface => new Response(204));
        $request = $this->createSignedRequest(
            $clientId,
            $secret,
            $timestamp,
            $rawBody,
            ServerAuthMiddleware::sign($timestamp, $rawBody, $secret)
        );

        $response = $middleware->process($request, $handler);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(['client_id' => $clientId, 'timestamp' => self::NOW], server_client());
    }

    public function testSingleClientFallbackAndMultiClientPrecedence(): void
    {
        $rawBody = '{"ping":1}';
        $timestamp = (string) self::NOW;

        // Fallback when only SRV_CLIENT_ID / SRV_CLIENT_SECRET are configured.
        $this->setTestContainer([
            'SRV_CLIENT_ID' => 'single-client',
            'SRV_CLIENT_SECRET' => 'single-secret',
        ]);
        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $handler = new ServerAuthTestHandler(static fn (): ResponseInterface => new Response(200));

        $response = $middleware->process(
            $this->createSignedRequest(
                'single-client',
                'single-secret',
                $timestamp,
                $rawBody,
                ServerAuthMiddleware::sign($timestamp, $rawBody, 'single-secret')
            ),
            $handler
        );
        $this->assertSame(200, $response->getStatusCode());

        // IDP_SERVER_CLIENTS takes precedence over SRV_CLIENT_ID / SRV_CLIENT_SECRET for same client_id.
        $this->setTestContainer([
            'IDP_SERVER_CLIENTS' => [
                'shared-client' => 'override-secret',
            ],
            'SRV_CLIENT_ID' => 'shared-client',
            'SRV_CLIENT_SECRET' => 'fallback-secret',
        ]);

        $rejected = $middleware->process(
            $this->createSignedRequest(
                'shared-client',
                'fallback-secret',
                $timestamp,
                $rawBody,
                ServerAuthMiddleware::sign($timestamp, $rawBody, 'fallback-secret')
            ),
            $handler
        );
        $this->assertAuthError($rejected, AuthCode::SERVER_AUTH_INVALID_CREDENTIALS->getCode());

        $accepted = $middleware->process(
            $this->createSignedRequest(
                'shared-client',
                'override-secret',
                $timestamp,
                $rawBody,
                ServerAuthMiddleware::sign($timestamp, $rawBody, 'override-secret')
            ),
            $handler
        );
        $this->assertSame(200, $accepted->getStatusCode());
    }

    public function testPythonReferenceVectorWithUtf8AndColonSecretMatchesExactBytes(): void
    {
        // Generated via Python:
        // client_id = "idp-client", client_secret = "secret-xyz:123"
        // body = json.dumps({"name": "张三", "action": "同步", "items": [1, 2]}, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
        // ts = "1700000000"
        $clientId = 'idp-client';
        $secret = 'secret-xyz:123';
        $rawBody = '{"name":"张三","action":"同步","items":[1,2]}';
        $pythonSignature = 'sha256=50425dccce7b77df9e699c0586dbf71cdcf55c82ae169d718381dea6c7ac7227';
        $pythonAuthHeader = 'Basic aWRwLWNsaWVudDpzZWNyZXQteHl6OjEyMw==';

        $this->assertSame($pythonSignature, ServerAuthMiddleware::sign('1700000000', $rawBody, $secret));

        $this->setTestContainer([
            'IDP_SERVER_CLIENTS' => [
                $clientId => $secret,
            ],
        ]);

        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $handler = new ServerAuthTestHandler(static fn (): ResponseInterface => new Response(200));
        $request = new ServerRequest('POST', '/v1/idp/callback', [
            'Content-Type' => 'application/json',
            'Authorization' => $pythonAuthHeader,
            GlobalConstants::X_TIMESTAMP_HEADER => '1700000000',
            GlobalConstants::X_SIGNATURE_HEADER => $pythonSignature,
        ], $rawBody);

        $response = $middleware->process($request, $handler);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['client_id' => $clientId, 'timestamp' => 1700000000], server_client());
    }

    public function testRawBodyWhitespaceIsNeverReformattedBeforeVerification(): void
    {
        $clientId = 'idp-client';
        $secret = 'secret-raw';
        $prettyRawBody = "{\n  \"a\": 1,\n  \"b\": \"你好\"\n}";
        $compactBody = '{"a":1,"b":"你好"}';
        $timestamp = (string) self::NOW;

        $this->setTestContainer([
            'IDP_SERVER_CLIENTS' => [$clientId => $secret],
        ]);
        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $handler = new ServerAuthTestHandler(static fn (): ResponseInterface => new Response(200));

        // Signed over exact pretty raw bytes -> passes.
        $passRequest = $this->createSignedRequest(
            $clientId,
            $secret,
            $timestamp,
            $prettyRawBody,
            ServerAuthMiddleware::sign($timestamp, $prettyRawBody, $secret)
        );
        $this->assertSame(200, $middleware->process($passRequest, $handler)->getStatusCode());

        // Same JSON content but signed over compact JSON while sending pretty JSON -> fails.
        $failRequest = $this->createSignedRequest(
            $clientId,
            $secret,
            $timestamp,
            $prettyRawBody,
            ServerAuthMiddleware::sign($timestamp, $compactBody, $secret)
        );
        $this->assertAuthError(
            $middleware->process($failRequest, $handler),
            AuthCode::SERVER_AUTH_INVALID_SIGNATURE->getCode()
        );
    }

    public function testEmptyBodyAndNonSeekableSwooleStreamAreSupported(): void
    {
        $clientId = 'idp-client';
        $secret = 'secret-stream';
        $timestamp = (string) self::NOW;

        $this->setTestContainer([
            'IDP_SERVER_CLIENTS' => [$clientId => $secret],
        ]);
        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $handler = new ServerAuthTestHandler(static fn (): ResponseInterface => new Response(200));

        // Empty body signed over "{$ts}."
        $emptyBodyRequest = $this->createSignedRequest(
            $clientId,
            $secret,
            $timestamp,
            '',
            ServerAuthMiddleware::sign($timestamp, '', $secret)
        );
        $this->assertSame(200, $middleware->process($emptyBodyRequest, $handler)->getStatusCode());

        // Non-seekable Hyperf SwooleStream
        $swooleBody = '{"stream":"swoole"}';
        $swooleRequest = (new ServerRequest('POST', '/v1/idp/sync', [
            'Authorization' => 'Basic ' . base64_encode("{$clientId}:{$secret}"),
            GlobalConstants::X_TIMESTAMP_HEADER => $timestamp,
            GlobalConstants::X_SIGNATURE_HEADER => ServerAuthMiddleware::sign($timestamp, $swooleBody, $secret),
        ]))->withBody(new SwooleStream($swooleBody));

        $this->assertFalse($swooleRequest->getBody()->isSeekable());
        $this->assertSame(200, $middleware->process($swooleRequest, $handler)->getStatusCode());
    }

    public function testTimestampToleranceBoundaryAndInvalidFormats(): void
    {
        $clientId = 'idp-client';
        $secret = 'secret-time';
        $rawBody = '{"ping":true}';

        $this->setTestContainer([
            'IDP_SERVER_CLIENTS' => [$clientId => $secret],
        ]);
        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $handler = new ServerAuthTestHandler(static fn (): ResponseInterface => new Response(200));

        // +300s and -300s pass.
        foreach ([self::NOW + 300, self::NOW - 300] as $boundaryTs) {
            $ts = (string) $boundaryTs;
            $request = $this->createSignedRequest(
                $clientId,
                $secret,
                $ts,
                $rawBody,
                ServerAuthMiddleware::sign($ts, $rawBody, $secret)
            );
            $this->assertSame(200, $middleware->process($request, $handler)->getStatusCode());
        }

        // +301s and -301s fail with SERVER_AUTH_REQUEST_EXPIRED.
        foreach ([self::NOW + 301, self::NOW - 301] as $expiredTs) {
            $ts = (string) $expiredTs;
            $request = $this->createSignedRequest(
                $clientId,
                $secret,
                $ts,
                $rawBody,
                ServerAuthMiddleware::sign($ts, $rawBody, $secret)
            );
            $response = $middleware->process($request, $handler);
            $this->assertAuthError($response, AuthCode::SERVER_AUTH_REQUEST_EXPIRED->getCode());
        }

        // Missing or non-canonical timestamps fail with SERVER_AUTH_REQUEST_EXPIRED.
        $invalidTimestamps = ['', 'abc', '1700000000.5', '1e9', '-1700000000', '01700000000'];
        foreach ($invalidTimestamps as $invalidTs) {
            $headers = [
                'Authorization' => 'Basic ' . base64_encode("{$clientId}:{$secret}"),
                GlobalConstants::X_SIGNATURE_HEADER => ServerAuthMiddleware::sign($invalidTs, $rawBody, $secret),
            ];
            if ($invalidTs !== '') {
                $headers[GlobalConstants::X_TIMESTAMP_HEADER] = $invalidTs;
            }
            $request = new ServerRequest('POST', '/v1/idp/sync', $headers, $rawBody);
            $response = $middleware->process($request, $handler);
            $this->assertAuthError($response, AuthCode::SERVER_AUTH_REQUEST_EXPIRED->getCode());
        }
    }

    public function testInvalidAuthorizationHeadersAndCredentialsAreRejectedWithoutLeakingSecrets(): void
    {
        $clientId = 'idp-client';
        $secret = 'super-sensitive-secret-value';
        $rawBody = '{"k":"v"}';
        $ts = (string) self::NOW;

        $this->setTestContainer([
            'IDP_SERVER_CLIENTS' => [$clientId => $secret],
        ]);
        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $handler = new ServerAuthTestHandler(static fn (): ResponseInterface => throw new RuntimeException('Handler must not be called'));

        $badAuthHeaders = [
            null,
            '',
            'Bearer some-token',
            'Basic !!!not-base64!!!',
            'Basic ' . base64_encode('no-colon-here'),
            'Basic ' . base64_encode(':empty-client-id'),
            'Basic ' . base64_encode('empty-secret:'),
            'Basic ' . base64_encode('unknown-client:' . $secret),
            'Basic ' . base64_encode($clientId . ':wrong-secret'),
        ];

        foreach ($badAuthHeaders as $authHeader) {
            $headers = [
                GlobalConstants::X_TIMESTAMP_HEADER => $ts,
                GlobalConstants::X_SIGNATURE_HEADER => ServerAuthMiddleware::sign($ts, $rawBody, $secret),
            ];
            if ($authHeader !== null) {
                $headers['Authorization'] = $authHeader;
            }
            $request = new ServerRequest('POST', '/v1/idp/sync', $headers, $rawBody);
            $response = $middleware->process($request, $handler);
            $this->assertAuthError($response, AuthCode::SERVER_AUTH_INVALID_CREDENTIALS->getCode());
        }

        // Unconfigured systemConfig also rejects with SERVER_AUTH_INVALID_CREDENTIALS.
        $this->setTestContainer([]);
        $unconfiguredRequest = $this->createSignedRequest(
            $clientId,
            $secret,
            $ts,
            $rawBody,
            ServerAuthMiddleware::sign($ts, $rawBody, $secret)
        );
        $this->assertAuthError(
            $middleware->process($unconfiguredRequest, $handler),
            AuthCode::SERVER_AUTH_INVALID_CREDENTIALS->getCode()
        );

        $serializedLogs = json_encode($middleware->authLogs, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($secret, $serializedLogs);
        $this->assertStringNotContainsString('wrong-secret', $serializedLogs);
    }

    public function testInvalidSignaturesAreRejectedWithoutLeakingExpectedDigest(): void
    {
        $clientId = 'idp-client';
        $secret = 'super-sensitive-secret-value';
        $rawBody = '{"k":"v"}';
        $ts = (string) self::NOW;
        $expectedSig = ServerAuthMiddleware::sign($ts, $rawBody, $secret);

        $this->setTestContainer([
            'IDP_SERVER_CLIENTS' => [$clientId => $secret],
        ]);
        $middleware = new TestableServerAuthMiddleware(self::NOW);
        $handler = new ServerAuthTestHandler(static fn (): ResponseInterface => throw new RuntimeException('Handler must not be called'));

        $badSignatures = [
            null,
            '',
            substr($expectedSig, 7), // missing sha256= prefix
            'md5=' . str_repeat('a', 32),
            'sha256=not-hex-digest',
            'sha256=' . str_repeat('0', 64),
        ];

        foreach ($badSignatures as $sigHeader) {
            $headers = [
                'Authorization' => 'Basic ' . base64_encode("{$clientId}:{$secret}"),
                GlobalConstants::X_TIMESTAMP_HEADER => $ts,
            ];
            if ($sigHeader !== null) {
                $headers[GlobalConstants::X_SIGNATURE_HEADER] = $sigHeader;
            }
            $request = new ServerRequest('POST', '/v1/idp/sync', $headers, $rawBody);
            $response = $middleware->process($request, $handler);
            $this->assertAuthError($response, AuthCode::SERVER_AUTH_INVALID_SIGNATURE->getCode());
        }

        $serializedLogs = json_encode($middleware->authLogs, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($secret, $serializedLogs);
        $this->assertStringNotContainsString(substr($expectedSig, 7), $serializedLogs);
    }

    private function createSignedRequest(
        string $clientId,
        string $clientSecret,
        string $timestamp,
        string $rawBody,
        string $signature
    ): ServerRequest {
        return new ServerRequest('POST', '/v1/idp/sync', [
            'Content-Type' => 'application/json',
            'Authorization' => 'Basic ' . base64_encode("{$clientId}:{$clientSecret}"),
            GlobalConstants::X_TIMESTAMP_HEADER => $timestamp,
            GlobalConstants::X_SIGNATURE_HEADER => $signature,
        ], $rawBody);
    }

    private function assertAuthError(ResponseInterface $response, ?int $expectedCode): void
    {
        $this->assertSame(401, $response->getStatusCode());
        $payload = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($payload);
        $this->assertSame($expectedCode, $payload['code'] ?? null);
    }

    private function setTestContainer(array|string|null $systemConfig): void
    {
        $config = $this->createMock(ConfigInterface::class);
        $config->method('get')->willReturnCallback(static function (string $key, mixed $default = null) use ($systemConfig) {
            return $key === 'systemConfig' ? $systemConfig : $default;
        });

        $httpResponse = $this->createMock(HttpResponseInterface::class);
        $httpResponse->method('json')->willReturnCallback(static function (array $data): Response {
            return new Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            );
        });

        ApplicationContext::setContainer(new ServerAuthMiddlewareTestContainer($config, $httpResponse));
    }
}

final class TestableServerAuthMiddleware extends ServerAuthMiddleware
{
    public array $authLogs = [];

    public function __construct(private readonly int $fixedNow)
    {
    }

    protected function currentTimestamp(): int
    {
        return $this->fixedNow;
    }

    protected function logAuth(string $level, string $message, array $context): void
    {
        $this->authLogs[] = compact('level', 'message', 'context');
    }
}

final class ServerAuthTestHandler implements RequestHandlerInterface
{
    public function __construct(private readonly mixed $callback)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return ($this->callback)($request);
    }
}

final class ServerAuthMiddlewareTestContainer implements HyperfContainerInterface
{
    public function __construct(
        private readonly ConfigInterface $config,
        private readonly HttpResponseInterface $httpResponse
    ) {
    }

    public function get(string $id)
    {
        return match ($id) {
            ContainerInterface::class,
            HyperfContainerInterface::class => $this,
            ConfigInterface::class => $this->config,
            HttpResponseInterface::class => $this->httpResponse,
            default => throw new RuntimeException("Unexpected container entry: {$id}"),
        };
    }

    public function has(string $id): bool
    {
        return in_array($id, [
            ContainerInterface::class,
            HyperfContainerInterface::class,
            ConfigInterface::class,
            HttpResponseInterface::class,
        ], true);
    }

    public function make(string $name, array $parameters = [])
    {
        return $this->get($name);
    }

    public function set(string $name, $entry): void
    {
    }

    public function unbind(string $name): void
    {
    }

    public function define(string $name, $definition): void
    {
    }
}
