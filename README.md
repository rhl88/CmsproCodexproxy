# Codex 代理转发 应用文档

> 应用ID：`cmspro.codexproxy` | 文档版本：1.0.0 | 应用版本：1.0.0 | 依赖：PHP ≥ 8.3, CmsPro ≥ 5.0.0

- 官方地址：https://www.cmspro.cn/apps/cmspro.codexproxy
- 本应用基于 CMSPRO 运行，请先安装 [CMSPRO](https://www.cmspro.cn/help/2)

## 1. 应用概述

将本地 Codex（OpenAI Codex CLI，ChatGPT 订阅额度登录）账号凭证包装为标准 OpenAI 兼容 API 的代理转发应用，支持多账号故障转移、OAuth 令牌自动续期、Responses ↔ Chat Completions 协议转换、代理 IP 池调度、流式与非流式响应，供 Cline、Roo Code、Continue 等第三方客户端直接对接。

- **OpenAI 兼容 API**：`/api/codex/v1/chat/completions`、`/api/codex/v1/models` 端点，标准 SSE 流式响应
- **协议双向转换**：上游 Codex 仅提供 Responses API，本应用完成 Chat Completions 请求 → Responses 请求、Responses SSE 事件 → Chat Completions chunk 的实时转换（含内容增量、思考过程增量、函数调用、结束原因、token 用量）
- **多账号故障转移**：额度耗尽/认证失败自动切换下一账号，已输出内容后不再切号；额度耗尽账号到期自动恢复
- **OAuth 自动续期**：access_token 到期前自动刷新（refresh_token 轮换结果持久化），每 6 小时定时保活防止 refresh_token 闲置失效
- **代理 IP 池调度**：多账号经独立代理 IP（http/https/socks4/socks5/socks5h 带认证）并行，规避上游「单 IP 单会话」限制；代理不足降级直连本地 IP；支持订阅链接批量导入与连通性测试
- **代理出口健康巡检**：链路类失败达阈值自动禁用故障出口，巡检任务每 5 分钟复检并自动恢复已通链路
- **流式体验增强**：活跃心跳（`: thinking` 注释行 + 空 delta）、首字节超时检测、长流预警（`event: notice`）
- **账号管理**：后台粘贴 auth.json 单条新增/批量导入、连通性测试、优先级配置、占用出口展示
- **模型管理**：预置模型列表刷新、启用/禁用、图像能力标记、客户端别名映射、模型对话测试（走真实生产链路非流式验证模型可用性）
- **配置管理**：超时、心跳、保活等 26 项参数后台可调，敏感项（代理 API 密钥）加密存储
- **调用日志**：请求/响应/耗时/失败原因全量记录，支持按状态、模型、账号、日期筛选

## 2. 目录结构

```
CmsproCodexproxy/
├── Config/
│   └── codexproxy.php                # 默认配置值（超时/心跳/保活/代理等 26 项）
├── Console/
│   └── Commands/
│       ├── CodexproxyKeepalive.php   # 账号 Token 保活命令
│       └── CodexproxyProxyCheck.php  # 代理出口健康巡检命令
├── Controllers/
│   ├── Admin/                        # 后台控制器（账号/代理 IP 池/模型/配置/日志/面板）
│   └── Proxy/                        # 代理转发控制器（OpenAI 兼容端点）
├── Migrations/                       # 应用表迁移（app_cmspro_codexproxy_ 前缀）
├── Models/
│   ├── Account.php                   # 账号模型（OAuth 令牌加密存储）
│   ├── AccountQuota.php              # 账号额度耗尽模型
│   ├── CallLog.php                   # 调用日志模型
│   ├── CodexModel.php                # 模型管理
│   ├── ProxyIp.php                   # 代理 IP 池模型
│   └── Setting.php                   # 配置项模型
├── Routes/
│   ├── proxy.php                     # OpenAI 兼容代理路由
│   └── web.php                       # 后台管理路由
├── Services/
│   ├── AccountService.php            # 账号选择/OAuth 续期/额度管理/连通性测试
│   ├── CodexApiClient.php            # Codex 上游客户端（OAuth 刷新/Responses 流/SSE 解析/代理）
│   ├── CodexApiException.php         # 上游异常类型判断（额度/认证/连接/重试语义）
│   ├── CurlSseStream.php             # 基于 cURL + curl_multi 的流式响应流（支持各类代理）
│   ├── LogService.php                # 调用日志服务
│   ├── ModelService.php              # 模型列表/别名/能力解析
│   ├── ProtocolConverter.php         # Responses ↔ Chat Completions 协议双向转换
│   ├── ProxyIpPoolService.php        # 代理 IP 池调度（分配/释放/占用/导入/连通性测试）
│   ├── ProxyService.php              # 代理转发核心编排（故障转移/心跳/收尾/日志）
│   └── SettingService.php            # 配置读写（含敏感字段加密）
├── Tests/                            # 应用级测试（禁止放入框架 tests/）
│   ├── Feature/
│   │   ├── ProtocolConverterTest.php # 协议转换测试（22 用例）
│   │   ├── AccountServiceTest.php    # 账号服务测试（25 用例）
│   │   └── ProxyEndpointTest.php     # 代理端点端到端测试（11 用例）
│   ├── Unit/
│   │   └── TokenRefreshTest.php      # 令牌刷新/JWT 解析测试（8 用例）
│   └── CodexproxyTestCase.php        # 应用测试基类（手写等价 schema，规避 SQLite 索引名库级唯一）
├── Views/
│   └── Admin/                        # 后台视图（账号/代理 IP 池/模型/配置/日志/面板）
├── Hooks.php                         # 钩子注册
├── Install.php                       # 安装/卸载/升级逻辑
├── ServiceProvider.php               # 应用服务提供者
├── manifest.json                     # 应用元数据唯一声明源
└── doc/                              # 应用文档
```

## 3. 应用文档

| 文档 | 说明 |
|------|------|
| [特性清单.md](doc/特性清单.md) | 应用功能特性逐项清单与实现说明 |
| [使用指南.md](doc/使用指南.md) | 安装、配置、账号导入、客户端对接指南 |
| [扩展指南.md](doc/扩展指南.md) | 代理 API、Service 调用、钩子点、模型引用说明 |
| [CmsPro-Codex代理转发-技术方案.md](doc/CmsPro-Codex代理转发-技术方案.md) | 完整技术方案（架构、DDL、协议转换、实施计划） |