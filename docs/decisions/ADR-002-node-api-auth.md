# ADR：节点控制面 API 身份绑定

- 状态：Accepted
- 日期：2026-11-30
- 范围：V2Board 与 v2node-rust 之间的配置、用户、流量上报接口

## 背景

当前 Server 控制器使用全局 `v2board.server_token`，随后按请求参数中的 `node_id` 查询节点。持全局 token 可以读取任意节点配置、用户列表，甚至伪造流量和在线上报；配置接口还可能返回节点加密私钥。

## 决策

为每个节点签发独立控制面 token：

- 数据包含 `node_type`、`node_id`、`token_hash`、`status`、创建/轮换/撤销时间。
- 面板统一中间件校验 token 与节点身份。
- 不再接受“全局 token + 任意 node_id”作为长期方案。
- 迁移期允许旧全局 token，但必须通过显式兼容开关，并记录风险。

## 密钥管理

- 只保存 token hash，不保存明文。
- 支持 current/previous 重叠与紧急撤销。
- token 不得出现在日志、错误、指标或订阅中。
- 当前兼容协议仍使用 `token` query 参数；应用错误已脱敏。2026-11-30 已把生产 `www.wxmuma.cn` 主访问日志改为 `wxmuma_safe`（只记录 method、`$uri`、status、bytes，不记录 query/UA/Cookie），旧日志移入 `/root/nginx-token-log-archive-20261130-204151/` 并以 600 权限保留。后续版本仍应迁移到 `Authorization: Bearer` 头。
- 节点配置中的 `ApiKey` 继续作为每节点 token 的载体。
- v2node 的 legacy 兼容由 `SERVER_API_ALLOW_LEGACY_TOKEN_V2NODE` 独立控制且默认 `false`；required 推广前必须保持关闭。全局 `SERVER_API_ALLOW_LEGACY_TOKEN` 仅可作为其他协议迁移期的兼容开关，不能覆盖 v2node。

## 验收

- Node A token 不能读取 Node B 配置或用户列表。
- Node A token 不能向 Node B 推送流量或在线状态。
- 撤销 token 立即失效。
- 旧节点迁移期间有明确兼容窗口与回滚路径。
