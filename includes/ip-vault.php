<?php

// 管理面板明文 IP 展示用的本地加密映射：
// 数据库只保存 IP 的 SHA-256 哈希；本文件将「哈希 -> 明文 IP」映射使用 AES-256-GCM
// 加密后存放在服务器本地文件（默认 storage/ip_vault.php），仅管理员面板读取展示。
// 映射文件与密钥文件均以 PHP exit 语句开头，避免被 Web 服务器直接访问时泄露内容。

function ipVaultDir(): string
{
    if (defined('IP_VAULT_DIR') && is_string(IP_VAULT_DIR) && trim(IP_VAULT_DIR) !== '') {
        return rtrim(trim(IP_VAULT_DIR), '/\\');
    }
    return dirname(__DIR__) . '/storage';
}

function ipVaultEnsureDir(string $dir): bool
{
    if (is_dir($dir)) {
        return true;
    }
    return @mkdir($dir, 0750, true) || is_dir($dir);
}

function ipVaultFilePath(): string
{
    return ipVaultDir() . '/ip_vault.php';
}

function ipVaultKeyFilePath(): string
{
    return ipVaultDir() . '/ip_vault_key.php';
}

function ipVaultFilePrefix(): string
{
    return "<?php exit; ?>\n";
}

function ipVaultReadKeyFile(string $path): ?string
{
    if (!is_file($path)) {
        return null;
    }
    $content = @file_get_contents($path);
    if ($content === false) {
        return null;
    }
    $prefix = ipVaultFilePrefix();
    if (strpos($content, $prefix) === 0) {
        $content = substr($content, strlen($prefix));
    }
    $raw = base64_decode(trim($content), true);
    if ($raw === false || strlen($raw) !== 32) {
        return null;
    }
    return $raw;
}

// 读取或生成加密密钥（32 字节原始二进制）。
// 优先使用 config.php 中的 IP_VAULT_KEY；未配置时自动生成并保存在受保护的密钥文件中。
function ipVaultKey(): ?string
{
    if (defined('IP_VAULT_KEY') && is_string(IP_VAULT_KEY) && IP_VAULT_KEY !== '') {
        return hash('sha256', IP_VAULT_KEY, true);
    }

    $dir = ipVaultDir();
    if (!ipVaultEnsureDir($dir)) {
        error_log('IP 映射目录不可用：' . $dir);
        return null;
    }

    $path = ipVaultKeyFilePath();
    $existing = ipVaultReadKeyFile($path);
    if ($existing !== null) {
        return $existing;
    }

    $key = random_bytes(32);
    $payload = ipVaultFilePrefix() . base64_encode($key);
    $fh = @fopen($path, 'x');
    if ($fh === false) {
        // 可能被并发请求抢先创建
        $existing = ipVaultReadKeyFile($path);
        if ($existing !== null) {
            return $existing;
        }
        error_log('IP 映射密钥文件不可写或已损坏：' . $path);
        return null;
    }

    @chmod($path, 0600);
    $written = fwrite($fh, $payload);
    fflush($fh);
    fclose($fh);
    if ($written !== strlen($payload)) {
        @unlink($path);
        error_log('IP 映射密钥文件写入失败：' . $path);
        return null;
    }
    return $key;
}

function ipVaultHasCrypto(): bool
{
    return function_exists('openssl_encrypt') && function_exists('openssl_decrypt');
}

function ipVaultEncrypt(string $plaintext, string $key): ?string
{
    if (!ipVaultHasCrypto()) {
        error_log('IP 映射加密失败：OpenSSL 扩展不可用');
        return null;
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = @openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false || strlen($tag) !== 16) {
        error_log('IP 映射加密失败');
        return null;
    }
    return base64_encode($iv . $tag . $cipher);
}

function ipVaultDecrypt(string $encoded, string $key): ?string
{
    if (!ipVaultHasCrypto()) {
        return null;
    }
    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) < 28) {
        return null;
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = @openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? null : $plain;
}

// 解密并解析映射文件；文件不存在或为空时返回 []，损坏/密钥不匹配时返回 null
function ipVaultDecodeFile(string $content, string $key): ?array
{
    $prefix = ipVaultFilePrefix();
    if (strpos($content, $prefix) !== 0) {
        return null;
    }
    $encoded = trim(substr($content, strlen($prefix)));
    if ($encoded === '') {
        return [];
    }
    $json = ipVaultDecrypt($encoded, $key);
    if ($json === null) {
        return null;
    }
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        return null;
    }
    $map = [];
    foreach ($decoded as $hash => $ip) {
        if (is_string($hash) && is_string($ip) && isIpHash($hash)) {
            $map[strtolower($hash)] = $ip;
        }
    }
    return $map;
}

