<?php

declare(strict_types=1);
/**
 * This file is part of tgkw-adc.
 *
 * @link     https://www.tgkw.com
 * @document https://hyperf.wiki
 */

namespace TgkwAdc\Middleware;

use Hyperf\Context\Context;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TgkwAdc\Constants\Code\AuthCode;
use TgkwAdc\Constants\GlobalConstants;
use TgkwAdc\Helper\ApiResponseHelper;
use TgkwAdc\Helper\Log\LogHelper;

use function abs;
use function base64_decode;
use function cfg;
use function count;
use function explode;
use function function_exists;
use function hash_equals;
use function hash_hmac;
use function is_array;
use function is_string;
use function json_decode;
use function preg_match;
use function strlen;
use function strtolower;
use function time;
use function trim;

/**
 * 服务端调用认证中间件（Basic 凭据校验 + 时间戳防重放 + HMAC-SHA256 请求体签名校验）.
 */
class ServerAuthMiddleware implements MiddlewareInterface
{
    public const TIMESTAMP_TOLERANCE_SECONDS = 300;

    public const SIGNATURE_PREFIX = 'sha256=';

    public const SYSTEM_CONFIG_CLIENTS_KEY = 'IDP_SERVER_CLIENTS';

    public const SYSTEM_CONFIG_CLIENT_ID_KEY = 'SRV_CLIENT_ID';

    public const SYSTEM_CONFIG_CLIENT_SECRET_KEY = 'SRV_CLIENT_SECRET';

    /**
     * 生成服务端请求签名头值（"sha256=" + hex(HMAC-SHA256(secret, timestamp + "." + rawBody))）.
     */
    public static function sign(string $timestamp, string $rawBody, string $clientSecret): string
    {
        return self::SIGNATURE_PREFIX . hash_hmac('sha256', $timestamp . '.' . $rawBody, $clientSecret);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $credentials = $this->parseBasicAuthorization($request->getHeaderLine('Authorization'));
        if ($credentials === null) {
            $this->logAuth('warning', '服务端认证失败：Authorization Basic 请求头缺失或格式无效', array_merge(
                $this->buildAuthLogContext($request),
                [
                    'stage' => 'authorization',
                    'reason' => 'basic_auth_missing_or_invalid',
                ]
            ));

            return $this->errorResponse(AuthCode::SERVER_AUTH_INVALID_CREDENTIALS);
        }

        [$clientId, $providedSecret] = $credentials;

        $clients = $this->resolveConfiguredClients();
        if ($clients === []) {
            $this->logAuth('warning', '服务端认证失败：未配置服务端调用凭据', array_merge(
                $this->buildAuthLogContext($request, $clientId),
                [
                    'stage' => 'config',
                    'reason' => 'clients_not_configured',
                ]
            ));

            return $this->errorResponse(AuthCode::SERVER_AUTH_INVALID_CREDENTIALS);
        }

        $expectedSecret = $clients[$clientId] ?? null;
        if ($expectedSecret === null) {
            $this->logAuth('warning', '服务端认证失败：未知的 client_id', array_merge(
                $this->buildAuthLogContext($request, $clientId),
                [
                    'stage' => 'credentials',
                    'reason' => 'unknown_client_id',
                ]
            ));

            return $this->errorResponse(AuthCode::SERVER_AUTH_INVALID_CREDENTIALS);
        }

        if (! hash_equals($expectedSecret, $providedSecret)) {
            $this->logAuth('warning', '服务端认证失败：client_secret 校验失败', array_merge(
                $this->buildAuthLogContext($request, $clientId),
                [
                    'stage' => 'credentials',
                    'reason' => 'client_secret_mismatch',
                ]
            ));

            return $this->errorResponse(AuthCode::SERVER_AUTH_INVALID_CREDENTIALS);
        }

        $timestampHeader = trim($request->getHeaderLine(GlobalConstants::X_TIMESTAMP_HEADER));
        if (! $this->isCanonicalDecimalTimestamp($timestampHeader)) {
            $this->logAuth('warning', '服务端认证失败：时间戳缺失或格式无效', array_merge(
                $this->buildAuthLogContext($request, $clientId),
                [
                    'stage' => 'timestamp',
                    'reason' => 'timestamp_missing_or_invalid',
                ]
            ));

            return $this->errorResponse(AuthCode::SERVER_AUTH_REQUEST_EXPIRED);
        }

        $requestTimestamp = (int) $timestampHeader;
        $serverTimestamp = $this->currentTimestamp();
        $skewSeconds = abs($serverTimestamp - $requestTimestamp);
        if ($skewSeconds > self::TIMESTAMP_TOLERANCE_SECONDS) {
            $this->logAuth('warning', '服务端认证失败：请求时间戳超出容忍偏差范围', array_merge(
                $this->buildAuthLogContext($request, $clientId),
                [
                    'stage' => 'timestamp',
                    'reason' => 'timestamp_expired',
                    'timestamp' => $requestTimestamp,
                    'server_time' => $serverTimestamp,
                    'skew_seconds' => $skewSeconds,
                ]
            ));

            return $this->errorResponse(AuthCode::SERVER_AUTH_REQUEST_EXPIRED);
        }

        $signatureHeader = trim($request->getHeaderLine(GlobalConstants::X_SIGNATURE_HEADER));
        if (preg_match('/^sha256=([0-9a-fA-F]{64})$/', $signatureHeader, $matches) !== 1) {
            $this->logAuth('warning', '服务端认证失败：签名请求头缺失或格式无效', array_merge(
                $this->buildAuthLogContext($request, $clientId),
                [
                    'stage' => 'signature',
                    'reason' => 'signature_missing_or_malformed',
                ]
            ));

            return $this->errorResponse(AuthCode::SERVER_AUTH_INVALID_SIGNATURE);
        }

        $rawBody = $this->getRawBody($request);
        $expectedDigest = hash_hmac('sha256', $timestampHeader . '.' . $rawBody, $expectedSecret);
        if (! hash_equals($expectedDigest, strtolower($matches[1]))) {
            $this->logAuth('warning', '服务端认证失败：请求体签名校验失败', array_merge(
                $this->buildAuthLogContext($request, $clientId),
                [
                    'stage' => 'signature',
                    'reason' => 'signature_mismatch',
                    'body_length' => strlen($rawBody),
                ]
            ));

            return $this->errorResponse(AuthCode::SERVER_AUTH_INVALID_SIGNATURE);
        }

        $clientContext = [
            'client_id' => $clientId,
            'timestamp' => $requestTimestamp,
        ];
        Context::set(GlobalConstants::SERVER_CLIENT_CONTEXT, $clientContext);
        $request = $request->withAttribute(GlobalConstants::SERVER_CLIENT_CONTEXT, $clientContext);

        $this->logAuth('info', '服务端认证成功', array_merge(
            $this->buildAuthLogContext($request, $clientId),
            [
                'stage' => 'completed',
                'reason' => 'authenticated',
                'timestamp' => $requestTimestamp,
                'body_length' => strlen($rawBody),
            ]
        ));

        return $handler->handle($request);
    }

