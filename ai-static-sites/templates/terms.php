<?php
/**
 * Public creator agreement served at /terms (no login required).
 *
 * @var array<string, mixed> $terms
 */
defined( 'ABSPATH' ) || exit;

$t_name        = (string) $terms['site_name'];
$t_login_url   = (string) $terms['login_url'];
$t_support_url = (string) $terms['support_url'];
$t_preview_url = (string) $terms['preview_url'];
$t_icon_url    = (string) $terms['icon_url'];
$t_email       = isset( $terms['support_email'] ) ? (string) $terms['support_email'] : '';
$t_icp         = isset( $terms['icp_number'] ) ? (string) $terms['icp_number'] : '';
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>创作者协议 · <?php echo esc_html( $t_name ); ?></title>
<link rel="icon" type="image/svg+xml" href="<?php echo esc_url( $t_icon_url ); ?>">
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
		--serif: "Noto Serif SC", "Source Han Serif SC", "Songti SC", Georgia, serif;
		--sans: -apple-system, BlinkMacSystemFont, "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
	}
	* { box-sizing: border-box; }
	html, body { margin: 0; padding: 0; background: var(--bg); color: var(--ink); }
	body {
		font-family: var(--sans);
		font-size: 15px;
		line-height: 1.75;
		-webkit-font-smoothing: antialiased;
	}
	a { color: var(--accent); text-decoration: none; }
	a:hover { text-decoration: underline; }
	.wrap {
		max-width: 820px;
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
	.brand-row img {
		width: 44px;
		height: 44px;
		border-radius: 10px;
		flex: none;
	}
	.kicker {
		font-size: 12px;
		letter-spacing: 0.08em;
		color: var(--accent);
		font-weight: 600;
	}
	h1 {
		margin: 2px 0 0;
		font-family: var(--serif);
		font-size: 27px;
		line-height: 1.25;
		font-weight: 700;
	}
	.lead {
		margin: 12px 0 0;
		color: var(--ink-soft);
		font-size: 15px;
	}
	.section {
		background: var(--card);
		border: 1px solid var(--line);
		border-radius: 14px;
		padding: 26px 30px;
		margin-bottom: 18px;
	}
	h2 {
		margin: 0 0 12px;
		font-family: var(--serif);
		font-size: 20px;
		font-weight: 700;
		line-height: 1.35;
	}
	p { margin: 0 0 12px; color: var(--ink-soft); }
	p:last-child { margin-bottom: 0; }
	ul, ol { margin: 0 0 12px; padding-left: 22px; color: var(--ink-soft); }
	li { margin-bottom: 8px; }
	li strong { color: var(--ink); }
	.callout {
		background: var(--accent-bg);
		border-left: 3px solid var(--accent);
		padding: 12px 16px;
		border-radius: 0 8px 8px 0;
		margin: 14px 0 0;
		font-size: 14px;
		color: var(--ink-soft);
	}
	footer {
		text-align: center;
		font-size: 13px;
		color: var(--muted);
		margin-top: 32px;
	}
	@media (max-width: 640px) {
		.wrap { padding: 20px 14px 48px; }
		.hero, .section { padding: 20px 18px; }
		h1 { font-size: 22px; }
		h2 { font-size: 18px; }
	}
</style>
</head>
<body>
<div class="wrap">
	<header class="hero">
		<div class="brand-row">
			<img src="<?php echo esc_url( $t_icon_url ); ?>" alt="<?php echo esc_attr( $t_name ); ?>">
			<div>
				<div class="kicker">合规与内容规范</div>
				<h1><?php echo esc_html( $t_name ); ?> · 创作者协议</h1>
			</div>
		</div>
		<p class="lead">欢迎成为「<?php echo esc_html( $t_name ); ?>」创作者。在登录后台或使用本平台发布、托管任何静态网页作品前，请仔细阅读本协议。勾选同意并登录即视为您已充分理解并承诺遵守以下全部条款。</p>
	</header>

	<section class="section">
		<h2>一、遵守国家法律法规</h2>
		<p>创作者在使用本平台制作、上传、托管、展示或分享任何网页、文字、图片、音视频、代码及其他信息时，必须严格遵守中华人民共和国宪法及现行有效法律法规，包括但不限于《中华人民共和国网络安全法》《中华人民共和国数据安全法》《中华人民共和国个人信息保护法》《互联网信息服务管理办法》等，自觉维护国家安全、社会公共利益与网络空间良好秩序。</p>
	</section>

	<section class="section">
		<h2>二、禁止发布的内容</h2>
		<p>创作者承诺绝不在本平台发布、上传、嵌入或传播含有以下任意情形的内容：</p>
		<ol>
			<li><strong>危害国家安全与不爱国言论</strong>：反对宪法确定的基本原则，危害国家安全、泄露国家秘密、颠覆国家政权、破坏国家统一、损害国家荣誉和利益、歪曲丑化历史或违背爱国主义精神的内容；</li>
			<li><strong>仇恨与歧视言论</strong>：煽动民族仇恨、民族歧视、破坏民族团结，或针对特定群体、地域、性别、宗教等发表仇恨、攻击、侮辱或煽动对立的言论；</li>
			<li><strong>暴力、谣言与违法信息</strong>：宣扬暴力、恐怖、极端主义、邪教、迷信，编造传播虚假谣言，扰乱经济秩序和社会秩序的内容；</li>
			<li><strong>低俗与侵害他人权益</strong>：淫秽、色情、赌博、诈骗、侮辱诽谤他人，或侵害他人名誉权、隐私权、肖像权等合法权益的内容；</li>
			<li><strong>恶意程序与安全风险</strong>：包含钓鱼欺诈页面、恶意脚本、木马病毒、未经授权的数据采集或其他危害平台及访客安全的内容。</li>
		</ol>
	</section>

	<section class="section">
		<h2>三、内容责任与知识产权</h2>
		<ul>
			<li>创作者对其名下发布的所有静态站点与展示内容（包括使用 AI 工具辅助生成的文本、代码、图像等）独立承担全部法律责任。</li>
			<li>创作者应确保上传的作品及素材拥有合法来源或已获相应授权，不得侵犯任何第三方的著作权、商标权、专利权或其他合法权益。</li>
		</ul>
	</section>

	<section class="section">
		<h2>四、违规处理机制</h2>
		<p>如发现创作者发布的公开或私有站点涉嫌违反法律法规或本协议约定，本平台有权在不提前通知的情况下，视情节采取以下一项或多项措施：</p>
		<ul>
			<li>立即将涉事站点设为私有、下线屏蔽或永久删除；</li>
			<li>限制发布权限、暂停或永久封禁创作者账号；</li>
			<li>依法保存相关记录，并配合国家有关主管部门进行调查处理。</li>
		</ul>
		<div class="callout">
			<strong>共同维护清朗创作环境</strong>：若您发现平台内存在违规或侵权内容，或对违规处理有异议，请随时通过客服邮箱联系我们处理。
		</div>
	</section>

	<section class="section">
		<h2>五、协议生效与联系方式</h2>
		<p>本协议自创作者在登录页面勾选同意并登录之时起生效。平台有权根据法律法规变化与运营需要对本协议进行更新，更新后的协议将在本页面公布。</p>
		<?php if ( '' !== $t_email ) : ?>
			<p>如有疑问、申诉或违规举报，请联系客服邮箱：<a href="mailto:<?php echo esc_attr( $t_email ); ?>"><?php echo esc_html( $t_email ); ?></a>。</p>
		<?php endif; ?>
	</section>

	<footer>
		<?php echo esc_html( $t_name ); ?>
		· <a href="<?php echo esc_url( $t_login_url ); ?>">返回登录</a>
		· <a href="<?php echo esc_url( $t_support_url ); ?>">创作者使用指南</a>
		<?php if ( '' !== $t_preview_url ) : ?>
			· <a href="<?php echo esc_url( $t_preview_url ); ?>">作品目录首页</a>
		<?php endif; ?>
		<?php if ( '' !== $t_email ) : ?>
			· <a href="mailto:<?php echo esc_attr( $t_email ); ?>"><?php echo esc_html( $t_email ); ?></a>
		<?php endif; ?>
		<?php if ( '' !== $t_icp ) : ?>
			· <a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener"><?php echo esc_html( $t_icp ); ?></a>
		<?php endif; ?>
	</footer>
</div>
</body>
</html>
