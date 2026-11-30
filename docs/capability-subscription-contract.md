# MClash 私有订阅与能力令牌契约

- 状态：Accepted
- 日期：2026-11-30
- 适用：V2Board → MClash 私有订阅；服务端 capability 协议见 `v2node-rust/docs/adr/ADR-capability-token.md`

## 1. 私有通道识别

面板在以下任一条件满足时，将订阅视为 MClash 私有通道：

- `User-Agent` 以 `Mclash/` 开头（大小写不敏感）；
- 请求头 `X-Mclash-Client: MClash`；
- 兼容参考实现：`X-Mcloud-Client` 等于面板配置的 `capability_private_client_value`。

MClash 应显式发送 `X-Mclash-Client: MClash`，不要只依赖可被用户覆盖的 User-Agent。

普通 Clash、Sing-box、Shadowrocket 等通用客户端不得携带 capability secret。私有订阅响应必须包含：

```text
Cache-Control: no-store, private
```

私有 MClash 通道固定按 ClashMeta YAML 返回，即使订阅 URL 未携带 `flag=meta`；通用客户端仍按原有 UA/flag 分流。

## 2. 每个 VLESS proxy 的附加字段

```yaml
proxies:
  - name: "hk2"
    type: vless
    server: "node.example.com"
    port: 443
    uuid: "<user-uuid>"
    network: ws
    tls: true
    servername: "node.example.com"
    ws-opts:
      path: "/cdn-api"
      headers:
        Host: "node.example.com"
    alpn:
      - "http/1.1"
    require-alpn: true
    capability:
      node_id: 10
      node_name: "hk2"
      secret_ref: "node-10"
      version: 1
      mode: "optional"
      header: "X-Wxmuma-Capability"
      max_ttl_sec: 300
      clock_skew_sec: 120
      kid: "k2026-01"
      secret: "<base64url-32-byte-secret>"
      current:
        kid: "k2026-01"
        secret: "<base64url-32-byte-secret>"
        created_at: 1796000000
      previous: null
```

约束：

- `capability` 必须挂在每个 VLESS proxy 上，不能使用顶层共享列表。
- `node_id` 是主节点/owner ID；优选子节点订阅继承主节点秘密。
- 节点配置 API 的 `network_settings.capability.node_id` 同样返回 canonical owner ID；独立子节点进程必须用该值校验令牌，不能使用配置请求中的子节点 ID。
- `secret_ref` 是稳定引用，建议为 `node-<owner_id>`。
- `mode` 为 `off` 时订阅不包含 `capability`。
- `alpn` 与 `require-alpn` 仅对私有 MClash 通道强制；通用订阅保持原有行为。
- `secret` 是对称 HMAC 秘密，不是公钥，也不是面板↔节点控制面 token。

## 3. MClash 存储与注入

- `capability.secret` 不得写入 MClash 的普通 profile、节点 JSON、日志、Debug、崩溃转储或通用订阅缓存。
- GUI 将 secret 存入 Windows 受保护存储；内核通过受控 IPC 按 `secret_ref` 注入内存。
- 注入项至少包含 `secret_ref`、`kid`、`secret`；注入响应只返回数量，不回显秘密。
- GUI 启动必须严格串行：`config.setup → capability.injectSecrets → listener.start`；不得让 listener 与 setup/注入并发，否则 required 模式存在启动窗口失败。
- 内核 secret 字节在 Drop 时清零；命名管道 ACL 仅允许当前用户、SYSTEM 与交互式用户，不得额外开放 `BA`、`Authenticated Users` 或 `Everyone`。
- 私有订阅原始响应如需缓存，必须加密存储并设置最短保留时间；禁止明文落盘。

## 4. 握手绑定

MClash 必须自行构造最终 WebSocket Request 与 `Sec-WebSocket-Key`，然后生成 capability token。Token 绑定：

```text
version, kid, node_id, method=GET, scheme=wss,
normalized_host, raw_request_target, sec_websocket_key,
iat, exp, nonce
```

HMAC 输入：

```text
"wxmuma-capability/v1\0" || ASCII("v1.<payload_b64url>")
```

每次新握手、TLS/ECH 重试都重新生成 Request、WebSocket Key、nonce 与 token；签名后不得修改 Host、path 或 Key。

## 5. 轮换与撤销

- 面板轮换后保留 `previous` 24 小时；MClash 优先使用 `current`，失败时可回退 `previous`。
- 紧急撤销会清空 `current` 与 `previous`；MClash 必须失败关闭，不得回退到旧缓存秘密。
- 订阅秘密泄露的影响范围是单个节点；处置方式为整节点轮换，不是单订阅撤销。

## 6. 验收

- MClash UA 私有订阅包含 secret、ALPN 与 `require-alpn`。
- 通用 Clash/Sing-box 订阅不含 secret。
- `mode=off` 订阅不含 `capability`。
- secret 不出现在 MClash profile、日志、Debug 或崩溃输出。
- required 模式无 secret 时失败关闭；optional 模式无 secret 时保持旧行为。

## 7. 威胁模型边界

`Mclash/` UA 与 `X-Mclash-Client: MClash` 是私有订阅路由标识，不是访问控制。任何持有有效订阅 token 的用户都可以自报 MClash，从而获得其有权访问节点的 node-level HMAC secret。本方案按用户决策采用每节点秘密，不引入每订阅/每设备 credential；因此 secret 泄露的影响范围是单个节点，处置方式为整节点轮换。若未来需要阻止用户提取节点 secret，必须单独设计每用户私有订阅密钥或公钥封装，不能继续把 UA/Header 当作鉴权凭据。
