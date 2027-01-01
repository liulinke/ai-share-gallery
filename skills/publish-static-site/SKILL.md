---
name: publish-static-site
description: >-
  将当前 AI 会话中生成的静态网页或前端项目打包、自检并发布、更新、切换可见性或下线到 WordPress AI Static Sites 托管服务。
  Publish, deploy, update, toggle visibility, list, or unpublish a static website or frontend build
  created in an AI session to a WordPress `ai-static-sites` server via REST API and Application Passwords.
  Use when the user asks to "发布网页", "部署到我的 WordPress", "上线这个静态站点", "更新已发布的页面",
  "改成私有/公开", "下线/删除站点", "publish static site", or "deploy this HTML/dist".
---

# Publish Static Site (`ai-static-sites`)

将本地单个 HTML 文件、静态目录或前端构建产物打包为**静态包（Static Package）**，通过 WordPress `ai-static-sites/v1` REST API 发布或更新为**静态站点（Static Site）**，并在**预览子域名（Preview Subdomain）**完成可用性自检。

脚本位置：`scripts/publish.sh`（相对于本 Skill 目录）。

## 1. 凭据加载与缺失引导（安全红线）

`scripts/publish.sh` 按以下优先级加载鉴权凭据：
1. 环境变量：`AISS_SITE_URL`、`AISS_USERNAME`、`AISS_APP_PASSWORD`（优先级最高，可覆盖凭据文件中的同名项）。
2. 本地凭据文件：`~/.config/aiss/credentials`（可通过 `AISS_CREDENTIALS_FILE` 覆盖路径，建议权限 `chmod 600`）。

> **安全红线：绝对不要要求用户在聊天窗口中粘贴明文密码或 Application Password！**

如果凭据缺失，停止发布并引导用户在**自己的终端**完成一次性配置：

1. 登录 WordPress 主站后台 → **用户（Users）** → **个人资料（Profile）** → **应用程序密码（Application Passwords）**。
2. 输入设备名称（如 `ai-static-sites-cli`），点击「添加新的应用程序密码」，复制生成的密码。
3. 在用户自己的终端中执行：

```bash
mkdir -p ~/.config/aiss
cat <<'EOF' > ~/.config/aiss/credentials
AISS_SITE_URL=https://your-wordpress-site.example.com
AISS_USERNAME=your_wp_username
AISS_APP_PASSWORD="xxxx xxxx xxxx xxxx xxxx xxxx"
EOF
chmod 600 ~/.config/aiss/credentials
```

配置完成后再重新执行发布。

## 2. 识别发布输入（Input Detection）

在调用脚本前，先确认用户要发布的本地路径类型：

1. **单个 `.html` / `.htm` 文件**：直接作为输入路径传入。
2. **静态目录**：根目录包含 `index.html` 或 `index.htm`，直接传入该目录。
3. **前端工程目录（含 `package.json`）**：
   - 若已存在构建产物目录（`dist/`、`build/` 或 `out/`）且其内包含 `index.html`/`index.htm`，`publish.sh` 会自动识别该产物目录（也可显式传入 `dist/`）。
   - 若尚未构建，先运行项目构建命令（如 `npm run build`）生成产物，再进行路径自检与发布。

打包时 `publish.sh package` 会自动排除 `.git`、`node_modules`、`.DS_Store`、`Thumbs.db`、`desktop.ini`、`.env`、`.env.*`、`*.pem`、`*.key`、`.phpunit.cache`、`__MACOSX`。

## 3. 发布前路径自检（Preflight Root-Relative Path Check）

由于静态站点运行在独立预览子域名的子路径下（如 `https://sites.example.com/<creator>/<slug>/`），HTML 中以 `/` 开头的本地根相对资源路径会指向子域名根目录导致 404（详见 ADR-0002）。

发布前先运行自检：

```bash
bash <skill_dir>/scripts/publish.sh check-paths <target_path> --json
```

