<?php

declare(strict_types=1);
/**
 * This file is part of tgkw-adc.
 *
 * @link     https://www.tgkw.com
 * @document https://hyperf.wiki
 */

namespace TgkwAdc\Helper;

use Exception;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Psr\Http\Message\ServerRequestInterface;
use TgkwAdc\Constants\Code\AuthCode;
use TgkwAdc\Constants\GlobalConstants;
use TgkwAdc\Exception\TokenException;
use TgkwAdc\Helper\Log\LogHelper;
use Throwable;

class JwtHelper
{
    private static ?string $sys_key = null;

    private static ?string $org_key = null;

    private static ?string $user_key = null;

    private static ?string $alg = 'HS256';

    public static function init(): void
    {
        if (self::$sys_key == null) {
            $systemCfg = cfg('systemConfig');
            if (is_string($systemCfg)) {
                $systemCfg = json_decode($systemCfg, true);
            }
            self::$sys_key = $systemCfg['JWT_SYSTEM_KEY'];
        }

        if (self::$org_key == null) {
            $systemCfg = cfg('systemConfig');
            if (is_string($systemCfg)) {
                $systemCfg = json_decode($systemCfg, true);
            }

            self::$org_key = $systemCfg['JWT_ORG_KEY'];
        }

        if (self::$user_key == null) {
            $systemCfg = cfg('systemConfig');
            if (is_string($systemCfg)) {
                $systemCfg = json_decode($systemCfg, true);
            }

            self::$user_key = $systemCfg['JWT_USER_KEY'] ?? $systemCfg['JWT_ORG_KEY'];
        }
    }

    /**
     * 生成 Token.
     */
    public static function createToken(string $type, array $payload = [], int $ttl = 3600): string
    {
        self::init();
        $issuedAt = time();
        $expire = $issuedAt + $ttl;

        $tokenPayload = array_merge($payload, [
            'iat' => $issuedAt,
            'exp' => $expire,
        ]);

        return JWT::encode($tokenPayload, self::getKey($type), self::$alg);
    }

    /**
     * 解析 Token.
     */
    public static function parseToken(string $type, string $token = ''): array
    {
        try {
            self::init();

            return (array) JWT::decode($token, new Key(self::getKey($type), self::$alg));
        } catch (Exception $e) {
            if ($e instanceof ExpiredException) {
                throw new TokenException(AuthCode::EXPIRED_TOKEN);
            }
            throw new TokenException(AuthCode::INVALID_TOKEN);
        }
    }

    /**
     * 解析 Token.
     */
    public static function getPayloadFromToken(string $token, string $type): array
    {
        try {
            self::init();
            return self::parseToken($type, token: $token);
        } catch (TokenException $e) {
            if ($e->getCode() === AuthCode::EXPIRED_TOKEN->getCode()) {
                LogHelper::info('Token 已过期');
                throw $e;
            }
            LogHelper::info('Token 无效');
            throw new TokenException(AuthCode::NEED_LOGIN);
        } catch (ExpiredException $e) {
            // 单独处理过期异常
            LogHelper::info('Token 已过期');
            throw new TokenException(AuthCode::EXPIRED_TOKEN);
        } catch (Exception $e) {
            // 所有其他异常统一视为无效令牌
            LogHelper::info('Token 无效');
            throw new TokenException(AuthCode::NEED_LOGIN);
        }
    }

    /**
     * Redis 中未命中 Token 时，区分「合法但已过期(400003)」与「非法/已失效(400001)」.
     */
    public static function classifyMissingRedisToken(
        string $token,
        string $type = GlobalConstants::ORG_TOKEN_TYPE
    ): AuthCode {
        if (trim($token) === '') {
            return AuthCode::NEED_LOGIN;
        }

        try {
            // 签名合法且未过期但 Redis 已删除（登出/踢下线/撤销），统一归类为未登录/已失效
            self::parseToken($type, token: $token);
            return AuthCode::NEED_LOGIN;
        } catch (Throwable $e) {
            return self::classifyAuthException($e);
        }
    }

    public static function classifyAuthException(Throwable $e): AuthCode
    {
        if ($e instanceof TokenException && $e->getCode() === AuthCode::EXPIRED_TOKEN->getCode()) {
            return AuthCode::EXPIRED_TOKEN;
        }

        return AuthCode::NEED_LOGIN;
    }

    public static function getTokenFromRequest(ServerRequestInterface $request, string $type)
    {
        self::init();

        $token_key = match ($type) {
            GlobalConstants::SYS_TOKEN_TYPE => GlobalConstants::SYS_TOKEN_KEY,
            GlobalConstants::USER_TOKEN_TYPE => GlobalConstants::USER_TOKEN_KEY,
            default => GlobalConstants::ORG_TOKEN_KEY,
        };

        $authHeader = $request->getHeaderLine($token_key);
        if (! $authHeader) {
            throw new TokenException(AuthCode::NEED_LOGIN);
        }
        if (! str_starts_with($authHeader, 'Bearer ')) {
            $authHeader = 'Bearer ' . $authHeader;
        }

        return substr($authHeader, 7);
    }

    private static function getKey(string $type): string
    {
        return match ($type) {
            GlobalConstants::SYS_TOKEN_TYPE => self::$sys_key,
            GlobalConstants::USER_TOKEN_TYPE => self::$user_key,
            default => self::$org_key,
        };
    }
}
