# 生产部署与灾备恢复手册

本文档记录 `AI Static Sites`（`myweb.example.com` + `sites.example.com`）的参考生产部署架构、日常插件发布流程、每日备份结构，以及**使用备份 ZIP 在全新服务器上从头重建**的完整操作步骤。

> Nginx 隔离规则原理另见 [ai-static-sites/docs/nginx.md](../ai-static-sites/docs/nginx.md) 与 [ADR-0002](adr/0002-isolated-preview-subdomain.md)、[ADR-0005](adr/0005-php-auth-gate-with-x-accel-redirect.md)。

---

## 1. 生产架构总览

| 组件 | 运行方式 | 关键路径 / 端口 |
|---|---|---|
| 反向代理 & 静态文件输出 | 宿主机 Nginx | `/etc/nginx/conf.d/wp.example.com.conf`（80 / 443） |
| WordPress + PHP-FPM | Docker `wp-ai-fpm`（`wordpress:6-php8.2-fpm`） | `127.0.0.1:9000 -> 9000`，挂载 `/var/www/wp.example.com:/var/www/html` |
| 数据库 | Docker `wp-ai-db`（`mariadb:10.11`） | 容器内 `3306`，数据卷 `/opt/wp-ai-sites/db_data:/var/lib/mysql` |
| 容器编排与 PHP 调优 | 宿主机目录 | `/opt/wp-ai-sites/`（`docker-compose.yml`、`.env`、`uploads.ini`、`zz-pool.conf`） |
| 插件代码目录 | 宿主机挂载（UID `33:33`） | `/var/www/wp.example.com/wp-content/plugins/ai-static-sites` |
| 静态站点存储目录 | 宿主机挂载（UID `33:33`） | `/var/www/wp.example.com/wp-content/uploads/ai-sites` |
| 主站域名 | HTTPS | `https://myweb.example.com/`（`wp.example.com` 301 跳转至此） |
| 预览子域名 | HTTPS | `https://sites.example.com/`（独立隔离，无主站 Cookie） |

---

## 2. 从零部署全新生产服务器

### 2.1 前置条件
1. DNS A 记录均指向服务器公网 IP：`myweb.example.com`、`sites.example.com`、`wp.example.com`。
2. 服务器已安装 `docker`（含 `docker compose` 插件）、`nginx`、`certbot`、`rsync`。
3. 本机 `~/.ssh/config` 已配置 SSH 别名（例如 `your-wp-server`）。

### 2.2 准备 `/opt/wp-ai-sites/` 编排与 PHP 配置
在服务器上创建目录与配置文件：

```bash
mkdir -p /opt/wp-ai-sites /var/www/wp.example.com
```

1. `/opt/wp-ai-sites/.env`（权限务必 `chmod 600`）：
```env
MYSQL_ROOT_PASSWORD=<强随机密码>
MYSQL_DATABASE=wordpress
MYSQL_USER=wordpress
MYSQL_PASSWORD=<强随机密码>
```

2. `/opt/wp-ai-sites/uploads.ini`：
```ini
upload_max_filesize = 32M
post_max_size = 36M
memory_limit = 128M
max_execution_time = 120
```

3. `/opt/wp-ai-sites/zz-pool.conf`：
```ini
[www]
pm = ondemand
pm.max_children = 6
pm.process_idle_timeout = 10s
pm.max_requests = 500
```

4. `/opt/wp-ai-sites/docker-compose.yml`：
```yaml
services:
  db:
    image: mariadb:10.11
    container_name: wp-ai-db
    restart: unless-stopped
    command:
      - --innodb-buffer-pool-size=64M
      - --performance-schema=OFF
      - --max-connections=30
      - --character-set-server=utf8mb4
      - --collation-server=utf8mb4_unicode_ci
    environment:
      MARIADB_ROOT_PASSWORD: ${MYSQL_ROOT_PASSWORD}
      MARIADB_DATABASE: ${MYSQL_DATABASE}
      MARIADB_USER: ${MYSQL_USER}
      MARIADB_PASSWORD: ${MYSQL_PASSWORD}
    volumes:
      - ./db_data:/var/lib/mysql

  wordpress:
    image: wordpress:6-php8.2-fpm
    container_name: wp-ai-fpm
    restart: unless-stopped
    depends_on:
      - db
    ports:
      - "127.0.0.1:9000:9000"
    environment:
      WORDPRESS_DB_HOST: db:3306
      WORDPRESS_DB_NAME: ${MYSQL_DATABASE}
      WORDPRESS_DB_USER: ${MYSQL_USER}
      WORDPRESS_DB_PASSWORD: ${MYSQL_PASSWORD}
      WORDPRESS_CONFIG_EXTRA: |
        define( 'WP_HOME', 'https://myweb.example.com' );
        define( 'WP_SITEURL', 'https://myweb.example.com' );
        define( 'FS_METHOD', 'direct' );
    volumes:
      - /var/www/wp.example.com:/var/www/html
      - ./uploads.ini:/usr/local/etc/php/conf.d/uploads.ini:ro
      - ./zz-pool.conf:/usr/local/etc/php-fpm.d/zz-pool.conf:ro
```

