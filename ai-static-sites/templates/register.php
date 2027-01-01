<?php
/**
 * Public invite-code creator self-registration page served at /register (no login required).
 *
 * @var array<string, mixed> $reg
 */
defined( 'ABSPATH' ) || exit;

$r_name        = (string) $reg['site_name'];
$r_login_url   = (string) $reg['login_url'];
$r_support_url = (string) $reg['support_url'];
$r_terms_url   = (string) $reg['terms_url'];
$r_icon_url    = (string) $reg['icon_url'];
$r_email       = (string) ( $reg['support_email'] ?? '' );
$r_icp         = (string) ( $reg['icp_number'] ?? '' );
$r_error         = (string) ( $reg['error'] ?? '' );
$r_success       = (string) ( $reg['success'] ?? '' );
$r_apply_error   = (string) ( $reg['apply_error'] ?? '' );
$r_apply_success = (string) ( $reg['apply_success'] ?? '' );
$r_apply_email   = (string) ( $reg['apply_email'] ?? '' );
$r_apply_note    = (string) ( $reg['apply_note'] ?? '' );
$r_values        = is_array( $reg['values'] ?? null ) ? $reg['values'] : array();
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>邀请码注册 · <?php echo esc_html( $r_name ); ?></title>
<link rel="icon" type="image/svg+xml" href="<?php echo esc_url( $r_icon_url ); ?>">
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
		--mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
	}
	* { box-sizing: border-box; }
	html, body { margin: 0; padding: 0; background: var(--bg); color: var(--ink); }
	body {
		font-family: var(--sans);
		font-size: 15px;
		line-height: 1.6;
		-webkit-font-smoothing: antialiased;
		min-height: 100vh;
		display: flex;
		flex-direction: column;
		align-items: center;
		justify-content: center;
		padding: 32px 16px;
	}
	a { color: var(--accent); text-decoration: none; }
	a:hover { text-decoration: underline; }
	.card {
		width: 100%;
		max-width: 440px;
		background: var(--card);
		border: 1px solid var(--line);
		border-radius: 16px;
		padding: 32px 28px 28px;
		box-shadow: 0 4px 20px rgba(23, 22, 20, 0.05);
	}
	.head {
		display: flex;
		align-items: center;
		gap: 12px;
		margin-bottom: 18px;
	}
	.head img { width: 42px; height: 42px; border-radius: 10px; }
	.kicker { font-size: 12px; color: var(--accent); font-weight: 600; }
	h1 {
		margin: 2px 0 0;
		font-family: var(--serif);
		font-size: 22px;
		font-weight: 700;
		line-height: 1.25;
	}
	.alert {
		padding: 11px 14px;
		border-radius: 10px;
		font-size: 14px;
		margin-bottom: 16px;
	}
	.alert-err { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
	.alert-ok { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
	.field { margin-bottom: 14px; }
	.field label {
		display: block;
		font-size: 13px;
		font-weight: 600;
		margin-bottom: 5px;
		color: var(--ink);
	}
	.field input[type="text"],
	.field input[type="email"],
	.field input[type="password"] {
		width: 100%;
		padding: 10px 12px;
		border: 1px solid #d6cec0;
		border-radius: 8px;
		font-size: 15px;
		background: #ffffff;
		color: var(--ink);
	}
	.field input:focus {
		outline: none;
		border-color: var(--accent);
		box-shadow: 0 0 0 2px rgba(194, 65, 12, 0.14);
	}
	.hint { font-size: 12px; color: var(--muted); margin-top: 4px; }
	.terms-box {
		margin: 16px 0 18px;
		padding: 10px 12px;
		background: #faf6ee;
		border: 1px solid var(--line);
		border-radius: 8px;
		font-size: 13px;
		color: var(--ink-soft);
	}
	.terms-box label {
		display: flex;
		align-items: flex-start;
		gap: 8px;
		cursor: pointer;
	}
	.terms-box input { margin-top: 3px; }
	.btn {
		width: 100%;
		padding: 11px 16px;
		border: none;
		border-radius: 999px;
		background: var(--ink);
		color: #ffffff;
		font-size: 15px;
		font-weight: 600;
		cursor: pointer;
	}
	.btn:hover:not(:disabled) { background: var(--accent); }
	.btn:disabled { background: #a8a29e; cursor: not-allowed; }
	.sub-links {
		text-align: center;
		margin-top: 16px;
		font-size: 13px;
		color: var(--muted);
	}
	footer {
		margin-top: 22px;
		text-align: center;
		font-size: 12px;
		color: var(--muted);
	}
</style>
</head>
<body>
<div class="card">
	<div class="head">
		<img src="<?php echo esc_url( $r_icon_url ); ?>" alt="<?php echo esc_attr( $r_name ); ?>">
		<div>
			<div class="kicker">创作者入驻</div>
			<h1><?php echo esc_html( $r_name ); ?> · 邀请码注册</h1>
		</div>
	</div>

	<?php if ( '' !== $r_error ) : ?>
		<div class="alert alert-err"><?php echo esc_html( $r_error ); ?></div>
	<?php endif; ?>

	<?php if ( '' === $r_success ) : ?>
		<p style="margin:0 0 16px;padding:9px 12px;background:#faf6ee;border:1px solid var(--line);border-radius:8px;font-size:13px;color:var(--ink-soft);">当前仅支持受邀 AI 创作者凭邀请码入驻，暂未开放公开注册（一码一人）。</p>
	<?php endif; ?>

	<?php if ( '' !== $r_success ) : ?>
		<div class="alert alert-ok"><?php echo esc_html( $r_success ); ?></div>
		<p style="text-align:center;margin:18px 0 6px;">
			<a class="btn" style="display:inline-block;text-decoration:none;" href="<?php echo esc_url( $r_login_url ); ?>">立即前往登录 →</a>
		</p>
	<?php else : ?>
		<form method="post" action="">
			<div class="field">
				<label for="invite_code">邀请码</label>
				<input id="invite_code" type="text" name="invite_code" required autocomplete="off" placeholder="例如：AI-XXXX-XXXX" value="<?php echo esc_attr( (string) ( $r_values['invite_code'] ?? '' ) ); ?>" style="font-family:var(--mono);text-transform:uppercase;">
			</div>
			<div class="field">
				<label for="username">用户名（用于个人主页网址）</label>
				<input id="username" type="text" name="username" required pattern="[a-z][a-z0-9_\-]{2,31}" autocomplete="username" placeholder="小写字母开头，3～32 位" value="<?php echo esc_attr( (string) ( $r_values['username'] ?? '' ) ); ?>">
				<div class="hint">注册后不可更改，将作为你的作品目录路径。</div>
			</div>
			<div class="field">
				<label for="display_name">显示昵称（可选）</label>
				<input id="display_name" type="text" name="display_name" maxlength="40" placeholder="展示在首页与个人主页" value="<?php echo esc_attr( (string) ( $r_values['display_name'] ?? '' ) ); ?>">
			</div>
			<div class="field">
				<label for="email">电子邮箱</label>
				<input id="email" type="email" name="email" required autocomplete="email" placeholder="用于找回密码" value="<?php echo esc_attr( (string) ( $r_values['email'] ?? '' ) ); ?>">
			</div>
			<div class="field">
				<label for="password">登录密码</label>
				<input id="password" type="password" name="password" required minlength="8" autocomplete="new-password" placeholder="至少 8 位">
			</div>
			<div class="terms-box">
				<label for="accept_terms">
					<input id="accept_terms" type="checkbox" name="accept_terms" value="1" required>
					<span>我已阅读并同意 <a href="<?php echo esc_url( $r_terms_url ); ?>" target="_blank" rel="noopener">《创作者协议》</a>，遵守法律法规。</span>
				</label>
			</div>
			<button id="reg-submit" type="submit" class="btn" disabled>创建创作者账号</button>
		</form>
		<script>
		(function () {
			var box = document.getElementById('accept_terms');
			var btn = document.getElementById('reg-submit');
			if (!box || !btn) return;
			var ver = <?php echo wp_json_encode( class_exists( 'AISS_Governance' ) ? AISS_Governance::TERMS_VERSION : '1' ); ?>;
			function sync() {
				btn.disabled = !box.checked;
				try {
					if (window.localStorage && box.checked) {
						localStorage.setItem('aiss_terms_accepted_v', ver);
					}
				} catch (e) {}
			}
			sync();
			box.addEventListener('change', sync);
		})();
		</script>
	<?php endif; ?>

	<?php if ( '' === $r_success ) : ?>
		<div id="apply-invite" style="margin-top:22px;padding-top:18px;border-top:1px dashed var(--line);">
			<div style="font-size:14px;font-weight:600;margin-bottom:6px;color:var(--ink);">还没有邀请码？申请内测邀请码</div>
			<p style="margin:0 0 12px;font-size:13px;color:var(--muted);">留下你的电子邮箱，审核通过后我们将在一周内将邀请码发送到你的邮箱。</p>
			<?php if ( '' !== $r_apply_error ) : ?>
				<div class="alert alert-err"><?php echo esc_html( $r_apply_error ); ?></div>
			<?php endif; ?>
			<?php if ( '' !== $r_apply_success ) : ?>
				<div class="alert alert-ok"><?php echo esc_html( $r_apply_success ); ?></div>
			<?php endif; ?>
			<form method="post" action="#apply-invite">
				<input type="hidden" name="aiss_form_mode" value="apply_invite">
				<div class="field">
					<label for="apply_email">你的电子邮箱</label>
					<input id="apply_email" type="email" name="apply_email" required autocomplete="email" placeholder="name@example.com" value="<?php echo esc_attr( $r_apply_email ); ?>">
				</div>
				<div class="field">
					<label for="apply_note">简单介绍（可选）</label>
					<input id="apply_note" type="text" name="apply_note" maxlength="200" placeholder="例如：想用豆包 / DeepSeek 发布互动网页作品" value="<?php echo esc_attr( $r_apply_note ); ?>">
				</div>
				<button type="submit" class="btn" style="background:transparent;color:var(--ink);border:1px solid #cfc6b6;">提交邀请码申请</button>
			</form>
		</div>
		<div class="sub-links">
			已有账号？<a href="<?php echo esc_url( $r_login_url ); ?>">直接登录</a> · <a href="<?php echo esc_url( $r_support_url ); ?>">使用指南</a>
		</div>
	<?php endif; ?>
</div>
<?php if ( '' !== $r_icp ) : ?>
	<footer><a href="https://beian.miit.gov.cn/" target="_blank" rel="noopener"><?php echo esc_html( $r_icp ); ?></a></footer>
<?php endif; ?>
</body>
</html>