// 读取 哈希 -> 明文 IP 映射（同一请求内缓存，避免重复解密）
function ipVaultLoadMap(bool $fresh = false): array
{
    if (!$fresh && isset($GLOBALS['__ip_vault_cache']) && is_array($GLOBALS['__ip_vault_cache'])) {
        return $GLOBALS['__ip_vault_cache'];
    }

    $key = ipVaultKey();
    if ($key === null) {
        return [];
    }
    $path = ipVaultFilePath();
    if (!is_file($path)) {
        $GLOBALS['__ip_vault_cache'] = [];
        return [];
    }
    $content = @file_get_contents($path);
    if ($content === false) {
        return [];
    }
    $map = ipVaultDecodeFile($content, $key);
    if ($map === null) {
        error_log('IP 映射文件解密失败：' . $path);
        $map = [];
    }
    $GLOBALS['__ip_vault_cache'] = $map;
    return $map;
}

// 记录一次 哈希 -> 明文 IP 映射（文件锁定 + 原子重写内容，已存在则跳过）
function ipVaultRemember(string $hash, string $ip): bool
{
    $hash = strtolower(trim($hash));
    $ip = trim($ip);
    if (!isIpHash($hash) || $ip === '') {
        return false;
    }

    $key = ipVaultKey();
    if ($key === null) {
        return false;
    }
    $dir = ipVaultDir();
    if (!ipVaultEnsureDir($dir)) {
        error_log('IP 映射目录不可用：' . $dir);
        return false;
    }

    $path = ipVaultFilePath();
    $fh = @fopen($path, 'c+');
    if ($fh === false) {
        error_log('IP 映射文件不可写：' . $path);
        return false;
    }
    @chmod($path, 0600);

    $success = false;
    if (!flock($fh, LOCK_EX)) {
        fclose($fh);
        error_log('IP 映射文件加锁失败：' . $path);
        return false;
    }

    try {
        rewind($fh);
        $content = stream_get_contents($fh);
        if ($content === false) {
            throw new RuntimeException('read failed');
        }
        $map = $content === '' ? [] : ipVaultDecodeFile($content, $key);
        if ($map === null) {
            throw new RuntimeException('decrypt failed');
        }

        if (isset($map[$hash]) && $map[$hash] === $ip) {
            $GLOBALS['__ip_vault_cache'] = $map;
            $success = true;
        } else {
            $map[$hash] = $ip;
            $json = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new RuntimeException('encode failed');
            }
            $encoded = ipVaultEncrypt($json, $key);
            if ($encoded === null) {
                throw new RuntimeException('encrypt failed');
            }
            $payload = ipVaultFilePrefix() . $encoded;
            rewind($fh);
            if (!ftruncate($fh, 0)) {
                throw new RuntimeException('truncate failed');
            }
            $written = fwrite($fh, $payload);
            fflush($fh);
            if ($written !== strlen($payload)) {
                throw new RuntimeException('write failed');
            }
            $GLOBALS['__ip_vault_cache'] = $map;
            $success = true;
        }
    } catch (Throwable $e) {
        error_log('IP 映射保存失败：' . $e->getMessage());
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    return $success;
}

// 仅用于管理面板展示：将哈希还原为明文 IP；映射缺失或非哈希时原样返回
function revealIpFromVault(?string $value): ?string
{
    if ($value === null) {
        return null;
    }
    $trimmed = trim($value);
    if ($trimmed === '' || !isIpHash($trimmed)) {
        return $value;
    }
    $map = ipVaultLoadMap();
    $hash = strtolower($trimmed);
    return isset($map[$hash]) ? $map[$hash] : $value;
}

// 仅用于管理面板展示：递归还原审计详情中的 IP 哈希
function revealIpsInArray($value)
{
    if (!is_array($value)) {
        return $value;
    }
    foreach ($value as $key => $item) {
        if (is_array($item)) {
            if (in_array($key, ['ips', 'ip_addresses', 'ip_list'], true)) {
                foreach ($item as $index => $ipValue) {
                    if (is_scalar($ipValue)) {
                        $item[$index] = revealIpFromVault((string)$ipValue);
                    }
                }
                $value[$key] = $item;
            } else {
                $value[$key] = revealIpsInArray($item);
            }
        } elseif (is_string($key) && in_array($key, ['ip', 'client_ip', 'remote_addr', 'ip_address'], true) && is_scalar($item)) {
            $value[$key] = revealIpFromVault((string)$item);
        }
    }
    return $value;
}

// 仅用于管理面板展示：还原审计日志 detail JSON 中的 IP 明文
function revealIpsInAuditDetail(?string $detail): ?string
{
    if ($detail === null || $detail === '') {
        return $detail;
    }
    $decoded = json_decode($detail, true);
    if (!is_array($decoded)) {
        return $detail;
    }
    $revealed = revealIpsInArray($decoded);
    if ($revealed === $decoded) {
        return $detail;
    }
    $encoded = json_encode($revealed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $encoded === false ? $detail : $encoded;
}