启动容器（`wordpress` 镜像首次启动会自动把 WordPress 核心文件释放到 `/var/www/wp.example.com`）：
```bash
cd /opt/wp-ai-sites && docker compose up -d
```

### 2.3 配置 HTTPS 证书与 Nginx
1. 先用 HTTP ACME 验证签发覆盖三个域名的证书：
```bash
certbot certonly --webroot -w /usr/share/nginx/html \
  -d wp.example.com -d myweb.example.com -d sites.example.com
```
2. 写入 `/etc/nginx/conf.d/wp.example.com.conf`（参考 [ai-static-sites/docs/nginx.md](../ai-static-sites/docs/nginx.md)，主站禁止直连 `/wp-content/uploads/ai-sites/`，预览域配置 `/_ai_sites_internal/` `internal` + `types {}` 并拦截 `wp-admin`/`wp-json` 等路径，FastCGI 指向 `127.0.0.1:9000`）。
3. 校验并重载 Nginx：
```bash
nginx -t && systemctl reload nginx
```

### 2.4 部署插件与后台初始化
1. 在本机仓库根目录运行同步命令（见第 3 节）。
2. 打开 `https://myweb.example.com/wp-admin/` 完成 WordPress 安装向导，启用 `AI Static Sites` 插件。
3. 进入「设置 → AI Static Sites」：
   - 预览子域名：`https://` + `sites.example.com`
   - 勾选启用 Nginx `X-Accel-Redirect`，前缀保持 `/_ai_sites_internal/`
   - 选择首页模板与创作者个人公开页模板并保存。

---

## 3. 日常插件更新发布

在本地仓库根目录执行：

```bash
rsync -avz --delete --exclude='.DS_Store' \
  ./ai-static-sites/ \
  your-wp-server:/var/www/wp.example.com/wp-content/plugins/ai-static-sites/

ssh your-wp-server 'chown -R 33:33 /var/www/wp.example.com/wp-content/plugins/ai-static-sites'
```

发布后快速冒烟检查：
```bash
curl -fsS -o /dev/null -w "home=%{http_code}\n" https://sites.example.com/
curl -fsS https://sites.example.com/_aiss/home.json | head -c 300 && echo ""
```

---

## 4. 备份包结构约定

每日备份归档保存在本机项目的 `backups/` 目录（已加入 `.gitignore`，不入库），命名格式为 `backups/wp-backup-YYYY-MM-DD.zip`，包内结构如下：

```text
wp-backup-YYYY-MM-DD.zip
├── manifest.json                         # 备份时间、来源主机、大小与 SHA-256 校验
├── db.sql                                # wp-ai-db 的 mariadb-dump --single-transaction 一致性导出
├── wp-config.php                         # 含 AUTH_SALT / SECURE_AUTH_SALT 等签名密钥
├── uploads/                              # 原 /var/www/wp.example.com/wp-content/uploads/
│   ├── ai-sites/{post_id}/...            # 所有创作者静态站点文件
│   └── 2026/...                          # 媒体库文件（含创作者封面图）
├── opt-wp-ai-sites/
│   ├── docker-compose.yml
│   ├── .env                              # 数据库凭据
│   ├── uploads.ini
│   └── zz-pool.conf
└── nginx/
    └── wp.example.com.conf
```

> **安全提示**：`backups/` 包含线上数据库、`.env` 和 `wp-config.php`，切勿上传到公开仓库或网盘未加密目录。

### 备份与本地演练脚本
- 手动执行备份：`AISS_SSH_HOST=your-wp-server ./scripts/backup-server.sh`（自动增量同步到 `backups/.mirror/`、打包校验当天 ZIP 并清理 30 天前旧包）
- 本地 Docker 恢复演练：`AISS_PROD_MAIN_URL=https://myweb.example.com AISS_PROD_PREVIEW_URL=https://sites.example.com ./scripts/restore-to-local.sh [backups/wp-backup-YYYY-MM-DD.zip]`（自动替换域名为 `myweb.localhost` / `sites.localhost`）

---

## 5. 用备份数据从头重建服务器（灾备恢复 Runbook）

当服务器损坏、迁移新机或数据误删时，按以下 7 步可在一台全新 Linux 服务器上完整恢复所有创作者、文章、静态站点、封面图与自定义模板。

