<?php
/**
 * Public profile page on the preview host.
 * Override with the `aiss_profile_template` filter. Available: $data (array).
 *
 * @var array $data
 */
defined( 'ABSPATH' ) || exit;

$aiss_name  = (string) $data['name'];
$aiss_sites = (array) $data['sites'];
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $aiss_name ); ?> 的静态作品</title>
<meta name="description" content="<?php echo esc_attr( $aiss_name ); ?> 公开分享的静态网页作品">
<style>
	:root{--bg:#f6f7fb;--card:#fff;--text:#1f2330;--muted:#6b7183;--line:#e7e9f0;--accent:#4f5bd5;--accent-2:#8a56e8}
	@media (prefers-color-scheme:dark){:root{--bg:#0f1117;--card:#181b24;--text:#e8eaf1;--muted:#9aa1b5;--line:#272b38;--accent:#8b95ff;--accent-2:#b48cff}}
	*{box-sizing:border-box}
	html,body{margin:0}
	body{background:var(--bg);color:var(--text);font:16px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Hiragino Sans GB","Microsoft YaHei",sans-serif;-webkit-font-smoothing:antialiased}
	.wrap{max-width:1120px;margin:0 auto;padding:48px 20px 64px}
	header{display:flex;align-items:center;gap:20px;margin-bottom:36px}
	header img{width:72px;height:72px;border-radius:50%;border:3px solid var(--card);box-shadow:0 4px 16px rgba(0,0,0,.08);flex:none}
	h1{font-size:28px;line-height:1.25;margin:0 0 4px;letter-spacing:-.01em}
	.sub{color:var(--muted);margin:0;font-size:14px}
	.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:20px;list-style:none;margin:0;padding:0}
	.card{position:relative;display:flex;flex-direction:column;height:100%;background:var(--card);border:1px solid var(--line);border-radius:16px;padding:22px 22px 18px;transition:transform .18s ease,box-shadow .18s ease,border-color .18s ease}
	.card::before{content:"";position:absolute;inset:0 0 auto 0;height:4px;border-radius:16px 16px 0 0;background:linear-gradient(90deg,var(--accent),var(--accent-2));opacity:.85}
	.card:hover{transform:translateY(-3px);box-shadow:0 12px 32px rgba(30,40,90,.12);border-color:transparent}
	.card h2{font-size:18px;line-height:1.35;margin:4px 0 8px;word-break:break-word}
	.card h2 a{color:inherit;text-decoration:none}
	.card h2 a::after{content:"";position:absolute;inset:0;border-radius:16px}
	.card p{color:var(--muted);font-size:14px;margin:0 0 16px;flex:1;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden;word-break:break-word}
	.meta{display:flex;justify-content:space-between;align-items:center;font-size:13px;color:var(--muted);border-top:1px dashed var(--line);padding-top:12px}
	.open{color:var(--accent);font-weight:600}
	.empty{background:var(--card);border:1px dashed var(--line);border-radius:16px;padding:56px 24px;text-align:center;color:var(--muted)}
	.empty strong{display:block;color:var(--text);font-size:18px;margin-bottom:6px}
	footer{margin-top:48px;text-align:center;font-size:13px;color:var(--muted)}
	footer a{color:inherit}
	@media (max-width:600px){
		.wrap{padding:28px 16px 48px}
		header{gap:14px;margin-bottom:24px}
		header img{width:56px;height:56px}
		h1{font-size:22px}
		.grid{grid-template-columns:1fr;gap:14px}
		.card{padding:18px 18px 14px}
	}
</style>
</head>
<body>
<div class="wrap">
	<header>
		<?php if ( ! empty( $data['avatar'] ) ) : ?>
			<img src="<?php echo esc_url( $data['avatar'] ); ?>" alt="" width="72" height="72" referrerpolicy="no-referrer">
		<?php endif; ?>
		<div>
			<h1><?php echo esc_html( $aiss_name ); ?> 的静态作品</h1>
			<p class="sub">共 <?php echo (int) count( $aiss_sites ); ?> 个公开站点</p>
		</div>
	</header>

	<?php if ( $aiss_sites ) : ?>
		<ul class="grid">
			<?php foreach ( $aiss_sites as $aiss_site ) : ?>
				<li>
					<article class="card">
						<h2><a href="<?php echo esc_attr( $aiss_site['url'] ); ?>"><?php echo esc_html( $aiss_site['title'] ); ?></a></h2>
						<p><?php echo esc_html( '' !== trim( (string) $aiss_site['description'] ) ? $aiss_site['description'] : '暂无简介' ); ?></p>
						<div class="meta">
							<time><?php echo esc_html( $aiss_site['modified'] ); ?></time>
							<span class="open">打开 →</span>
						</div>
					</article>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php else : ?>
		<div class="empty">
			<strong>还没有公开的作品</strong>
			<?php echo esc_html( $aiss_name ); ?> 暂时没有公开分享任何静态网页，稍后再来看看吧。
		</div>
	<?php endif; ?>

	<footer>发布于 <a href="<?php echo esc_url( $data['main_url'] ); ?>"><?php echo esc_html( $data['main_name'] ); ?></a></footer>
</div>
</body>
</html>
