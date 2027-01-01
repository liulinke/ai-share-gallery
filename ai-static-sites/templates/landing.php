<?php
/**
 * Public brand landing page served at / on the main WordPress host.
 *
 * @var array<string, mixed> $landing
 */
defined( 'ABSPATH' ) || exit;

$l_name        = (string) $landing['site_name'];
$l_subtitle    = trim( (string) ( $landing['site_subtitle'] ?? '' ) );
if ( '' === $l_subtitle ) {
	$l_subtitle = '记录与分享你与 AI 共同创作的作品';
}
$l_preview_url = (string) $landing['preview_url'];
$l_login_url   = (string) $landing['login_url'];
$l_reg_url     = (string) $landing['register_url'];
$l_support_url = (string) $landing['support_url'];
$l_terms_url   = (string) $landing['terms_url'];
$l_icon_url    = (string) $landing['icon_url'];
$l_email       = (string) ( $landing['support_email'] ?? '' );
$l_icp         = (string) ( $landing['icp_number'] ?? '' );
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $l_name ); ?> · <?php echo esc_html( $l_subtitle ); ?></title>
<link rel="icon" type="image/svg+xml" href="<?php echo esc_url( $l_icon_url ); ?>">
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
		--serif: "Noto Serif SC", "Source Han Serif SC", "Songti SC", Georgia, serif;
		--sans: -apple-system, BlinkMacSystemFont, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
	}
	* { box-sizing: border-box; }
	html, body { margin: 0; padding: 0; background: var(--bg); color: var(--ink); }
	body {
		font-family: var(--sans);
		font-size: 15px;
		line-height: 1.7;
		-webkit-font-smoothing: antialiased;
		min-height: 100vh;
		display: flex;
		flex-direction: column;
	}
	a { color: var(--accent); text-decoration: none; }
	a:hover { text-decoration: underline; }
	.wrap {
		width: 100%;
		max-width: 960px;
		margin: 0 auto;
		padding: 28px 20px 64px;
		flex: 1;
	}
	.nav {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 16px;
		padding-bottom: 20px;
		border-bottom: 1px solid var(--line);
		margin-bottom: 44px;
	}
	.brand {
		display: flex;
		align-items: center;
		gap: 12px;
		color: var(--ink);
		text-decoration: none !important;
	}
	.brand img { width: 38px; height: 38px; border-radius: 9px; }
	.brand-name {
		font-family: var(--serif);
		font-size: 20px;
		font-weight: 700;
	}
	.nav-links {
		display: flex;
		align-items: center;
		gap: 18px;
		font-size: 14px;
	}
	.nav-links a { color: var(--ink-soft); }
	.nav-links a:hover { color: var(--ink); }
	.hero {
		text-align: center;
		padding: 36px 24px 42px;
		background: var(--card);
		border: 1px solid var(--line);
		border-radius: 20px;
		box-shadow: 0 4px 20px rgba(23, 22, 20, 0.04);
		margin-bottom: 28px;
	}
	.kicker {
		display: inline-block;
		font-size: 12px;
		font-weight: 600;
		letter-spacing: 0.08em;
		color: var(--accent);
		background: #fff7ed;
		border: 1px solid #fed7aa;
		padding: 3px 12px;
		border-radius: 999px;
		margin-bottom: 16px;
	}
	h1 {
		margin: 0 auto 14px;
		max-width: 680px;
		font-family: var(--serif);
		font-size: 36px;
		line-height: 1.28;
		font-weight: 700;
	}
	.lead {
		margin: 0 auto 28px;
		max-width: 600px;
		color: var(--ink-soft);
		font-size: 16px;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		justify-content: center;
		gap: 12px;
	}
	.btn {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		padding: 11px 22px;
		border-radius: 999px;
		font-size: 15px;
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
	.features {
		display: grid;
		grid-template-columns: repeat(3, minmax(0, 1fr));
		gap: 18px;
		margin-bottom: 36px;
	}
	.feat {
		background: var(--card);
		border: 1px solid var(--line);
		border-radius: 14px;
		padding: 22px 22px 20px;
	}
	.feat-num {
		font-family: var(--serif);
		font-size: 13px;
		font-weight: 700;
		color: var(--accent);
		margin-bottom: 6px;
	}
	.feat h2 {
		margin: 0 0 8px;
		font-family: var(--serif);
		font-size: 18px;
		font-weight: 700;
	}
	.feat p {
		margin: 0;
		font-size: 14px;
		color: var(--ink-soft);
	}
	footer {
		text-align: center;
		font-size: 13px;
		color: var(--muted);
		padding: 20px 16px 32px;
		border-top: 1px solid var(--line);
	}
	@media (max-width: 760px) {
		h1 { font-size: 27px; }
		.features { grid-template-columns: 1fr; }
		.nav-links { gap: 12px; font-size: 13px; }
	}
</style>
</head>
<body>
<div class="wrap">
	<nav class="nav">
		<a class="brand" href="/">
			<img src="<?php echo esc_url( $l_icon_url ); ?>" alt="<?php echo esc_attr( $l_name ); ?>">
			<span class="brand-name"><?php echo esc_html( $l_name ); ?></span>
		</a>
		<div class="nav-links">
			<?php if ( '' !== $l_preview_url ) : ?>
				<a href="<?php echo esc_url( $l_preview_url ); ?>">作品目录</a>
			<?php endif; ?>
			<a href="<?php echo esc_url( $l_support_url ); ?>">使用指南</a>
			<a href="<?php echo esc_url( $l_login_url ); ?>">登录</a>
		</div>
	</nav>

	<section class="hero">
		<div class="kicker">AI 创作者作品馆</div>
		<h1>在 AI 时代，留下你的创作足迹</h1>
		<p class="lead">记录、陈列并分享你使用 AI 创作的每一个灵感作品。</p>
		<div class="actions">
			<?php if ( '' !== $l_preview_url ) : ?>
				<a class="btn btn-primary" href="<?php echo esc_url( $l_preview_url ); ?>">逛逛作品目录 →</a>
			<?php endif; ?>
			<a class="btn btn-ghost" href="<?php echo esc_url( $l_login_url ); ?>">创作者登录</a>
			<a class="btn btn-ghost" href="<?php echo esc_url( $l_reg_url ); ?>">邀请码注册</a>
		</div>
		<p style="margin:18px auto 0;font-size:13px;color:var(--muted);">当前仅支持受邀 AI 创作者凭邀请码入驻，暂未开放公开注册。<a href="<?php echo esc_url( $l_reg_url . '#apply-invite' ); ?>">申请邀请码 →</a></p>
	</section>

	<section class="features">
		<div class="feat">
			<div class="feat-num">01</div>
			<h2>轻松上传，即刻成页</h2>
			<p>无论是用豆包、DeepSeek 还是其他 AI 生成的网页作品，上传即可在线展示；先私密预览验收，满意再公开。</p>
		</div>
		<div class="feat">
			<div class="feat-num">02</div>
			<h2>你的专属作品馆</h2>
			<p>所有公开作品自动汇聚为个人主页，支持自定义封面图与暗色编辑、暖纸杂志两套主题风格。</p>
		</div>
		<div class="feat">
			<div class="feat-num">03</div>
			<h2>留存与分享</h2>
			<p>每件作品都有独立链接，发给微信好友直接打开体验，留存你与 AI 的每一次漫游探索。</p>
		</div>
	</section>
</div>

<footer>
	<?php echo esc_html( $l_name ); ?>
	· <a href="<?php echo esc_url( $l_support_url ); ?>">创作者使用指南</a>
	· <a href="<?php echo esc_url( $l_terms_url ); ?>">创作者协议</a>
	<?php if ( '' !== $l_email ) : ?>
		· <a href="mailto:<?php echo esc_attr( $l_email ); ?>"><?php echo esc_html( $l_email ); ?></a>
	<?php endif; ?>
	<?php if ( '' !== $l_icp ) : ?>
		· <a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener"><?php echo esc_html( $l_icp ); ?></a>
	<?php endif; ?>
</footer>
</body>
</html>
