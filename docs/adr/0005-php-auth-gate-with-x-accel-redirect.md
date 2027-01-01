# PHP 鉴权网关配合 Nginx X-Accel-Redirect 输出

预览子域名的所有静态站点请求均先进入 WordPress PHP 层完成站点查找、可见性与预览凭证校验，随后在启用 `X-Accel-Redirect` 时仅返回内部转发头，由 Nginx 从 `internal` 保护的存储目录零拷贝输出文件；未启用时自动降级为 PHP 安全流式输出。相比直接由 Nginx 暴露静态目录，此方案确保私有静态站点及其全部子资源在未授权时无法被直接访问。

## Consequences

- 每个静态子资源请求都会经过一次 PHP-FPM 鉴权开销，换取严格的私有访问控制与统一 404 策略。
- 需在 Nginx 配置中将内部路径前缀设为 `internal` 并清空默认 `types {}` 块，避免 Nginx 覆盖 PHP 指定的 `Content-Type`。
