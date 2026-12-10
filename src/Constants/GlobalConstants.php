<?php

declare(strict_types=1);
/**
 * This file is part of tgkw-adc.
 *
 * @link     https://www.tgkw.com
 * @document https://hyperf.wiki
 */

namespace TgkwAdc\Constants;

class GlobalConstants
{
    public const ORG_TOKEN_TYPE = 'ORG'; // 客户端令牌类型标识

    public const ORG_TOKEN_KEY = 'Org-Token'; // 客户端令牌标识

    public const ORG_TOKEN_REDIS_KEY_PREFIX = 'user_token:token:'; // 客户端令牌缓存标识

    public const ORG_TOKEN_REDIS_SET_KEY_PREFIX = 'user_token:token_key:'; //  token 集合 标识

    public const ORG_REFRESH_TOKEN_REDIS_KEY = 'user_refresh_token:'; // 客户端刷新令牌缓存标识

    public const SYS_TOKEN_TYPE = 'SYS'; // 系统总后台令牌类型标识

    public const SYS_TOKEN_KEY = 'System-Token'; // 系统总后台令牌标识

    public const SYS_TOKEN_REDIS_KEY_PREFIX = 'admin_token:'; // 系统总后台令牌缓存标识

    public const SYS_TOKEN_REDIS_SET_KEY_PREFIX = 'admin_token:'; // 系统总后台令牌缓存标识

    public const ORG_USER_CONTEXT = 'nowUser'; // 协程上下文中客户端当前用户

    public const USER_TOKEN_TYPE = 'USER'; // 基础用户令牌类型标识（仅认证，不校验租户/权限）

    public const USER_TOKEN_KEY = 'User-Token'; // 基础用户令牌标识

    public const BASE_USER_CONTEXT = 'baseUser'; // 协程上下文中基础用户（仅 token 认证）

    public const SYS_ADMIN_CONTEXT = 'nowSystemAdmin'; // 协程上下文中系统总后台当前管理员

    public const SERVER_CLIENT_CONTEXT = 'serverClient'; // 协程上下文中服务端签名认证客户端信息

    public const X_TIMESTAMP_HEADER = 'X-Timestamp'; // 服务端签名认证时间戳请求头

    public const X_SIGNATURE_HEADER = 'X-Signature'; // 服务端签名认证签名请求头

    public const IS_CURRENT_TENANT_MAIN_ADMIN = 'is_current_tenant_main_admin'; // 协程上下文中标识当前用户是否是当前租户的主管理员

    public const CURRENT_TENANT_ID = 'current_tenant_id'; // 协程上下文中标识当前用户的当前租户ID

    public const OBJECT_KEY_PREFIX = 'tgkwfile';
}
