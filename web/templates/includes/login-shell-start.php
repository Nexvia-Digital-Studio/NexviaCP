<?php
$nx_auth_is_tr = (($_SESSION["language"] ?? "") === "tr" || ($_SESSION["LANGUAGE"] ?? "") === "tr");
$nx_auth_tr = static function (string $en, string $tr) use ($nx_auth_is_tr): string {
	return $nx_auth_is_tr ? $tr : _($en);
};
$nx_auth_ver = defined("NEXVIA_VERSION") ? NEXVIA_VERSION : ($_SESSION["VERSION"] ?? "2.2.0");
$nx_auth_app = $_SESSION["APP_NAME"] ?? "Nexvia Control Panel";
$nx_auth_step = $nx_auth_step ?? 0;
?>
<script>
try {
	var savedTheme = localStorage.getItem('nx_theme');
	if (savedTheme === 'dark' || savedTheme === 'default') {
		document.documentElement.setAttribute('data-theme', savedTheme);
	}
} catch (e) {}
</script>
<div class="nx-auth-layout">
	<!-- Left Editorial Artwork Showcase -->
	<aside class="nx-auth-visual" aria-hidden="true">
		<img src="/images/login-hero.jpg" alt="" class="nx-auth-visual-bg" loading="eager">
		<div class="nx-auth-visual-scrim"></div>
		<div class="nx-auth-visual-inner">
			<div class="nx-auth-brand">
				<img src="/images/logo.webp" alt="<?= tohtml($nx_auth_app) ?>" width="28" height="28">
				<span class="nx-auth-brand-name"><?= tohtml($nx_auth_app) ?></span>
				<span class="nx-auth-brand-ver">v<?= tohtml($nx_auth_ver) ?></span>
			</div>

			<div class="nx-auth-hero">
				<span class="nx-auth-pill">
					<span class="nx-auth-pill-dot"></span>
					<?= tohtml($nx_auth_tr("Modern Server & Cloud Operations", "Modern Sunucu & Bulut Yönetimi")) ?>
				</span>
				<h2 class="nx-auth-headline">
					<?= tohtml($nx_auth_tr(
						"Your infrastructure, unified, fast, and effortlessly controlled.",
						"Altyapınız tek merkezde, hızlı ve her an kontrol altında."
					)) ?>
				</h2>
				<p class="nx-auth-lead">
					<?= tohtml($nx_auth_tr(
						"Manage web domains, isolated containers, mail, databases, WAF security, and AI self-healing from one lightweight workspace.",
						"Web siteleri, izole konteynerler, e-posta, veritabanı, WAF güvenliği ve AI oto-onarım akışlarını tek hafif arayüzden yönetin."
					)) ?>
				</p>

				<div class="nx-auth-features">
					<div class="nx-auth-feat">
						<span class="nx-auth-feat-icon"><i class="fas fa-bolt"></i></span>
						<div>
							<strong><?= tohtml($nx_auth_tr("Instant Deploy & Docker", "Anlık Deploy & Docker")) ?></strong>
							<span><?= tohtml($nx_auth_tr("GitHub CI/CD, API runtimes & demos", "GitHub CI/CD, API servisleri ve demolar")) ?></span>
						</div>
					</div>
					<div class="nx-auth-feat">
						<span class="nx-auth-feat-icon"><i class="fas fa-shield-halved"></i></span>
						<div>
							<strong><?= tohtml($nx_auth_tr("WAF & AI Self-Healing", "WAF & AI Oto-Onarım")) ?></strong>
							<span><?= tohtml($nx_auth_tr("Real-time threat shield & recovery", "Canlı tehdit kalkanı ve otomatik kurtarma")) ?></span>
						</div>
					</div>
					<div class="nx-auth-feat">
						<span class="nx-auth-feat-icon"><i class="fas fa-gauge-high"></i></span>
						<div>
							<strong><?= tohtml($nx_auth_tr("Isolated Cache & Backups", "İzole Önbellek & Yedek")) ?></strong>
							<span><?= tohtml($nx_auth_tr("Redis, Nginx microcache & cloud sync", "Redis, Nginx önbelleği ve bulut yedeği")) ?></span>
						</div>
					</div>
				</div>
			</div>

			<div class="nx-auth-visual-foot">
				<span>Nexvia Digital Studio</span>
				<span class="nx-auth-sec-badge"><i class="fas fa-lock"></i> <?= tohtml($nx_auth_tr("Encrypted Session · 2FA Ready", "Şifreli Oturum · 2FA Destekli")) ?></span>
			</div>
		</div>
	</aside>

	<!-- Right Clean Form Workspace -->
	<section class="nx-auth-pane">
		<div class="nx-auth-pane-top">
			<a href="/" class="nx-auth-mobile-brand">
				<img src="/images/logo.webp" alt="<?= tohtml($nx_auth_app) ?>" width="26" height="26">
				<span><?= tohtml($nx_auth_app) ?></span>
			</a>
			<button
				type="button"
				class="nx-theme-toggle"
				data-toggle-theme
				title="<?= tohtml($nx_auth_tr("Switch Light / Dark theme", "Açık / Koyu tema değiştir")) ?>"
				aria-label="<?= tohtml($nx_auth_tr("Switch Light / Dark theme", "Açık / Koyu tema değiştir")) ?>"
			>
				<i class="fas fa-sun nx-theme-icon-light"></i>
				<i class="fas fa-moon nx-theme-icon-dark"></i>
			</button>
		</div>

		<div class="nx-auth-pane-body">
			<div class="login nx-auth-form-wrap">
				<?php if ($nx_auth_step > 0) { ?>
					<div class="nx-auth-steps" aria-label="Login progress">
						<span class="nx-auth-step <?= $nx_auth_step >= 1 ? "is-active" : "" ?> <?= $nx_auth_step > 1 ? "is-done" : "" ?>">
							<span>1</span><?= tohtml($nx_auth_tr("Account", "Hesap")) ?>
						</span>
						<span class="nx-auth-step-line"></span>
						<span class="nx-auth-step <?= $nx_auth_step >= 2 ? "is-active" : "" ?> <?= $nx_auth_step > 2 ? "is-done" : "" ?>">
							<span>2</span><?= tohtml($nx_auth_tr("Password", "Parola")) ?>
						</span>
						<?php if ($nx_auth_step >= 3) { ?>
							<span class="nx-auth-step-line"></span>
							<span class="nx-auth-step is-active">
								<span>3</span>2FA
							</span>
						<?php } ?>
					</div>
				<?php } ?>
