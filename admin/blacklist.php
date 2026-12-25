<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/api.php';
require_once __DIR__ . '/../includes/admin-data.php';
require_once __DIR__ . '/../includes/blacklist.php';
require_once __DIR__ . '/auth.php';

initSecurity();
sendSecurityHeaders();

$admin = requireAdmin();
$pdo = getPDO();

$message = isset($_GET['msg']) ? trim((string)$_GET['msg']) : '';
$error = isset($_GET['err']) ? trim((string)$_GET['err']) : '';

$editing = isset($_GET['edit']) ? getBlacklistEntry(max(1, (int)$_GET['edit'])) : null;

// 表单回显数据：编辑时显示条目当前值，校验失败时保留刚才填写的内容
$formFromEditing = function (?array $entry): array {
    if ($entry === null) {
        return ['email' => '', 'ips' => '', 'reason' => ''];
    }
    return [
        'email' => (string)$entry['email'],
        'ips' => implode("\n", array_map('revealIpFromVault', $entry['ips'])),
        'reason' => (string)($entry['reason'] ?? ''),
    ];
};
$form = $formFromEditing($editing);

// 创建条目（服务端处理，JavaScript 可用时由 admin.js 通过 API 异步提交）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['blacklist_action']) && $_POST['blacklist_action'] === 'create') {
    $postedForm = [
        'email' => trim((string)($_POST['email'] ?? '')),
        'ips' => trim((string)($_POST['ips'] ?? '')),
        'reason' => trim((string)($_POST['reason'] ?? '')),
    ];
    if (!validateCSRFToken($_POST['csrf_token'] ?? null)) {
        $form = $postedForm;
        $error = 'CSRF 验证失败，请刷新页面后重试。';
    } else {
        $email = $postedForm['email'];
        $reason = $postedForm['reason'];
        $ipsInput = validateBlacklistIpsInput(splitBlacklistIpsInput($postedForm['ips']));

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $form = $postedForm;
            $error = '电子邮箱地址格式不正确。';
        } elseif (isset($ipsInput['error'])) {
            $form = $postedForm;
            $error = $ipsInput['error'];
        } else {
            $ips = $ipsInput['ips'];
            $result = createBlacklistEntry($email, $ips, $reason);
            if (isset($result['error'])) {
                $form = $postedForm;
                $error = $result['error'];
            } else {
                auditLog($pdo, $admin['identity_label'], 'blacklist:create', '黑名单：' . strtolower($email), ['ips' => normalizeBlacklistIps($ips), 'reason' => $reason !== '' ? $reason : null]);
                $message = '黑名单条目已创建。';
                $form = $formFromEditing(null);
            }
        }
    }
}

// 更新条目（服务端处理）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['blacklist_action'], $_POST['blacklist_id']) && $_POST['blacklist_action'] === 'update') {
    $entryId = max(1, (int)$_POST['blacklist_id']);
    $entry = getBlacklistEntry($entryId);
    if ($entry !== null) {
        $editing = $entry;
    }
    $postedForm = [
        'email' => $entry !== null ? (string)$entry['email'] : '',
        'ips' => trim((string)($_POST['ips'] ?? '')),
        'reason' => trim((string)($_POST['reason'] ?? '')),
    ];
    if (!validateCSRFToken($_POST['csrf_token'] ?? null)) {
        $form = $postedForm;
        $error = 'CSRF 验证失败，请刷新页面后重试。';
    } else {
        $reason = $postedForm['reason'];
        $ipsInput = validateBlacklistIpsInput(splitBlacklistIpsInput($postedForm['ips']));

        if ($entry === null) {
            $error = '黑名单条目不存在。';
        } elseif (isset($ipsInput['error'])) {
            $form = $postedForm;
            $error = $ipsInput['error'];
        } else {
            $ips = $ipsInput['ips'];
            updateBlacklistEntry($entryId, $ips, $reason);
            auditLog($pdo, $admin['identity_label'], 'blacklist:update', '黑名单：' . $entry['email'], ['ips' => normalizeBlacklistIps($ips), 'reason' => $reason !== '' ? $reason : null]);
            $message = '黑名单条目已更新。';
            $editing = getBlacklistEntry($entryId);
            $form = $formFromEditing($editing);
        }
    }
}

// 删除条目（服务端处理）
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['blacklist_action'], $_POST['blacklist_id']) && $_POST['blacklist_action'] === 'delete') {
    if (!validateCSRFToken($_POST['csrf_token'] ?? null)) {
        $error = 'CSRF 验证失败，请刷新页面后重试。';
    } else {
        $entryId = max(1, (int)$_POST['blacklist_id']);
        $entry = getBlacklistEntry($entryId);
        if ($entry === null) {
            $error = '黑名单条目不存在。';
        } else {
            deleteBlacklistEntry($entryId);
            auditLog($pdo, $admin['identity_label'], 'blacklist:delete', '黑名单：' . $entry['email']);
            $message = '黑名单条目已删除。';
            if ($editing !== null && (int)$editing['id'] === $entryId) {
                $editing = null;
                $form = $formFromEditing(null);
            }
        }
    }
}

