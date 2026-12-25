(function () {
    'use strict';

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function apiRequest(method, path, params) {
        method = method || 'GET';
        var url = '../api/index.php/v1' + path;
        var options = {
            method: method,
            credentials: 'same-origin'
        };

        var query = Object.keys(params || {}).filter(function (k) {
            return params[k] !== '' && params[k] !== null && params[k] !== undefined;
        }).map(function (k) {
            return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]);
        }).join('&');

        if (method === 'GET' || method === 'DELETE') {
            if (query) {
                url += (url.indexOf('?') === -1 ? '?' : '&') + query;
            }
            if (method === 'DELETE') {
                options.headers = {
                    'X-CSRF-Token': csrfToken()
                };
            }
        } else {
            options.headers = {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken()
            };
            options.body = JSON.stringify(params || {});
        }

        return fetch(url, options).catch(function () {
            throw new Error('网络请求失败，请检查网络连接后重试。');
        }).then(function (response) {
            if (response.status === 204) {
                return null;
            }
            return response.text().then(function (text) {
                var payload = null;
                if (text) {
                    try {
                        payload = JSON.parse(text);
                    } catch (error) {
                        payload = null;
                    }
                }
                if (!response.ok || !payload || !payload.ok) {
                    var message = payload && payload.data && payload.data.error && payload.data.error.message
                        ? payload.data.error.message
                        : '请求失败（HTTP ' + response.status + '）。';
                    throw new Error(message);
                }
                return payload.data;
            });
        });
    }

    function setFormBusy(form, busy) {
        form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function (button) {
            button.disabled = busy;
        });
    }

    // 管理面板表单防重复提交：提交后禁用提交按钮（确认框取消时不触发）
    document.querySelectorAll('form[method="post"]:not([onsubmit]), form[method="POST"]:not([onsubmit])').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }
            setFormBusy(form, true);
        });
    });

    // ---------- tests.php ----------

    var statusLabels = {
        submitted: '已完成',
        in_progress: '进行中',
        abandoned: '中途退出',
        not_started: '未开始'
    };

    var detailButtons = document.querySelectorAll('[data-detail]');
    detailButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            var channel = button.getAttribute('data-channel');
            var hasResult = button.getAttribute('data-has-result') === '1';
            var id = button.getAttribute('data-detail');
            var userId = button.getAttribute('data-user-id');
            var status = button.getAttribute('data-status') || '';
            var body = document.getElementById('detailModalBody');
            body.innerHTML = '<div class="text-muted">加载中…</div>';

            var request = hasResult
                ? apiRequest('GET', '/results/' + encodeURIComponent(id), { channel: channel })
                : apiRequest('GET', '/users/' + encodeURIComponent(userId), { channel: channel });

            request.then(function (data) {
                var user = data.user;
                var history = data.history || [];
                var html = '<dl class="row mb-3">';
                html += '<dt class="col-sm-3">用户 ID</dt><dd class="col-sm-9">' + escapeHtml(user.id !== undefined ? user.id : user.user_id) + '</dd>';
                html += '<dt class="col-sm-3">用户名</dt><dd class="col-sm-9">' + escapeHtml(user.username) + '</dd>';
                html += '<dt class="col-sm-3">邮箱</dt><dd class="col-sm-9">' + escapeHtml(user.email) + '</dd>';
                if (user.selected_categories) {
                    html += '<dt class="col-sm-3">基类组合</dt><dd class="col-sm-9">' + escapeHtml(user.selected_categories) + '</dd>';
                }
                if (user.matrix_oauth_mxid) {
                    html += '<dt class="col-sm-3">Matrix 免考</dt><dd class="col-sm-9">' + escapeHtml(user.matrix_oauth_mxid) + (user.matrix_oauth_verified_at ? '（' + escapeHtml(user.matrix_oauth_verified_at) + '）' : '') + '</dd>';
                }
                if (user.forum_oauth_user_id) {
                    html += '<dt class="col-sm-3">论坛免考</dt><dd class="col-sm-9">用户 #' + escapeHtml(user.forum_oauth_user_id) + (user.forum_oauth_verified_at ? '（' + escapeHtml(user.forum_oauth_verified_at) + '）' : '') + '</dd>';
                }
                html += '<dt class="col-sm-3">状态</dt><dd class="col-sm-9">' + escapeHtml(statusLabels[status] || '—') + '</dd>';
                html += '<dt class="col-sm-3">开始时间</dt><dd class="col-sm-9">' + escapeHtml(user.start_time || '—') + '</dd>';
                html += '</dl>';

                html += '<h6 class="section-head">历史测试记录</h6>';
                html += '<table class="table table-sm"><thead><tr><th>ID</th><th>分数</th><th>交卷时间</th><th>凭据</th></tr></thead><tbody>';
                history.forEach(function (row) {
                    html += '<tr><td>' + escapeHtml(row.id) + '</td><td>' + escapeHtml(row.score) + '</td><td>' + escapeHtml(row.end_time) + '</td><td><code>' + escapeHtml(row.code) + '</code></td></tr>';
                });
                if (history.length === 0) {
                    html += '<tr><td colspan="4" class="text-muted">暂无记录</td></tr>';
                }
                html += '</tbody></table>';
                body.innerHTML = html;
            }).catch(function (error) {
                body.innerHTML = '<div class="alert alert-danger mb-0" role="alert">' + escapeHtml(error.message) + '</div>';
            });
        });
    });

    document.querySelectorAll('.btn-delete-result').forEach(function (button) {
        button.addEventListener('click', function () {
            var channel = button.getAttribute('data-channel');
            var id = button.getAttribute('data-id');
            if (!confirm('确定要删除该测试记录吗？')) {
                return;
            }
            apiRequest('DELETE', '/results/' + encodeURIComponent(id), { channel: channel }).then(function () {
                location.reload();
            }).catch(function (error) {
                alert(error.message);
            });
        });
    });

    document.querySelectorAll('.btn-delete-user').forEach(function (button) {
        button.addEventListener('click', function () {
            var channel = button.getAttribute('data-channel');
            var userId = button.getAttribute('data-user-id');
            if (!confirm('确定要删除该用户及其全部测试记录吗？此操作不可恢复。')) {
                return;
            }
            apiRequest('DELETE', '/users/' + encodeURIComponent(userId), { channel: channel }).then(function () {
                location.reload();
            }).catch(function (error) {
                alert(error.message);
            });
        });
    });

    // ---------- questions.php ----------

    function fillEditForm(question) {
        document.getElementById('edit_id').value = question.id;
        document.getElementById('edit_category').value = question.category;
        document.getElementById('edit_type').value = question.type;
        document.getElementById('edit_author').value = question.author || '';
        document.getElementById('edit_question_text').value = question.question_text;
        document.getElementById('edit_option_a').value = question.option_a;
        document.getElementById('edit_option_b').value = question.option_b;
        document.getElementById('edit_option_c').value = question.option_c;
        document.getElementById('edit_option_d').value = question.option_d;
        document.getElementById('edit_answer').value = question.answer;
        var error = document.getElementById('editModalError');
        error.classList.add('d-none');
    }

    document.querySelectorAll('.btn-edit-question').forEach(function (button) {
        button.addEventListener('click', function () {
            apiRequest('GET', '/questions/' + encodeURIComponent(button.getAttribute('data-id'))).then(function (question) {
                fillEditForm(question);
                var modal = new bootstrap.Modal(document.getElementById('editModal'));
                modal.show();
            }).catch(function (error) {
                alert(error.message);
            });
        });
    });

    var saveButton = document.getElementById('btn-save-question');
    if (saveButton) {
        saveButton.addEventListener('click', function () {
            var payload = {
                id: document.getElementById('edit_id').value,
                category: document.getElementById('edit_category').value,
                type: document.getElementById('edit_type').value,
                author: document.getElementById('edit_author').value,
                question_text: document.getElementById('edit_question_text').value,
                option_a: document.getElementById('edit_option_a').value,
                option_b: document.getElementById('edit_option_b').value,
                option_c: document.getElementById('edit_option_c').value,
                option_d: document.getElementById('edit_option_d').value,
                answer: document.getElementById('edit_answer').value
            };
            saveButton.disabled = true;
            apiRequest('PUT', '/questions/' + encodeURIComponent(document.getElementById('edit_id').value), payload).then(function () {
                location.reload();
            }).catch(function (error) {
                var errorBox = document.getElementById('editModalError');
                errorBox.textContent = error.message;
                errorBox.classList.remove('d-none');
                saveButton.disabled = false;
            });
        });
    }

    document.querySelectorAll('.btn-delete-question').forEach(function (button) {
        button.addEventListener('click', function () {
            var id = button.getAttribute('data-id');
            if (!confirm('确定要删除这道题目吗？此操作不可恢复。')) {
                return;
            }
            apiRequest('DELETE', '/questions/' + encodeURIComponent(id)).then(function () {
                location.reload();
            }).catch(function (error) {
                alert(error.message);
            });
        });
    });

    // ---------- 导入预览 / 确认 ----------

    var previewButton = document.getElementById('btn-preview-import');
    var confirmButton = document.getElementById('btn-confirm-import');
    var clearButton = document.getElementById('btn-clear-import');

    if (previewButton) {
        var pendingMarkdown = null;
        var pendingCategory = '';

        previewButton.addEventListener('click', function () {
            var markdown = document.getElementById('import_markdown').value;
            if (!markdown.trim()) {
                alert('请先粘贴 Markdown 表格内容。');
                return;
            }
            previewButton.disabled = true;
            apiRequest('POST', '/questions/import', {
                markdown: markdown,
                category: document.getElementById('import_category').value,
                skip_duplicates: document.getElementById('skip_duplicates').checked,
                dry_run: true
            }).then(function (data) {
                pendingMarkdown = markdown;
                pendingCategory = document.getElementById('import_category').value;

                var html = '<div class="alert alert-info" role="alert">共识别 ' + data.total + ' 行，其中有效 ' + data.valid + ' 行、无效 ' + data.invalid + ' 行。</div>';

                if (data.errors.length > 0) {
                    html += '<h6 class="section-head">无效行（不参与导入）</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>行号</th><th>内容</th><th>问题</th></tr></thead><tbody>';
                    data.errors.forEach(function (item) {
                        html += '<tr><td>' + item.row + '</td><td><code>' + escapeHtml(item.raw) + '</code></td><td>' + escapeHtml(item.errors.join('；')) + '</td></tr>';
                    });
                    html += '</tbody></table></div>';
                }

                var resultBox = document.getElementById('import-result');
                resultBox.innerHTML = html;
                confirmButton.classList.remove('d-none');
                clearButton.classList.remove('d-none');
            }).catch(function (error) {
                alert(error.message);
            }).finally(function () {
                previewButton.disabled = false;
            });
        });

        confirmButton.addEventListener('click', function () {
            confirmButton.disabled = true;
            apiRequest('POST', '/questions/import', {
                markdown: pendingMarkdown,
                category: pendingCategory,
                skip_duplicates: document.getElementById('skip_duplicates').checked,
                dry_run: false
            }).then(function (data) {
                document.getElementById('import-result').innerHTML =
                    '<div class="alert alert-success" role="alert">导入完成：新增 ' + data.imported + ' 题、跳过重复 ' + data.skipped + ' 题、失败 ' + data.failed + ' 题。</div>' +
                    (data.errors.length > 0 ? '<div class="alert alert-warning" role="alert">' + data.errors.map(escapeHtml).join('<br>') + '</div>' : '');
                confirmButton.classList.add('d-none');
                clearButton.classList.remove('d-none');
                document.getElementById('import_markdown').value = '';
            }).catch(function (error) {
                alert(error.message);
                confirmButton.disabled = false;
            });
        });

        clearButton.addEventListener('click', function () {
            document.getElementById('import-result').innerHTML = '';
            confirmButton.classList.add('d-none');
            clearButton.classList.add('d-none');
        });
    }

    // ---------- keys.php ----------

    var keyCreateForm = document.getElementById('key-create-form');
    var keysFeedback = document.getElementById('keys-feedback');

    var showKeysFeedback = function (type, message) {
        if (!keysFeedback) {
            return;
        }
        keysFeedback.innerHTML = '<div class="alert alert-' + type + ' mt-3" role="alert">' + escapeHtml(message) + '</div>';
    };

    var buildKeyRow = function (row) {
        var tr = document.createElement('tr');
        var scopes = String(row.scopes || '').split(',').filter(function (scope) {
            return scope !== '';
        });
        var scopesHtml = scopes.map(function (scope) {
            return '<span class="badge bg-light text-dark border">' + escapeHtml(scope) + '</span>';
        }).join(' ');
        tr.innerHTML = '<td>' + escapeHtml(row.name) + '</td>'
            + '<td>' + scopesHtml + '</td>'
            + '<td><span class="badge bg-success">启用</span></td>'
            + '<td>' + escapeHtml(row.created_at) + '</td>'
            + '<td>从未使用</td>'
            + '<td class="text-nowrap">'
            + '<form method="post" action="keys.php" class="d-inline js-key-action">'
            + '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken()) + '">'
            + '<input type="hidden" name="key_action" value="revoke">'
            + '<input type="hidden" name="key_id" value="' + escapeHtml(row.id) + '">'
            + '<button type="submit" class="btn btn-sm btn-outline-secondary">停用</button>'
            + '</form> '
            + '<form method="post" action="keys.php" class="d-inline js-key-action js-key-delete">'
            + '<input type="hidden" name="csrf_token" value="' + escapeHtml(csrfToken()) + '">'
            + '<input type="hidden" name="key_action" value="delete">'
            + '<input type="hidden" name="key_id" value="' + escapeHtml(row.id) + '">'
            + '<button type="submit" class="btn btn-sm btn-outline-danger">删除</button>'
            + '</form>'
            + '</td>';
        var deleteForm = tr.querySelector('.js-key-delete');
        if (deleteForm) {
            deleteForm.onsubmit = function () {
                return confirm('确定要删除该密钥吗？删除后无法恢复。');
            };
        }
        return tr;
    };

    if (keyCreateForm) {
        keyCreateForm.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }
            event.preventDefault();

            var nameInput = keyCreateForm.querySelector('[name="name"]');
            var expiryInput = keyCreateForm.querySelector('[name="expiry_days"]');
            var scopes = [];
            keyCreateForm.querySelectorAll('[name="scopes[]"]:checked').forEach(function (input) {
                scopes.push(input.value);
            });
            if (scopes.length === 0) {
                setFormBusy(keyCreateForm, false);
                showKeysFeedback('danger', '请至少选择一个作用域。');
                return;
            }

            if (keysFeedback) {
                keysFeedback.innerHTML = '';
            }
            setFormBusy(keyCreateForm, true);
            apiRequest('POST', '/keys', {
                name: nameInput ? nameInput.value : '',
                scopes: scopes,
                expiry_days: expiryInput ? (parseInt(expiryInput.value, 10) || 0) : 0
            }).then(function (data) {
                var key = data && data.key ? String(data.key) : '';
                var row = data && data.row ? data.row : null;
                if (keysFeedback) {
                    keysFeedback.innerHTML = '<div class="alert alert-primary mt-3" role="alert">'
                        + '新密钥已创建，请立即复制保存（关闭本提示后无法再次查看）：<br>'
                        + '<code class="d-block mt-2 user-select-all">' + escapeHtml(key) + '</code></div>';
                }
                if (nameInput) {
                    nameInput.value = '';
                }
                if (expiryInput) {
                    expiryInput.value = '0';
                }
                keyCreateForm.querySelectorAll('[name="scopes[]"]').forEach(function (input) {
                    input.checked = false;
                });
                if (row) {
                    var tbody = document.getElementById('keys-table-body');
                    if (tbody) {
                        if (tbody.querySelector('td[colspan]')) {
                            tbody.innerHTML = '';
                        }
                        tbody.insertBefore(buildKeyRow(row), tbody.firstChild);
                    }
                }
                setFormBusy(keyCreateForm, false);
            }).catch(function (error) {
                showKeysFeedback('danger', error.message);
                setFormBusy(keyCreateForm, false);
            });
        });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || !form.classList || !form.classList.contains('js-key-action') || event.defaultPrevented) {
            return;
        }
        event.preventDefault();

        var actionInput = form.querySelector('[name="key_action"]');
        var idInput = form.querySelector('[name="key_id"]');
        if (!actionInput || !idInput) {
            return;
        }
        var action = actionInput.value;
        var keyId = idInput.value;
        var request;
        if (action === 'revoke' || action === 'enable') {
            request = apiRequest('PATCH', '/keys/' + encodeURIComponent(keyId), { enabled: action === 'enable' });
        } else if (action === 'delete') {
            request = apiRequest('DELETE', '/keys/' + encodeURIComponent(keyId));
        } else {
            return;
        }

        setFormBusy(form, true);
        request.then(function () {
            var message = action === 'revoke' ? '密钥已停用。' : (action === 'enable' ? '密钥已启用。' : '密钥已删除。');
            location.href = 'keys.php?msg=' + encodeURIComponent(message);
        }).catch(function (error) {
            alert(error.message);
            setFormBusy(form, false);
        });
    });

    // ---------- blacklist.php ----------

    var blacklistForm = document.getElementById('blacklist-form');
    if (blacklistForm) {
        var blacklistFeedback = document.getElementById('blacklist-form-feedback');

        var showBlacklistFeedback = function (message) {
            if (!blacklistFeedback) {
                return;
            }
            blacklistFeedback.innerHTML = '<div class="alert alert-danger mb-3" role="alert">' + escapeHtml(message) + '</div>';
        };

        blacklistForm.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }
            event.preventDefault();

            var actionInput = blacklistForm.querySelector('[name="blacklist_action"]');
            var idInput = blacklistForm.querySelector('[name="blacklist_id"]');
            var emailInput = blacklistForm.querySelector('[name="email"]');
            var ipsInput = blacklistForm.querySelector('[name="ips"]');
            var reasonInput = blacklistForm.querySelector('[name="reason"]');
            var action = actionInput ? actionInput.value : 'create';
            var entryId = idInput ? idInput.value : '';

            var ips = (ipsInput ? ipsInput.value : '').split(/[\s,，;；]+/).filter(function (value) {
                return value.trim() !== '';
            });
            var payload = {
                ips: ips,
                reason: reasonInput ? reasonInput.value : ''
            };
            var method = 'POST';
            var path = '/blacklist';
            if (action === 'update' && entryId) {
                method = 'PUT';
                path = '/blacklist/' + encodeURIComponent(entryId);
            } else {
                payload.email = emailInput ? emailInput.value : '';
            }

            if (blacklistFeedback) {
                blacklistFeedback.innerHTML = '';
            }
            setFormBusy(blacklistForm, true);
            apiRequest(method, path, payload).then(function () {
                var message = method === 'PUT' ? '黑名单条目已更新。' : '黑名单条目已创建。';
                var url = 'blacklist.php?msg=' + encodeURIComponent(message);
                if (method === 'PUT' && entryId) {
                    url = 'blacklist.php?edit=' + encodeURIComponent(entryId) + '&msg=' + encodeURIComponent(message);
                }
                location.href = url;
            }).catch(function (error) {
                showBlacklistFeedback(error.message);
                setFormBusy(blacklistForm, false);
            });
        });

        document.querySelectorAll('.js-blacklist-delete').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (event.defaultPrevented) {
                    return;
                }
                event.preventDefault();
                var idInput = form.querySelector('[name="blacklist_id"]');
                if (!idInput) {
                    return;
                }
                apiRequest('DELETE', '/blacklist/' + encodeURIComponent(idInput.value)).then(function () {
                    location.reload();
                }).catch(function (error) {
                    alert(error.message);
                    setFormBusy(form, false);
                });
            });
        });
    }

    // ---------- 导出 ----------

    var exportButton = document.getElementById('btn-export');
    if (exportButton) {
        exportButton.addEventListener('click', function () {
            exportButton.disabled = true;
            apiRequest('GET', '/questions/export', {
                category: document.getElementById('export_category').value,
                type: document.getElementById('export_type').value
            }).then(function (data) {
                document.getElementById('export_markdown').value = data.markdown;
            }).catch(function (error) {
                alert(error.message);
            }).finally(function () {
                exportButton.disabled = false;
            });
        });
    }

    function escapeHtml(value) {
        var div = document.createElement('div');
        div.textContent = String(value === null || value === undefined ? '' : value);
        return div.innerHTML;
    }
})();
