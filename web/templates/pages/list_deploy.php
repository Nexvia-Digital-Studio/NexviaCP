<?php
// Customer & Admin Vercel-like Deploy Page Template
// Supports two modes:
//   - $deploy_mode === "list"   : domain picker with deploy state + "Yayınla" links
//   - $deploy_mode === "detail" : full single-domain deploy console

$nx_state_meta = static function (string $state): array {
	switch ($state) {
		case "live":
			return [
				"label" => __tr("Live", "Canlı"),
				"class" => "nx-dp-badge-live",
				"icon" => "fa-circle-check",
			];
		case "building":
			return [
				"label" => __tr("Building", "Derleniyor"),
				"class" => "nx-dp-badge-building",
				"icon" => "fa-spinner fa-spin",
			];
		case "queued":
			return [
				"label" => __tr("Queued", "Kuyrukta"),
				"class" => "nx-dp-badge-queued",
				"icon" => "fa-clock",
			];
		case "failed":
			return [
				"label" => __tr("Failed", "Başarısız"),
				"class" => "nx-dp-badge-failed",
				"icon" => "fa-circle-xmark",
			];
		default:
			return [
				"label" => __tr("Idle", "Hazır"),
				"class" => "nx-dp-badge-idle",
				"icon" => "fa-circle",
			];
	}
};

$nx_is_ro = ($read_only === "true") || !empty($is_read_only_session) || (!empty($domain_suspended) && empty($is_admin));
?>

