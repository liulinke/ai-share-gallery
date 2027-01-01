# 独立 REST API 命名空间配合 WordPress Application Passwords 鉴权

尽管 `ai_static_site` 自定义文章类型刻意关闭了 `show_in_rest`（以禁用古腾堡编辑器并锁定专用后台表单），面向外部自动化客户端（如 AI 会话中的 `publish-static-site` Skill）的发布能力通过插件自定义 REST 命名空间 `ai-static-sites/v1` 提供，并使用 WordPress 原生 Application Passwords（HTTP Basic Auth）进行鉴权。这样做既保留了后台防误公开的专用表单体验，又复用了 WordPress 原生角色能力、可按设备随时吊销的凭据管理，以及 `AISS_Uploader` 全部安全校验管线，避免依赖服务器 SSH 私钥或脆弱的浏览器后台模拟登录。

## Consequences

- 服务端需运行在 HTTPS 下，WordPress 才会启用原生 Application Passwords。
- REST API 服务端默认可见性保持 `private`、`on_conflict` 默认 `error`（409 返回冲突站点摘要），将「默认公开发布」与「冲突交互选择」交给调用方 Skill 控制，避免原始 API 误覆盖或误公开。
