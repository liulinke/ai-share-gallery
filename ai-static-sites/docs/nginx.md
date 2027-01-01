# Nginx 配置说明

以下以 WordPress 根目录 `/var/www/wordpress`、预览子域名 `sites.example.com`、PHP-FPM `unix:/run/php/php-fpm.sock` 为例，请按实际环境替换。

## 1. 主站 server 块：禁止直连存储目录

在主站（如 `wp.example.com`）的 `server {}` 中加入（放在其它 `location ~ \.php$` 之前）：

```nginx
location ^~ /wp-content/uploads/ai-sites/ {
    deny all;
    return 404;
}
```

## 2. 预览子域名 server 块

```nginx
server {
    listen 80;
    server_name sites.example.com;
    root /var/www/wordpress;

    client_max_body_size 1m;          # 子域名只读，不接收上传
    server_tokens off;

    # 用户上传的静态文件：只允许 PHP 校验权限后通过 X-Accel-Redirect 内部访问
    location ^~ /_ai_sites_internal/ {
        internal;
        alias /var/www/wordpress/wp-content/uploads/ai-sites/;
        types { }                      # 使用 PHP 设置的 Content-Type
        default_type application/octet-stream;
    }

    # 子域名上不暴露任何 WordPress 后台入口
    location ~* ^/(wp-admin|wp-login\.php|xmlrpc\.php|wp-json|wp-content|wp-includes) {
        return 404;
    }

    # 其余所有请求交给 WordPress 前端控制器，由插件路由
    location / {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

> `wp-content` 前缀被整体屏蔽，用户若在作品中创建 `wp-content` 目录会无法访问，属可接受限制。
> 注意：用户名为 `wp-admin` 等保留词的用户无法使用个人页，正常不会出现。

启用 HTTPS（例如 certbot）：

```bash
certbot --nginx -d sites.example.com
```

## 3. WordPress 设置

1. 设置 → AI Static Sites：填写预览子域名 `sites.example.com`，协议 https。
2. 勾选「启用 X-Accel-Redirect」，内部路径前缀保持 `/_ai_sites_internal/`。
3. 确认 `wp-config.php` **没有**把 `COOKIE_DOMAIN` 设置为 `.example.com`，否则主站登录 Cookie 会被发送到子域名。

## 4. 上传大小

实际上传上限 = min(插件设置, PHP `upload_max_filesize`, PHP `post_max_size`, 主站 Nginx `client_max_body_size`)。
