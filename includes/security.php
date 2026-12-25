<?php

require_once __DIR__ . '/ip-vault.php';

function initSecurity(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function sendSecurityHeaders(): void
{
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://challenges.cloudflare.com; frame-src 'self' https://challenges.cloudflare.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self';");
}

function getClientIP(): string
{
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return trim($ips[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
}

// 将 IP 地址规范化为标准文本（IPv6 使用压缩形式），无法解析时原样返回（去首尾空白）
function normalizeIpAddress(string $ip): string
{
    $ip = trim($ip);
    $packed = @inet_pton($ip);
    return $packed !== false ? (string)inet_ntop($packed) : $ip;
}

// 判断字符串是否为数据库中保存的 SHA-256 哈希（64 位十六进制）
function isIpHash(string $value): bool
{
    return preg_match('/^[0-9a-fA-F]{64}$/', $value) === 1;
}

// 计算 IP 地址的 SHA-256 哈希：结果只取决于规范化后的 IP，与产生时间无关
function hashIpAddress(string $ip): string
{
    return hash('sha256', normalizeIpAddress($ip));
}

// 写入数据库前统一处理 IP：已是哈希则原样保留（转小写），否则计算 SHA-256 哈希
function hashIpForStorage(string $ip): string
{
    $ip = trim($ip);
    if (isIpHash($ip)) {
        return strtolower($ip);
    }
    return hashIpAddress($ip);
}

// 计算 IP 哈希并同时写入本地加密映射文件（仅用于即将保存到数据库的 IP）
function rememberIpForStorage(string $ip): string
{
    $ip = trim($ip);
    if ($ip === '') {
        return '';
    }
    if (isIpHash($ip)) {
        return strtolower($ip);
    }
    $hash = hashIpForStorage($ip);
    $plain = normalizeIpAddress($ip);
    if ($plain !== '') {
        ipVaultRemember($hash, $plain);
    }
    return $hash;
}

// 处理数据库中已存储的 IP 字段（兼容历史明文 IP，迁移时幂等并记录加密映射）
function hashStoredIp(?string $ip): ?string
{
    if ($ip === null) {
        return null;
    }
    $trimmed = trim($ip);
    if ($trimmed === '') {
        return $ip;
    }
    if (isIpHash($trimmed)) {
        return strtolower($trimmed);
    }
    return rememberIpForStorage($trimmed);
}

// 递归清理审计详情中的 IP 信息：ips 数组 / ip 字段统一转换为哈希
function sanitizeAuditDetail($detail)
{
    if (!is_array($detail)) {
        return $detail;
    }

    foreach ($detail as $key => $value) {
        if (is_array($value)) {
            if (in_array($key, ['ips', 'ip_addresses', 'ip_list'], true)) {
                $hashes = [];
                foreach ($value as $item) {
                    if (!is_scalar($item)) {
                        continue;
                    }
                    $hash = hashStoredIp((string)$item);
                    if ($hash !== null && $hash !== '' && !in_array($hash, $hashes, true)) {
                        $hashes[] = $hash;
                    }
                }
                $detail[$key] = $hashes;
            } else {
                $detail[$key] = sanitizeAuditDetail($value);
            }
        } elseif (is_string($key) && in_array($key, ['ip', 'client_ip', 'remote_addr', 'ip_address'], true) && is_scalar($value)) {
            $detail[$key] = hashStoredIp((string)$value);
        }
    }

    return $detail;
}

// 规范化审计日志行的 IP 与详情字段，返回 ['ip' => ..., 'detail' => ..., 'changed' => bool]
function normalizeAuditLogFields(?string $ip, ?string $detail): array
{
    $newIp = hashStoredIp($ip);
    $newDetail = $detail;

    if ($detail !== null && $detail !== '') {
        $decoded = json_decode($detail, true);
        if (is_array($decoded)) {
            $sanitized = sanitizeAuditDetail($decoded);
            if ($sanitized !== $decoded) {
                $newDetail = json_encode($sanitized, JSON_UNESCAPED_UNICODE);
            }
        }
    }

    return [
        'ip' => $newIp,
        'detail' => $newDetail,
        'changed' => $newIp !== $ip || $newDetail !== $detail,
    ];
}

function generateCSRFToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validateCSRFToken(?string $token): bool
{
    return isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token ?? '');
}
