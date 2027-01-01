<?php
/**
 * Public creator support & onboarding guide served at /support (no login required).
 *
 * @var array<string, mixed> $support
 */
defined( 'ABSPATH' ) || exit;

$s_name        = (string) $support['site_name'];
$s_admin_url   = (string) $support['admin_url'];
$s_login_url   = (string) $support['login_url'];
$s_preview_url = (string) $support['preview_url'];
$s_icon_url    = (string) $support['icon_url'];
$s_email       = isset( $support['support_email'] ) ? (string) $support['support_email'] : '';
$s_icp         = isset( $support['icp_number'] ) ? (string) $support['icp_number'] : '';
$s_max_zip     = (int) $support['max_zip_mb'];
$s_max_unzip   = (int) $support['max_unzip_mb'];
$s_max_files   = (int) $support['max_files'];
$s_preview_host = '' !== $s_preview_url ? rtrim( $s_preview_url, '/' ) : 'https://sites.example.com';
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>创作者使用指南 · <?php echo esc_html( $s_name ); ?></title>
<link rel="icon" type="image/svg+xml" href="<?php echo esc_url( $s_icon_url ); ?>">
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
		max-width: 880px;
		margin: 0 auto;
		padding: 36px 20px 72px;
	}
	.hero {
		background: var(--card);
		border: 1px solid var(--line);
		border-radius: 16px;
		padding: 32px 32px 28px;
		margin-bottom: 28px;
		box-shadow: 0 2px 12px rgba(23, 22, 20, 0.04);
	}
	.brand-row {
		display: flex;
		align-items: center;
		gap: 14px;
		margin-bottom: 14px;
	}
	.brand-row img {
		width: 44px;
		height: 44px;
		border-radius: 11px;
		flex: none;
	}
	.kicker {
		font-family: var(--mono);
		font-size: 12px;
		letter-spacing: 0.08em;
		text-transform: uppercase;
		color: var(--accent);
	}
	h1 {
		margin: 2px 0 0;
		font-family: var(--serif);
		font-size: 28px;
		line-height: 1.25;
		font-weight: 700;
	}
	.lead {
		margin: 12px 0 22px;
		color: var(--ink-soft);
		font-size: 15px;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 12px;
	}
	.btn {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		padding: 9px 18px;
		border-radius: 999px;
		font-size: 14px;
		font-weight: 600;
		text-decoration: none !important;
		transition: background-color 0.15s ease, border-color 0.15s ease;
	}
	.btn-primary {
		background: var(--ink);
		color: #ffffff;
		border: 1px solid var(--ink);
	}
	.btn-primary:hover { background: var(--accent); border-color: var(--accent); }
	.btn-ghost {
		background: transparent;
		color: var(--ink);
		border: 1px solid #cfc6b6;
	}
	.btn-ghost:hover { border-color: var(--ink); }
	.toc {
		display: flex;
		flex-wrap: wrap;
		gap: 8px 16px;
		font-size: 13px;
		margin-top: 20px;
		padding-top: 16px;
		border-top: 1px dashed var(--line);
		color: var(--muted);
	}
	.toc a { color: var(--ink-soft); }
	.section {
		background: var(--card);
		border: 1px solid var(--line);
		border-radius: 14px;
		padding: 26px 30px;
		margin-bottom: 20px;
	}
	h2 {
		margin: 0 0 14px;
		font-family: var(--serif);
		font-size: 21px;
		font-weight: 700;
		line-height: 1.35;
	}
	h3 {
		margin: 20px 0 8px;
		font-size: 16px;
		font-weight: 600;
	}
	p { margin: 0 0 12px; color: var(--ink-soft); }
	ol, ul { margin: 0 0 14px; padding-left: 22px; color: var(--ink-soft); }
	li { margin-bottom: 8px; }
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
		margin: 12px 0 16px;
		padding: 14px 16px;
		background: var(--code-bg);
		color: var(--code-ink);
		border-radius: 10px;
		overflow-x: auto;
		font-family: var(--mono);
		font-size: 13px;
		line-height: 1.6;
	}
	pre code { background: transparent; color: inherit; padding: 0; }
	.callout {
		background: var(--accent-bg);
		border-left: 3px solid var(--accent);
		padding: 12px 16px;
		border-radius: 0 8px 8px 0;
		margin: 14px 0;
		font-size: 14px;
		color: var(--ink-soft);
	}
	table {
		width: 100%;
		border-collapse: collapse;
		margin: 12px 0 16px;
		font-size: 14px;
	}
	th, td {
		text-align: left;
		padding: 10px 12px;
		border-bottom: 1px solid var(--line);
		vertical-align: top;
	}
	th { width: 32%; color: var(--ink); font-weight: 600; background: #faf6ee; }
	td { color: var(--ink-soft); }
	footer {
		text-align: center;
		font-size: 13px;
		color: var(--muted);
		margin-top: 32px;
	}
	@media (max-width: 640px) {
		.wrap { padding: 20px 14px 48px; }
		.hero, .section { padding: 20px 18px; }
		h1 { font-size: 23px; }
		h2 { font-size: 19px; }
		th { width: 38%; }
	}
</style>
</head>
<body>
<div class="wrap">
	<header class="hero">
		<div class="brand-row">
			<img src="<?php echo esc_url( $s_icon_url ); ?>" alt="<?php echo esc_attr( $s_name ); ?>">
			<div>
				<div class="kicker">创作者指南</div>
				<h1><?php echo esc_html( $s_name ); ?> · 创作者使用指南</h1>
			</div>
		</div>
		<p class="lead">欢迎加入！这里专门用来托管和分享你用 AI 创作的交互式静态网页（单文件 HTML 或完整前端项目）。无需懂服务器运维，3 分钟就能把作品上线到独立预览域名。</p>
		<div class="actions">
			<a class="btn btn-primary" href="<?php echo esc_url( $s_admin_url ); ?>">登录后台发布 →</a>
			<?php if ( '' !== $s_preview_url ) : ?>
				<a class="btn btn-ghost" href="<?php echo esc_url( $s_preview_url ); ?>">逛逛作品目录</a>
			<?php endif; ?>
		</div>
		<nav class="toc" aria-label="目录">
			<a href="#quickstart">1. 快速发布</a>
			<a href="#doubao-deepseek">2. 豆包 / DeepSeek 零基础教程</a>
			<a href="#profile">3. 个人主页与封面</a>
			<a href="#packaging">4. 打包与路径规范</a>
			<a href="#limits">5. 格式与安全限制</a>
			<a href="#ai-publish">6. AI 一键发布</a>
			<a href="#faq">7. 常见问题</a>
		</nav>
	</header>

	<section class="section" id="quickstart">
		<h2>一、4 步完成发布</h2>
		<div class="callout" style="margin-bottom:14px;">
			<strong>入驻说明</strong>：当前仅支持受邀 AI 创作者凭邀请码入驻，暂未开放公开注册。还没有邀请码？<a href="<?php echo esc_url( home_url( '/register#apply-invite' ) ); ?>">点此留下邮箱申请 →</a>
		</div>
		<ol>
			<li><strong>注册并登录创作后台</strong>：凭邀请码在 <a href="<?php echo esc_url( home_url( '/register' ) ); ?>"><?php echo esc_html( home_url( '/register' ) ); ?></a> 完成自助注册（注册后会自动登录进入后台）；已有账号可直接从 <a href="<?php echo esc_url( $s_login_url ); ?>"><?php echo esc_html( $s_login_url ); ?></a> 登录。</li>
			<li><strong>新建静态站点</strong>：点击左侧菜单 <strong>「AI 静态站点」→「新建静态站点」</strong>，填写：
				<ul>
					<li><strong>标题</strong>：作品名称，公开后会展示在首页与你的个人公开页上。</li>
					<li><strong>站点标识</strong>：只能用小写字母、数字和连字符（如 <code>pomodoro</code>），决定访问地址 <code><?php echo esc_html( $s_preview_host ); ?>/{你的用户名}/{站点标识}/</code>；留空会自动生成。</li>
					<li><strong>简介</strong>：可选，展示在个人作品卡片上。</li>
				</ul>
			</li>
			<li><strong>上传静态包</strong>：可直接上传单个 <code>.html</code> 文件、<code>.zip</code> 压缩包，或直接点击<strong>「选择整个文件夹」</strong>（浏览器会自动打包成 ZIP 上传）。</li>
			<li><strong>先私有预览，再公开分享</strong>：
				<ul>
					<li>默认状态为<strong>「私有」</strong>，保存后点击<strong>「预览站点」</strong>即可在当前浏览器安全验收（未授权访客直接访问会看到 404）。</li>
					<li>确认效果无误后，将可见性切为<strong>「公开」</strong>并点击<strong>「保存」</strong>，作品即刻上线并自动出现在你的个人公开页与首页目录中。</li>
				</ul>
			</li>
		</ol>
	</section>

	<section class="section" id="doubao-deepseek">
		<h2>二、用豆包 / DeepSeek 生成网页并上线（零基础教程）</h2>
		<p>如果你平时主要用<strong>豆包、DeepSeek、Kimi、通义千问、腾讯元宝</strong>等国产 AI 对话软件，不懂任何代码，照下面 3 步就能把 AI 写的网页变成自己的独立网址：</p>

		<h3>第 1 步：把这段「防翻车提示词」发给豆包或 DeepSeek</h3>
		<p>国产 AI 默认有时会把代码拆成多个文件，或引用国外加载很慢的字体/图标库。发需求时带上下面几条约束，一次就能出成品（把第一句换成你想要做的网页）：</p>
		<pre><code id="aiss-cn-prompt">请帮我做一个【番茄钟倒计时 / 个人名片 / 趣味答题小游戏】网页。请严格满足以下要求：
1. 所有 HTML、CSS、JavaScript 代码必须写在同一个完整的单文件 HTML 中（从 &lt;!doctype html&gt; 写到 &lt;/html&gt;，不要省略任何代码）。
2. 不要引用 Google Fonts、jsdelivr、unpkg 等境外外链，图标请直接用内联 SVG 或 Emoji，保证国内网络秒开。
3. 界面精致美观，同时适配手机端和电脑端屏幕。
4. 不要使用不存在的假图片链接。</code></pre>
		<p><button type="button" class="btn btn-ghost" id="aiss-copy-prompt" style="cursor:pointer;padding:6px 14px;font-size:13px;">一键复制上方提示词</button> <span id="aiss-copy-msg" style="font-size:13px;color:#166534;margin-left:8px;"></span></p>

		<h3>第 2 步：把 AI 生成的代码保存为 <code>index.html</code></h3>
		<ul>
			<li><strong>豆包 / DeepSeek 网页版</strong>：等代码全部输出完毕后，点击代码块右上角的<strong>「复制」</strong>按钮（如果界面直接提供了「下载 HTML」按钮，也可直接下载并跳到第 3 步）。</li>
			<li><strong>最省事办法（推荐）</strong>：把刚复制的代码直接粘贴到下方输入框，点一下按钮就会自动生成标准的 UTF-8 <code>index.html</code> 文件下载到你的电脑，彻底避免 Windows 存成 <code>.txt</code> 或 Mac 变乱码的坑：</li>
		</ul>
		<div style="background:#faf6ee;border:1px solid var(--line);border-radius:10px;padding:14px 16px;margin:10px 0 14px;">
			<textarea id="aiss-html-paste" rows="5" placeholder="把从豆包 / DeepSeek 复制的整段代码粘贴到这里（带 ```html 标记也没关系，会自动清理）…" style="width:100%;padding:10px 12px;border:1px solid #d6cec0;border-radius:8px;font-family:var(--mono);font-size:12px;background:#fff;color:var(--ink);resize:vertical;"></textarea>
			<div style="display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin-top:10px;">
				<button type="button" class="btn btn-primary" id="aiss-download-html" style="cursor:pointer;padding:7px 16px;font-size:13px;">一键生成并下载 index.html</button>
				<span id="aiss-dl-msg" style="font-size:13px;color:var(--ink-soft);"></span>
			</div>
		</div>
		<details style="margin:8px 0 14px;font-size:14px;color:var(--ink-soft);">
			<summary style="cursor:pointer;color:var(--accent);font-weight:600;">或者手动用系统自带记事本保存（展开查看步骤）</summary>
			<ul style="margin-top:8px;">
				<li><strong>Windows 电脑</strong>：桌面右键「新建 → 文本文档」→ 粘贴代码 → 点左上角「文件 → 另存为」→ 文件名填 <code>index.html</code> → 下方「保存类型」务必改为<strong>「所有文件 (*.*)」</strong> → 编码选 <code>UTF-8</code> → 保存。</li>
				<li><strong>Mac 电脑</strong>：打开「文本编辑」→ 新建文稿 → 顶部菜单点<strong>「格式 → 制作纯文本」</strong>（这一步非常关键）→ 粘贴代码 → 存储为 <code>index.html</code>。</li>
			</ul>
		</details>

		<h3>第 3 步：上传到本站并分享</h3>
		<ol>
			<li>先在电脑上双击下载好的 <code>index.html</code>，在浏览器里确认效果满意；不满意就继续对豆包/DeepSeek 说「把背景改成浅色、字号加大，重新输出完整单文件 HTML」。</li>
			<li>登录后台进入<strong>「AI 静态站点 → 新建静态站点」</strong>，把 <code>index.html</code> 拖进上传框，填好标题和站点标识，点「保存」先私有预览，确认无误切为「公开」即可把链接发到微信群或朋友圈！</li>
		</ol>

		<div class="callout">
			<strong>豆包 / DeepSeek 常见 3 个小坑</strong>：<br>
			1. <strong>代码太长写到一半停了</strong>：看最后一行有没有 <code>&lt;/html&gt;</code>；如果没有，回复一句「代码被截断了，请把页面精简一点，重新完整输出单文件 HTML」。<br>
			2. <strong>页面打开空白或加载很慢</strong>：多半是 AI 引用了国外脚本库，对它说「去掉所有外部 CDN 链接，全部改用原生 HTML/CSS/JS 实现」。<br>
			3. <strong>想在网页里放自己的照片</strong>：把照片（如 <code>photo.jpg</code>）和 <code>index.html</code> 放进同一个文件夹，告诉 AI 用 <code>&lt;img src="./photo.jpg"&gt;</code> 引用，上传时点<strong>「选择整个文件夹」</strong>一起上传即可。
		</div>
	</section>

	<section class="section" id="profile">
		<h2>三、设置你的个人主页、封面与皮肤</h2>
		<p>每位创作者都拥有一个专属个人公开页：<code><?php echo esc_html( $s_preview_host ); ?>/{你的用户名}/</code>，聚合展示你名下全部公开作品。</p>
		<p>在后台左侧点击 <strong>「个人资料」</strong>（或站点列表页顶部的「设置主页封面与皮肤」按钮），可以自由完善：</p>
		<ul>
			<li><strong>显示名称与个人说明</strong>：填写昵称和一段个人简介，会直接显示在个人主页顶部。</li>
			<li><strong>创作者封面图</strong>：页面最下方「AI 静态站点主页封面」支持从媒体库上传图片或填写外部图片链接（推荐 16:10 横图）；未设置时系统会自动渲染高质感渐变占位图。</li>
			<li><strong>个人公开页皮肤</strong>：可在「个人公开页皮肤」下拉框里自由切换<strong>「跟随全站默认」「暗色编辑风」</strong>或<strong>「暖纸杂志风」</strong>。</li>
		</ul>
	</section>

	<section class="section" id="packaging">
		<h2>四、ZIP 打包与相对路径规范</h2>
		<h3>1. 根目录必须有 <code>index.html</code></h3>
		<p>以下两种压缩方式都支持（直接压缩整个文件夹时，系统会自动把最外层单文件夹展平，并忽略 <code>__MACOSX</code> / <code>.DS_Store</code>）：</p>
		<pre><code>✅ 方式 A（直接选中内部文件压缩）      ✅ 方式 B（右键压缩整个项目文件夹）
my-site.zip                            my-site.zip
├── index.html                         └── my-site/
├── style.css                              ├── index.html
└── assets/app.js                          └── assets/app.js</code></pre>

		<h3>2. 静态资源必须使用「相对路径」</h3>
		<p>你的作品部署在 <code>/{用户名}/{站点标识}/</code> 子路径下，请<strong>不要使用 <code>/</code> 开头的根路径</strong>：</p>
		<ul>
			<li>✅ 正确：<code>./assets/style.css</code>、<code>assets/app.js</code>、<code>images/cover.png</code></li>
			<li>❌ 错误：<code>/assets/style.css</code>、<code>/app.js</code>（会指向域名根目录导致 404）</li>
		</ul>
		<div class="callout">
			<strong>给 AI 的推荐提示词</strong>：请生成一个纯静态网页项目，入口文件命名为 <code>index.html</code>，所有 CSS、JS、图片、JSON 等本地资源都使用相对路径（如 <code>./assets/...</code>），不要以 <code>/</code> 开头。若使用 Vite 构建，请在 <code>vite.config.js</code> 中设置 <code>base: './'</code>，构建后上传 <code>dist</code> 目录即可。
		</div>
	</section>

	<section class="section" id="limits">
		<h2>五、支持的文件格式与安全限制</h2>
		<table>
			<tr>
				<th>单次上传大小上限</th>
				<td>≤ <?php echo (int) $s_max_zip; ?> MB</td>
			</tr>
			<tr>
				<th>解压后总大小上限</th>
				<td>≤ <?php echo (int) $s_max_unzip; ?> MB</td>
			</tr>
			<tr>
				<th>单站文件数上限</th>
				<td>≤ <?php echo (int) $s_max_files; ?> 个</td>
			</tr>
			<tr>
				<th>允许的静态资源</th>
				<td><code>html / htm / css / js / mjs / json / svg / png / jpg / webp / avif / gif / woff2 / mp3 / mp4 / wasm / pdf / md / glb</code> 等常见前端资源</td>
			</tr>
			<tr>
				<th>高危与非白名单文件（自动忽略）</th>
				<td>目录或压缩包内若夹带 <code>.sh / .php / .py / .exe / .htaccess / .user.ini</code> 或其他非白名单文件，系统会<strong>自动忽略（不写入磁盘）并给出警告提示</strong>，其余合法静态文件正常部署。</td>
			</tr>
			<tr>
				<th>结构性安全拦截（整包拒绝）</th>
				<td>包含符号链接、路径穿越（<code>../</code>）或缺少 <code>index.html</code> 的压缩包会被整包拒绝，原有线上版本保持不动。</td>
			</tr>
		</table>
	</section>

	<section class="section" id="ai-publish">
		<h2>六、进阶：用 AI 工具 + 应用程序密码一键发布</h2>
		<p>如果你在本地使用支持命令行/技能的 AI 编程助手，可以直接把生成的静态网页通过 REST API 一键推送上线，无需手动打开浏览器上传：</p>
		<ol>
			<li>登录后台，进入左侧<strong>「用户 → 个人资料」</strong>，滚动到页面底部的<strong>「应用程序密码」</strong>，输入名称（如 <code>ai-publish</code>）并点击「添加新的应用程序密码」，复制生成的 24 位密码。</li>
			<li>通过 Basic Auth（用户名 + 应用程序密码）调用 <code>POST <?php echo esc_html( rtrim( (string) home_url( '/' ), '/' ) ); ?>/wp-json/ai-static-sites/v1/sites</code> 上传 <code>.html</code> 或 <code>.zip</code> 包，即可自动创建或覆盖同名站点。</li>
			<li>支持参数：<code>title</code>（标题）、<code>slug</code>（站点标识）、<code>visibility</code>（<code>private</code> 或 <code>publish</code>）、<code>on_conflict=overwrite</code>（覆盖更新）。</li>
		</ol>
	</section>

	<section class="section" id="faq">
		<h2>七、常见问题排查</h2>
		<ul>
			<li><strong>页面打开了，但样式丢失或按钮没反应？</strong><br>按 F12 打开浏览器「网络」面板，若看到请求路径是 <code><?php echo esc_html( $s_preview_host ); ?>/assets/...</code>（少了用户名和站点标识），说明用了 <code>/</code> 开头的绝对路径，改为 <code>./assets/...</code> 重新上传即可。</li>
			<li><strong>更新上传失败，原来的页面会挂掉吗？</strong><br>不会。系统先在隔离临时目录完成全部解压与校验，全部通过后才会原子替换；失败时线上旧版本完好无损。</li>
			<li><strong>想临时下线或彻底删除作品？</strong><br>把可见性改回「私有」并保存即可立刻对外不可见；移入回收站后点「永久删除」会同步清理磁盘文件。</li>
			<li><strong>忘记密码、需要开通账号或遇到其他问题？</strong><br><?php if ( '' !== $s_email ) : ?>请发邮件联系客服：<a href="mailto:<?php echo esc_attr( $s_email ); ?>"><?php echo esc_html( $s_email ); ?></a>，我们会尽快协助处理。<?php else : ?>请联系站点管理员重置或开通创作者权限。<?php endif; ?></li>
		</ul>
	</section>

	<footer>
		<?php echo esc_html( $s_name ); ?> · <a href="<?php echo esc_url( $s_login_url ); ?>">创作者登录</a>
		· <a href="<?php echo esc_url( home_url( '/terms' ) ); ?>">创作者协议</a>
		<?php if ( '' !== $s_preview_url ) : ?>
			· <a href="<?php echo esc_url( $s_preview_url ); ?>">作品目录首页</a>
		<?php endif; ?>
		<?php if ( '' !== $s_email ) : ?>
			· 客服邮箱：<a href="mailto:<?php echo esc_attr( $s_email ); ?>"><?php echo esc_html( $s_email ); ?></a>
		<?php endif; ?>
		<?php if ( '' !== $s_icp ) : ?>
			· <a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener"><?php echo esc_html( $s_icp ); ?></a>
		<?php endif; ?>
	</footer>
</div>
<script>
(function () {
	var copyBtn = document.getElementById('aiss-copy-prompt');
	var promptEl = document.getElementById('aiss-cn-prompt');
	var copyMsg = document.getElementById('aiss-copy-msg');
	if (copyBtn && promptEl) {
		copyBtn.addEventListener('click', function () {
			var txt = promptEl.textContent || '';
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(txt).then(function () {
					copyMsg.textContent = '已复制，直接粘贴发给豆包或 DeepSeek 即可！';
				});
			}
		});
	}

	var dlBtn = document.getElementById('aiss-download-html');
	var area = document.getElementById('aiss-html-paste');
	var dlMsg = document.getElementById('aiss-dl-msg');
	if (dlBtn && area) {
		dlBtn.addEventListener('click', function () {
			var raw = (area.value || '').trim();
			if (!raw) {
				dlMsg.textContent = '请先粘贴从豆包或 DeepSeek 复制的 HTML 代码。';
				return;
			}
			raw = raw.replace(/^```(?:html|htm)?\s*/i, '').replace(/\s*```$/i, '').trim();
			var warn = raw.toLowerCase().indexOf('</html>') === -1 ? '（提示：未检测到 </html>，请确认代码没有被截断）' : '';
			var blob = new Blob([raw], { type: 'text/html;charset=utf-8' });
			var url = URL.createObjectURL(blob);
			var a = document.createElement('a');
			a.href = url;
			a.download = 'index.html';
			document.body.appendChild(a);
			a.click();
			document.body.removeChild(a);
			setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
			dlMsg.textContent = '已生成并下载 index.html！' + warn;
		});
	}
})();
</script>
</body>
</html>