$page = max(1, (int)($_GET['page'] ?? 1));
$data = listBlacklistEntries(['q' => trim((string)($_GET['q'] ?? ''))], $page, 20);

$queryString = function (array $overrides) use ($data) {
    $params = array_merge(['q' => trim((string)($_GET['q'] ?? ''))], $overrides);
    return http_build_query(array_filter($params, function ($v) {
        return $v !== '';
    }));
};
?>
<!DOCTYPE html>
<html lang="zh-CN">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>黑名单 - 十八桥社区入站测试系统</title>
    <link rel="stylesheet" href="../vendor/twbs/bootstrap/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="../views/assets/css/noto-face.css">
    <link rel="stylesheet" href="../views/assets/css/tokens.css">
    <meta name="csrf-token" content="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
</head>
<?php require './views/nav.php'; ?>
<div class="page">
    <h1 class="page-title">黑名单</h1>
    <p class="page-subtitle">被拉黑的邮箱或 IP 地址无法开始或提交测试。数据库中的 IP 地址仅以 SHA-256 哈希形式存储，管理面板通过服务器本地加密映射显示明文（映射缺失时回退显示哈希）。命中黑名单时，系统会先经安全验证页采集设备信息（UA / 位置；检测次数超过 3 次时强制尝试采集 IMEI，仅存哈希）并安全记录，随后才拦截请求。检测到被拉黑邮箱时，系统还会自动记录访问者 IP 哈希并累计检测次数。</p>

    <?php if ($message !== '') : ?>
        <div class="alert alert-success mt-3" role="alert"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>
    <?php if ($error !== '') : ?>
        <div class="alert alert-danger mt-3" role="alert"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <div class="row g-3 mt-2">
        <div class="col-md-5">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title"><?php echo $editing !== null ? '编辑条目' : '新建条目'; ?></h5>
                    <div id="blacklist-form-feedback"></div>
                    <form method="post" action="blacklist.php<?php echo $editing !== null ? '?edit=' . (int)$editing['id'] : ''; ?>" id="blacklist-form">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
                        <input type="hidden" name="blacklist_action" value="<?php echo $editing !== null ? 'update' : 'create'; ?>">
                        <?php if ($editing !== null) : ?>
                            <input type="hidden" name="blacklist_id" value="<?php echo (int)$editing['id']; ?>">
                            <div class="form-section">
                                <label for="email" class="form-label">邮箱</label>
                                <input type="email" class="form-control" id="email" value="<?php echo htmlspecialchars($form['email']); ?>" disabled>
                                <small class="form-text">邮箱作为条目主键，创建后不可修改。</small>
                            </div>
                        <?php else : ?>
                            <div class="form-section">
                                <label for="email" class="form-label">邮箱 <span class="text-danger">*</span></label>
                                <input type="email" class="form-control" id="email" name="email" maxlength="254" placeholder="被拉黑的邮箱地址" value="<?php echo htmlspecialchars($form['email']); ?>" required>
                            </div>
                        <?php endif; ?>
                        <div class="form-section">
                            <label for="ips" class="form-label">IP 地址（可选）</label>
                            <textarea class="form-control" id="ips" name="ips" rows="4" placeholder="每行一个，或使用逗号分隔，支持多个 IP；留空表示仅匹配邮箱"><?php echo htmlspecialchars($form['ips']); ?></textarea>
                            <small class="form-text">IPv4 / IPv6 均可，提交后仅以 SHA-256 哈希存库；管理面板通过本地加密映射显示明文（映射缺失时显示哈希）。留空则仅匹配邮箱；检测到被拉黑邮箱时系统会自动补充其访问 IP。</small>
                        </div>
                        <div class="form-section">
                            <label for="reason" class="form-label">原因</label>
                            <input type="text" class="form-control" id="reason" name="reason" maxlength="255" value="<?php echo htmlspecialchars($form['reason']); ?>" placeholder="可选">
                        </div>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary flex-grow-1"><?php echo $editing !== null ? '保存修改' : '创建'; ?></button>
                            <?php if ($editing !== null) : ?>
                                <a class="btn btn-outline-secondary" href="blacklist.php">取消</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>
            <?php if ($editing !== null) : ?>
            <div class="card mt-3">
                <div class="card-body">
                    <h5 class="card-title">设备记录</h5>
                    <p class="card-text text-muted small">命中黑名单时由安全验证页自动采集，仅按邮箱条目关联查看，不支持手动管理。</p>
                    <?php if ($editing['devices'] === []) : ?>
                        <p class="text-muted mb-0">暂无设备记录</p>
                    <?php else : ?>
                        <div class="table-responsive">
                            <table class="table table-sm mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">UA</th>
                                        <th scope="col">位置</th>
                                        <th scope="col">IMEI</th>
                                        <th scope="col">首次出现</th>
                                        <th scope="col">最近出现</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($editing['devices'] as $device) : ?>
                                        <tr>
                                            <td><code class="text-break small"><?php echo htmlspecialchars($device['ua']); ?></code></td>
                                            <td>
                                                <?php if (is_array($device['location']) && isset($device['location']['latitude'], $device['location']['longitude'])) : ?>
                                                    <span class="badge bg-light text-dark border font-monospace"><?php echo htmlspecialchars(number_format((float)$device['location']['latitude'], 4)); ?>, <?php echo htmlspecialchars(number_format((float)$device['location']['longitude'], 4)); ?></span>
                                                    <?php if (isset($device['location']['accuracy']) && $device['location']['accuracy'] !== null) : ?>
                                                        <small class="text-muted">±<?php echo htmlspecialchars((string)round((float)$device['location']['accuracy'])); ?>m</small>
                                                    <?php endif; ?>
                                                <?php else : ?>
                                                    <span class="text-muted">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo $device['imei_captured'] ? '<span class="badge bg-success">已采集</span>' : '<span class="badge bg-light text-dark border">未采集</span>'; ?></td>
                                            <td class="small"><?php echo htmlspecialchars($device['first_seen_at']); ?></td>
                                            <td class="small"><?php echo htmlspecialchars($device['last_seen_at']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <div class="col-md-7">
            <form method="get" action="blacklist.php" class="row g-2 align-items-end mb-3">
                <div class="col-auto">
                    <label for="q" class="visually-hidden">关键词</label>
                    <input type="text" class="form-control" id="q" name="q" placeholder="邮箱 / 原因" value="<?php echo htmlspecialchars($_GET['q'] ?? ''); ?>">
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary">筛选</button>
                </div>
                <div class="col-auto">
                    <a class="btn btn-outline-secondary" href="blacklist.php">重置</a>
                </div>
            </form>
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title">条目列表</h5>
                    <div class="table-responsive">
                        <table class="table mb-0">
                            <thead>
                                <tr>
                                    <th scope="col">ID</th>
                                    <th scope="col">邮箱</th>
                                    <th scope="col">IP 地址</th>
                                    <th scope="col">检测次数</th>
                                    <th scope="col">设备</th>
                                    <th scope="col">原因</th>
                                    <th scope="col">创建时间</th>
                                    <th scope="col">操作</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($data['items'] === []) : ?>
                                    <tr><td colspan="8" class="text-muted">暂无条目</td></tr>
                                <?php else : ?>
                                    <?php foreach ($data['items'] as $entry) : ?>
                                        <tr>
                                            <th scope="row"><?php echo (int)$entry['id']; ?></th>
                                            <td><?php echo htmlspecialchars($entry['email']); ?></td>
                                            <td>
                                                <?php if ($entry['ips'] === []) : ?>
                                                    <span class="text-muted">—</span>
                                                <?php else : ?>
                                                    <?php foreach ($entry['ips'] as $ipHash) : ?>
                                                        <span class="badge bg-light text-dark border font-monospace text-break"><?php echo htmlspecialchars((string)revealIpFromVault($ipHash)); ?></span>
                                                    <?php endforeach; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td><span class="badge bg-<?php echo (int)$entry['detection_count'] > 0 ? 'warning' : 'light text-dark border'; ?>"><?php echo (int)$entry['detection_count']; ?></span></td>
                                            <td>
                                                <?php if ($entry['devices'] === []) : ?>
                                                    <span class="text-muted">—</span>
                                                <?php else : ?>
                                                    <a class="badge bg-light text-dark border text-decoration-none" href="?edit=<?php echo (int)$entry['id']; ?>"><?php echo count($entry['devices']); ?> 台</a>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo $entry['reason'] !== null ? htmlspecialchars($entry['reason']) : '—'; ?></td>
                                            <td><?php echo htmlspecialchars($entry['created_at']); ?></td>
                                            <td class="text-nowrap">
                                                <a class="btn btn-sm btn-outline-secondary" href="?edit=<?php echo (int)$entry['id']; ?>">编辑</a>
                                                <form method="post" action="blacklist.php" class="d-inline js-blacklist-delete" onsubmit="return confirm('确定要删除该黑名单条目吗？删除后无法恢复。');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateCSRFToken()); ?>">
                                                    <input type="hidden" name="blacklist_action" value="delete">
                                                    <input type="hidden" name="blacklist_id" value="<?php echo (int)$entry['id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">删除</button>
                                                </form>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <?php if ($data['pages'] > 1) : ?>
                        <nav class="mt-3" aria-label="分页">
                            <ul class="pagination mb-0">
                                <?php for ($i = 1; $i <= $data['pages']; $i++) : ?>
                                    <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>">
                                        <a class="page-link" href="?<?php echo htmlspecialchars($queryString(['page' => $i])); ?>"><?php echo $i; ?></a>
                                    </li>
                                <?php endfor; ?>
                            </ul>
                        </nav>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php require './views/footer.php'; ?>
