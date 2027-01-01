# AI Share Gallery — AI 漫游记（`ai-static-sites`）

[![PHPUnit CI](https://github.com/liulinke/ai-share-gallery/actions/workflows/ci.yml/badge.svg)](https://github.com/liulinke/ai-share-gallery/actions/workflows/ci.yml)
[![License: GPL v2+](https://img.shields.io/badge/License-GPL_v2%2B-blue.svg)](./LICENSE)

中文 | [English](./README.md)

一套开源、可自托管的 WordPress 静态网页托管插件与完整部署方案，专为 **AI 创作者** 设计：直接拖拽上传单个 `.html`、`.zip` 或整个本地项目文件夹，或由 AI 助手通过 REST API 一键发布；所有作品部署在**独立预览子域名**上，与 WordPress 主站 Cookie 严格隔离。

---

## 在线演示（AI 漫游记）

本项目已上线运行「**AI 漫游记** — 记录与分享你与 AI 共同创作的作品」：

- **公开作品目录（预览子域名）**：https://sites.liulinke.com/
- **主站与创作后台**：https://myweb.liulinke.com/
- **创作者使用指南**：https://myweb.liulinke.com/support
- **创作者协议**：https://myweb.liulinke.com/terms
- **邀请码注册 / 申请邀请码**：https://myweb.liulinke.com/register

---

## 为什么做这个项目？

用豆包、DeepSeek、ChatGPT、Claude、Cursor 等工具生成的交互网页、小游戏、可视化工具，如果直接和 WordPress 同域托管，会带来严重的 XSS 盗取后台 Cookie 风险；而让非开发创作者去折腾 GitHub Pages / Vercel / 服务器门槛又太高。

**AI Static Sites** 兼顾了**零门槛体验**与**生产级安全**：

1. **双域名严格隔离**：主站（如 `myweb.example.com`）负责登录、管理与品牌门户；预览子域名（如 `sites.example.com`）仅托管静态作品、作品目录与创作者公开主页，彻底隔离 WordPress 登录 Cookie。
2. **多种极简上传方式**：支持后台拖拽单个 `.html`/`.htm`、`.zip` 压缩包，或**直接选择整个文件夹**（浏览器端自动打包并跳过危险脚本文件），也支持 AI 助手通过 WordPress 应用程序密码（Application Passwords）调用 REST API 一键发布。
3. **无状态私有预览**：私有作品采用「一次性 HMAC 预览令牌 → 2 小时有效 `HttpOnly` 作用域 Cookie」两阶段鉴权；私有与不存在站点返回字节级一致 404，防止存在性探测。
4. **数据与 UI 完全分离**：目录首页（`/_aiss/home.json`）与创作者公开页（`/_aiss/profile/{user}.json`）均采用结构化 JSON + 单文件 HTML 模板渲染，内置「**暗色编辑风**」与「**暖纸杂志风**」双响应式皮肤，支持管理员自定义模板和创作者自选皮肤。

---

## 核心特性

- **创作者体验**
  - 单 HTML / ZIP / 整文件夹上传，自动过滤 `.php`/`.sh`/`.exe` 等危险文件并原子切换部署目录。
  - **本地自定义头像上传**（全局接管 WordPress 头像，无需 Gravatar）、创作者主页封面、单作品封面与个人公开页皮肤选择。
  - 创作者后台精简模式（隐藏非管理员无关的 WordPress 菜单）+ 媒体库按作者严格隔离。
  - 内置「内测反馈」通道（支持最多 3 张私密截图附件与邮件通知）。
  - 可选独立作品页左下角 Shadow DOM 隔离「返回创作者主页」悬浮入口。
- **公开运营与安全治理**
  - 邀请码自助注册（`/register`、一人一码）、后台批量生成/作废邀请码，以及访客「申请邀请码」表单。
  - 《创作者协议》（`/terms`）登录/注册前后端双重强制校验与同意版本/时间/IP 留痕。
  - 管理员「违规下架并锁定」（强制私有且禁止创作者改回公开）与公开页脚违规举报。
  - 单用户站点数（默认 20）与总存储（默认 500 MB）配额、登录/注册 IP 限流、内置轻量 SMTP 发信、可选 ICP 备案号与轻量站点浏览量（PV）。
- **性能与可维护性**
  - 支持 PHP 鉴权门禁 + Nginx `X-Accel-Redirect` 高性能静态文件分发。
  - 基于不可变 `post_id` 的磁盘存储路径，修改访问标识不搬移文件。
  - 默认非破坏性卸载（保护已发布作品与元数据）。

---

## 快速开始（本地 Docker 测试环境）

仓库内置开箱即用的 Docker Compose 环境（WordPress PHP-FPM + MariaDB + 双域名 Nginx）：

```bash
# 启动预置测试环境（admin/admin + 10 位测试创作者各 1~10 篇作品 + 3 位新创作者）
./docker/env.sh seeded

# 切换到干净空环境（仅 admin/admin）
./docker/env.sh empty

# 查看状态 / 停止
./docker/env.sh status
./docker/env.sh down
```

### 运行自动化测试（PHPUnit）

全套测试纯内存运行（无需数据库），覆盖路由鉴权、安全边界、上传流水线、REST API、运营治理、反馈通道与端到端 HTTP 流程（85+ tests，1,000+ assertions）：

```bash
phpunit -c phpunit.xml.dist
# 或：php /path/to/phpunit.phar -c phpunit.xml.dist
```

---

## 生产环境部署

1. 将 `ai-static-sites/` 目录放入 WordPress 的 `wp-content/plugins/` 并启用 **AI Static Sites**。
2. 为主站域名与预览子域名配置 DNS 和 Nginx（参见 [ai-static-sites/docs/nginx.md](./ai-static-sites/docs/nginx.md) 与 [docs/deployment.md](./docs/deployment.md)）。
3. 在后台 **设置 → AI Static Sites** 中配置预览子域名、客服邮箱、邀请码申请接收邮箱，以及可选的 SMTP 发信和 `X-Accel-Redirect`。
4. 在后台 **设置 → 常规** 中设置站点标题与副标题（副标题会自动展示在预览子域名目录首页）。

### 配套 AI 一键发布 Skill

仓库内置 [skills/publish-static-site/SKILL.md](./skills/publish-static-site/SKILL.md)，可接入 AI 编程助手，实现自动打包、路径自检并通过应用程序密码一键部署或更新站点。

---

## 目录结构

```text
ai-static-sites/          WordPress 插件源码（includes / templates / assets / docs）
docker/                   本地 Docker 测试环境与一键重置脚本
docs/                     生产部署与灾备手册、架构决策记录（docs/adr/）
scripts/                  生产部署、自动备份与本地恢复演练脚本
skills/                   配套 AI 一键发布 Skill
tests/                    纯内存 PHPUnit 单元与端到端 HTTP 测试套件
```

架构决策记录见 [docs/adr/](./docs/adr/)，领域术语表见 [GLOSSARY.md](./GLOSSARY.md)。

---

## 开源协议

本项目基于 [GNU General Public License v2.0 or later](./LICENSE)（`GPL-2.0-or-later`）开源。
