<?php
/**
 * Admin-only operations & management handbook served at /admin_guide.
 *
 * @var array<string, mixed> $guide
 */
defined( 'ABSPATH' ) || exit;

$g_name        = (string) $guide['site_name'];
$g_icon_url    = (string) $guide['icon_url'];
$g_preview_url = (string) $guide['preview_url'];
$g_settings_url = (string) $guide['settings_url'];
$g_invites_url = (string) $guide['invites_url'];
$g_sites_url   = (string) $guide['sites_url'];
$g_users_url   = (string) $guide['users_url'];
$g_support_url = (string) $guide['support_url'];
$g_terms_url   = (string) $guide['terms_url'];
$g_reg_url     = (string) $guide['register_url'];
$g_email       = (string) $guide['support_email'];
$g_icp         = (string) $guide['icp_number'];
$g_smtp_on     = (bool) $guide['smtp_enabled'];
$g_smtp_host   = (string) $guide['smtp_host'];
$g_max_zip     = (int) $guide['max_zip_mb'];
$g_max_unzip   = (int) $guide['max_unzip_mb'];
$g_max_files   = (int) $guide['max_files'];
$g_user_sites  = (int) $guide['max_sites_per_user'];
$g_user_mb     = (int) $guide['max_user_storage_mb'];
$g_inv_active  = (int) $guide['invites_active'];
$g_inv_used    = (int) $guide['invites_used'];
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>管理员运维手册 · <?php echo esc_html( $g_name ); ?></title>
<link rel="icon" type="image/svg+xml" href="<?php echo esc_url( $g_icon_url ); ?>">
<link rel="preconnect" href="https://fonts.loli.net" crossorigin>
<link rel="stylesheet" href="https://fonts.loli.net/css2?family=Noto+Serif+SC:wght@500;600;700&display=swap">
<style>
	:root {
		--bg: #f6f3ec;
		--card: #fffdf9;
		--ink: #171614;
		--ink-soft: #4a463f;
		--muted: #7c756a;
		--line: #e4ddd0;
		--accent: #c2410c;
		--accent-bg: #fff7ed;
		--ok-bg: #f0fdf4;
		--ok-ink: #166534;
		--warn-bg: #fefce8;
		--warn-ink: #854d0e;
		--code-bg: #17181d;
		--code-ink: #f3f3f1;
		--serif: "Noto Serif SC", "Source Han Serif SC", "Songti SC", Georgia, serif;
		--sans: -apple-system, BlinkMacSystemFont, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
		--mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
	}
	* { box-sizing: border-box; }
	html, body { margin: 0; padding: 0; background: var(--bg); color: var(--ink); }
	body {
		font-family: var(--sans);
		font-size: 15px;
		line-height: 1.7;
		-webkit-font-smoothing: antialiased;
	}
	a { color: var(--accent); text-decoration: none; }
	a:hover { text-decoration: underline; }
	.wrap {
		max-width: 920px;
		margin: 0 auto;
		padding: 36px 20px 72px;
	}
	.hero {
		background: var(--card);
		border: 1px solid var(--line);
		border-radius: 16px;
		padding: 30px 32px 26px;
		margin-bottom: 24px;
		box-shadow: 0 2px 12px rgba(23, 22, 20, 0.04);
	}
	.brand-row {
		display: flex;
		align-items: center;
		gap: 14px;
		margin-bottom: 12px;
	}
	.brand-row img { width: 44px; height: 44px; border-radius: 10px; flex: none; }
	.kicker {
		display: inline-block;
		font-size: 12px;
		font-weight: 600;
		color: var(--accent);
		letter-spacing: 0.06em;
	}
	h1 {
		margin: 2px 0 0;
		font-family: var(--serif);
		font-size: 27px;
		font-weight: 700;
		line-height: 1.25;
	}
	.lead { margin: 10px 0 18px; color: var(--ink-soft); }
	.quick-grid {
		display: grid;
		grid-template-columns: repeat(4, minmax(0, 1fr));
		gap: 10px;
		margin-bottom: 18px;
	}
	.stat {
		background: #faf6ee;
		border: 1px solid var(--line);
		border-radius: 10px;
		padding: 10px 12px;
	}
	.stat-k { font-size: 12px; color: var(--muted); }
	.stat-v { font-size: 15px; font-weight: 700; color: var(--ink); margin-top: 2px; }
	.badge-ok { color: var(--ok-ink); }
	.badge-warn { color: var(--warn-ink); }
	.actions { display: flex; flex-wrap: wrap; gap: 10px; }
	.btn {
		display: inline-flex;
		align-items: center;
		padding: 8px 16px;
		border-radius: 999px;
		font-size: 13px;
		font-weight: 600;
		text-decoration: none !important;
	}
	.btn-primary { background: var(--ink); color: #fff; border: 1px solid var(--ink); }
	.btn-primary:hover { background: var(--accent); border-color: var(--accent); }
	.btn-ghost { background: transparent; color: var(--ink); border: 1px solid #cfc6b6; }
	.btn-ghost:hover { border-color: var(--ink); }
	.toc {
		display: flex;
		flex-wrap: wrap;
		gap: 8px 16px;
		font-size: 13px;
		margin-top: 18px;
		padding-top: 14px;
		border-top: 1px dashed var(--line);
	}
	.toc a { color: var(--ink-soft); }
	.section {
		background: var(--card);
		border: 1px solid var(--line);
		border-radius: 14px;
		padding: 24px 28px;
		margin-bottom: 18px;
	}
	h2 {
		margin: 0 0 12px;
		font-family: var(--serif);
		font-size: 20px;
		font-weight: 700;
	}
	h3 { margin: 18px 0 8px; font-size: 15px; font-weight: 600; }
	p { margin: 0 0 10px; color: var(--ink-soft); }
	ul, ol { margin: 0 0 12px; padding-left: 22px; color: var(--ink-soft); }
	li { margin-bottom: 6px; }
	li strong { color: var(--ink); }
	code {
		font-family: var(--mono);
		font-size: 13px;
		background: #f1ece2;
		color: var(--ink);
		padding: 1px 6px;
		border-radius: 4px;
	}
	pre {
		margin: 10px 0 14px;
		padding: 13px 16px;
		background: var(--code-bg);
		color: var(--code-ink);
		border-radius: 10px;
		overflow-x: auto;
		font-family: var(--mono);
		font-size: 13px;
		line-height: 1.6;
	}
	pre code { background: transparent; color: inherit; padding: 0; }
	table { width: 100%; border-collapse: collapse; margin: 10px 0 14px; font-size: 14px; }
	th, td { text-align: left; padding: 9px 12px; border-bottom: 1px solid var(--line); vertical-align: top; }
	th { width: 28%; background: #faf6ee; color: var(--ink); font-weight: 600; }
	td { color: var(--ink-soft); }
	footer { text-align: center; font-size: 13px; color: var(--muted); margin-top: 28px; }
	@media (max-width: 720px) {
		.quick-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
		.hero, .section { padding: 20px 18px; }
	}
</style>
</head>
<body>
<div class="wrap">
	<header class="hero">
		<div class="brand-row">
			<img src="<?php echo esc_url( $g_icon_url ); ?>" alt="<?php echo esc_attr( $g_name ); ?>">
			<div>
				<div class="kicker">仅限站点管理员可见</div>
				<h1><?php echo esc_html( $g_name ); ?> · 管理员运维手册</h1>
			</div>
		</div>
		<p class="lead">汇总创作者入驻、合规治理、邮件发信、模板定制及服务器备份/灾备的全部常用操作，随时对照执行。</p>

		<div class="quick-grid">
			<div class="stat">
				<div class="stat-k">邀请码状态</div>
				<div class="stat-v">可用 <?php echo (int) $g_inv_active; ?> / 已用 <?php echo (int) $g_inv_used; ?></div>
			</div>
			<div class="stat">
				<div class="stat-k">SMTP 发信</div>
				<div class="stat-v <?php echo $g_smtp_on ? 'badge-ok' : 'badge-warn'; ?>">
					<?php echo $g_smtp_on ? '已启用' : '未启用'; ?>
				</div>
			</div>
			<div class="stat">
				<div class="stat-k">单用户配额</div>
				<div class="stat-v"><?php echo (int) $g_user_sites; ?> 站 / <?php echo (int) $g_user_mb; ?> MB</div>
			</div>
			<div class="stat">
				<div class="stat-k">ICP 备案号</div>
				<div class="stat-v"><?php echo '' !== $g_icp ? esc_html( $g_icp ) : '未填写'; ?></div>
			</div>
		</div>

		<div class="actions">
			<a class="btn btn-primary" href="<?php echo esc_url( $g_invites_url ); ?>">邀请码管理</a>
			<a class="btn btn-ghost" href="<?php echo esc_url( $g_sites_url ); ?>">全部静态站点</a>
			<a class="btn btn-ghost" href="<?php echo esc_url( $g_settings_url ); ?>">插件设置</a>
			<a class="btn btn-ghost" href="<?php echo esc_url( $g_users_url ); ?>">用户与协议记录</a>
		</div>

		<nav class="toc" aria-label="目录">
			<a href="#invites">1. 发放邀请码</a>
			<a href="#moderation">2. 违规下架与审计</a>
			<a href="#smtp">3. 飞书 SMTP 配置</a>
			<a href="#quotas">4. 配额与模板定制</a>
			<a href="#ops">5. 部署、备份与巡检</a>
			<a href="#routes">6. 全站关键地址</a>
		</nav>
	</header>

	<section class="section" id="invites">
		<h2>一、创作者入驻与邀请码管理</h2>
		<ul>
			<li><strong>生成邀请码</strong>：前往 <a href="<?php echo esc_url( $g_invites_url ); ?>">AI 静态站点 → 邀请码管理</a>，设置数量（1～50）和备注（如对方邮箱或批次名），点击生成。</li>
			<li><strong>一码一人原则</strong>：每个邀请码仅限 1 人注册使用一次，用完后自动失效并记录注册者用户名与时间。</li>
			<li><strong>发放方式</strong>：直接把带码注册链接 <code><?php echo esc_html( $g_reg_url ); ?>?code=AI-XXXX-XXXX</code> 发给受邀创作者，对方打开后会自动回填邀请码。</li>
			<li><strong>作废未使用码</strong>：在邀请码表格右侧点击「作废」即可立即失效。</li>
		</ul>
	</section>

	<section class="section" id="moderation">
		<h2>二、合规治理、协议留痕与违规下架</h2>
		<ul>
			<li><strong>协议强制勾选</strong>：创作者注册与登录时必须勾选同意 <a href="<?php echo esc_url( $g_terms_url ); ?>" target="_blank" rel="noopener">《创作者协议》</a>（前端禁用提交按钮 + 服务端 `authenticate` 硬拦截，不影响 REST API 应用程序密码）。</li>
			<li><strong>签署审计留痕</strong>：在 <a href="<?php echo esc_url( $g_users_url ); ?>">用户列表</a> 的「创作者协议」列中可查看每位用户的同意版本号与时间。</li>
			<li><strong>一键违规下架并锁定</strong>：在 <a href="<?php echo esc_url( $g_sites_url ); ?>">全部静态站点</a> 列表将鼠标悬停于涉事站点，点击红色<strong>「违规下架」</strong>。站点会立即转为私有并加锁，创作者在后台和 REST API 均无法自行改回公开；确认整改完成后可点绿色「解除锁定」。</li>
			<li><strong>举报受理</strong>：公开页脚「违规举报」会引导发送至客服邮箱 <code><?php echo esc_html( $g_email ); ?></code>。</li>
		</ul>
	</section>

	<section class="section" id="smtp">
		<h2>三、配置飞书企业邮 SMTP（打通找回密码）</h2>
		<p>前往 <a href="<?php echo esc_url( $g_settings_url ); ?>">设置 → AI Static Sites</a>，在「SMTP 邮件发信」栏填写：</p>
		<table>
			<tr><th>主机</th><td><code><?php echo esc_html( '' !== $g_smtp_host ? $g_smtp_host : 'smtp.feishu.cn' ); ?></code></td></tr>
			<tr><th>端口 / 加密</th><td><code>465</code> / <code>SSL</code></td></tr>
			<tr><th>发信账号</th><td><code><?php echo esc_html( '' !== $g_email ? $g_email : 'support@example.com' ); ?></code></td></tr>
			<tr><th>专用密码</th><td>在飞书邮箱网页版「设置 → 第三方客户端登录」生成的专用密码（仅存数据库，不写入 Git）</td></tr>
		</table>
		<p>保存后，使用设置页底部的<strong>「发送测试邮件」</strong>按钮验证收信；测试通过即代表「忘记密码」重置邮件已正常工作。</p>
	</section>

	<section class="section" id="quotas">
		<h2>四、资源配额与前后台模板定制</h2>
		<table>
			<tr><th>当前单站限制</th><td>上传包 ≤ <?php echo (int) $g_max_zip; ?> MB / 解压后 ≤ <?php echo (int) $g_max_unzip; ?> MB / 文件数 ≤ <?php echo (int) $g_max_files; ?> 个</td></tr>
			<tr><th>当前单用户总配额</th><td>最多 <?php echo (int) $g_user_sites; ?> 个站点 / 总存储 ≤ <?php echo (int) $g_user_mb; ?> MB（管理员自动豁免）</td></tr>
			<tr><th>首页与个人页风格</th><td>在 <a href="<?php echo esc_url( $g_settings_url ); ?>">插件设置</a> 中可切换「暗色编辑风」「暖纸杂志风」或上传自定义单文件 HTML 模板；开启「允许创作者自选内置皮肤」后，创作者可在个人资料页自选皮肤。</td></tr>
			<tr><th>安全防护</th><td>登录连续失败 10 次 / 注册 5 次（15 分钟内）自动触发 IP 限流；线上 PHP 已关闭 <code>expose_php</code> 隐藏版本头。</td></tr>
		</table>
	</section>

	<section class="section" id="ops">
		<h2>五、部署、备份与灾备演练（本机命令）</h2>
		<pre><code># 1. 一键跑自动化测试 + 部署线上 + 线上冒烟检查
AISS_REMOTE_HOST=your-wp-server AISS_MAIN_URL=https://myweb.example.com AISS_PREVIEW_URL=https://sites.example.com ./scripts/deploy.sh

# 2. 手动执行一次线上全量备份（默认保留 30 天）
AISS_SSH_HOST=your-wp-server ./scripts/backup-server.sh

# 3. 灾备演练：把任意备份 ZIP 恢复到本地 Docker 验证数据完整
AISS_PROD_MAIN_URL=https://myweb.example.com AISS_PROD_PREVIEW_URL=https://sites.example.com ./scripts/restore-to-local.sh backups/wp-backup-YYYY-MM-DD.zip</code></pre>
		<p>线上架构细节与裸机 7 步重建手册见仓库文档 <code>docs/deployment.md</code>。</p>
	</section>

	<section class="section" id="routes">
		<h2>六、全站关键地址速查</h2>
		<table>
			<tr><th>主站品牌落地页</th><td><a href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( home_url( '/' ) ); ?></a></td></tr>
			<tr><th>公开作品目录首页</th><td><a href="<?php echo esc_url( $g_preview_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $g_preview_url ); ?></a></td></tr>
			<tr><th>邀请码注册页</th><td><a href="<?php echo esc_url( $g_reg_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $g_reg_url ); ?></a></td></tr>
			<tr><th>创作者使用指南</th><td><a href="<?php echo esc_url( $g_support_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $g_support_url ); ?></a></td></tr>
			<tr><th>创作者协议</th><td><a href="<?php echo esc_url( $g_terms_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $g_terms_url ); ?></a></td></tr>
			<tr><th>管理员手册（本页）</th><td><code><?php echo esc_html( home_url( '/admin_guide' ) ); ?></code>（仅管理员可访问）</td></tr>
		</table>
	</section>

	<footer>
		<?php echo esc_html( $g_name ); ?> · 管理员运维手册 · <a href="<?php echo esc_url( $g_settings_url ); ?>">返回后台设置</a>
	</footer>
</div>
</body>
</html>