### 步骤 1：准备新服务器与上传备份包
在新服务器上安装 `docker`（含 `docker compose`）、`nginx`、`certbot`、`unzip`、`rsync`，并将备份包传到新机：

```bash
scp backups/wp-backup-YYYY-MM-DD.zip new-server:/tmp/restore.zip
```

登录新服务器解压到临时目录：
```bash
ssh new-server
mkdir -p /tmp/aiss-restore
unzip -q /tmp/restore.zip -d /tmp/aiss-restore
```

### 步骤 2：恢复 `/opt/wp-ai-sites/` 编排配置
```bash
mkdir -p /opt/wp-ai-sites /var/www/wp.example.com
cp /tmp/aiss-restore/opt-wp-ai-sites/docker-compose.yml /opt/wp-ai-sites/
cp /tmp/aiss-restore/opt-wp-ai-sites/.env /opt/wp-ai-sites/
cp /tmp/aiss-restore/opt-wp-ai-sites/uploads.ini /opt/wp-ai-sites/
cp /tmp/aiss-restore/opt-wp-ai-sites/zz-pool.conf /opt/wp-ai-sites/
chmod 600 /opt/wp-ai-sites/.env
```

### 步骤 3：启动容器（自动释放干净的 WordPress 核心代码）
```bash
cd /opt/wp-ai-sites
docker compose up -d
```

等待数据库就绪（直到输出 `mysqld is alive` / `mariadb is alive`）：
```bash
until docker exec wp-ai-db sh -c 'mariadb-admin ping -h 127.0.0.1 -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" --silent'; do
  sleep 2
done
```

### 步骤 4：恢复数据库（`db.sql`）
```bash
docker exec -i wp-ai-db sh -c \
  'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"' \
  < /tmp/aiss-restore/db.sql
```

### 步骤 5：恢复 `wp-config.php`、`uploads/` 并部署最新插件代码
```bash
# 1. 恢复 wp-config.php（保持原 Salt，避免既有预览链接/会话密钥失效）
cp /tmp/aiss-restore/wp-config.php /var/www/wp.example.com/wp-config.php

# 2. 恢复 uploads（含 ai-sites 静态站点目录与媒体库封面图）
rm -rf /var/www/wp.example.com/wp-content/uploads
cp -a /tmp/aiss-restore/uploads /var/www/wp.example.com/wp-content/uploads

# 3. 修正 WordPress 目录属主为容器内的 www-data (33:33)
chown -R 33:33 /var/www/wp.example.com/wp-content/uploads /var/www/wp.example.com/wp-config.php
```

然后在本机仓库根目录把插件代码同步到新服务器：
```bash
rsync -avz --delete --exclude='.DS_Store' \
  ./ai-static-sites/ \
  new-server:/var/www/wp.example.com/wp-content/plugins/ai-static-sites/

ssh new-server 'chown -R 33:33 /var/www/wp.example.com/wp-content/plugins/ai-static-sites'
```

### 步骤 6：恢复 Nginx 配置与 HTTPS 证书
1. 将 DNS 切到新服务器 IP 后，先签发 TLS 证书：
```bash
certbot certonly --webroot -w /usr/share/nginx/html \
  -d wp.example.com -d myweb.example.com -d sites.example.com
```
2. 恢复 Nginx 站点配置并重载：
```bash
cp /tmp/aiss-restore/nginx/wp.example.com.conf /etc/nginx/conf.d/wp.example.com.conf
nginx -t && systemctl reload nginx
```
3. 清理临时解压文件（避免留存明文 `.env` 与 `db.sql`）：
```bash
rm -rf /tmp/aiss-restore /tmp/restore.zip
```

### 步骤 7：恢复后上线验收清单
逐项确认以下检查全部通过：
- [ ] 主站后台登录：`https://myweb.example.com/wp-admin/` 可用原管理员账号登录，插件处于激活状态。
- [ ] 预览子域名首页：`https://sites.example.com/` 返回 `200`，创作者列表与自定义/内置模板正常渲染。
- [ ] 首页 JSON 接口：`https://sites.example.com/_aiss/home.json` 返回正确的 `total_creators` 与创作者列表。
- [ ] 创作者个人公开页：`https://sites.example.com/{user}/` 返回 `200`，封面图与作品列表正常显示。
- [ ] 静态站点访问：`https://sites.example.com/{user}/{slug}/` 公开站点返回 `200`，子资源（CSS/JS/图片）加载正常。
- [ ] 私有站点鉴权：未带预览凭证访问私有站点返回 `404`；后台点击「私密预览」可换取 Cookie 正常访问。
- [ ] 隔离防线：`https://myweb.example.com/wp-content/uploads/ai-sites/` 返回 `404`；`https://sites.example.com/wp-admin/` 返回 `404`。