    protected function currentTimestamp(): int
    {
        return time();
    }

    protected function logAuth(string $level, string $message, array $context): void
    {
        match ($level) {
            'info' => LogHelper::info($message, $context, filename: 'serverAuth'),
            'error' => LogHelper::error($message, $context, filename: 'serverAuth'),
            default => LogHelper::warning($message, $context, filename: 'serverAuth'),
        };
    }

    private function errorResponse(AuthCode $code): ResponseInterface
    {
        return ApiResponseHelper::error(
            message: (string) $code->getI18nMsg(),
            code: $code->getCode() ?? 401,
            httpStatusCode: 401
        );
    }

    /**
     * @return null|array{0: string, 1: string}
     */
    private function parseBasicAuthorization(string $header): ?array
    {
        $trimmed = trim($header);
        if ($trimmed === '' || preg_match('/^Basic\s+(\S+)$/i', $trimmed, $matches) !== 1) {
            return null;
        }

        $decoded = base64_decode($matches[1], true);
        if ($decoded === false || $decoded === '') {
            return null;
        }

        $parts = explode(':', $decoded, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$clientId, $clientSecret] = $parts;
        if ($clientId === '' || $clientSecret === '') {
            return null;
        }

        return [$clientId, $clientSecret];
    }

    /**
     * @return array<string, string>
     */
    private function resolveConfiguredClients(): array
    {
        $systemConfig = $this->getSystemConfig();
        if ($systemConfig === []) {
            return [];
        }

        $clients = [];
        $rawClients = $systemConfig[self::SYSTEM_CONFIG_CLIENTS_KEY] ?? null;
        if (is_string($rawClients)) {
            $decoded = json_decode($rawClients, true);
            $rawClients = is_array($decoded) ? $decoded : null;
        }

        if (is_array($rawClients)) {
            foreach ($rawClients as $key => $value) {
                if (is_string($key) && $key !== '' && is_string($value) && $value !== '') {
                    $clients[$key] = $value;
                    continue;
                }

                if (is_array($value)) {
                    $itemId = $value['client_id'] ?? null;
                    $itemSecret = $value['client_secret'] ?? null;
                    if (is_string($itemId) && $itemId !== '' && is_string($itemSecret) && $itemSecret !== '') {
                        $clients[$itemId] = $itemSecret;
                    }
                }
            }
        }

        $singleId = $systemConfig[self::SYSTEM_CONFIG_CLIENT_ID_KEY] ?? null;
        $singleSecret = $systemConfig[self::SYSTEM_CONFIG_CLIENT_SECRET_KEY] ?? null;
        if (is_string($singleId) && $singleId !== '' && is_string($singleSecret) && $singleSecret !== '') {
            $clients[$singleId] ??= $singleSecret;
        }

        return $clients;
    }

    /**
     * @return array<string, mixed>
     */
    private function getSystemConfig(): array
    {
        $systemConfig = function_exists('cfg') ? cfg('systemConfig') : null;
        if (is_string($systemConfig)) {
            $decoded = json_decode($systemConfig, true);
            $systemConfig = is_array($decoded) ? $decoded : null;
        }

        return is_array($systemConfig) ? $systemConfig : [];
    }

    private function isCanonicalDecimalTimestamp(string $value): bool
    {
        if ($value === '' || preg_match('/^\d+$/', $value) !== 1) {
            return false;
        }

        return (string) (int) $value === $value;
    }

    private function getRawBody(ServerRequestInterface $request): string
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $rawBody = $body->getContents();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $rawBody;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAuthLogContext(ServerRequestInterface $request, ?string $clientId = null): array
    {
        return [
            'trace_id' => Context::get('trace_id'),
            'client_ip' => Context::get('client_ip')
                ?: $request->getHeaderLine('X-Forwarded-For')
                ?: $request->getHeaderLine('X-Real-IP'),
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'user_agent' => Context::get('user_agent') ?: $request->getHeaderLine('User-Agent'),
            'client_id' => $clientId,
            'authorization_present' => $request->getHeaderLine('Authorization') !== '',
            'timestamp_header_present' => $request->getHeaderLine(GlobalConstants::X_TIMESTAMP_HEADER) !== '',
            'signature_header_present' => $request->getHeaderLine(GlobalConstants::X_SIGNATURE_HEADER) !== '',
        ];
    }
}
