<?php

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/security.php';

if (DB_TIMEZONE_LOCK) {
} else {
    date_default_timezone_set(PHP_TIMEZONE);
}

// Establish database connection
function connectToDatabase()
{
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }
    return $conn;
}

// Close the database connection
function closeDatabaseConnection($conn)
{
    $conn->close();
}

const IP_HASH_MIGRATION_NAME = 'ip_hash_only_v1';

// 将历史数据中可能存在的明文 IP 地址转为哈希（幂等）。
// 覆盖 audit_log（ip 及 detail 中的 ips）、blacklist.ips 与 api_rate_limits.bucket。
function migrateLegacyIpAddresses(PDO $db): void
{
    $canTrack = true;
    try {
        $stmt = $db->prepare('SELECT 1 FROM `schema_migrations` WHERE `name` = ?');
        $stmt->execute([IP_HASH_MIGRATION_NAME]);
        if ($stmt->fetchColumn() !== false) {
            return;
        }
    } catch (Throwable $e) {
        try {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS `schema_migrations` ('
                . '`name` varchar(191) NOT NULL,'
                . '`applied_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . 'PRIMARY KEY (`name`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
        } catch (Throwable $e2) {
            $canTrack = false;
            error_log('IP 哈希迁移标记表不可用：' . $e2->getMessage());
        }
    }

    // 1. 审计日志：ip 字段与 detail JSON 中的 ips
    $lastId = 0;
    while (true) {
        $stmt = $db->prepare('SELECT id, ip, detail FROM audit_log WHERE id > ? AND (ip IS NOT NULL OR detail IS NOT NULL) ORDER BY id ASC LIMIT 500');
        $stmt->execute([$lastId]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            break;
        }
        foreach ($rows as $row) {
            $lastId = (int)$row['id'];
            $fields = normalizeAuditLogFields(
                $row['ip'] !== null ? (string)$row['ip'] : null,
                $row['detail'] !== null ? (string)$row['detail'] : null
            );
            if ($fields['changed']) {
                $db->prepare('UPDATE audit_log SET ip = ?, detail = ? WHERE id = ?')
                    ->execute([$fields['ip'], $fields['detail'], $lastId]);
            }
        }
        if (count($rows) < 500) {
            break;
        }
    }

    // 2. 黑名单 IP 列表（JSON 数组）
    $lastId = 0;
    while (true) {
        $stmt = $db->prepare('SELECT id, ips FROM blacklist WHERE id > ? ORDER BY id ASC LIMIT 200');
        $stmt->execute([$lastId]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            break;
        }
        foreach ($rows as $row) {
            $lastId = (int)$row['id'];
            $raw = $row['ips'];
            if ($raw === null || trim((string)$raw) === '') {
                $decoded = [];
            } else {
                $decoded = json_decode((string)$raw, true);
                if (is_string($decoded) && trim($decoded) !== '') {
                    $decoded = [trim($decoded)];
                } elseif (!is_array($decoded)) {
                    continue;
                }
            }
            $hashes = [];
            foreach ($decoded as $value) {
                if (!is_scalar($value)) {
                    continue;
                }
                $hash = hashStoredIp((string)$value);
                if ($hash !== null && $hash !== '' && !in_array($hash, $hashes, true)) {
                    $hashes[] = $hash;
                }
            }
            $newJson = json_encode($hashes, JSON_UNESCAPED_UNICODE);
            if ($newJson !== $raw) {
                $db->prepare('UPDATE blacklist SET ips = ?, updated_at = updated_at WHERE id = ?')
                    ->execute([$newJson, $lastId]);
            }
        }
        if (count($rows) < 200) {
            break;
        }
    }

    // 3. API 限流桶：ip:<明文> → ip:<哈希>
    $buckets = $db->query("SELECT bucket FROM api_rate_limits WHERE bucket LIKE 'ip:%'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($buckets as $bucket) {
        $bucket = (string)$bucket;
        $suffix = substr($bucket, 3);
        if (isIpHash($suffix)) {
            continue;
        }
        $newBucket = 'ip:' . hashIpForStorage($suffix);
        if ($newBucket === $bucket) {
            continue;
        }
        $stmt = $db->prepare('SELECT 1 FROM api_rate_limits WHERE bucket = ?');
        $stmt->execute([$newBucket]);
        if ($stmt->fetchColumn() !== false) {
            $db->prepare('DELETE FROM api_rate_limits WHERE bucket = ?')->execute([$bucket]);
        } else {
            $db->prepare('UPDATE api_rate_limits SET bucket = ? WHERE bucket = ?')->execute([$newBucket, $bucket]);
        }
    }

    if ($canTrack) {
        try {
            $db->prepare('INSERT IGNORE INTO `schema_migrations` (`name`) VALUES (?)')
                ->execute([IP_HASH_MIGRATION_NAME]);
        } catch (Throwable $e) {
            error_log('写入 IP 哈希迁移标记失败：' . $e->getMessage());
        }
    }
}

// Establish a shared PDO connection (for admin panel and API)
// $throwOnFailure 为 true 时连接失败抛出 PDOException（供 API 健康检查等场景自行处理），否则直接输出错误并终止脚本
function getPDO(bool $throwOnFailure = false): PDO
{
    static $pdo = null;
    static $ipMigrationChecked = false;

    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            error_log("数据库连接失败：" . $e->getMessage());
            if ($throwOnFailure || defined('API_REQUEST')) {
                throw $e;
            }
            die("数据库连接失败。如果问题依旧存在，请稍后重试。");
        }
    }

    if (!$ipMigrationChecked) {
        $ipMigrationChecked = true;
        try {
            migrateLegacyIpAddresses($pdo);
        } catch (Throwable $e) {
            error_log('历史 IP 哈希迁移失败：' . $e->getMessage());
        }
    }

    return $pdo;
}