- 扫描 `.html` / `.htm` 中的 `href="/..."` 和 `src="/..."`（自动忽略 `//...`、`/#...`、`http://`、`https://`、`data:`、`mailto:` 及单独的 `/`）。
- 退出码 `0`：路径干净，可继续发布。
- 退出码 `2`：检测到根相对路径。**先向用户展示命中的文件与行号，并主动提出将其改为 `./...` 相对路径**；仅在用户明确确认无需修改时，才在发布命令中加 `--skip-path-check`。

## 4. 首次发布与默认可见性

- **Skill 默认采用公开可见性（`--visibility publish`）**，发布成功后立即返回可直接分享的公开 URL。
- 仅当用户**明确要求私有发布**（如「先发成私有」「仅我可见」）时，才传入 `--visibility private`（返回带 5 分钟有效期的**预览链接令牌**预览链接）。
- 首次发布默认 `--on-conflict error`，避免静默覆盖已有站点。

```bash
bash <skill_dir>/scripts/publish.sh publish <target_path> \
  --title "<站点标题>" \
  --slug "<站点标识>" \
  --visibility publish \
  --on-conflict error
```

### 发布后烟雾自检（Smoke Check）

对于 `--visibility publish` 的静态站点，`publish.sh` 在上传成功后会自动向返回的 `public_url` 发送 HTTP 请求校验返回 **HTTP 200**。若非 200，脚本会输出诊断信息并以非零状态退出，此时应先排查预览子域名配置或文件结构，不要向用户汇报发布成功。

## 5. 同会话更新与冲突处理（HTTP 409）

### 同会话持续迭代
- 首次发布成功后，在当前会话中**记住返回的 `id`**（以及 `slug` 和 `public_url`）。
- 同一会话后续修改网页并重新发布时，直接调用 `update --post-id <id>` 全量替换静态包，避免重复创建或触发冲突：

```bash
bash <skill_dir>/scripts/publish.sh update --post-id <id> <target_path>
```

### 站点标识冲突（HTTP 409 → 退出码 `49`）
当首次发布遇到同名**站点标识（Site Slug）**时，`publish.sh` 会将包含 `existing_site` 的 JSON 输出到 stdout 并以退出码 **49** 退出。此时必须：
1. 向用户展示已有站点的 `title`、`slug`、`modified`（最后修改时间）及 `public_url`。
2. 询问用户选择：
   - **覆盖更新原站点**：使用 `--on-conflict overwrite`，或使用 `update --post-id <existing_id> <target_path>`。
   - **重命名新建站点**：使用 `--on-conflict rename`（或指定新的 `--slug`）。

## 6. 站点管理常用命令

### 切换可见性（公开 ↔ 私有）

```bash
# 切换为私有（返回 5 分钟有效预览链接）
bash <skill_dir>/scripts/publish.sh update --post-id <id> --visibility private

# 切换为公开（自动校验公开 URL 返回 HTTP 200）
bash <skill_dir>/scripts/publish.sh update --post-id <id> --visibility publish
```

### 查看名下静态站点列表

```bash
bash <skill_dir>/scripts/publish.sh list
bash <skill_dir>/scripts/publish.sh list --slug "<站点标识>"
```

### 下线 / 删除静态站点

```bash
# 移入回收站（可恢复）
bash <skill_dir>/scripts/publish.sh delete --post-id <id>

# 彻底删除（不可恢复，操作前需向用户确认）
bash <skill_dir>/scripts/publish.sh delete --post-id <id> --force
```

## 7. 交付输出要求

每次发布或更新完成后，向用户清晰汇报：
- 站点 `id` 与 `slug`
- 当前可见性（`publish` / `private`）
- 可访问链接（公开站点给出 `public_url`；私有站点给出 `preview_url` 并注明 5 分钟有效期）
- 烟雾自检结果（公开站点确认 HTTP 200）
