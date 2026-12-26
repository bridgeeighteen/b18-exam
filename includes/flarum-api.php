<?php

/**
 * Flarum API 兼容层：默认适配 Flarum 2.x，Legacy 模式保留 Flarum 1.x 与
 * “论坛账号 OAuth 免考 Matrix 通道礼仪测试”功能。
 *
 * 默认模式（FLARUM_LEGACY_MODE 未定义或为 false）：
 * - Flarum 2.x 内置 OAuth Provider（flarum/oauth-provider）：
 *   /oauth/authorize、/oauth/token、/oauth/userinfo、/oauth/revoke
 *   用户信息通过 OpenID Connect UserInfo 获取（sub / preferred_username / email）；
 * - FoF Doorman 3.x：POST /api/doorkeys；
 * - Flarum REST API 认证头：Authorization: Token <token>[; userId=<id>]。
 *
 * Legacy 模式（FLARUM_LEGACY_MODE = true，已弃用）：
 * - Flarum 1.x OAuth Center（FoskyM/flarum-oauth-center）：
 *   /oauth/authorize、/oauth/token、/api/user?access_token=...；
 * - FoF Doorman 2.x：POST /api/fof/doorkeys；
 * - 同时启用已弃用的“论坛账号 OAuth 免考 Matrix 通道礼仪测试”功能。
 * 启用 Legacy 模式后管理面板会显示警告，相关代码均标记为弃用。
 *
 * 注意：Flarum 2.x 模式下系统不实现 Matrix 通道的论坛账号 OAuth 免考。若希望论坛
 * 用户直接注册 Matrix 账号（绕过注册 Token / 礼仪测试），请在 MAS 的
 * upstream_oauth2 配置中直接对接 Flarum 2.x 的 OIDC 端点（见 docs/mas-oidc.md）。
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/version.php';

// 是否启用 Legacy 模式（Flarum 1.x API + Matrix 通道免考）
function flarumLegacyMode(): bool
{
    return defined('FLARUM_LEGACY_MODE') && (bool)FLARUM_LEGACY_MODE;
}

// 管理面板显示的 Legacy 模式警告文案
function flarumLegacyModeWarning(): string
{
    return '警告：当前已启用 Legacy 模式（FLARUM_LEGACY_MODE = true）。系统正在使用已弃用的 Flarum 1.x API 实现'
        . '（OAuth Center、FoF Doorman 2.x）以及 Matrix 通道免考功能（论坛账号 OAuth 免考礼仪测试）。'
        . '相关代码已标记为弃用，将自 2027 年 3 月起择期移除。请尽快迁移到 Flarum 2.x'
        . '（内置 OAuth Provider、FoF Doorman 3.x）然后将 FLARUM_LEGACY_MODE 设为 false。';
}

// 拼接 Flarum 站点地址（自动补齐 https:// 前缀）
function flarumForumUrl(string $path = ''): string
{
    $site = defined('API_SITE') ? (string)API_SITE : '';
    if (strpos($site, 'http://') !== 0 && strpos($site, 'https://') !== 0) {
        $site = 'https://' . $site;
    }
    return rtrim($site, '/') . $path;
}

// Flarum REST API 认证头。
// Flarum 2.x 使用数据库 api_keys 中的 API Key 时需以 `; userId=<id>` 指定操作者；
// 使用个人 developer access token 时可省略 userId（配置了 API_USER_ID 时附加也无妨）。
function flarumApiAuthorizationHeader(): string
{
    $token = defined('API_X_CSRF_TOKEN') ? (string)API_X_CSRF_TOKEN : '';
    $header = 'Authorization: Token ' . $token;
    if (defined('API_USER_ID') && (int)API_USER_ID > 0) {
        $header .= '; userId=' . (int)API_USER_ID;
    }
    return $header;
}

// FoF Doorman 创建邀请码端点路径。
// Flarum 2.x 对应 FoF Doorman 3.x：POST /api/doorkeys；
// Legacy（已弃用）对应 FoF Doorman 2.x：POST /api/fof/doorkeys。
function flarumDoormanEndpoint(): string
{
    if (flarumLegacyMode()) {
        /** @deprecated Legacy（Flarum 1.x / FoF Doorman 2.x）API 端点，仅保留用于兼容旧部署。 */
        return '/api/fof/doorkeys';
    }
    return '/api/doorkeys';
}
