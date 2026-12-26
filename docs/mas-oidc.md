# 在 MAS 中配置 Flarum 2.x OIDC，直接注册 Matrix 账号

本系统在默认的 Flarum 2.x 模式下**不再实现**“论坛账号 OAuth 免考 Matrix 通道礼仪测试”，
也不会为通过论坛账号注册 Matrix 的用户发放注册 Token。推荐改为在 Matrix Authentication
Service（MAS）中把 Flarum 2.x 的 OIDC 端点配置为 **upstream OAuth 2.0 provider**：

- 用户可在 MAS 的登录/注册页面选择“使用社区论坛账号登录”；
- MAS 直接创建 Matrix 账号，无需注册 Token，也无需参加本系统的 Matrix 礼仪测试；
- 本系统的 Matrix 测试通道可以继续保留给其他用户，或在不需要时关闭。

> 本文依据 Flarum 2.x 内置的 `flarum/oauth-provider` 扩展与 MAS 的
> `upstream_oauth2.providers` 配置编写。不同 MAS 版本的配置项可能略有差异，请以你的
> MAS 版本配置参考为准。

## 1. 在 Flarum 2.x 中启用 OAuth Provider

1. 在 Flarum 管理面板启用内置的 **OAuth Provider** 扩展
   （`flarum/oauth-provider`，如未安装可执行 `composer require flarum/oauth-provider`）。
2. 进入该扩展的应用管理页面，点击 **Add client**：
   - **Display name**：`千万桥` 或 `Matrix` 等显示名称；
   - **Redirect URIs**：`https://<MAS 域名>/upstream/callback/<provider-id>`
     （必须与第 2 步 MAS 配置中的 `id` 完全一致，例如
     `https://auth.example.com/upstream/callback/01HFVBY12TMNTYTBV8W921M5FA`）；
   - **Allowed scopes**：`openid profile email`；
   - **Confidential client**：开启（MAS 使用客户端密钥认证）。
3. 保存后复制客户端 **Client ID** 与 **Client Secret**。

Flarum 2.x OAuth Provider 会提供以下标准 OIDC 端点（issuer 通常为论坛根地址）：

- Discovery：`https://<论坛域名>/.well-known/openid-configuration`
- Authorization：`https://<论坛域名>/oauth/authorize`
- Token：`https://<论坛域名>/oauth/token`
- UserInfo：`https://<论坛域名>/oauth/userinfo`
- JWKS：`https://<论坛域名>/.well-known/jwks.json`
- Revoke：`https://<论坛域名>/oauth/revoke`

## 2. 在 MAS 中配置 upstream OAuth 2.0 provider

在 MAS 的配置文件（通常为 `config.yaml`）中新增：

```yaml
upstream_oauth2:
  providers:
    # 必须是合法 ULID，且与 Flarum 中登记的回调地址 /upstream/callback/<id> 一致
    - id: 01HFVBY12TMNTYTBV8W921M5FA
      enabled: true
      human_name: 社区论坛
      # OIDC issuer，必须与 https://<论坛域名>/.well-known/openid-configuration
      # 返回的 issuer 字段完全一致（通常为 https://<论坛域名>，末尾无斜杠）
      issuer: https://forum.example.com
      client_id: <Flarum OAuth Provider 的 Client ID>
      client_secret_file: /path/to/flarum-client-secret
      # 或直接写 client_secret: <Client Secret>（注意保护配置文件权限）
      token_endpoint_auth_method: client_secret_post
      scope: "openid profile email"
      # 默认通过 OIDC discovery 自动读取 Flarum 2.x 的 OIDC 端点
      discovery_mode: oidc
      pkce_method: auto
      fetch_userinfo: true
      # 通过该 provider 注册时不要求注册 Token（通常默认即为 false）
      registration_token_required: false
      claims_imports:
        # 必须配置 localpart 映射，才能用 Flarum 用户名创建 Matrix 用户名；
        # 若允许用户自行修改，可改为 action: suggest
        localpart:
          action: require
          template: "{{ user.preferred_username }}"
        displayname:
          action: force
          template: "{{ user.name }}"
        email:
          action: force
          template: "{{ user.email }}"
        account_name:
          template: "@{{ user.preferred_username }}"
        # 可选：跳过新用户属性确认页，直接完成注册
        # 需要 localpart.action 为 require，其余 action 为 ignore/force/require
        #skip_confirmation: true
```

如果不想使用 discovery，也可以在 provider 中显式填写 Flarum 2.x 的端点：

```yaml
      discovery_mode: disabled
      issuer: https://forum.example.com
      authorization_endpoint: https://forum.example.com/oauth/authorize
      token_endpoint: https://forum.example.com/oauth/token
      userinfo_endpoint: https://forum.example.com/oauth/userinfo
      jwks_uri: https://forum.example.com/.well-known/jwks.json
```

保存配置后重启 MAS（配置中的新增/修改会在启动时同步到数据库；删除 provider 需要使用
`mas-cli config sync --prune`）。

> 关于注册 Token：MAS 当前版本将密码注册的 Token 要求与上游 provider 分开处理，
> provider 的 `registration_token_required` 默认为 `false`；`account.password_registration_token_required`
> 只影响密码注册。若你在较旧的 MAS 版本上遇到 SSO 注册仍被要求注册 Token 的问题，
> 请升级 MAS，或在确认风险后调整对应版本中影响 SSO 的全局设置，
> 同时保留 provider 级别的 `registration_token_required: false`。

## 3. 在本系统中如何处理

- 默认 Flarum 2.x 模式（`FLARUM_LEGACY_MODE = false`）下，本系统不实现 Matrix 通道的
  论坛账号 OAuth 免考；`oauth-forum.php`、`FORUM_OAUTH_*` 与 `forum_oauth_user_id`
  仅在 Legacy 模式（已弃用）中保留，详见 README。
- 通过 MAS + Flarum 2.x OIDC 注册的用户无需本系统的 Matrix 注册 Token，因此可以把
  `MATRIX_ENABLED` 设为 `false` 或 `MATRIX_CLOSED` 设为 `true` 关闭 Matrix 测试通道
  （如果仍需要注册 Token 给其他用户，则保持开启即可）。
- 本系统的管理面板论坛登录仍使用 Flarum 2.x OAuth Provider 的 `/oauth/authorize`、
  `/oauth/token`、`/oauth/userinfo` 与 `/oauth/revoke`，这与 MAS 的 upstream 配置互不影响：
  管理面板登录应用的回调地址为 `https://<本系统域名>/admin/oauth.php`。