<style>
.nx-dp-wrap {
	max-width: 1220px;
	margin: 0 auto;
	padding: 16px 0 36px;
}
.nx-dp-head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	margin-bottom: 18px;
}
.nx-dp-title-group {
	min-width: 0;
	flex: 1 1 240px;
}
.nx-dp-title {
	margin: 0;
	font-size: 1.35rem;
	font-weight: 700;
	color: var(--nx-text-heading, var(--color-text-heading));
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 10px;
	word-break: break-word;
}
.nx-dp-sub {
	margin: 4px 0 0;
	font-size: 0.875rem;
	color: var(--nx-text-muted, var(--color-text-muted));
}
.nx-dp-head-actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: center;
}
.nx-dp-grid {
	display: grid;
	grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr);
	gap: 18px;
	align-items: start;
}
.nx-dp-col {
	display: flex;
	flex-direction: column;
	gap: 18px;
	min-width: 0;
}
.nx-dp-card {
	background: var(--nx-surface, var(--color-background-card));
	border: 1px solid var(--nx-border, var(--border-color));
	border-radius: var(--nx-radius-md, 10px);
	box-shadow: var(--nx-shadow-xs, none);
	overflow: hidden;
	min-width: 0;
}
.nx-dp-card-head {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
	padding: 13px 16px;
	border-bottom: 1px solid var(--nx-border, var(--border-color));
	background: var(--nx-surface-2, transparent);
}
.nx-dp-card-title {
	margin: 0;
	font-size: 0.95rem;
	font-weight: 700;
	color: var(--nx-text-heading, var(--color-text-heading));
	display: inline-flex;
	align-items: center;
	gap: 8px;
}
.nx-dp-card-body {
	padding: 16px;
	min-width: 0;
}
.nx-dp-badge {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	padding: 3px 10px;
	border-radius: 999px;
	font-size: 0.75rem;
	font-weight: 700;
	white-space: nowrap;
}
.nx-dp-badge-live {
	background: rgba(22, 163, 74, 0.14);
	color: var(--icon-color-green, #16a34a);
}
.nx-dp-badge-building,
.nx-dp-badge-queued {
	background: rgba(37, 99, 235, 0.14);
	color: var(--nx-primary, #2563eb);
}
.nx-dp-badge-failed {
	background: rgba(220, 38, 38, 0.14);
	color: var(--icon-color-red, #dc2626);
}
.nx-dp-badge-idle {
	background: var(--nx-surface-2, rgba(100, 116, 139, 0.14));
	color: var(--nx-text-muted, #64748b);
}
.nx-dp-badge-warn {
	background: rgba(217, 119, 6, 0.15);
	color: var(--icon-color-orange, #d97706);
}
.nx-dp-steps {
	display: flex;
	flex-wrap: wrap;
	gap: 6px;
	margin: 0 0 14px;
	padding: 0;
	list-style: none;
}
.nx-dp-step {
	display: inline-flex;
	align-items: center;
	gap: 5px;
	padding: 4px 10px;
	border-radius: 999px;
	font-size: 0.76rem;
	font-weight: 600;
	border: 1px solid var(--nx-border, var(--border-color));
	color: var(--nx-text-muted, var(--color-text-muted));
	background: var(--nx-surface-2, transparent);
}
.nx-dp-step.is-done {
	border-color: rgba(22, 163, 74, 0.35);
	color: var(--icon-color-green, #16a34a);
	background: rgba(22, 163, 74, 0.08);
}
.nx-dp-step.is-active {
	border-color: var(--nx-primary, #2563eb);
	color: var(--nx-primary, #2563eb);
	background: rgba(37, 99, 235, 0.12);
}
.nx-dp-step.is-failed {
	border-color: rgba(220, 38, 38, 0.4);
	color: var(--icon-color-red, #dc2626);
	background: rgba(220, 38, 38, 0.1);
}
.nx-dp-log {
	margin: 12px 0 0;
	padding: 12px 14px;
	border-radius: var(--nx-radius-sm, 7px);
	background: #0b0f19;
	color: #e2e8f0;
	border: 1px solid var(--nx-border-strong, rgba(148, 163, 184, 0.2));
	font-family: var(--font-family-monospace, monospace);
	font-size: 0.78rem;
	line-height: 1.55;
	max-height: 300px;
	overflow: auto;
	white-space: pre-wrap;
	word-break: break-word;
}
.nx-dp-field-grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 12px;
}
.nx-dp-field {
	display: flex;
	flex-direction: column;
	gap: 4px;
	margin-bottom: 12px;
	min-width: 0;
}
.nx-dp-field:last-child {
	margin-bottom: 0;
}
.nx-dp-hint {
	font-size: 0.78rem;
	color: var(--nx-text-muted, var(--color-text-muted));
	line-height: 1.4;
}
.nx-dp-input-row {
	display: flex;
	gap: 6px;
	align-items: stretch;
	min-width: 0;
}
.nx-dp-input-row > input {
	flex: 1 1 0;
	min-width: 0;
}
.nx-dp-details {
	border: 1px solid var(--nx-border, var(--border-color));
	border-radius: var(--nx-radius-sm, 7px);
	padding: 10px 12px;
	background: var(--nx-surface-2, transparent);
	margin: 12px 0;
}
.nx-dp-details > summary {
	cursor: pointer;
	font-weight: 600;
	font-size: 0.86rem;
	color: var(--nx-text-heading, var(--color-text-heading));
	list-style: none;
	display: flex;
	align-items: center;
	gap: 8px;
}
.nx-dp-details > summary::-webkit-details-marker {
	display: none;
}
.nx-dp-details[open] > summary {
	margin-bottom: 12px;
}
.nx-dp-kv-row {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
	padding: 9px 10px;
	border: 1px solid var(--nx-border, var(--border-color));
	border-radius: var(--nx-radius-sm, 7px);
	background: var(--nx-surface-2, transparent);
	margin-bottom: 8px;
	min-width: 0;
}
.nx-dp-kv-row:last-child {
	margin-bottom: 0;
}
.nx-dp-code {
	font-family: var(--font-family-monospace, monospace);
	font-size: 0.82rem;
	word-break: break-all;
}
.nx-dp-dns-box {
	display: grid;
	grid-template-columns: auto minmax(0, 1fr) auto;
	gap: 8px 12px;
	align-items: center;
	padding: 10px 12px;
	border-radius: var(--nx-radius-sm, 7px);
	border: 1px solid var(--nx-border, var(--border-color));
	background: var(--nx-surface-2, transparent);
	margin: 10px 0;
	font-size: 0.84rem;
}
.nx-dp-actions {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: center;
	margin-top: 14px;
}
.nx-dp-domain-grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
	gap: 14px;
}
.nx-dp-domain-card {
	background: var(--nx-surface, var(--color-background-card));
	border: 1px solid var(--nx-border, var(--border-color));
	border-radius: var(--nx-radius-md, 10px);
	padding: 16px;
	display: flex;
	flex-direction: column;
	gap: 10px;
	box-shadow: var(--nx-shadow-xs, none);
	min-width: 0;
}
.nx-dp-meta-line {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	font-size: 0.82rem;
	color: var(--nx-text-muted, var(--color-text-muted));
}
.nx-dp-ol {
	margin: 10px 0 0;
	padding-left: 18px;
	font-size: 0.82rem;
	line-height: 1.55;
	color: var(--nx-text-muted, var(--color-text-muted));
}
.nx-dp-danger-card {
	border-color: rgba(220, 38, 38, 0.35);
}
@media (max-width: 920px) {
	.nx-dp-grid {
		grid-template-columns: minmax(0, 1fr);
	}
}
@media (max-width: 560px) {
	.nx-dp-field-grid {
		grid-template-columns: minmax(0, 1fr);
	}
	.nx-dp-domain-grid {
		grid-template-columns: minmax(0, 1fr);
	}
	.nx-dp-dns-box {
		grid-template-columns: minmax(0, 1fr);
	}
	.nx-dp-input-row {
		flex-wrap: wrap;
	}
	.nx-dp-input-row > input {
		flex: 1 1 100%;
	}
}
</style>

<!-- Begin toolbar -->
<div class="toolbar">
	<div class="toolbar-inner">
		<div class="toolbar-buttons">
			<?php if ($deploy_mode === "detail"): ?>
				<a href="/list/deploy/" class="button button-secondary button-back js-button-back">
					<i class="fas fa-arrow-left icon-blue"></i><?= tohtml(__tr("All Domains", "Tüm Domainler")) ?>
				</a>
				<a href="<?= tohtml($edit_web_url) ?>" class="button button-secondary">
					<i class="fas fa-sliders icon-orange"></i><?= tohtml(__tr("Domain Settings", "Domain Ayarları")) ?>
				</a>
			<?php else: ?>
				<a href="/list/web/" class="button button-secondary button-back js-button-back">
					<i class="fas fa-arrow-left icon-blue"></i><?= tohtml(__tr("Web Domains", "Web Domainleri")) ?>
				</a>
				<?php if (!$nx_is_ro): ?>
					<a href="/add/web/" class="button button-secondary">
						<i class="fas fa-circle-plus icon-green"></i><?= tohtml(__tr("Add Domain", "Domain Ekle")) ?>
					</a>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php if ($deploy_mode === "detail"): ?>
			<div class="toolbar-buttons">
				<a
					href="/list/logs/?<?= tohtml(http_build_query(["domain" => $v_domain, "type" => "app"])) ?>"
					class="button button-secondary"
				>
					<i class="fas fa-terminal icon-purple"></i><?= tohtml(__tr("Live Logs", "Canlı Loglar")) ?>
				</a>
			</div>
		<?php endif; ?>
	</div>
</div>
<!-- End toolbar -->

<div class="container">
	<div class="nx-dp-wrap">

		<?php show_alert_message($_SESSION); ?>

		<?php if ($deploy_mode === "list"): ?>
			<div class="nx-dp-head">
				<div class="nx-dp-title-group">
					<h1 class="nx-dp-title">
						<i class="fas fa-rocket icon-blue"></i>
						<?= tohtml(__tr("Deployments", "Yayınlama")) ?>
					</h1>
					<p class="nx-dp-sub">
						<?= tohtml(__tr("Choose a web domain to connect a GitHub repository, configure environment variables, and publish.", "Bir GitHub deposu bağlamak, ortam değişkenlerini yönetmek ve sitenizi yayınlamak için bir alan adı seçin.")) ?>
					</p>
				</div>
			</div>

			<?php if (empty($deploy_domains)): ?>
				<div class="nx-dp-card">
					<div class="nx-dp-card-body u-text-center" style="padding: 36px 20px;">
						<i class="fas fa-globe fa-2x u-mb10" style="color: var(--nx-text-muted);"></i>
						<p class="u-mb15" style="margin: 8px 0 16px;">
							<?= tohtml(__tr("You do not have any web domains yet.", "Henüz bir web alan adınız yok.")) ?>
						</p>
						<?php if (!$nx_is_ro): ?>
							<a href="/add/web/" class="button button-primary">
								<i class="fas fa-circle-plus"></i><?= tohtml(__tr("Add Domain", "Domain Ekle")) ?>
							</a>
						<?php endif; ?>
					</div>
				</div>
			<?php else: ?>
				<div class="nx-dp-domain-grid">
					<?php foreach ($deploy_domains as $d_item):
						$d_state = $d_item["deploy"]["status"]["state"] ?? "idle";
						$d_connected = !empty($d_item["deploy"]["connected"]);
						$d_badge = $d_connected
							? $nx_state_meta($d_state)
							: [
								"label" => __tr("Not connected", "Bağlı değil"),
								"class" => "nx-dp-badge-idle",
								"icon" => "fa-link-slash",
							];
						$d_link_params = ["domain" => $d_item["domain"]];
						if (!empty($admin_overview) && $d_item["owner"] !== "") {
							$d_link_params["user"] = $d_item["owner"];
						}
						$d_link = "/list/deploy/?" . http_build_query($d_link_params);
						$d_repo = $d_item["deploy"]["conf"]["repo"] ?? "";
						$d_repo_slug = rtrim(
							preg_replace('#^https?://(?:www\.)?github\.com/#i', "", $d_repo),
							".git",
						);
					?>
						<div class="nx-dp-domain-card">
							<div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px;">
								<div style="min-width:0;">
									<div style="font-weight:700; font-size:1rem; word-break:break-word; color:var(--nx-text-heading);">
										<?= tohtml($d_item["domain"]) ?>
									</div>
									<?php if (!empty($admin_overview)): ?>
										<div class="nx-dp-hint"><?= tohtml($d_item["owner"]) ?></div>
									<?php endif; ?>
								</div>
								<span class="nx-dp-badge <?= tohtml($d_badge["class"]) ?>">
									<i class="fas <?= tohtml($d_badge["icon"]) ?>"></i>
									<?= tohtml($d_badge["label"]) ?>
								</span>
							</div>

							<div class="nx-dp-meta-line">
								<?php if ($d_connected): ?>
									<span>
										<i class="fab fa-github"></i>
										<?= tohtml($d_repo_slug ?: $d_repo) ?>
										(<?= tohtml($d_item["deploy"]["conf"]["branch"] ?? "main") ?>)
									</span>
								<?php else: ?>
									<span><?= tohtml(__tr("No repository connected yet", "Henüz depo bağlı değil")) ?></span>
								<?php endif; ?>
							</div>

							<div class="nx-dp-meta-line">
								<span>
									<i class="fas <?= $d_item["ssl"] ? "fa-lock icon-green" : "fa-lock-open icon-orange" ?>"></i>
									<?= tohtml($d_item["ssl"] ? __tr("SSL Active", "SSL Aktif") : __tr("No SSL", "SSL Yok")) ?>
								</span>
								<?php if (!empty($d_item["deploy"]["status"]["type"])): ?>
									<span>· <?= tohtml($d_item["deploy"]["status"]["type"]) ?></span>
								<?php endif; ?>
							</div>

							<div style="margin-top:auto; padding-top:6px;">
								<a href="<?= tohtml($d_link) ?>" class="button button-primary" style="width:100%; justify-content:center;">
									<i class="fas fa-rocket"></i><?= tohtml(__tr("Deploy", "Yayınla")) ?>
								</a>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

		<?php else:
			$st = $deploy_info["status"];
			$cf = $deploy_info["conf"];
			$connected = !empty($deploy_info["connected"]);
			$state_badge = $nx_state_meta($st["state"]);
			$site_scheme = ($domain_info["SSL"] ?? "no") === "yes" || !empty($dns_info["ssl"]) ? "https" : "http";
			$site_url = $site_scheme . "://" . $v_domain;
			$is_ssl_on = ($domain_info["SSL"] ?? "no") === "yes" || !empty($dns_info["ssl"]);
			$steps = [
				"clone" => __tr("Clone", "Klonla"),
				"install" => __tr("Install", "Kurulum"),
				"build" => __tr("Build", "Derleme"),
				"start" => __tr("Start", "Başlat"),
				"switch" => __tr("Switch", "Canlıya Al"),
				"done" => __tr("Done", "Tamam"),
			];
			$step_keys = array_keys($steps);
			$cur_step_idx = array_search($st["step"], $step_keys, true);
			$is_polling_initial = in_array($st["state"], ["queued", "building"], true);
			$expected_ip_primary = $dns_info["expected"][0] ?? "";
			$has_advanced_values =
				$cf["root_dir"] !== "" ||
				$cf["install_cmd"] !== "" ||
				$cf["build_cmd"] !== "" ||
				$cf["start_cmd"] !== "" ||
				$cf["output_dir"] !== "" ||
				$cf["persist"] !== "" ||
				$cf["node_version"] !== "" ||
				$cf["port"] !== "";
		?>
			<div
				id="nx-deploy-root"
				data-poll-url="<?= tohtml($ajax_status_url) ?>"
				data-initial-state="<?= tohtml($st["state"]) ?>"
				data-label-idle="<?= tohtml(__tr("Idle", "Hazır")) ?>"
				data-label-queued="<?= tohtml(__tr("Queued", "Kuyrukta")) ?>"
				data-label-building="<?= tohtml(__tr("Building", "Derleniyor")) ?>"
				data-label-live="<?= tohtml(__tr("Live", "Canlı")) ?>"
				data-label-failed="<?= tohtml(__tr("Failed", "Başarısız")) ?>"
				data-label-copied="<?= tohtml(__tr("Copied", "Kopyalandı")) ?>"
				data-label-empty-log="<?= tohtml(__tr("No deploy log output yet.", "Henüz yayınlama günlüğü yok.")) ?>"
			>
				<!-- Page Header -->
				<div class="nx-dp-head">
					<div class="nx-dp-title-group">
						<h1 class="nx-dp-title">
							<i class="fas fa-rocket icon-blue"></i>
							<span><?= tohtml($v_domain) ?></span>
							<span id="nx-dp-header-badge" class="nx-dp-badge <?= tohtml($state_badge["class"]) ?>">
								<i class="fas <?= tohtml($state_badge["icon"]) ?>"></i>
								<span id="nx-dp-header-state-text"><?= tohtml($state_badge["label"]) ?></span>
							</span>
						</h1>
						<p class="nx-dp-sub">
							<?= tohtml(__tr("Connect a Git repository, manage builds, SSL, environment variables, and automatic push deploys.", "Git deposu bağlayın, derlemeleri, SSL'i, ortam değişkenlerini ve otomatik push yayınlamayı yönetin.")) ?>
						</p>
					</div>
					<div class="nx-dp-head-actions">
						<a href="<?= tohtml($site_url) ?>" target="_blank" rel="noopener" class="button button-secondary">
							<i class="fas fa-arrow-up-right-from-square icon-blue"></i><?= tohtml(__tr("Open Site", "Siteyi Aç")) ?>
						</a>
						<?php if ($connected && !$nx_is_ro): ?>
							<form method="post" action="<?= tohtml($self_url) ?>" style="margin:0;">
								<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
								<input type="hidden" name="deploy_action" value="redeploy">
								<button type="submit" class="button button-primary">
									<i class="fas fa-rotate"></i><?= tohtml(__tr("Redeploy", "Yeniden yayınla")) ?>
								</button>
							</form>
						<?php endif; ?>
					</div>
				</div>

				<div class="nx-dp-grid">
					<!-- LEFT COLUMN: Status + GitHub Form + Releases -->
					<div class="nx-dp-col">

						<!-- Deployment Status & Live Log Card -->
						<section class="nx-dp-card" aria-label="<?= tohtml(__tr("Deployment Status", "Yayınlama Durumu")) ?>">
							<div class="nx-dp-card-head">
								<h2 class="nx-dp-card-title">
									<i class="fas fa-wave-square icon-blue"></i>
									<?= tohtml(__tr("Deployment Status", "Yayınlama Durumu")) ?>
								</h2>
								<span id="nx-dp-status-badge" class="nx-dp-badge <?= tohtml($state_badge["class"]) ?>">
									<i id="nx-dp-status-icon" class="fas <?= tohtml($state_badge["icon"]) ?>"></i>
									<span id="nx-dp-status-text"><?= tohtml($state_badge["label"]) ?></span>
								</span>
							</div>
							<div class="nx-dp-card-body">
								<ul class="nx-dp-steps" id="nx-dp-steps">
									<?php foreach ($steps as $s_key => $s_label):
										$s_idx = array_search($s_key, $step_keys, true);
										$s_cls = "";
										if ($st["state"] === "live" || $st["step"] === "done") {
											$s_cls = "is-done";
										} elseif ($cur_step_idx !== false) {
											if ($s_idx < $cur_step_idx) {
												$s_cls = "is-done";
											} elseif ($s_idx === $cur_step_idx) {
												$s_cls = $st["state"] === "failed" ? "is-failed" : "is-active";
											}
										}
									?>
										<li class="nx-dp-step <?= tohtml($s_cls) ?>" data-step="<?= tohtml($s_key) ?>">
											<?= tohtml($s_label) ?>
										</li>
									<?php endforeach; ?>
								</ul>

								<div id="nx-dp-error-box" class="inline-alert inline-alert-danger u-mb10" role="alert"<?= ($st["state"] === "failed" && $st["error"] !== "") ? "" : " hidden" ?>>
									<i class="fas fa-circle-exclamation"></i>
									<p id="nx-dp-error-text"><?= tohtml($st["error"]) ?></p>
								</div>

								<div class="nx-dp-meta-line" id="nx-dp-commit-meta">
									<?php if ($st["commit"] !== ""): ?>
										<span>
											<i class="fas fa-code-commit"></i>
											<code id="nx-dp-commit-hash" class="nx-dp-code"><?= tohtml(substr($st["commit"], 0, 12)) ?></code>
										</span>
									<?php else: ?>
										<span hidden><i class="fas fa-code-commit"></i> <code id="nx-dp-commit-hash" class="nx-dp-code"></code></span>
									<?php endif; ?>
									<span id="nx-dp-commit-msg"><?= tohtml($st["message"]) ?></span>
									<?php if ($st["type"] !== ""): ?>
										<span id="nx-dp-detected-type" class="nx-dp-badge nx-dp-badge-idle"><?= tohtml($st["type"]) ?></span>
									<?php else: ?>
										<span id="nx-dp-detected-type" class="nx-dp-badge nx-dp-badge-idle" hidden></span>
									<?php endif; ?>
									<?php if ($st["live_release"] !== ""): ?>
										<span><?= tohtml(__tr("Live release", "Canlı sürüm")) ?>: <code id="nx-dp-live-release" class="nx-dp-code"><?= tohtml($st["live_release"]) ?></code></span>
									<?php else: ?>
										<span hidden><?= tohtml(__tr("Live release", "Canlı sürüm")) ?>: <code id="nx-dp-live-release" class="nx-dp-code"></code></span>
									<?php endif; ?>
								</div>

								<pre id="nx-dp-log" class="nx-dp-log"><?= tohtml($deploy_log !== "" ? $deploy_log : __tr("No deploy log output yet.", "Henüz yayınlama günlüğü yok.")) ?></pre>

								<div class="nx-dp-hint" style="margin-top: 8px; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 6px;">
									<span id="nx-dp-poll-hint">
										<?= tohtml($is_polling_initial ? __tr("Live updates every 2 seconds while building…", "Derleme sırasında her 2 saniyede güncellenir…") : __tr("Auto-refresh starts automatically during deployments.", "Otomatik yenileme yalnızca yayınlama sırasında çalışır.")) ?>
									</span>
								</div>
							</div>
						</section>

						<!-- GitHub Connection & Build Settings Form -->
						<section class="nx-dp-card" aria-label="<?= tohtml(__tr("GitHub Connection", "GitHub Bağlantısı")) ?>">
							<div class="nx-dp-card-head">
								<h2 class="nx-dp-card-title">
									<i class="fab fa-github"></i>
									<?= tohtml(__tr("GitHub Repository & Build", "GitHub Deposu ve Derleme")) ?>
								</h2>
								<?php if ($connected): ?>
									<span class="nx-dp-badge nx-dp-badge-live">
										<i class="fas fa-link"></i><?= tohtml(__tr("Connected", "Bağlı")) ?>
									</span>
								<?php endif; ?>
							</div>
							<div class="nx-dp-card-body">
								<form method="post" action="<?= tohtml($self_url) ?>" autocomplete="off">
									<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">

									<div class="nx-dp-field">
										<label for="dp-repo" class="form-label"><?= tohtml(__tr("Repository URL", "GitHub Depo Adresi (URL)")) ?></label>
										<input
											type="url"
											id="dp-repo"
											name="repo"
											class="form-control"
											required
											placeholder="https://github.com/kullanici/proje"
											value="<?= tohtml($cf["repo"]) ?>"
											<?= $nx_is_ro ? "disabled" : "" ?>
										>
									</div>

									<div class="nx-dp-field-grid">
										<div class="nx-dp-field">
											<label for="dp-branch" class="form-label"><?= tohtml(__tr("Branch", "Dal (Branch)")) ?></label>
											<input
												type="text"
												id="dp-branch"
												name="branch"
												class="form-control"
												placeholder="main"
												value="<?= tohtml($cf["branch"]) ?>"
												<?= $nx_is_ro ? "disabled" : "" ?>
											>
										</div>
										<div class="nx-dp-field">
											<label for="dp-app-type" class="form-label"><?= tohtml(__tr("Application Type", "Uygulama Türü")) ?></label>
											<select id="dp-app-type" name="app_type" class="form-select" <?= $nx_is_ro ? "disabled" : "" ?>>
												<option value="auto" <?= $cf["app_type"] === "auto" ? "selected" : "" ?>><?= tohtml(__tr("Auto-detect", "Otomatik algıla")) ?></option>
												<option value="node" <?= $cf["app_type"] === "node" ? "selected" : "" ?>>Node.js / Next.js</option>
												<option value="static" <?= $cf["app_type"] === "static" ? "selected" : "" ?>><?= tohtml(__tr("Static / SPA (React, Vite, HTML)", "Statik / SPA (React, Vite, HTML)")) ?></option>
												<option value="php" <?= $cf["app_type"] === "php" ? "selected" : "" ?>>PHP / Laravel</option>
												<option value="dotnet" <?= $cf["app_type"] === "dotnet" ? "selected" : "" ?>>.NET</option>
												<option value="python" <?= $cf["app_type"] === "python" ? "selected" : "" ?>>Python</option>
												<?php if (!empty($can_docker)): ?>
													<option value="docker" <?= $cf["app_type"] === "docker" ? "selected" : "" ?>>Docker</option>
												<?php endif; ?>
											</select>
										</div>
									</div>

									<div class="nx-dp-field">
										<label for="dp-token" class="form-label">
											<?= tohtml(__tr("GitHub Token (optional, for private repositories)", "GitHub Token (opsiyonel, özel depolar için)")) ?>
										</label>
										<input
											type="password"
											id="dp-token"
											name="git_token"
											class="form-control"
											autocomplete="new-password"
											value=""
											placeholder="<?= tohtml($deploy_info["has_token"] ? __tr("Saved token kept if left empty", "Boş bırakırsanız kayıtlı token korunur") : "ghp_...") ?>"
											<?= $nx_is_ro ? "disabled" : "" ?>
										>
										<div class="nx-dp-hint">
											<?php if ($deploy_info["has_token"]): ?>
												<span class="nx-dp-badge nx-dp-badge-live" style="margin-right:6px;">
													<i class="fas fa-key"></i><?= tohtml(__tr("Token saved", "Token kayıtlı")) ?>
												</span>
												<?= tohtml(__tr("Stored securely; leave empty to keep it.", "Güvenle saklanır; korumak için boş bırakın.")) ?>
											<?php else: ?>
												<?= tohtml(__tr("Not needed for public repositories. Stored write-only.", "Herkese açık depolar için gerekmez. Yalnızca yazılır, bir daha gösterilmez.")) ?>
											<?php endif; ?>
										</div>
										<?php if ($deploy_info["has_token"] && !$nx_is_ro): ?>
											<label class="form-check" style="margin-top:6px; display:inline-flex; align-items:center; gap:6px; font-size:0.82rem;">
												<input type="checkbox" class="form-check-input" name="clear_token" value="1">
												<span><?= tohtml(__tr("Remove saved token", "Kayıtlı token'ı sil")) ?></span>
											</label>
										<?php endif; ?>
									</div>

									<details class="nx-dp-details"<?= $has_advanced_values ? " open" : "" ?>>
										<summary>
											<i class="fas fa-sliders icon-blue"></i>
											<span><?= tohtml(__tr("Advanced", "Gelişmiş")) ?></span>
										</summary>
										<div class="nx-dp-field-grid">
											<div class="nx-dp-field">
												<label for="dp-root-dir" class="form-label"><?= tohtml(__tr("Root Directory", "Kök Dizin")) ?></label>
												<input type="text" id="dp-root-dir" name="root_dir" class="form-control" placeholder="./" value="<?= tohtml($cf["root_dir"]) ?>" <?= $nx_is_ro ? "disabled" : "" ?>>
											</div>
											<div class="nx-dp-field">
												<label for="dp-output-dir" class="form-label"><?= tohtml(__tr("Output Directory", "Çıktı Dizini")) ?></label>
												<input type="text" id="dp-output-dir" name="output_dir" class="form-control" placeholder="dist" value="<?= tohtml($cf["output_dir"]) ?>" <?= $nx_is_ro ? "disabled" : "" ?>>
											</div>
											<div class="nx-dp-field">
												<label for="dp-persist" class="form-label"><?= tohtml(__tr("Persistent Folders", "Kalıcı Klasörler")) ?></label>
												<input type="text" id="dp-persist" name="persist" class="form-control" placeholder="uploads, data/app.db" title="<?= tohtml(__tr("Kept between deployments, e.g. uploads. Separate with commas.", "Dağıtımlar arasında korunur, örn. uploads. Virgülle ayırın.")) ?>" value="<?= tohtml($cf["persist"]) ?>" <?= $nx_is_ro ? "disabled" : "" ?>>
											</div>
											<div class="nx-dp-field">
												<label for="dp-install-cmd" class="form-label"><?= tohtml(__tr("Install Command", "Kurulum Komutu")) ?></label>
												<input type="text" id="dp-install-cmd" name="install_cmd" class="form-control" placeholder="npm ci" value="<?= tohtml($cf["install_cmd"]) ?>" <?= $nx_is_ro ? "disabled" : "" ?>>
											</div>
											<div class="nx-dp-field">
												<label for="dp-build-cmd" class="form-label"><?= tohtml(__tr("Build Command", "Derleme Komutu")) ?></label>
												<input type="text" id="dp-build-cmd" name="build_cmd" class="form-control" placeholder="npm run build" value="<?= tohtml($cf["build_cmd"]) ?>" <?= $nx_is_ro ? "disabled" : "" ?>>
											</div>
											<div class="nx-dp-field">
												<label for="dp-start-cmd" class="form-label"><?= tohtml(__tr("Start Command", "Başlatma Komutu")) ?></label>
												<input type="text" id="dp-start-cmd" name="start_cmd" class="form-control" placeholder="npm start" value="<?= tohtml($cf["start_cmd"]) ?>" <?= $nx_is_ro ? "disabled" : "" ?>>
											</div>
											<div class="nx-dp-field">
												<label for="dp-node-ver" class="form-label"><?= tohtml(__tr("Node.js Version", "Node.js Sürümü")) ?></label>
												<select id="dp-node-ver" name="node_version" class="form-select" <?= $nx_is_ro ? "disabled" : "" ?>>
													<option value="" <?= $cf["node_version"] === "" ? "selected" : "" ?>><?= tohtml(__tr("Default", "Varsayılan")) ?></option>
													<option value="20" <?= $cf["node_version"] === "20" ? "selected" : "" ?>>Node 20 LTS</option>
													<option value="22" <?= $cf["node_version"] === "22" ? "selected" : "" ?>>Node 22 LTS</option>
													<option value="24" <?= $cf["node_version"] === "24" ? "selected" : "" ?>>Node 24</option>
												</select>
											</div>
											<div class="nx-dp-field">
												<label for="dp-port" class="form-label"><?= tohtml(__tr("Port", "Port")) ?></label>
												<input type="text" inputmode="numeric" id="dp-port" name="port" class="form-control" placeholder="<?= tohtml(__tr("Auto", "Otomatik")) ?>" value="<?= tohtml($cf["port"]) ?>" <?= $nx_is_ro ? "disabled" : "" ?>>
											</div>
										</div>
									</details>

									<?php if (!$nx_is_ro): ?>
										<div class="nx-dp-actions">
											<button type="submit" name="deploy_action" value="save_and_deploy" class="button button-primary">
												<i class="fas fa-rocket"></i><?= tohtml(__tr("Save & Deploy", "Kaydet ve yayınla")) ?>
											</button>
											<button type="submit" name="deploy_action" value="save_deploy" class="button button-secondary">
												<i class="fas fa-floppy-disk"></i><?= tohtml(__tr("Save Settings", "Ayarları kaydet")) ?>
											</button>
										</div>
									<?php endif; ?>
								</form>
							</div>
						</section>

						<!-- Release History & Rollback -->
						<section class="nx-dp-card" aria-label="<?= tohtml(__tr("Release History", "Sürüm Geçmişi")) ?>">
							<div class="nx-dp-card-head">
								<h2 class="nx-dp-card-title">
									<i class="fas fa-clock-rotate-left icon-purple"></i>
									<?= tohtml(__tr("Release History", "Sürüm Geçmişi")) ?>
								</h2>
								<span class="nx-dp-hint"><?= tohtml((string) count($deploy_info["releases"])) ?></span>
							</div>
							<div class="nx-dp-card-body">
								<?php if (empty($deploy_info["releases"])): ?>
									<p class="nx-dp-hint" style="margin:0;">
										<?= tohtml(__tr("No releases yet. Deploy your repository to create the first release.", "Henüz sürüm yok. İlk sürümü oluşturmak için deponuzu yayınlayın.")) ?>
									</p>
								<?php else: ?>
									<?php foreach ($deploy_info["releases"] as $rel): ?>
										<div class="nx-dp-kv-row">
											<div style="min-width:0;">
												<div style="display:flex; flex-wrap:wrap; align-items:center; gap:8px;">
													<code class="nx-dp-code" style="font-weight:700;"><?= tohtml($rel["id"]) ?></code>
													<?php if (!empty($rel["live"])): ?>
														<span class="nx-dp-badge nx-dp-badge-live">
															<i class="fas fa-circle-check"></i><?= tohtml(__tr("Live", "Canlı")) ?>
														</span>
													<?php endif; ?>
													<?php if ($rel["commit"] !== ""): ?>
														<code class="nx-dp-code" style="opacity:0.8;"><?= tohtml(substr($rel["commit"], 0, 10)) ?></code>
													<?php endif; ?>
												</div>
												<?php if ($rel["message"] !== "" || $rel["created"] !== ""): ?>
													<div class="nx-dp-hint">
														<?= tohtml(trim($rel["message"] . ($rel["created"] !== "" ? " · " . $rel["created"] : ""))) ?>
													</div>
												<?php endif; ?>
											</div>
											<?php if (empty($rel["live"]) && !$nx_is_ro): ?>
												<form
													method="post"
													action="<?= tohtml($self_url) ?>"
													class="js-dp-confirm-form"
													data-confirm-message="<?= tohtml(sprintf(__tr("Roll back live traffic to release %s without rebuilding?", "Yeniden derlemeden %s sürümüne geri dönülsün mü?"), $rel["id"])) ?>"
													style="margin:0;"
												>
													<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
													<input type="hidden" name="deploy_action" value="rollback">
													<input type="hidden" name="release" value="<?= tohtml($rel["id"]) ?>">
													<button type="submit" class="button button-secondary">
														<i class="fas fa-rotate-left"></i><?= tohtml(__tr("Rollback", "Geri al")) ?>
													</button>
												</form>
											<?php endif; ?>
										</div>
									<?php endforeach; ?>
								<?php endif; ?>
							</div>
						</section>

					</div>

					<!-- RIGHT COLUMN: Domain/DNS/SSL + Env Vars + Webhook + Disconnect -->
					<div class="nx-dp-col">

						<!-- Domain DNS & SSL Card -->
						<section class="nx-dp-card" aria-label="<?= tohtml(__tr("Domain & SSL", "Alan Adı ve SSL")) ?>">
							<div class="nx-dp-card-head">
								<h2 class="nx-dp-card-title">
									<i class="fas fa-globe icon-green"></i>
									<?= tohtml(__tr("Domain, DNS & SSL", "Alan Adı, DNS ve SSL")) ?>
								</h2>
								<?php if ($is_ssl_on): ?>
									<span class="nx-dp-badge nx-dp-badge-live">
										<i class="fas fa-lock"></i><?= tohtml(__tr("SSL Active", "SSL Aktif")) ?>
									</span>
								<?php else: ?>
									<span class="nx-dp-badge nx-dp-badge-warn">
										<i class="fas fa-lock-open"></i><?= tohtml(__tr("No SSL", "SSL Yok")) ?>
									</span>
								<?php endif; ?>
							</div>
							<div class="nx-dp-card-body">
								<div style="display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin-bottom:10px;">
									<?php if (!empty($dns_info["points_here"])): ?>
										<span class="nx-dp-badge nx-dp-badge-live">
											<i class="fas fa-circle-check"></i><?= tohtml(__tr("DNS points to this server", "DNS bu sunucuyu gösteriyor")) ?>
										</span>
									<?php else: ?>
										<span class="nx-dp-badge nx-dp-badge-warn">
											<i class="fas fa-triangle-exclamation"></i><?= tohtml(__tr("DNS A record required", "DNS A kaydı gerekli")) ?>
										</span>
									<?php endif; ?>
									<?php if (!empty($dns_info["cloudflare"])): ?>
										<span class="nx-dp-badge nx-dp-badge-idle">
											<i class="fas fa-cloud"></i>Cloudflare
										</span>
									<?php endif; ?>
								</div>

								<?php if ($dns_info["message"] !== ""): ?>
									<p class="nx-dp-hint" style="margin:0 0 10px;"><?= tohtml($dns_info["message"]) ?></p>
								<?php endif; ?>

								<?php if ($expected_ip_primary !== ""): ?>
									<div class="nx-dp-hint" style="margin-bottom:4px; font-weight:600;">
										<?= tohtml(__tr("Add this A record at your DNS provider:", "DNS sağlayıcınızda şu A kaydını ekleyin:")) ?>
									</div>
									<div class="nx-dp-dns-box">
										<strong>A</strong>
										<div style="min-width:0;">
											<div><code class="nx-dp-code">@</code> → <code id="nx-dp-expected-ip" class="nx-dp-code"><?= tohtml($expected_ip_primary) ?></code></div>
											<div class="nx-dp-hint">
												<?= tohtml(__tr("Resolved:", "Çözümlenen:")) ?>
												<code class="nx-dp-code"><?= tohtml(!empty($dns_info["resolved"]) ? implode(", ", $dns_info["resolved"]) : "—") ?></code>
											</div>
										</div>
										<button
											type="button"
											class="button button-secondary js-dp-copy"
											data-copy-target="nx-dp-expected-ip"
										>
											<i class="fas fa-copy"></i><?= tohtml(__tr("Copy", "Kopyala")) ?>
										</button>
									</div>
								<?php endif; ?>

								<?php if (!$nx_is_ro): ?>
									<form method="post" action="<?= tohtml($self_url) ?>" style="margin-top:12px;">
										<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
										<input type="hidden" name="deploy_action" value="issue_ssl">
										<button type="submit" class="button <?= $is_ssl_on ? "button-secondary" : "button-primary" ?>">
											<i class="fas fa-shield-halved"></i><?= tohtml(__tr("Get SSL", "SSL al")) ?>
										</button>
									</form>
								<?php endif; ?>
							</div>
						</section>

						<!-- Environment Variables (.env) Card -->
						<section class="nx-dp-card" aria-label="<?= tohtml(__tr("Environment Variables", "Ortam Değişkenleri")) ?>">
							<div class="nx-dp-card-head">
								<h2 class="nx-dp-card-title">
									<i class="fas fa-key icon-orange"></i>
									<?= tohtml(__tr("Environment Variables (.env)", "Ortam Değişkenleri (.env)")) ?>
								</h2>
								<span class="nx-dp-hint"><?= tohtml((string) count($env_keys)) ?></span>
							</div>
							<div class="nx-dp-card-body">
								<p class="nx-dp-hint" style="margin:0 0 12px;">
									<?= tohtml(__tr("Values are write-only and never displayed after saving. Redeploy after changing variables to apply them.", "Değerler yalnızca yazılır ve kaydedildikten sonra bir daha gösterilmez. Değişikliklerin geçerli olması için yeniden yayınlayın.")) ?>
								</p>

								<?php if (!empty($env_keys)): ?>
									<div style="margin-bottom:14px;">
										<?php foreach ($env_keys as $ekey): ?>
											<div class="nx-dp-kv-row">
												<div style="min-width:0;">
													<code class="nx-dp-code" style="font-weight:700;"><?= tohtml($ekey) ?></code>
													<span class="nx-dp-hint" style="margin-left:8px;">••••••••</span>
												</div>
												<?php if (!$nx_is_ro): ?>
													<form
														method="post"
														action="<?= tohtml($self_url) ?>"
														class="js-dp-confirm-form"
														data-confirm-message="<?= tohtml(sprintf(__tr("Delete environment variable %s?", "%s ortam değişkeni silinsin mi?"), $ekey)) ?>"
														style="margin:0;"
													>
														<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
														<input type="hidden" name="deploy_action" value="env_delete">
														<input type="hidden" name="env_key" value="<?= tohtml($ekey) ?>">
														<button type="submit" class="button button-secondary" title="<?= tohtml(__tr("Delete", "Sil")) ?>">
															<i class="fas fa-trash icon-red"></i>
														</button>
													</form>
												<?php endif; ?>
											</div>
										<?php endforeach; ?>
									</div>
								<?php else: ?>
									<p class="nx-dp-hint" style="margin:0 0 12px;">
										<?= tohtml(__tr("No environment variables saved yet.", "Henüz kayıtlı ortam değişkeni yok.")) ?>
									</p>
								<?php endif; ?>

								<?php if (!$nx_is_ro): ?>
									<form method="post" action="<?= tohtml($self_url) ?>" autocomplete="off">
										<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
										<input type="hidden" name="deploy_action" value="env_set">
										<div class="nx-dp-field-grid">
											<div class="nx-dp-field">
												<label for="dp-env-key" class="form-label"><?= tohtml(__tr("Key", "Anahtar")) ?></label>
												<input type="text" id="dp-env-key" name="env_key" class="form-control" required placeholder="DATABASE_URL" pattern="[A-Za-z_][A-Za-z0-9_]*">
											</div>
											<div class="nx-dp-field">
												<label for="dp-env-val" class="form-label"><?= tohtml(__tr("Value", "Değer")) ?></label>
												<input type="password" id="dp-env-val" name="env_value" class="form-control" autocomplete="new-password" placeholder="••••••">
											</div>
										</div>
										<div class="nx-dp-actions" style="margin-top:8px;">
											<button type="submit" class="button button-secondary">
												<i class="fas fa-plus icon-green"></i><?= tohtml(__tr("Add / Update", "Ekle / Güncelle")) ?>
											</button>
										</div>
									</form>

									<details class="nx-dp-details" style="margin-top:14px;">
										<summary>
											<i class="fas fa-paste icon-blue"></i>
											<span><?= tohtml(__tr("Paste .env (multi-line)", "Çok satırlı .env yapıştır")) ?></span>
										</summary>
										<form method="post" action="<?= tohtml($self_url) ?>" autocomplete="off">
											<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
											<input type="hidden" name="deploy_action" value="env_bulk">
											<div class="nx-dp-field">
												<label for="dp-env-bulk" class="form-label"><?= tohtml(__tr("KEY=VALUE lines", "ANAHTAR=DEĞER satırları")) ?></label>
												<textarea
													id="dp-env-bulk"
													name="env_bulk_text"
													rows="5"
													class="form-control nx-dp-code"
													placeholder="NODE_ENV=production&#10;API_KEY=..."
												></textarea>
											</div>
											<div class="nx-dp-actions" style="margin-top:8px;">
												<button type="submit" class="button button-secondary">
													<i class="fas fa-floppy-disk"></i><?= tohtml(__tr("Import .env", ".env Kaydet")) ?>
												</button>
											</div>
										</form>
									</details>
								<?php endif; ?>
							</div>
						</section>

						<!-- GitHub Webhook Card -->
						<section class="nx-dp-card" aria-label="<?= tohtml(__tr("GitHub Webhook", "GitHub Webhook")) ?>">
							<div class="nx-dp-card-head">
								<h2 class="nx-dp-card-title">
									<i class="fas fa-bolt icon-blue"></i>
									<?= tohtml(__tr("Auto-Deploy Webhook", "Otomatik Yayınlama Webhook")) ?>
								</h2>
							</div>
							<div class="nx-dp-card-body">
								<div class="nx-dp-field">
									<label for="nx-dp-webhook-url" class="form-label"><?= tohtml(__tr("Payload URL", "Webhook URL")) ?></label>
									<div class="nx-dp-input-row">
										<input type="text" id="nx-dp-webhook-url" class="form-control nx-dp-code" value="<?= tohtml($webhook_url) ?>" readonly>
										<button type="button" class="button button-secondary js-dp-copy" data-copy-target="nx-dp-webhook-url">
											<i class="fas fa-copy"></i><?= tohtml(__tr("Copy", "Kopyala")) ?>
										</button>
									</div>
								</div>

								<div class="nx-dp-field">
									<label for="nx-dp-webhook-secret" class="form-label"><?= tohtml(__tr("Webhook Secret", "Webhook Gizli Anahtarı")) ?></label>
									<?php if ($deploy_info["webhook_secret"] !== ""): ?>
										<div class="nx-dp-input-row">
											<input type="password" id="nx-dp-webhook-secret" class="form-control nx-dp-code" value="<?= tohtml($deploy_info["webhook_secret"]) ?>" readonly>
											<button
												type="button"
												class="button button-secondary js-dp-toggle-secret"
												data-toggle-target="nx-dp-webhook-secret"
												aria-label="<?= tohtml(__tr("Show or hide secret", "Gizli anahtarı göster veya gizle")) ?>"
											>
												<i class="fas fa-eye"></i>
											</button>
											<button type="button" class="button button-secondary js-dp-copy" data-copy-target="nx-dp-webhook-secret">
												<i class="fas fa-copy"></i><?= tohtml(__tr("Copy", "Kopyala")) ?>
											</button>
										</div>
									<?php else: ?>
										<p class="nx-dp-hint" style="margin:0;">
											<?= tohtml(__tr("Save your repository settings to generate a webhook secret.", "Webhook gizli anahtarı oluşturmak için depo ayarlarını kaydedin.")) ?>
										</p>
									<?php endif; ?>
								</div>

								<ol class="nx-dp-ol">
									<li><?= tohtml(__tr("In GitHub, open Settings → Webhooks → Add webhook.", "GitHub'da Settings → Webhooks → Add webhook yolunu açın.")) ?></li>
									<li><?= tohtml(__tr("Paste the Payload URL and Secret above.", "Yukarıdaki Webhook URL ve Gizli Anahtarı yapıştırın.")) ?></li>
									<li><?= tohtml(__tr("Set Content type to application/json and trigger on Just the push event.", "Content type olarak application/json ve tetikleyici olarak Just the push event seçin.")) ?></li>
								</ol>
							</div>
						</section>

						<!-- Disconnect Card -->
						<?php if ($connected && !$nx_is_ro): ?>
							<section class="nx-dp-card nx-dp-danger-card" aria-label="<?= tohtml(__tr("Disconnect Repository", "Bağlantıyı Kaldır")) ?>">
								<div class="nx-dp-card-head">
									<h2 class="nx-dp-card-title">
										<i class="fas fa-link-slash icon-red"></i>
										<?= tohtml(__tr("Disconnect Repository", "Depo Bağlantısını Kaldır")) ?>
									</h2>
								</div>
								<div class="nx-dp-card-body">
									<p class="nx-dp-hint" style="margin:0 0 12px;">
										<?= tohtml(__tr("Stops the deployed application, removes the deploy configuration, and returns this domain to a standard web site.", "Yayınlanan uygulamayı durdurur, dağıtım ayarlarını kaldırır ve alan adını düz web sitesine döndürür.")) ?>
									</p>
									<form
										method="post"
										action="<?= tohtml($self_url) ?>"
										class="js-dp-confirm-form"
										data-confirm-message="<?= tohtml(sprintf(__tr("Disconnect deployment for %s and stop the running app?", "%s için yayınlama bağlantısı kaldırılsın ve çalışan uygulama durdurulsun mu?"), $v_domain)) ?>"
										style="margin:0;"
									>
										<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
										<input type="hidden" name="deploy_action" value="disconnect">
										<button type="submit" class="button button-danger">
											<i class="fas fa-unlink"></i><?= tohtml(__tr("Disconnect", "Bağlantıyı kaldır")) ?>
										</button>
									</form>
								</div>
							</section>
						<?php endif; ?>

					</div>
				</div>
			</div>

			<script>
			(function () {
				var root = document.getElementById("nx-deploy-root");
				if (!root) return;

				// Confirmation handler for destructive POST forms
				document.querySelectorAll(".js-dp-confirm-form").forEach(function (form) {
					form.addEventListener("submit", function (evt) {
						var msg = form.getAttribute("data-confirm-message") || "";
						if (msg && !window.confirm(msg)) {
							evt.preventDefault();
						}
					});
				});

				// Copy-to-clipboard buttons (supports <input> and text elements)
				var copiedLabel = root.getAttribute("data-label-copied") || "Copied";
				document.querySelectorAll(".js-dp-copy").forEach(function (btn) {
					btn.addEventListener("click", function () {
						var targetId = btn.getAttribute("data-copy-target");
						var el = targetId ? document.getElementById(targetId) : null;
						if (!el) return;
						var text = typeof el.value === "string" ? el.value : (el.textContent || "");
						if (!text) return;
						var origHtml = btn.innerHTML;
						var done = function () {
							btn.textContent = copiedLabel;
							btn.disabled = true;
							window.setTimeout(function () {
								btn.innerHTML = origHtml;
								btn.disabled = false;
							}, 1800);
						};
						if (navigator.clipboard && navigator.clipboard.writeText) {
							navigator.clipboard.writeText(text).then(done).catch(function () {});
						}
					});
				});

				// Secret show/hide toggle
				document.querySelectorAll(".js-dp-toggle-secret").forEach(function (btn) {
					btn.addEventListener("click", function () {
						var targetId = btn.getAttribute("data-toggle-target");
						var input = targetId ? document.getElementById(targetId) : null;
						if (!input) return;
						var showing = input.type === "text";
						input.type = showing ? "password" : "text";
						var icon = btn.querySelector("i");
						if (icon) {
							icon.className = showing ? "fas fa-eye" : "fas fa-eye-slash";
						}
					});
				});

				// Live status & log polling ONLY while state is queued or building
				var pollUrl = root.getAttribute("data-poll-url") || "";
				var currentState = root.getAttribute("data-initial-state") || "idle";
				var pollTimer = null;
				var stepOrder = ["clone", "install", "build", "start", "switch", "done"];
				var stateMeta = {
					idle: { cls: "nx-dp-badge-idle", icon: "fa-circle", label: root.getAttribute("data-label-idle") || "Idle" },
					queued: { cls: "nx-dp-badge-queued", icon: "fa-clock", label: root.getAttribute("data-label-queued") || "Queued" },
					building: { cls: "nx-dp-badge-building", icon: "fa-spinner fa-spin", label: root.getAttribute("data-label-building") || "Building" },
					live: { cls: "nx-dp-badge-live", icon: "fa-circle-check", label: root.getAttribute("data-label-live") || "Live" },
					failed: { cls: "nx-dp-badge-failed", icon: "fa-circle-xmark", label: root.getAttribute("data-label-failed") || "Failed" }
				};

				function updateBadge(badgeEl, iconEl, textEl, state) {
					var m = stateMeta[state] || stateMeta.idle;
					if (badgeEl) badgeEl.className = "nx-dp-badge " + m.cls;
					if (iconEl) iconEl.className = "fas " + m.icon;
					if (textEl) textEl.textContent = m.label;
				}

				function applyStatus(data) {
					if (!data || !data.ok) return;
					var st = data.state || "idle";
					var prevState = currentState;
					currentState = st;

					var hBadge = document.getElementById("nx-dp-header-badge");
					var hIcon = hBadge ? hBadge.querySelector("i") : null;
					var hText = document.getElementById("nx-dp-header-state-text");
					updateBadge(hBadge, hIcon, hText, st);
					updateBadge(
						document.getElementById("nx-dp-status-badge"),
						document.getElementById("nx-dp-status-icon"),
						document.getElementById("nx-dp-status-text"),
						st
					);

					// Step pills
					var curIdx = stepOrder.indexOf(data.step || "");
					document.querySelectorAll("#nx-dp-steps .nx-dp-step").forEach(function (li) {
						li.classList.remove("is-done", "is-active", "is-failed");
						var idx = stepOrder.indexOf(li.getAttribute("data-step") || "");
						if (st === "live" || data.step === "done") {
							li.classList.add("is-done");
						} else if (curIdx >= 0) {
							if (idx < curIdx) li.classList.add("is-done");
							else if (idx === curIdx) li.classList.add(st === "failed" ? "is-failed" : "is-active");
						}
					});

					// Error box
					var errBox = document.getElementById("nx-dp-error-box");
					var errText = document.getElementById("nx-dp-error-text");
					if (errBox && errText) {
						if (st === "failed" && data.error) {
							errText.textContent = data.error;
							errBox.hidden = false;
						} else {
							errBox.hidden = true;
						}
					}

					// Commit / type / live release
					var commitHash = document.getElementById("nx-dp-commit-hash");
					if (commitHash && data.commit) {
						commitHash.textContent = String(data.commit).slice(0, 12);
						if (commitHash.parentElement) commitHash.parentElement.hidden = false;
					}
					var commitMsg = document.getElementById("nx-dp-commit-msg");
					if (commitMsg && typeof data.message === "string") {
						commitMsg.textContent = data.message;
					}
					var typeEl = document.getElementById("nx-dp-detected-type");
					if (typeEl && data.type) {
						typeEl.textContent = data.type;
						typeEl.hidden = false;
					}
					var liveRel = document.getElementById("nx-dp-live-release");
					if (liveRel && data.live_release) {
						liveRel.textContent = data.live_release;
						if (liveRel.parentElement) liveRel.parentElement.hidden = false;
					}

					// Log output
					var logEl = document.getElementById("nx-dp-log");
					if (logEl) {
						var atBottom = logEl.scrollHeight - logEl.scrollTop - logEl.clientHeight < 40;
						logEl.textContent = data.log && data.log.length ? data.log : (root.getAttribute("data-label-empty-log") || "");
						if (atBottom) {
							logEl.scrollTop = logEl.scrollHeight;
						}
					}

					if (st !== "queued" && st !== "building") {
						stopPolling();
						if (prevState === "queued" || prevState === "building") {
							window.location.reload();
						}
					}
				}

				function stopPolling() {
					if (pollTimer) {
						window.clearInterval(pollTimer);
						pollTimer = null;
					}
				}

				function pollOnce() {
					if (!pollUrl || document.hidden) return;
					fetch(pollUrl, { credentials: "same-origin" })
						.then(function (r) { return r.ok ? r.json() : null; })
						.then(function (d) { if (d) applyStatus(d); })
						.catch(function () {});
				}

				if (currentState === "queued" || currentState === "building") {
					pollTimer = window.setInterval(pollOnce, 2000);
				}
			})();
			</script>
		<?php endif; ?>

	</div>
</div>
