# 独立预览子域名隔离渲染

所有静态站点与个人公开页均在独立的预览子域名下渲染，WordPress 主站不提供任何用户上传 HTML/JS 的渲染入口，且预览子域名请求强制清空当前 WordPress 登录态。这样做可以彻底隔离同域 XSS 对主站账户 Cookie 与 Nonce 的威胁，同时无需通过沙箱 iframe 或严苛 CSP 限制 AI 生成网页常用的 `localStorage`、`fetch` 等前端能力。

## Consequences

- 部署时需为预览子域名额外配置 DNS、HTTPS 与 Nginx server 块，且需确保 WordPress 未设置跨子域 `COOKIE_DOMAIN`。
- 静态包内子资源必须使用相对路径（如 `./assets/app.js`），以 `/` 开头的绝对路径会指向子域名根目录导致 404。
- 同一预览子域名下不同创作者的静态站点仍处于同源关系，开放给不可信用户前需在三期升级为每创作者/每站点独立子域名。
