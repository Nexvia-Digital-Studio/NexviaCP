<?php
$ap = $autopilot ?? [];
$pol = $ap["policy"] ?? ["enabled" => true, "safety" => []];
$safety = $pol["safety"] ?? [];
$scores = $ap["scores"] ?? ["health_score" => 100, "shield_score" => 100, "health_reasons" => [], "shield_reasons" => []];
$host = $ap["host"] ?? [];
$counts = $ap["counts"] ?? [];
$subs = $ap["subsystems"] ?? [];
$modules = $ap["modules"] ?? [];
$approvals = $ap["approvals"] ?? [];
$incidents = $ap["incidents"] ?? [];
$actions = $ap["actions"] ?? [];
$breakers = $ap["circuit_breakers"] ?? [];
$attack_locks = $ap["attack_locks"] ?? [];
$ap_enabled = !empty($pol["enabled"]);
$token = $_SESSION["token"] ?? "";

$score_tone = static function (int $val): string {
	if ($val >= 85) return "ok";
	if ($val >= 60) return "warn";
	return "crit";
};
$sev_tone = static function (string $s): string {
	$l = strtolower($s);
	if (in_array($l, ["critical", "high", "error", "attack"], true)) return "crit";
	if (in_array($l, ["warning", "medium", "warn", "approve"], true)) return "warn";
	return "ok";
};
?>

<div class="toolbar">
	<div class="toolbar-inner">
		<div class="toolbar-buttons">
			<form method="post" action="/list/autopilot/?tab=<?= htmlspecialchars($active_tab) ?>" class="nx-ap-inline-form">
				<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
				<input type="hidden" name="ap_action" value="toggle_global">
				<input type="hidden" name="enabled" value="<?= $ap_enabled ? "0" : "1" ?>">
				<button type="submit" class="button <?= $ap_enabled ? "button-secondary" : "" ?>">
					<i class="fas <?= $ap_enabled ? "fa-pause-circle" : "fa-play-circle" ?>"></i>
					<?= $ap_enabled ? __tr("Pause Autopilot", "Otopilotu Duraklat") : __tr("Enable Autopilot", "Otopilotu Etkinleştir") ?>
				</button>
			</form>
			<form method="post" action="/list/autopilot/?tab=<?= htmlspecialchars($active_tab) ?>" class="nx-ap-inline-form">
				<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
				<input type="hidden" name="ap_action" value="run_cycle">
				<input type="hidden" name="cycle" value="normal">
				<button type="submit" class="button">
					<i class="fas fa-bolt"></i>
					<?= __tr("Run Cycle Now", "Döngüyü Çalıştır") ?>
				</button>
			</form>
			<button type="button" class="button button-secondary" id="nx-ap-open-safety">
				<i class="fas fa-sliders-h"></i>
				<?= __tr("Safety Rails", "Güvenlik Sınırları") ?>
			</button>
		</div>
	</div>
</div>

<div class="container nx-ap-root">
	<?php show_alert_message($_SESSION); ?>

	<?php if (!empty($ap["jobs"])): ?>
		<?php
		$job_names = [
			"cycle" => __tr("Autopilot cycle", "Otopilot döngüsü"),
			"aide_setup" => __tr("AIDE install", "AIDE kurulumu"),
			"aide_check" => __tr("AIDE check", "AIDE kontrolü"),
			"aide_rebaseline" => __tr("AIDE baseline rebuild", "AIDE referans yenileme"),
			"cve" => __tr("CVE scan", "CVE taraması"),
			"maintenance" => __tr("Maintenance", "Sistem bakımı"),
		];
		$engine_names = [
			"v-ddos-guard" => __tr("DDoS Shield", "DDoS kalkanı"),
			"v-monitor-sys-healing" => __tr("Self-healing", "Oto-onarım"),
			"v-tune-sys-resources" => __tr("Resource tuning", "Kaynak yönetimi"),
			"v-collect-domain-metrics" => __tr("Traffic measurement", "Trafik ölçümü"),
			"v-detect-domain-anomalies" => __tr("Anomaly detection", "Anomali tespiti"),
			"v-check-sys-certs" => __tr("SSL check", "SSL kontrolü"),
			"v-check-sys-cves" => __tr("CVE scan", "CVE taraması"),
		];
		$engine_statuses = [
			"ok" => __tr("Completed", "Tamamlandı"),
			"error" => __tr("Failed", "Başarısız"),
			"missing" => __tr("Command missing", "Komut bulunamadı"),
			"timeout" => __tr("Timed out", "Zaman aşımı"),
			"skipped" => __tr("Another run was already active", "Başka bir tur çalışıyordu"),
			"dry_run" => __tr("Preview", "Önizleme"),
		];
		$job_statuses = [
			"queued" => __tr("Queued", "Sırada"),
			"running" => __tr("In progress", "Sürüyor"),
			"completed" => __tr("Completed", "Tamamlandı"),
			"failed" => __tr("Failed", "Başarısız"),
			"timed_out" => __tr("Timed out", "Zaman aşımı"),
			"partial" => __tr("Some checks failed", "Bazı kontroller başarısız"),
			"disabled" => __tr("Autopilot is paused", "Otopilot duraklatılmış"),
			"skipped" => __tr("Another operation was already running", "Aynı türden başka bir işlem sürüyordu"),
		];
		?>
		<details class="nx-ap-card" open>
			<summary><strong><?= __tr("Recent operations", "Son işlemler") ?></strong></summary>
			<ul>
				<?php foreach ($ap["jobs"] as $job): ?>
					<li>
						<?= htmlspecialchars($job_names[$job["name"]] ?? $job["name"]) ?>
						· <strong><?= htmlspecialchars($job_statuses[$job["status"]] ?? $job["status"]) ?></strong>
						· <?= (new DateTimeImmutable("@" . (int) ($job["finished_at"] ?? $job["started_at"])))->setTimezone(new DateTimeZone("Europe/Istanbul"))->format("d.m H:i") ?>
						<?php if (!empty($job["engines"])): ?>
							<details <?= $job["status"] === "partial" ? "open" : "" ?>>
								<summary><?= __tr("Individual checks", "Alt kontroller") ?></summary>
								<ul>
									<?php foreach ($job["engines"] as $engine): ?>
										<li>
											<?= htmlspecialchars($engine_names[$engine["script"]] ?? $engine["script"]) ?>
											· <?= htmlspecialchars($engine_statuses[$engine["status"]] ?? $engine["status"]) ?>
											<?php if (!empty($engine["rc"])): ?>
												· <?= __tr("Exit code", "Çıkış kodu") ?> <?= (int) $engine["rc"] ?>
											<?php endif; ?>
										</li>
									<?php endforeach; ?>
								</ul>
							</details>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<a href="/list/autopilot/?tab=<?= rawurlencode($active_tab) ?><?= $active_tab === "analytics" ? "&amp;domain=" . rawurlencode($analytics_domain) . "&amp;period=" . rawurlencode($analytics_period) : "" ?>"><?= __tr("Refresh status", "Durumu yenile") ?></a>
		</details>
	<?php endif; ?>

	<!-- Single-row accessible navigation strip (page navigation per Modern Web Guidance) -->
	<nav class="nx-ap-tabs" aria-label="<?= htmlspecialchars(__tr("Autopilot sections", "Otopilot bölümleri")) ?>">
		<?php
		$tab_defs = [
			"overview" => ["icon" => "fa-gauge-high", "label" => __tr("Overview", "Genel Bakış"), "badge" => (int) ($counts["pending_approvals"] ?? 0) + (int) ($counts["active_incidents"] ?? 0)],
			"analytics" => ["icon" => "fa-chart-area", "label" => __tr("Statistics & Analytics", "İstatistik & Analitik"), "badge" => 0],
			"security" => ["icon" => "fa-shield-halved", "label" => __tr("Auto-Security", "Oto-Güvenlik"), "badge" => (int) ($subs["malware"]["total_threats"] ?? 0) + (!empty($subs["ddos"]["active_attack"]) ? 1 : 0)],
			"healing" => ["icon" => "fa-heart-pulse", "label" => __tr("Self-Healing", "Oto-Onarım"), "badge" => (int) ($counts["open_breakers"] ?? 0)],
			"resources" => ["icon" => "fa-microchip", "label" => __tr("Resources & DB", "Kaynak & DB"), "badge" => (int) ($counts["attack_locks"] ?? 0)],
			"anomalies" => ["icon" => "fa-chart-line", "label" => __tr("Anomalies", "Anomali İzleme"), "badge" => (int) ($subs["anomalies"]["active_count"] ?? 0)],
			"operations" => ["icon" => "fa-screwdriver-wrench", "label" => __tr("Health, Maint & Alerts", "Sağlık, Bakım & Bildirim"), "badge" => (int) ($subs["certs"]["expired"] ?? 0)],
		];
		foreach ($tab_defs as $tk => $td):
			$is_cur = ($active_tab === $tk);
		?>
			<a class="nx-ap-tab<?= $is_cur ? " is-active" : "" ?>"
			   href="/list/autopilot/?tab=<?= $tk ?>"
			   <?= $is_cur ? 'aria-current="page"' : "" ?>>
				<i class="fas <?= $td["icon"] ?>" aria-hidden="true"></i>
				<span><?= htmlspecialchars($td["label"]) ?></span>
				<?php if ($td["badge"] > 0): ?>
					<span class="nx-ap-pill nx-ap-pill--warn"><?= (int) $td["badge"] ?></span>
				<?php endif; ?>
			</a>
		<?php endforeach; ?>
	</nav>

	<?php if ($active_tab === "overview"): ?>
		<!-- ==================== TAB 1: OVERVIEW ==================== -->
		<section class="nx-ap-kpi-grid" aria-label="<?= htmlspecialchars(__tr("System scores", "Sistem skorları")) ?>">
			<?php
			$h_score = (int) ($scores["health_score"] ?? 100);
			$s_score = (int) ($scores["shield_score"] ?? 100);
			$mem_pct = (int) ($host["memory"]["used_pct"] ?? 0);
			$budget_pct = (int) ($host["ram_budget_pct"] ?? 85);
			?>
			<article class="nx-ap-card nx-ap-kpi">
				<div class="nx-ap-kpi-head">
					<span><?= __tr("System Health Score", "Sistem Sağlık Skoru") ?></span>
					<span class="nx-ap-badge nx-ap-badge--<?= $score_tone($h_score) ?>"><?= $ap_enabled ? __tr("ACTIVE", "AKTİF") : __tr("PAUSED", "DURAKLATILDI") ?></span>
				</div>
				<div class="nx-ap-kpi-val nx-ap-tone--<?= $score_tone($h_score) ?>"><?= $h_score ?><span>/100</span></div>
				<div class="nx-ap-kpi-sub">
					<?php if (!empty($scores["health_reasons"])): ?>
						<?= htmlspecialchars($scores["health_reasons"][0]["reason"]) ?>
					<?php else: ?>
						<?= __tr("All daemons, PSI & certs nominal", "Tüm servisler, PSI ve sertifikalar normal") ?>
					<?php endif; ?>
				</div>
			</article>

			<article class="nx-ap-card nx-ap-kpi">
				<div class="nx-ap-kpi-head">
					<span><?= __tr("Security Shield Score", "Güvenlik Kalkan Skoru") ?></span>
					<span class="nx-ap-badge nx-ap-badge--<?= $score_tone($s_score) ?>"><?= htmlspecialchars(strtoupper((string) ($subs["ddos"]["mode"] ?? "NORMAL"))) ?></span>
				</div>
				<div class="nx-ap-kpi-val nx-ap-tone--<?= $score_tone($s_score) ?>"><?= $s_score ?><span>/100</span></div>
				<div class="nx-ap-kpi-sub">
					<?php if (!empty($scores["shield_reasons"])): ?>
						<?= htmlspecialchars($scores["shield_reasons"][0]["reason"]) ?>
					<?php else: ?>
						<?= __tr("No active threats, malware or AIDE drift", "Aktif tehdit, zararlı yazılım veya bütünlük sapması yok") ?>
					<?php endif; ?>
				</div>
			</article>

			<article class="nx-ap-card nx-ap-kpi">
				<div class="nx-ap-kpi-head">
					<span><?= __tr("Approval Queue", "Onay Kuyruğu") ?></span>
					<i class="fas fa-inbox" aria-hidden="true"></i>
				</div>
				<div class="nx-ap-kpi-val"><?= (int) ($counts["pending_approvals"] ?? 0) ?></div>
				<div class="nx-ap-kpi-sub">
					<?= sprintf(__tr("%d active incident(s) · %d rollbackable", "%d aktif korele olay · %d geri alınabilir"), (int) ($counts["active_incidents"] ?? 0), (int) ($counts["rollbackable_actions"] ?? 0)) ?>
				</div>
			</article>

			<article class="nx-ap-card nx-ap-kpi">
				<div class="nx-ap-kpi-head">
					<span><?= __tr("Host RAM & Pressure", "Sunucu RAM & Baskı") ?></span>
					<span class="nx-ap-badge nx-ap-badge--<?= $mem_pct >= $budget_pct ? "warn" : "ok" ?>"><?= $mem_pct ?>%</span>
				</div>
				<div class="nx-ap-kpi-val"><?= (int) ($host["memory"]["used_mb"] ?? 0) ?><span> / <?= (int) ($host["memory"]["total_mb"] ?? 0) ?> MB</span></div>
				<div class="nx-ap-kpi-sub">
					<?= sprintf(__tr("Budget cap %d%% · PSI CPU %.1f%% · MEM %.1f%%", "Bütçe tavanı %%%d · PSI CPU %%%.1f · MEM %%%.1f"), $budget_pct, (float) ($host["psi_cpu_avg60"] ?? 0), (float) ($host["psi_mem_avg60"] ?? 0)) ?>
				</div>
			</article>
		</section>

		<!-- Per-Module 4-Level Autonomy Matrix -->
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<div>
					<h2><?= __tr("Autonomous Modules & Hybrid Policy", "Otonom Modüller & Hibrit Politika") ?></h2>
					<p><?= __tr("Configure each engine independently: Off, Observe-only, Approval Queue, or Full Auto with safety rails.", "Her motoru bağımsız ayarlayın: Kapalı, Gözlem, Onay Kuyruğu veya güvenlik sınırlı Tam Oto.") ?></p>
				</div>
			</div>
			<div class="nx-ap-mod-grid">
				<?php foreach ($modules as $mkey => $minfo):
					$cur_mode = (string) ($minfo["mode"] ?? "observe");
					$mlabel = $is_tr ? ($minfo["name_tr"] ?? $mkey) : ($minfo["name_en"] ?? $mkey);
				?>
					<div class="nx-ap-mod-item">
						<div class="nx-ap-mod-top">
							<strong><?= htmlspecialchars($mlabel) ?></strong>
							<span class="nx-ap-badge nx-ap-badge--<?= $cur_mode === "auto" ? "ok" : ($cur_mode === "approve" ? "warn" : "muted") ?>">
								<?= htmlspecialchars(strtoupper($cur_mode)) ?>
							</span>
						</div>
						<form method="post" action="/list/autopilot/?tab=overview" class="nx-ap-mode-bar">
							<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
							<input type="hidden" name="ap_action" value="set_module_mode">
							<input type="hidden" name="module" value="<?= htmlspecialchars($mkey) ?>">
							<?php foreach (["off" => __tr("Off", "Kapalı"), "observe" => __tr("Observe", "Gözlem"), "approve" => __tr("Approve", "Onaylı"), "auto" => __tr("Auto", "Oto")] as $mv => $ml): ?>
								<button type="submit" name="mode" value="<?= $mv ?>" class="nx-ap-seg<?= $cur_mode === $mv ? " is-selected" : "" ?>">
									<?= htmlspecialchars($ml) ?>
								</button>
							<?php endforeach; ?>
						</form>
					</div>
				<?php endforeach; ?>
			</div>
		</section>

		<div class="nx-ap-two-col">
			<!-- Pending Approvals -->
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<h2><?= __tr("Pending Approval Queue", "Bekleyen Onay Kuyruğu") ?> (<?= count($approvals) ?>)</h2>
				</div>
				<?php if (empty($approvals)): ?>
					<p class="nx-ap-empty"><?= __tr("No pending actions awaiting approval.", "Onay bekleyen aksiyon bulunmuyor.") ?></p>
				<?php else: ?>
					<div class="nx-ap-stack">
						<?php foreach ($approvals as $apr): ?>
							<div class="nx-ap-row-box">
								<div class="nx-ap-row-main">
									<span class="nx-ap-badge nx-ap-badge--<?= $sev_tone((string) ($apr["severity"] ?? "warning")) ?>"><?= htmlspecialchars(strtoupper((string) ($apr["module"] ?? ""))) ?></span>
									<strong><?= htmlspecialchars((string) ($apr["title"] ?? "")) ?></strong>
									<p><?= htmlspecialchars((string) ($apr["summary"] ?? "")) ?></p>
									<small><?= htmlspecialchars((string) ($apr["target"] ?? "")) ?> · <?= htmlspecialchars((string) ($apr["created_at"] ?? "")) ?></small>
								</div>
								<div class="nx-ap-row-actions">
									<form method="post" action="/list/autopilot/?tab=overview">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="approve_action">
										<input type="hidden" name="approval_id" value="<?= htmlspecialchars((string) $apr["id"]) ?>">
										<button type="submit" class="button"><?= __tr("Approve", "Onayla") ?></button>
									</form>
									<form method="post" action="/list/autopilot/?tab=overview">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="reject_action">
										<input type="hidden" name="approval_id" value="<?= htmlspecialchars((string) $apr["id"]) ?>">
										<button type="submit" class="button button-secondary"><?= __tr("Reject", "Reddet") ?></button>
									</form>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</section>

			<!-- Correlated Incidents & Safety Locks -->
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<h2><?= __tr("Correlated Incidents & Safety Locks", "Korele Olaylar & Güvenlik Kilitleri") ?></h2>
				</div>
				<?php if (!empty($attack_locks)): ?>
					<div class="nx-ap-alert-strip">
						<strong><i class="fas fa-lock"></i> <?= __tr("Active DDoS Attack Locks (RAM boost blocked):", "Aktif Saldırı Kilitleri (RAM artışı engellendi):") ?></strong>
						<?php foreach ($attack_locks as $lk_key => $lk_val): ?>
							<form method="post" action="/list/autopilot/?tab=overview" class="nx-ap-inline-form">
								<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
								<input type="hidden" name="ap_action" value="clear_attack_lock">
								<input type="hidden" name="lock_target" value="<?= htmlspecialchars((string) $lk_key) ?>">
								<span class="nx-ap-badge nx-ap-badge--crit"><?= htmlspecialchars((string) $lk_key) ?></span>
								<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Unlock", "Kilidi Aç") ?></button>
							</form>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<?php if (empty($incidents)): ?>
					<p class="nx-ap-empty"><?= __tr("No active cross-module incidents.", "Aktif çapraz modül olayı yok.") ?></p>
				<?php else: ?>
					<div class="nx-ap-stack">
						<?php foreach ($incidents as $inc): ?>
							<div class="nx-ap-row-box">
								<div class="nx-ap-row-main">
									<span class="nx-ap-badge nx-ap-badge--<?= $sev_tone((string) ($inc["severity"] ?? "warning")) ?>"><?= htmlspecialchars(implode(" + ", $inc["modules"] ?? [])) ?></span>
									<strong><?= htmlspecialchars((string) ($inc["title"] ?? "")) ?></strong>
									<p><?= htmlspecialchars((string) ($inc["summary"] ?? "")) ?></p>
									<?php if (!empty($inc["recommendation"])): ?>
										<small><?= htmlspecialchars((string) $inc["recommendation"]) ?></small>
									<?php endif; ?>
								</div>
								<form method="post" action="/list/autopilot/?tab=overview">
									<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
									<input type="hidden" name="ap_action" value="resolve_incident">
									<input type="hidden" name="incident_id" value="<?= htmlspecialchars((string) $inc["id"]) ?>">
									<button type="submit" class="button button-secondary"><?= __tr("Resolve", "Çözüldü") ?></button>
								</form>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</section>
		</div>

		<!-- Unified Action & Rollback Journal -->
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<h2><?= __tr("Action & Rollback Audit Journal", "Aksiyon & Geri Alma Denetim Günlüğü") ?></h2>
			</div>
			<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Action journal", "Aksiyon günlüğü")) ?>">
				<table class="nx-ap-table">
					<thead>
						<tr>
							<th><?= __tr("Time", "Zaman") ?></th>
							<th><?= __tr("Module", "Modül") ?></th>
							<th><?= __tr("Target", "Hedef") ?></th>
							<th><?= __tr("Summary", "Özet") ?></th>
							<th><?= __tr("Status", "Durum") ?></th>
							<th><?= __tr("Rollback", "Geri Al") ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if (empty($actions)): ?>
							<tr><td colspan="6" class="nx-ap-empty"><?= __tr("No autonomous actions recorded yet.", "Henüz otonom aksiyon kaydı yok.") ?></td></tr>
						<?php else: foreach (array_slice($actions, 0, 25) as $act_row): ?>
							<tr>
								<td><code><?= htmlspecialchars(substr((string) ($act_row["created_at"] ?? ""), 0, 19)) ?></code></td>
								<td><span class="nx-ap-badge nx-ap-badge--muted"><?= htmlspecialchars((string) ($act_row["module"] ?? "")) ?></span></td>
								<td><?= htmlspecialchars((string) ($act_row["target"] ?? "")) ?></td>
								<td><?= htmlspecialchars((string) ($act_row["summary"] ?? "")) ?></td>
								<td><span class="nx-ap-badge nx-ap-badge--<?= ($act_row["status"] ?? "") === "applied" ? "ok" : (($act_row["status"] ?? "") === "failed" ? "crit" : "warn") ?>"><?= htmlspecialchars(strtoupper((string) ($act_row["status"] ?? ""))) ?></span></td>
								<td>
									<?php if (!empty($act_row["rollback_available"])): ?>
										<form method="post" action="/list/autopilot/?tab=overview">
											<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
											<input type="hidden" name="ap_action" value="rollback_action">
											<input type="hidden" name="action_id" value="<?= htmlspecialchars((string) $act_row["id"]) ?>">
											<button type="submit" class="button button-secondary nx-ap-btn-xs"><i class="fas fa-rotate-left"></i> <?= __tr("Rollback", "Geri Al") ?></button>
										</form>
									<?php else: ?>
										<span class="nx-ap-muted">—</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; endif; ?>
					</tbody>
				</table>
			</div>
		</section>

	<?php elseif ($active_tab === "analytics"): ?>
		<!-- ==================== TAB 1B: STATISTICS & ANALYTICS ==================== -->
		<?php
		$ana = $analytics_data ?? [];
		$ak = $ana["kpis"] ?? [];
		$avail_doms = $ana["available_domains"] ?? [];
		$cur_dom = (string) ($ana["domain"] ?? ($analytics_domain ?? "all"));
		$cur_per = (string) ($ana["period"] ?? ($analytics_period ?? "24h"));
		$status_dist = $ana["status_distribution"] ?? ["2xx" => 0, "3xx" => 0, "403" => 0, "404" => 0, "4xx_other" => 0, "5xx" => 0];
		$top_ips = $ana["top_ips"] ?? [];
		$top_paths = $ana["top_paths"] ?? [];
		$board = $ana["leaderboard"] ?? [];
		$tl = $ana["timeline"] ?? [];
		$is_global_scope = ($cur_dom === "all");
		?>

		<!-- Filter Bar: Global vs Per-Domain + Period -->
		<section class="nx-ap-card nx-ap-filter-bar">
			<form method="get" action="/list/autopilot/" class="nx-ap-filter-form">
				<input type="hidden" name="tab" value="analytics">
				<input type="hidden" name="period" value="<?= htmlspecialchars($cur_per) ?>">
				<label class="nx-ap-filter-field">
					<span><i class="fas fa-filter"></i> <?= __tr("Scope / Site", "Kapsam / Site Filtresi") ?></span>
					<select name="domain" class="form-select" onchange="this.form.submit()">
						<option value="all" <?= $is_global_scope ? "selected" : "" ?>><?= __tr("All Sites (Server-Wide)", "Tüm Sunucu (Genel)") ?></option>
						<?php foreach ($avail_doms as $ad): ?>
							<option value="<?= htmlspecialchars((string) $ad) ?>" <?= $cur_dom === $ad ? "selected" : "" ?>><?= htmlspecialchars((string) $ad) ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</form>
			<div class="nx-ap-btn-row">
				<?php foreach (["1h" => __tr("1 Hour", "1 Saat"), "24h" => __tr("24 Hours", "24 Saat"), "7d" => __tr("7 Days", "7 Gün"), "30d" => __tr("30 Days", "30 Gün")] as $pk => $pl): ?>
					<a class="button <?= $cur_per === $pk ? "" : "button-secondary" ?> nx-ap-btn-xs"
					   href="/list/autopilot/?tab=analytics&domain=<?= urlencode($cur_dom) ?>&period=<?= $pk ?>">
						<?= htmlspecialchars($pl) ?>
					</a>
				<?php endforeach; ?>
				<?php if (!$is_global_scope): ?>
					<a class="button button-secondary nx-ap-btn-xs" href="/list/autopilot/?tab=analytics&domain=all&period=<?= urlencode($cur_per) ?>">
						<i class="fas fa-globe"></i> <?= __tr("Back to Global", "Genele Dön") ?>
					</a>
				<?php endif; ?>
			</div>
		</section>

		<!-- Scoped KPI Strip -->
		<section class="nx-ap-kpi-grid" aria-label="<?= htmlspecialchars(__tr("Analytics summary", "Analitik özeti")) ?>">
			<article class="nx-ap-card nx-ap-kpi">
				<div class="nx-ap-kpi-head">
					<span><?= __tr("Total Requests", "Toplam İstek") ?></span>
					<span class="nx-ap-badge nx-ap-badge--muted"><?= htmlspecialchars($is_global_scope ? __tr("GLOBAL", "GENEL") : $cur_dom) ?></span>
				</div>
				<div class="nx-ap-kpi-val"><?= number_format((int) ($ak["total_requests"] ?? 0)) ?></div>
				<div class="nx-ap-kpi-sub">
					<?= sprintf(__tr("%s unique IPs · Bot share %.1f%%", "%s tekil IP · Bot oranı %%%.1f"), number_format((int) ($ak["unique_ips"] ?? 0)), (float) ($ak["bot_share_pct"] ?? 0)) ?>
				</div>
			</article>

			<article class="nx-ap-card nx-ap-kpi">
				<div class="nx-ap-kpi-head">
					<span><?= __tr("Error & Block Rate", "Hata & Engel Oranı") ?></span>
					<span class="nx-ap-badge nx-ap-badge--<?= ((float) ($ak["err_rate_pct"] ?? 0)) >= 15 ? "crit" : (((float) ($ak["err_rate_pct"] ?? 0)) >= 5 ? "warn" : "ok") ?>">
						<?= number_format((float) ($ak["err_rate_pct"] ?? 0), 1) ?>%
					</span>
				</div>
				<div class="nx-ap-kpi-val"><?= number_format((int) ($ak["err_4xx"] ?? 0)) ?><span> 4xx</span> · <?= number_format((int) ($ak["err_5xx"] ?? 0)) ?><span> 5xx</span></div>
				<div class="nx-ap-kpi-sub">
					<?= sprintf(__tr("403 WAF Blocks: %s · Avg RT: %.0f ms", "403 WAF Engeli: %s · Ort. Yanıt: %.0f ms"), number_format((int) ($status_dist["403"] ?? 0)), (float) ($ak["avg_rt_ms"] ?? 0)) ?>
				</div>
			</article>

			<article class="nx-ap-card nx-ap-kpi">
				<div class="nx-ap-kpi-head">
					<span><?= __tr("Peak DDoS Score", "Zirve DDoS Skoru") ?></span>
					<span class="nx-ap-badge nx-ap-badge--<?= ((float) ($ak["peak_ddos_score"] ?? 0)) >= 55 ? "crit" : (((float) ($ak["peak_ddos_score"] ?? 0)) >= 25 ? "warn" : "ok") ?>">
						<?= (int) ($ak["attack_ticks"] ?? 0) ?> <?= __tr("spikes", "dalga") ?>
					</span>
				</div>
				<div class="nx-ap-kpi-val"><?= number_format((float) ($ak["peak_ddos_score"] ?? 0), 1) ?><span>/100</span></div>
				<div class="nx-ap-kpi-sub"><?= __tr("Threshold >= 55 triggers targeted shield", ">= 55 eşiği hedefli kalkanı tetikler") ?></div>
			</article>

			<article class="nx-ap-card nx-ap-kpi">
				<div class="nx-ap-kpi-head">
					<span><?= __tr("Autonomous Events", "Otonom Olaylar") ?></span>
					<i class="fas fa-bolt" aria-hidden="true"></i>
				</div>
				<div class="nx-ap-kpi-val"><?= (int) ($ak["anomalies_count"] ?? 0) + (int) ($ak["healing_count"] ?? 0) + (int) ($ak["actions_count"] ?? 0) ?></div>
				<div class="nx-ap-kpi-sub">
					<?= sprintf(__tr("%d anomalies · %d heals · %d actions", "%d anomali · %d onarım · %d aksiyon"), (int) ($ak["anomalies_count"] ?? 0), (int) ($ak["healing_count"] ?? 0), (int) ($ak["actions_count"] ?? 0)) ?>
				</div>
			</article>
		</section>

		<!-- Interactive Charts (Local Chart.js bundle) -->
		<div class="nx-ap-two-col">
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<div>
						<h2><i class="fas fa-chart-line"></i> <?= $is_global_scope ? __tr("Traffic Waves & DDoS Score Trend", "Trafik Dalgaları & DDoS Skor Trendi") : sprintf(__tr("Traffic & Response Time — %s", "Trafik & Yanıt Süresi — %s"), htmlspecialchars($cur_dom)) ?></h2>
						<?php if (!$is_global_scope && ($ana["domain_series_window"] ?? null) === "10m"): ?>
							<p><?= __tr("Times are in Istanbul. Each point shows the previous 10 minutes and may include requests from adjacent points.", "Saatler TSİ. Her nokta önceki 10 dakikayı gösterir. Aynı istekler birden fazla noktada görünebilir.") ?></p>
						<?php elseif (!$is_global_scope && ($ana["domain_series_window"] ?? null) === "1h"): ?>
							<p><?= __tr("Times are in Istanbul. Each point is an hourly traffic total.", "Saatler TSİ. Her nokta bir saatlik trafik toplamıdır.") ?></p>
						<?php endif; ?>
					</div>
				</div>
				<div class="nx-ap-chart-box">
					<canvas id="nx-ap-chart-main" aria-label="<?= htmlspecialchars(__tr("Traffic trend chart", "Trafik trend grafiği")) ?>"></canvas>
				</div>
			</section>

			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<div>
						<h2><i class="fas fa-chart-pie"></i> <?= __tr("HTTP Status & Block Distribution", "HTTP Durum & Engel Dağılımı") ?></h2>
					</div>
				</div>
				<div class="nx-ap-chart-box">
					<canvas id="nx-ap-chart-status" aria-label="<?= htmlspecialchars(__tr("HTTP status distribution chart", "HTTP durum dağılımı grafiği")) ?>"></canvas>
				</div>
			</section>
		</div>

		<!-- Top Offending / High-Volume IPs + Top Targeted Pages/Paths -->
		<div class="nx-ap-stack">
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<div>
						<h2><i class="fas fa-user-shield"></i> <?= __tr("Top Client & Offending IPs", "En Yoğun & Saldırgan IP'ler") ?></h2>
						<p><?= __tr("Counts show past requests. The firewall rule applies to direct IPv4 web connections; Cloudflare-proxied traffic is evaluated at Cloudflare.", "Sayılar geçmiş istekleri gösterir. Kural doğrudan IPv4 web bağlantılarına uygulanır. Cloudflare üzerinden gelen trafik Cloudflare'de değerlendirilir.") ?></p>
					</div>
				</div>
				<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Top IPs", "En yoğun IP'ler")) ?>">
					<table class="nx-ap-table">
						<thead>
							<tr>
								<th>IP</th>
								<th><?= __tr("Hits", "İstek") ?></th>
								<th>403/429</th>
								<th>5xx</th>
								<th><?= __tr("Action", "İşlem") ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if (empty($top_ips)): ?>
								<tr><td colspan="5" class="nx-ap-empty"><?= __tr("No IP telemetry in this window.", "Bu aralıkta IP kaydı yok.") ?></td></tr>
							<?php else: foreach ($top_ips as $tip):
								$ban_status = $tip["web_ban"] ?? "unavailable";
								$is_banned = $ban_status === "active";
							?>
								<tr>
									<th>
										<code><?= htmlspecialchars((string) $tip["ip"]) ?></code>
										<?php if ((int) ($tip["bot_hits"] ?? 0) > 0): ?><span class="nx-ap-badge nx-ap-badge--warn">BOT</span><?php endif; ?>
										<?php if ($is_global_scope && !empty($tip["domains"])): ?>
											<div><small class="nx-ap-muted"><?= htmlspecialchars(implode(", ", $tip["domains"])) ?></small></div>
										<?php endif; ?>
									</th>
									<td><strong><?= number_format((int) $tip["requests"]) ?></strong></td>
									<td><span class="nx-ap-badge nx-ap-badge--<?= (int) $tip["blocked"] > 0 ? "crit" : "muted" ?>"><?= (int) $tip["blocked"] ?></span></td>
									<td><?= (int) $tip["err_5xx"] ?></td>
									<td>
										<?php if ($is_banned): ?>
											<span class="nx-ap-badge nx-ap-badge--crit"><?= __tr("Web rule active", "Web engeli aktif") ?></span>
										<?php elseif ($ban_status === "range"): ?>
											<span class="nx-ap-badge nx-ap-badge--crit"><?= __tr("IP range blocked", "IP aralığı engelli") ?></span>
										<?php elseif ($ban_status === "unsupported"): ?>
											<small><?= __tr("IPv6 rule unavailable", "IPv6 kuralı yok") ?></small>
										<?php elseif ($ban_status === "unavailable"): ?>
											<small><?= __tr("Firewall state unavailable", "Firewall durumu okunamadı") ?></small>
										<?php endif; ?>
										<?php if (in_array($ban_status, ["active", "clear"], true)): ?>
										<form method="post" action="/list/autopilot/?tab=analytics">
											<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
											<input type="hidden" name="ap_action" value="<?= $is_banned ? "unban_ip_quick" : "ban_ip_quick" ?>">
											<input type="hidden" name="ban_ip" value="<?= htmlspecialchars((string) $tip["ip"]) ?>">
											<input type="hidden" name="ban_chain" value="WEB">
											<input type="hidden" name="analytics_domain" value="<?= htmlspecialchars($cur_dom) ?>">
											<input type="hidden" name="analytics_period" value="<?= htmlspecialchars($cur_per) ?>">
											<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= $is_banned ? __tr("Remove Web Block", "Engeli Kaldır") : __tr("Ban IP", "Yasakla") ?></button>
										</form>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; endif; ?>
						</tbody>
					</table>
				</div>
			</section>

			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<h2><i class="fas fa-route"></i> <?= __tr("Top Targeted Pages / Endpoints", "En Çok Hedef Alınan Sayfalar / URL'ler") ?></h2>
				</div>
				<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Top paths", "En yoğun sayfalar")) ?>">
					<table class="nx-ap-table">
						<thead>
							<tr>
								<th><?= __tr("Path / Endpoint", "Sayfa / Yol") ?></th>
								<th><?= __tr("Hits", "İstek") ?></th>
								<th><?= __tr("Errors", "Hata") ?></th>
							</tr>
						</thead>
						<tbody>
							<?php if (empty($top_paths)): ?>
								<tr><td colspan="3" class="nx-ap-empty"><?= __tr("No path data in this window.", "Bu aralıkta sayfa verisi yok.") ?></td></tr>
							<?php else: foreach ($top_paths as $tp): ?>
								<tr>
									<td><code><?= htmlspecialchars((string) $tp["path"]) ?></code></td>
									<td><strong><?= number_format((int) $tp["hits"]) ?></strong></td>
									<td><span class="nx-ap-badge nx-ap-badge--<?= (int) $tp["errors"] > 0 ? "warn" : "ok" ?>"><?= (int) $tp["errors"] ?></span></td>
								</tr>
							<?php endforeach; endif; ?>
						</tbody>
					</table>
				</div>
			</section>
		</div>

		<!-- Per-Domain Comparative Leaderboard (Click any domain to filter!) -->
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<div>
					<h2><i class="fas fa-ranking-star"></i> <?= __tr("Per-Site Comparative Statistics", "Site Bazlı Karşılaştırmalı İstatistikler") ?></h2>
					<p><?= __tr("Click any domain to filter all charts, IPs, paths and events to that site.", "Herhangi bir siteye tıklayarak tüm grafikleri, IP'leri, sayfaları ve olayları o siteye filtreleyin.") ?></p>
				</div>
			</div>
			<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Site comparison", "Site karşılaştırması")) ?>">
				<table class="nx-ap-table">
					<thead>
						<tr>
							<th><?= __tr("Domain", "Site") ?></th>
							<th><?= __tr("Requests", "İstek") ?></th>
							<th><?= __tr("Unique IPs", "Tekil IP") ?></th>
							<th><?= __tr("403 / 5xx", "403 / 5xx") ?></th>
							<th><?= __tr("Error %", "Hata %") ?></th>
							<th><?= __tr("Bot %", "Bot %") ?></th>
							<th><?= __tr("Avg RT", "Ort. Yanıt") ?></th>
							<th><?= __tr("State / RAM", "Durum / RAM") ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if (empty($board)): ?>
							<tr><td colspan="8" class="nx-ap-empty"><?= __tr("No domains indexed yet.", "Henüz site verisi yok.") ?></td></tr>
						<?php else: foreach ($board as $row): ?>
							<tr>
								<th>
									<a class="nx-ap-domain-link" href="/list/autopilot/?tab=analytics&domain=<?= urlencode((string) $row["domain"]) ?>&period=<?= urlencode($cur_per) ?>">
										<?= htmlspecialchars((string) $row["domain"]) ?>
									</a>
									<?php if (!empty($row["attack_locked"])): ?><span class="nx-ap-badge nx-ap-badge--crit">LOCKED</span><?php endif; ?>
								</th>
								<td><strong><?= number_format((int) $row["requests"]) ?></strong></td>
								<td><?= number_format((int) $row["unique_ips"]) ?></td>
								<td><?= (int) $row["err_403"] ?> / <?= (int) $row["err_5xx"] ?></td>
								<td><span class="nx-ap-badge nx-ap-badge--<?= ((float) $row["err_rate_pct"]) >= 15 ? "crit" : (((float) $row["err_rate_pct"]) >= 5 ? "warn" : "ok") ?>"><?= number_format((float) $row["err_rate_pct"], 1) ?>%</span></td>
								<td><?= number_format((float) $row["bot_pct"], 1) ?>%</td>
								<td><?= number_format((float) $row["avg_rt_ms"], 0) ?> ms</td>
								<td><span class="nx-ap-badge nx-ap-badge--muted"><?= htmlspecialchars(strtoupper((string) $row["status"])) ?></span> <code><?= htmlspecialchars((string) $row["ram_max"]) ?></code></td>
							</tr>
						<?php endforeach; endif; ?>
					</tbody>
				</table>
			</div>
		</section>

		<!-- Filtered Unified Events Timeline -->
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<h2><i class="fas fa-clock-rotate-left"></i> <?= __tr("Filtered Security, Healing & Anomaly Timeline", "Filtrelenmiş Güvenlik, Onarım & Anomali Akışı") ?></h2>
			</div>
			<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Event timeline", "Olay akışı")) ?>">
				<table class="nx-ap-table">
					<thead>
						<tr>
							<th><?= __tr("Time", "Zaman") ?></th>
							<th><?= __tr("Type", "Tür") ?></th>
							<th><?= __tr("Target", "Hedef") ?></th>
							<th><?= __tr("Event", "Olay") ?></th>
							<th><?= __tr("Detail", "Detay") ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if (empty($tl)): ?>
							<tr><td colspan="5" class="nx-ap-empty"><?= __tr("No events recorded in this period.", "Bu dönemde kayıtlı olay yok.") ?></td></tr>
						<?php else: foreach ($tl as $ev): ?>
							<tr>
								<td><code><?= htmlspecialchars(substr((string) ($ev["time"] ?? ""), 0, 19)) ?></code></td>
								<td><span class="nx-ap-badge nx-ap-badge--<?= $sev_tone((string) ($ev["severity"] ?? "info")) ?>"><?= htmlspecialchars(strtoupper((string) ($ev["category"] ?? ""))) ?></span></td>
								<th><?= htmlspecialchars((string) ($ev["domain"] ?? "")) ?></th>
								<td><strong><?= htmlspecialchars((string) ($ev["title"] ?? "")) ?></strong></td>
								<td><?= htmlspecialchars((string) ($ev["detail"] ?? "")) ?></td>
							</tr>
						<?php endforeach; endif; ?>
					</tbody>
				</table>
			</div>
		</section>

		<script type="module">
		const anaPayload = <?= json_encode([
			"isGlobal" => $is_global_scope,
			"ddosSeries" => $ana["ddos_series"] ?? [],
			"domainSeries" => $ana["domain_series"] ?? [],
			"statusDist" => $status_dist,
			"labels" => [
				"reqs" => __tr("Requests", "İstek"),
				"ddos" => __tr("DDoS Score", "DDoS Skoru"),
				"dyn" => __tr("Dynamic Reqs", "Dinamik İstek"),
				"rt" => __tr("Avg RT (ms)", "Ort. Yanıt (ms)"),
			],
		], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

		(async () => {
			try {
				const { Chart } = await import("/js/dist/chart.js-auto.min.js");
				const cs = getComputedStyle(document.documentElement);
				const labelColor = cs.getPropertyValue("--chart-label-color").trim() || "#64748b";
				const gridColor = cs.getPropertyValue("--chart-grid-color").trim() || "rgba(100,116,139,0.16)";

				const mainCtx = document.getElementById("nx-ap-chart-main");
				if (mainCtx) {
					const series = anaPayload.isGlobal ? anaPayload.ddosSeries : anaPayload.domainSeries;
					const xLabels = series.map((p) => p.label);
					const datasets = anaPayload.isGlobal
						? [
							{ label: anaPayload.labels.reqs, data: series.map((p) => p.req), borderColor: "#0284c7", backgroundColor: "rgba(2,132,199,0.16)", fill: true, tension: 0.35, yAxisID: "y" },
							{ label: anaPayload.labels.ddos, data: series.map((p) => p.score), borderColor: "#e11d48", backgroundColor: "rgba(225,29,72,0.12)", fill: false, tension: 0.35, yAxisID: "y1" },
						]
						: [
							{ label: anaPayload.labels.reqs, data: series.map((p) => p.req), borderColor: "#0284c7", backgroundColor: "rgba(2,132,199,0.16)", fill: true, tension: 0.35, yAxisID: "y" },
							{ label: anaPayload.labels.rt, data: series.map((p) => p.rt_ms || 0), borderColor: "#d97706", backgroundColor: "rgba(217,119,6,0.12)", fill: false, tension: 0.35, yAxisID: "y1" },
						];
					new Chart(mainCtx, {
						type: "line",
						data: { labels: xLabels, datasets },
						options: {
							responsive: true,
							maintainAspectRatio: false,
							interaction: { mode: "index", intersect: false },
							plugins: { legend: { labels: { color: labelColor } } },
							scales: {
								x: { ticks: { color: labelColor, maxTicksLimit: 8 }, grid: { display: false } },
								y: { beginAtZero: true, position: "left", ticks: { color: labelColor }, grid: { color: gridColor } },
								y1: { beginAtZero: true, position: "right", ticks: { color: labelColor }, grid: { drawOnChartArea: false } },
							},
						},
					});
				}

				const stCtx = document.getElementById("nx-ap-chart-status");
				if (stCtx) {
					const sd = anaPayload.statusDist || {};
					new Chart(stCtx, {
						type: "doughnut",
						data: {
							labels: ["2xx OK", "3xx Redirect", "403 WAF/Block", "404 Not Found", "4xx Other", "5xx Error"],
							datasets: [{
								data: [sd["2xx"] || 0, sd["3xx"] || 0, sd["403"] || 0, sd["404"] || 0, sd["4xx_other"] || 0, sd["5xx"] || 0],
								backgroundColor: ["#16a34a", "#0284c7", "#e11d48", "#d97706", "#9333ea", "#dc2626"],
								borderWidth: 0,
							}],
						},
						options: {
							responsive: true,
							maintainAspectRatio: false,
							plugins: { legend: { position: "right", labels: { color: labelColor, boxWidth: 12 } } },
						},
					});
				}
			} catch (err) {
				console.warn("Autopilot analytics chart init failed:", err);
			}
		})();
		</script>

	<?php elseif ($active_tab === "security"): ?>
		<!-- ==================== TAB 2: AUTO-SECURITY ==================== -->
		<?php
		$ddos = $subs["ddos"] ?? [];
		$ddos_forced = $ddos["forced"] ?? null;
		$ddos_active = !empty($ddos["active_attack"]);
		$ddos_modes = [
			"on" => __tr("Manual · Attack mode", "Manuel · Saldırı modu"),
			"off" => __tr("Manual · Off", "Manuel · Kapalı"),
		];
		$ddos_outcomes = [
			"applied" => __tr("Protection applied.", "Koruma uygulandı."),
			"partial" => __tr("Protection applied to some zones. Other zones could not be updated.", "Koruma bazı bölgelere uygulandı. Diğer bölgeler güncellenemedi."),
			"apply_failed" => __tr("The protection attempt failed.", "Koruma uygulanamadı."),
			"no_mitigation" => __tr("No Cloudflare zone or qualifying local rule was available.", "Uygun Cloudflare bölgesi veya yerel engelleme koşulu bulunamadı."),
			"restored" => __tr("Guard-managed protection was released.", "Kalkanın uyguladığı koruma kaldırıldı."),
			"restore_failed" => __tr("Some protections could not be released. The guard will retry.", "Bazı korumalar kaldırılamadı. Kalkan yeniden deneyecek."),
		];
		$measurement = !empty($ddos["updated_at"]) && is_numeric($ddos["updated_at"])
			? (new DateTimeImmutable("@" . (int) $ddos["updated_at"]))->setTimezone(new DateTimeZone("Europe/Istanbul"))->format("d.m.Y H:i")
			: null;
		$aide = $subs["aide"] ?? [];
		$cves = $subs["cves"] ?? [];
		$sec_domains = $security_data["domains"] ?? [];
		$sec_bans = $security_data["banned_ips"] ?? [];
		?>
		<div class="nx-ap-two-col">
			<!-- DDoS Shield -->
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<div>
						<h2><i class="fas fa-bolt"></i> <?= __tr("Adaptive DDoS Shield", "Adaptif DDoS Kalkanı") ?></h2>
						<p><?= __tr("Applies Cloudflare Under Attack or a local firewall rule when available.", "Uygun olduğunda Cloudflare saldırı koruması veya yerel güvenlik duvarı kuralı uygular.") ?></p>
					</div>
					<span class="nx-ap-badge nx-ap-badge--<?= $ddos_active ? "warn" : "muted" ?>">
						<?= htmlspecialchars($ddos_modes[$ddos_forced ?? ""] ?? __tr("Automatic", "Otomatik")) ?>
					</span>
				</div>
				<p>
					<strong><?= $ddos_active ? __tr("Protection applied", "Koruma uygulanıyor") : __tr("No active mitigation", "Uygulanmış koruma yok") ?></strong>
					<?php if (isset($ddos_outcomes[$ddos["outcome"] ?? ""])): ?>
						· <?= htmlspecialchars($ddos_outcomes[$ddos["outcome"]]) ?>
					<?php endif; ?>
				</p>
				<p>
					<?= __tr("Traffic score", "Trafik skoru") ?> <strong><?= $measurement ? number_format((float) $ddos["score"], 1) . "/100" : "–" ?></strong>
					<?php if ($measurement): ?> · <?= __tr("Last measured", "Son ölçüm") ?> <?= htmlspecialchars($measurement) ?><?php endif; ?>
					<?php if (!empty($ddos["forced_until"])): ?>
						· <?= __tr("Manual until", "Manuel mod bitişi") ?> <?= (new DateTimeImmutable("@" . (int) $ddos["forced_until"]))->setTimezone(new DateTimeZone("Europe/Istanbul"))->format("d.m.Y H:i") ?>
					<?php endif; ?>
				</p>
				<div class="nx-ap-meta-row">
					<span><?= __tr("1m Reqs:", "1dk İstek:") ?> <strong><?= (int) ($ddos["signals"]["req_1m"] ?? 0) ?></strong></span>
					<span>SYN_RECV: <strong><?= (int) ($ddos["signals"]["syn_recv"] ?? 0) ?></strong></span>
					<span>PSI CPU: <strong><?= number_format((float) ($ddos["signals"]["psi_cpu"] ?? 0), 1) ?>%</strong></span>
					<span><?= __tr("Cloudflare zones:", "Cloudflare bölgesi:") ?> <strong><?= (int) ($ddos["zones_protected"] ?? 0) ?></strong></span>
					<?php if (!empty($ddos["failed_zones"])): ?><span><?= __tr("Failed:", "Başarısız:") ?> <strong><?= (int) $ddos["failed_zones"] ?></strong></span><?php endif; ?>
					<?php if (!empty($ddos["local_protection"])): ?><span><?= __tr("Local firewall rule active", "Yerel firewall kuralı aktif") ?></span><?php endif; ?>
				</div>
				<div class="nx-ap-btn-row">
					<?php foreach (["run" => __tr("Measure Now", "Şimdi Ölç"), "force-on" => __tr("Enable Attack Mode", "Saldırı Modunu Aç"), "force-off" => __tr("Turn Protection Off", "Korumayı Kapat"), "auto" => __tr("Return to Automatic", "Otomatiğe Dön")] as $dm => $dl):
						$current = ($ddos_forced === "on" && $dm === "force-on")
							|| ($ddos_forced === "off" && $dm === "force-off")
							|| ($ddos_forced === null && $dm === "auto");
						$retry = in_array($ddos["outcome"] ?? "", ["apply_failed", "no_mitigation", "partial", "restore_failed"], true);
					?>
						<form method="post" action="/list/autopilot/?tab=security">
							<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
							<input type="hidden" name="ap_action" value="ddos_control">
							<input type="hidden" name="ddos_mode" value="<?= $dm ?>">
							<button type="submit" class="button <?= $dm === "force-on" ? "button-danger" : "button-secondary" ?> nx-ap-btn-xs" <?= $current && !$retry ? "disabled" : "" ?>><?= htmlspecialchars($current && !$retry ? __tr("Selected", "Seçili") . " · " . $dl : $dl) ?></button>
						</form>
					<?php endforeach; ?>
				</div>
			</section>

			<!-- AIDE & CVE Posture -->
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<div>
						<h2><i class="fas fa-fingerprint"></i> <?= __tr("AIDE Integrity & CVE Posture", "AIDE Bütünlük & CVE Durumu") ?></h2>
						<p><?= __tr("Watches bin/, func/, lib/, web/, /etc/nginx, /etc/cron.d, systemd + OS & PHP CVEs.", "bin/, func/, lib/, web/, /etc/nginx, /etc/cron.d, systemd bütünlüğü + OS ve PHP CVE taraması.") ?></p>
					</div>
				</div>
				<?php
				$aide_st = strtolower((string) ($aide["status"] ?? "unconfigured"));
				$aide_labels = [
					"unconfigured" => __tr("NOT INSTALLED", "KURULU DEĞİL"),
					"initializing" => !empty($aide["db_ready"])
						? __tr("CHECK IN PROGRESS", "KONTROL SÜRÜYOR")
						: __tr("BUILDING BASELINE", "REFERANS OLUŞTURULUYOR"),
					"baseline_ready" => __tr("BASELINE READY", "TEMEL HAZIR"),
					"pending_init" => __tr("PENDING INIT", "İLK KURULUM BEKLİYOR"),
					"clean" => __tr("CLEAN", "TEMİZ"),
					"ok" => __tr("CLEAN", "TEMİZ"),
					"changed" => __tr("DRIFT DETECTED", "DEĞİŞİKLİK TESPİT EDİLDİ"),
					"changes" => __tr("DRIFT DETECTED", "DEĞİŞİKLİK TESPİT EDİLDİ"),
					"error" => __tr("CHECK FAILED", "KONTROL BAŞARISIZ"),
					"timeout" => __tr("CHECK TIMED OUT", "KONTROL ZAMAN AŞIMINA UĞRADI"),
				];
				$aide_label = $aide_labels[$aide_st] ?? strtoupper($aide_st);
				?>
				<div class="nx-ap-meta-row">
					<span>AIDE: <strong><?= htmlspecialchars($aide_label) ?></strong></span>
					<span><?= __tr("Drift:", "Sapma:") ?> <strong>+<?= (int) ($aide["added"] ?? 0) ?> / ~<?= (int) ($aide["changed"] ?? 0) ?> / -<?= (int) ($aide["removed"] ?? 0) ?></strong></span>
					<?php $aide_cat = is_array($aide["by_category"] ?? null) ? $aide["by_category"] : []; ?>
					<?php if (!empty($aide_cat)): ?><span><?= __tr("Critical / scripts in uploads / site code:", "Kritik / yüklemede betik / site kodu:") ?> <strong><?= (int) ($aide_cat["critical"] ?? 0) ?> / <?= (int) ($aide_cat["suspicious"] ?? 0) ?> / <?= (int) ($aide_cat["site"] ?? 0) ?></strong></span><?php endif; ?>
					<?php if (!empty($aide["checked_at"])): ?><span><?= __tr("Last AIDE check:", "Son AIDE kontrolü:") ?> <strong><?= htmlspecialchars($aide["checked_at"]) ?></strong></span><?php endif; ?>
					<span><?= __tr("OS Security Updates:", "OS Güvenlik Yaması:") ?> <strong><?= empty($cves["checked_at"]) ? "–" : (int) ($cves["security_updates_count"] ?? 0) ?></strong></span>
					<span><?= __tr("Vulnerable PHP:", "Açıklı PHP:") ?> <strong><?= empty($cves["php_audit_known"]) ? "–" : (int) ($cves["php_vulnerable_count"] ?? 0) ?></strong></span>
					<?php if (!empty($cves["checked_at"])): ?><span><?= __tr("Last CVE scan:", "Son CVE taraması:") ?> <strong><?= htmlspecialchars($cves["checked_at"]) ?></strong></span><?php endif; ?>
				</div>
				<div class="nx-ap-btn-row">
					<form method="post" action="/list/autopilot/?tab=security">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="<?= !empty($aide["installed"]) ? "aide_check" : "aide_setup" ?>">
						<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= !empty($aide["installed"]) ? __tr("Run AIDE Check", "AIDE Kontrolü") : __tr("Install AIDE", "AIDE Kur") ?></button>
					</form>
					<?php if (!empty($aide["installed"])): ?>
						<form method="post" action="/list/autopilot/?tab=security">
							<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
							<input type="hidden" name="ap_action" value="aide_rebaseline">
							<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Accept & Re-Baseline", "Değişikliği Onayla") ?></button>
						</form>
					<?php endif; ?>
					<form method="post" action="/list/autopilot/?tab=security">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="cve_rescan">
						<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Rescan CVEs", "CVE Tara") ?></button>
					</form>
					<?php if ((int) ($cves["security_updates_count"] ?? 0) > 0): ?>
						<form method="post" action="/list/autopilot/?tab=security">
							<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
							<input type="hidden" name="ap_action" value="queue_security_patch">
							<button type="submit" class="button nx-ap-btn-xs"><?= __tr("Apply / Queue Patches", "Yamaları Uygula / Onaya Gönder") ?></button>
						</form>
					<?php endif; ?>
				</div>
			</section>
		</div>

		<!-- Domain WAF, Malware & Config Security Matrix -->
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<h2><?= __tr("Domain WAF, Malware & Config Shield", "Domain WAF, Zararlı Kod & Yapılandırma Kalkanı") ?></h2>
			</div>
			<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Domain security matrix", "Domain güvenlik matrisi")) ?>">
				<table class="nx-ap-table">
					<thead>
						<tr>
							<th><?= __tr("Domain", "Alan Adı") ?></th>
							<th><?= __tr("WAF Mode", "WAF Modu") ?></th>
							<th><?= __tr("Malware Status", "Malware Durumu") ?></th>
							<th><?= __tr("Actions", "Aksiyonlar") ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if (empty($sec_domains)): ?>
							<tr><td colspan="4" class="nx-ap-empty"><?= __tr("No web domains detected.", "Web alanı bulunamadı.") ?></td></tr>
						<?php else: foreach ($sec_domains as $dom_key => $dinfo):
							$du = (string) ($dinfo["user"] ?? "admin");
							$dn = (string) ($dinfo["domain"] ?? $dom_key);
							$dwaf = strtolower((string) ($dinfo["waf_mode"] ?? "off"));
							$dthreats = (int) ($dinfo["malware_threats"] ?? 0);
						?>
							<tr>
								<th><?= htmlspecialchars($dn) ?> <small class="nx-ap-muted">(<?= htmlspecialchars($du) ?>)</small></th>
								<td>
									<form method="post" action="/list/autopilot/?tab=security" class="nx-ap-inline-form">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="waf_mode">
										<input type="hidden" name="waf_user" value="<?= htmlspecialchars($du) ?>">
										<input type="hidden" name="waf_domain" value="<?= htmlspecialchars($dn) ?>">
										<select name="waf_mode" class="form-select nx-ap-select-xs" onchange="this.form.submit()">
											<?php foreach (["off", "detect", "block", "aggressive"] as $wm): ?>
												<option value="<?= $wm ?>" <?= $dwaf === $wm ? "selected" : "" ?>><?= strtoupper($wm) ?></option>
											<?php endforeach; ?>
										</select>
									</form>
								</td>
								<td>
									<span class="nx-ap-badge nx-ap-badge--<?= $dthreats > 0 ? "crit" : "ok" ?>">
										<?= $dthreats > 0 ? sprintf(__tr("%d Threat(s)", "%d Tehdit"), $dthreats) : __tr("Clean", "Temiz") ?>
									</span>
								</td>
								<td class="nx-ap-btn-row">
									<form method="post" action="/list/autopilot/?tab=security">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="scan_malware">
										<input type="hidden" name="scan_user" value="<?= htmlspecialchars($du) ?>">
										<input type="hidden" name="scan_domain" value="<?= htmlspecialchars($dn) ?>">
										<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Malware Scan", "Malware Tara") ?></button>
									</form>
									<form method="post" action="/list/autopilot/?tab=security">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="scan_config">
										<input type="hidden" name="scan_user" value="<?= htmlspecialchars($du) ?>">
										<input type="hidden" name="scan_domain" value="<?= htmlspecialchars($dn) ?>">
										<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Config Audit", "Config Tara") ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; endif; ?>
					</tbody>
				</table>
			</div>
		</section>

		<div class="nx-ap-two-col">
			<!-- Global Whitelist -->
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<h2><?= __tr("Global Admin & Auto-Ban Whitelist", "Global Beyaz Liste (Oto-Ban Korumalı)") ?></h2>
					<form method="post" action="/list/autopilot/?tab=security">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="whitelist_save">
						<input type="hidden" name="wl_mode" value="add_my_ip">
						<button type="submit" class="button button-secondary nx-ap-btn-xs">+ <?= __tr("Add My IP", "IP'mi Ekle") ?></button>
					</form>
				</div>
				<form method="post" action="/list/autopilot/?tab=security">
					<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
					<input type="hidden" name="ap_action" value="whitelist_save">
					<input type="hidden" name="wl_mode" value="set">
					<textarea name="wl_ips" rows="3" class="form-control" placeholder="1.2.3.4&#10;10.0.0.0/24"><?= htmlspecialchars(implode("\n", $global_whitelist)) ?></textarea>
					<div class="nx-ap-mt-sm">
						<button type="submit" class="button"><?= __tr("Save Whitelist", "Beyaz Listeyi Kaydet") ?></button>
					</div>
				</form>
			</section>

			<!-- Active Firewall Bans -->
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<h2><?= __tr("Active Firewall Bans", "Aktif Firewall Yasakları") ?> (<?= count($sec_bans) ?>)</h2>
				</div>
				<?php if (empty($sec_bans)): ?>
					<p class="nx-ap-empty"><?= __tr("No banned IPs.", "Yasaklı IP yok.") ?></p>
				<?php else: ?>
					<div class="nx-ap-stack">
						<?php foreach (array_slice($sec_bans, 0, 15) as $ip_k => $binfo):
							$bip = is_array($binfo) ? (string) ($binfo["IP"] ?? $ip_k) : (string) $ip_k;
							$bch = is_array($binfo) ? (string) ($binfo["CHAIN"] ?? "WEB") : "WEB";
						?>
							<div class="nx-ap-row-box">
								<div><strong><code><?= htmlspecialchars($bip) ?></code></strong> <span class="nx-ap-badge nx-ap-badge--muted"><?= htmlspecialchars($bch) ?></span></div>
								<form method="post" action="/list/autopilot/?tab=security">
									<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
									<input type="hidden" name="ap_action" value="unban_ip">
									<input type="hidden" name="ban_ip" value="<?= htmlspecialchars($bip) ?>">
									<input type="hidden" name="ban_chain" value="<?= htmlspecialchars($bch) ?>">
									<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Unban", "Kaldır") ?></button>
								</form>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</section>
		</div>

	<?php elseif ($active_tab === "healing"): ?>
		<!-- ==================== TAB 3: SELF-HEALING ==================== -->
		<?php
		$h_events = $healing_data["events"] ?? ($subs["healing"]["recent_events"] ?? []);
		$h_services = $healing_data["services"] ?? [];
		?>
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<div>
					<h2><?= __tr("Self-Healing Radar & Circuit Breakers", "Oto-Onarım Radarı & Devre Kesiciler") ?></h2>
					<p><?= __tr("Monitors systemd apps, Docker containers, PHP-FPM pools, Nginx 502s (6m window) & core daemons with restart-loop protection.", "Systemd uygulamaları, Docker konteynerleri, PHP-FPM havuzları, 6dk pencereli Nginx 502 ve temel servisleri devre kesici korumasıyla izler.") ?></p>
				</div>
				<div class="nx-ap-btn-row">
					<form method="post" action="/list/autopilot/?tab=healing">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="healing_scan">
						<input type="hidden" name="scan_mode" value="force">
						<button type="submit" class="button"><?= __tr("Scan & Heal Now", "Tara & Onar") ?></button>
					</form>
					<form method="post" action="/list/autopilot/?tab=healing">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="healing_scan">
						<input type="hidden" name="scan_mode" value="observe">
						<button type="submit" class="button button-secondary"><?= __tr("Observe Scan", "Gözlem Taraması") ?></button>
					</form>
					<form method="post" action="/list/autopilot/?tab=healing">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="healing_clear">
						<button type="submit" class="button button-secondary"><?= __tr("Clear History", "Geçmişi Temizle") ?></button>
					</form>
				</div>
			</div>

			<?php if (!empty($breakers)): ?>
				<div class="nx-ap-alert-strip">
					<strong><?= __tr("Circuit Breakers:", "Devre Kesiciler:") ?></strong>
					<?php foreach ($breakers as $brk): ?>
						<form method="post" action="/list/autopilot/?tab=healing" class="nx-ap-inline-form">
							<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
							<input type="hidden" name="ap_action" value="reset_breaker">
							<input type="hidden" name="breaker_key" value="<?= htmlspecialchars((string) $brk["key"]) ?>">
							<span class="nx-ap-badge nx-ap-badge--<?= !empty($brk["open"]) ? "crit" : "warn" ?>">
								<?= htmlspecialchars((string) $brk["key"]) ?> (<?= (int) $brk["count"] ?>/<?= (int) $brk["max_count"] ?>)
							</span>
							<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Reset", "Sıfırla") ?></button>
						</form>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if (!empty($h_services)): ?>
				<div class="nx-ap-chip-grid">
					<?php foreach ($h_services as $sv):
						$st = strtolower((string) ($sv["status"] ?? "unknown"));
					?>
						<div class="nx-ap-chip">
							<span class="nx-ap-dot nx-ap-dot--<?= $st === "active" || $st === "running" ? "ok" : "crit" ?>"></span>
							<span><?= htmlspecialchars((string) ($sv["name"] ?? "")) ?></span>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>

		<section class="nx-ap-card">
			<div class="nx-ap-sec-head"><h2><?= __tr("Self-Healing Events Timeline", "Oto-Onarım Olay Geçmişi") ?></h2></div>
			<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Healing events", "Onarım olayları")) ?>">
				<table class="nx-ap-table">
					<thead>
						<tr>
							<th><?= __tr("Timestamp", "Zaman") ?></th>
							<th><?= __tr("Service / Target", "Servis / Hedef") ?></th>
							<th><?= __tr("Root Cause", "Kök Neden") ?></th>
							<th><?= __tr("Action & Status", "Aksiyon & Durum") ?></th>
							<th><?= __tr("Logs", "Günlük") ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if (empty($h_events)): ?>
							<tr><td colspan="5" class="nx-ap-empty"><?= __tr("No self-healing incidents recorded.", "Kayıtlı oto-onarım olayı yok.") ?></td></tr>
						<?php else: foreach (array_slice($h_events, 0, 30) as $ev): ?>
							<tr>
								<td><code><?= htmlspecialchars((string) ($ev["timestamp"] ?? "")) ?></code></td>
								<th><?= htmlspecialchars((string) ($ev["service"] ?? "")) ?> <small class="nx-ap-muted"><?= htmlspecialchars((string) ($ev["domain"] ?? "")) ?></small></th>
								<td>
									<span class="nx-ap-badge nx-ap-badge--<?= $sev_tone((string) ($ev["level"] ?? "info")) ?>"><?= htmlspecialchars((string) ($ev["type"] ?? "")) ?></span>
									<div><?= htmlspecialchars((string) ($ev["diagnosis"] ?? "")) ?></div>
								</td>
								<td>
									<div><?= htmlspecialchars((string) ($ev["action_taken"] ?? "")) ?></div>
									<small class="nx-ap-muted"><?= htmlspecialchars((string) ($ev["status"] ?? "")) ?></small>
								</td>
								<td>
									<?php if (!empty($ev["log_snippet"])): ?>
										<button type="button" class="button button-secondary nx-ap-btn-xs nx-ap-log-btn"
											data-title="<?= htmlspecialchars((string) ($ev["service"] ?? "Logs")) ?>"
											data-log="<?= htmlspecialchars((string) $ev["log_snippet"]) ?>">
											<?= __tr("Inspect", "İncele") ?>
										</button>
									<?php else: ?>
										<span class="nx-ap-muted">—</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; endif; ?>
					</tbody>
				</table>
			</div>
		</section>

	<?php elseif ($active_tab === "resources"): ?>
		<!-- ==================== TAB 4: RESOURCES & DB OPTIMIZER ==================== -->
		<?php
		$gov_domains = $gov_data["DOMAINS"] ?? ($gov_data["domains"] ?? []);
		$sql_queries = $slow_queries_data["queries"] ?? [];
		$total_mb = max(1, (int) ($host["memory"]["total_mb"] ?? 1));
		$alloc_mb = (int) ($host["allocated_mb"] ?? 0);
		$budget_mb = (int) ($host["ram_budget_mb"] ?? 0);
		$alloc_pct = min(100, (int) round(($alloc_mb / $total_mb) * 100));
		?>
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<div>
					<h2><?= __tr("Smart Resource Governance & Host RAM Budget", "Akıllı Kaynak Yönetimi & Sunucu RAM Bütçesi") ?></h2>
					<p><?= sprintf(__tr("Allocated %d MB / Budget Cap %d MB (%d%% of %d MB host RAM). Attack-locked domains are blocked from scaling up.", "Tahsis: %d MB / Bütçe Sınırı: %d MB (%d MB RAM'in %%%d'i). Saldırı kilitli domainlere RAM artışı engellenir."), $alloc_mb, $budget_mb, (int) ($host["ram_budget_pct"] ?? 85), $total_mb) ?></p>
				</div>
				<div class="nx-ap-btn-row">
					<form method="post" action="/list/autopilot/?tab=resources">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="tune_resources">
						<button type="submit" class="button"><?= __tr("Optimize Now", "Şimdi Optimize Et") ?></button>
					</form>
					<form method="post" action="/list/autopilot/?tab=resources">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="tune_resources">
						<input type="hidden" name="dry_run" value="1">
						<button type="submit" class="button button-secondary"><?= __tr("Dry-Run", "Simülasyon") ?></button>
					</form>
				</div>
			</div>
			<div class="nx-ap-meter" role="progressbar" aria-valuenow="<?= $alloc_pct ?>" aria-valuemin="0" aria-valuemax="100">
				<div class="nx-ap-meter-fill" style="width: <?= $alloc_pct ?>%"></div>
			</div>
		</section>

		<section class="nx-ap-card">
			<div class="nx-ap-sec-head"><h2><?= __tr("Web Domains Resource Matrix", "Web Domain Kaynak Matrisi") ?></h2></div>
			<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Domain resources", "Domain kaynakları")) ?>">
				<table class="nx-ap-table">
					<thead>
						<tr>
							<th><?= __tr("Domain", "Alan Adı") ?></th>
							<th><?= __tr("State & Score", "Durum & Skor") ?></th>
							<th><?= __tr("RAM High / Max", "RAM Normal / Tavan") ?></th>
							<th><?= __tr("CPU Quota", "CPU Kotası") ?></th>
							<th><?= __tr("10m Traffic / RT", "10dk Trafik / Gecikme") ?></th>
							<th><?= __tr("Priority Tier", "Öncelik Seviyesi") ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if (empty($gov_domains)): ?>
							<tr><td colspan="6" class="nx-ap-empty"><?= __tr("Run optimization to populate domain telemetry.", "Domain verileri için optimizasyonu çalıştırın.") ?></td></tr>
						<?php else: foreach ($gov_domains as $gd_name => $gd):
							$du = (string) ($gd["USER"] ?? "admin");
							$dn = (string) ($gd["DOMAIN"] ?? $gd_name);
							$st = strtolower((string) ($gd["STATUS"] ?? "active"));
							$prio = (int) ($gd["PRIORITY"] ?? 0);
							$locked = !empty($gd["ATTACK_LOCKED"]);
						?>
							<tr>
								<th>
									<?= htmlspecialchars($dn) ?>
									<?php if ($locked): ?><span class="nx-ap-badge nx-ap-badge--crit">ATTACK LOCK</span><?php endif; ?>
								</th>
								<td>
									<span class="nx-ap-badge nx-ap-badge--<?= $st === "boosted" ? "warn" : ($st === "idle" ? "muted" : "ok") ?>"><?= htmlspecialchars(strtoupper($st)) ?></span>
									<small><?= (int) ($gd["DEMAND_SCORE"] ?? 0) ?>/100</small>
								</td>
								<td><code><?= htmlspecialchars((string) ($gd["MEMORY_HIGH"] ?? "-")) ?> / <?= htmlspecialchars((string) ($gd["MEMORY_MAX"] ?? "-")) ?></code></td>
								<td><code><?= htmlspecialchars((string) ($gd["CPU_QUOTA"] ?? "-")) ?></code></td>
								<td><?= (int) ($gd["REQ_COUNT_10M"] ?? 0) ?> req · <?= (int) ($gd["AVG_RT_MS"] ?? 0) ?> ms</td>
								<td>
									<form method="post" action="/list/autopilot/?tab=resources" class="nx-ap-inline-form">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="change_priority">
										<input type="hidden" name="target_user" value="<?= htmlspecialchars($du) ?>">
										<input type="hidden" name="target_domain" value="<?= htmlspecialchars($dn) ?>">
										<select name="priority" class="form-select nx-ap-select-xs" onchange="this.form.submit()">
											<option value="0" <?= $prio === 0 ? "selected" : "" ?>>0 - <?= __tr("Auto", "Otomatik") ?></option>
											<option value="1" <?= $prio === 1 ? "selected" : "" ?>>1 - <?= __tr("Eco / Low", "Ekonomik") ?></option>
											<option value="2" <?= $prio === 2 ? "selected" : "" ?>>2 - <?= __tr("Standard", "Standart") ?></option>
											<option value="3" <?= $prio === 3 ? "selected" : "" ?>>3 - <?= __tr("High", "Yüksek") ?></option>
											<option value="4" <?= $prio === 4 ? "selected" : "" ?>>4 - <?= __tr("VIP", "VIP") ?></option>
											<option value="5" <?= $prio === 5 ? "selected" : "" ?>>5 - <?= __tr("Max Priority", "Maksimum") ?></option>
										</select>
									</form>
								</td>
							</tr>
						<?php endforeach; endif; ?>
					</tbody>
				</table>
			</div>
		</section>

		<!-- EXPLAIN-Backed DB Slow Query & Index Optimizer -->
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<div>
					<h2><i class="fas fa-database"></i> <?= __tr("EXPLAIN-Verified DB Index Optimizer", "EXPLAIN Doğrulamalı DB İndeks Danışmanı") ?></h2>
					<p><?= __tr("Verifies columns against information_schema, skips existing indexes, runs EXPLAIN & applies online non-blocking DDL.", "Sütunları information_schema ile doğrular, mevcut indeksleri atlar, EXPLAIN çalıştırır ve kilitsiz online DDL uygular.") ?></p>
				</div>
				<div class="nx-ap-btn-row">
					<form method="post" action="/list/autopilot/?tab=resources">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="toggle_slow_log">
						<input type="hidden" name="slow_op" value="on">
						<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Enable Slow Log", "Slow Log Aç") ?></button>
					</form>
					<form method="post" action="/list/autopilot/?tab=resources">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="toggle_slow_log">
						<input type="hidden" name="slow_op" value="reset">
						<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Reset Log", "Logu Sıfırla") ?></button>
					</form>
				</div>
			</div>
			<?php if (empty($sql_queries)): ?>
				<p class="nx-ap-empty"><?= __tr("No slow queries detected in the current slow log.", "Mevcut yavaş sorgu günlüğünde darboğaz tespit edilmedi.") ?></p>
			<?php else: ?>
				<div class="nx-ap-stack">
					<?php foreach ($sql_queries as $sq):
						$sug = (string) ($sq["suggested_sql"] ?? "");
						$dbn = (string) ($sq["database"] ?? "");
					?>
						<div class="nx-ap-row-box">
							<div class="nx-ap-row-main">
								<strong><code><?= htmlspecialchars($dbn) ?></code> · <?= htmlspecialchars((string) ($sq["table"] ?? "")) ?></strong>
								<span class="nx-ap-badge nx-ap-badge--warn"><?= number_format((float) ($sq["avg_time"] ?? 0), 3) ?>s avg · <?= (int) ($sq["count"] ?? 0) ?>x</span>
								<p><?= htmlspecialchars((string) ($sq["ai_explanation"] ?? "")) ?></p>
								<?php if ($sug !== ""): ?><code><?= htmlspecialchars($sug) ?></code><?php endif; ?>
							</div>
							<?php if ($sug !== "" && $dbn !== "" && empty($sq["already_indexed"])): ?>
								<form method="post" action="/list/autopilot/?tab=resources">
									<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
									<input type="hidden" name="ap_action" value="apply_sql_index">
									<input type="hidden" name="db_user" value="<?= htmlspecialchars((string) ($sq["user"] ?? "admin")) ?>">
									<input type="hidden" name="db_name" value="<?= htmlspecialchars($dbn) ?>">
									<input type="hidden" name="index_sql" value="<?= htmlspecialchars($sug) ?>">
									<input type="hidden" name="via_policy" value="1">
									<button type="submit" class="button nx-ap-btn-xs"><?= __tr("Apply / Queue Index", "İndeksi Uygula / Onaya Gönder") ?></button>
								</form>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>

		<!-- Docker Apps & System Services (Fixed real commands!) -->
		<div class="nx-ap-two-col">
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head"><h2><?= __tr("Docker Apps", "Docker Uygulamaları") ?></h2></div>
				<?php if (empty($docker_apps)): ?>
					<p class="nx-ap-empty"><?= __tr("No Docker apps deployed.", "Kurulu Docker uygulaması yok.") ?></p>
				<?php else: ?>
					<div class="nx-ap-stack">
						<?php foreach ($docker_apps as $dapp_name => $dapp):
							$ast = strtolower((string) ($dapp["STATUS"] ?? $dapp["status"] ?? "running"));
						?>
							<div class="nx-ap-row-box">
								<div>
									<strong><?= htmlspecialchars((string) $dapp_name) ?></strong>
									<span class="nx-ap-badge nx-ap-badge--<?= $ast === "running" || $ast === "active" ? "ok" : "warn" ?>"><?= htmlspecialchars(strtoupper($ast)) ?></span>
								</div>
								<div class="nx-ap-btn-row">
									<form method="post" action="/list/autopilot/?tab=resources">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="docker_action">
										<input type="hidden" name="app_name" value="<?= htmlspecialchars((string) $dapp_name) ?>">
										<input type="hidden" name="docker_op" value="restart">
										<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Restart", "Yeniden Başlat") ?></button>
									</form>
									<form method="post" action="/list/autopilot/?tab=resources">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="docker_action">
										<input type="hidden" name="app_name" value="<?= htmlspecialchars((string) $dapp_name) ?>">
										<input type="hidden" name="docker_op" value="<?= $ast === "suspended" ? "unsuspend" : "suspend" ?>">
										<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= $ast === "suspended" ? __tr("Resume", "Başlat") : __tr("Suspend", "Askıya Al") ?></button>
									</form>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</section>

			<section class="nx-ap-card">
				<div class="nx-ap-sec-head"><h2><?= __tr("Core Services", "Temel Servisler") ?></h2></div>
				<div class="nx-ap-stack">
					<?php foreach (array_slice($services_data, 0, 12, true) as $sname => $sinfo):
						$sst = strtolower((string) ($sinfo["STATE"] ?? "unknown"));
					?>
						<div class="nx-ap-row-box">
							<div>
								<strong><?= htmlspecialchars((string) $sname) ?></strong>
								<span class="nx-ap-badge nx-ap-badge--<?= $sst === "running" ? "ok" : "crit" ?>"><?= htmlspecialchars(strtoupper($sst)) ?></span>
							</div>
							<form method="post" action="/list/autopilot/?tab=resources">
								<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
								<input type="hidden" name="ap_action" value="service_action">
								<input type="hidden" name="service_name" value="<?= htmlspecialchars((string) $sname) ?>">
								<input type="hidden" name="service_op" value="restart">
								<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Restart", "Yeniden Başlat") ?></button>
							</form>
						</div>
					<?php endforeach; ?>
				</div>
			</section>
		</div>

	<?php elseif ($active_tab === "anomalies"): ?>
		<!-- ==================== TAB 5: SEASONAL ANOMALIES ==================== -->
		<?php $anom_list = $anomalies_data["anomalies"] ?? ($subs["anomalies"]["active"] ?? []); ?>
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head">
				<div>
					<h2><?= __tr("Seasonal Median/MAD Domain Anomaly Monitor", "Mevsimsel Medyan/MAD Domain Anomali İzleme") ?></h2>
					<p><?= __tr("Compares completed-hour metrics against same-hour (±2h) 7-day rolling median & MAD.", "Tamamlanmış saat metriklerini 7 günlük aynı saat (±2s) medyan ve MAD tabanıyla kıyaslar.") ?></p>
				</div>
				<div class="nx-ap-btn-row">
					<?php foreach (["24h", "7d", "30d"] as $pr): ?>
						<a href="/list/autopilot/?tab=anomalies&period=<?= $pr ?>" class="button <?= $anom_period === $pr ? "" : "button-secondary" ?> nx-ap-btn-xs"><?= strtoupper($pr) ?></a>
					<?php endforeach; ?>
					<form method="post" action="/list/autopilot/?tab=anomalies">
						<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
						<input type="hidden" name="ap_action" value="collect_anomalies">
						<button type="submit" class="button nx-ap-btn-xs"><?= __tr("Scan Now", "Şimdi Tara") ?></button>
					</form>
				</div>
			</div>
			<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("Domain anomalies", "Domain anomalileri")) ?>">
				<table class="nx-ap-table">
					<thead>
						<tr>
							<th><?= __tr("Domain", "Alan Adı") ?></th>
							<th><?= __tr("Metric", "Metrik") ?></th>
							<th><?= __tr("Expected -> Actual", "Beklenen -> Gerçek") ?></th>
							<th><?= __tr("Robust Z", "Z-Skor") ?></th>
							<th><?= __tr("Status", "Durum") ?></th>
							<th><?= __tr("Action", "Aksiyon") ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if (empty($anom_list)): ?>
							<tr><td colspan="6" class="nx-ap-empty"><?= __tr("No anomalies in this period.", "Bu dönemde anomali tespit edilmedi.") ?></td></tr>
						<?php else: foreach (array_slice($anom_list, 0, 40) as $an):
							$is_res = !empty($an["resolved"]) || !empty($an["acknowledged"]);
						?>
							<tr>
								<th><?= htmlspecialchars((string) ($an["domain"] ?? "")) ?></th>
								<td><?= htmlspecialchars((string) ($is_tr ? ($an["label_tr"] ?? $an["metric"] ?? "") : ($an["label_en"] ?? $an["metric"] ?? ""))) ?></td>
								<td><?= htmlspecialchars((string) ($an["expected"] ?? $an["baseline_mean"] ?? 0)) ?> &rarr; <strong><?= htmlspecialchars((string) ($an["actual"] ?? $an["current_value"] ?? 0)) ?></strong></td>
								<td><span class="nx-ap-badge nx-ap-badge--<?= $sev_tone((string) ($an["severity"] ?? "warning")) ?>">Z=<?= htmlspecialchars((string) ($an["z_score"] ?? 0)) ?></span></td>
								<td><span class="nx-ap-badge nx-ap-badge--<?= $is_res ? "ok" : "warn" ?>"><?= $is_res ? __tr("Resolved", "Çözüldü") : __tr("Active", "Aktif") ?></span></td>
								<td>
									<?php if (!$is_res && !empty($an["id"])): ?>
										<form method="post" action="/list/autopilot/?tab=anomalies">
											<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
											<input type="hidden" name="ap_action" value="ack_anomaly">
											<input type="hidden" name="anom_domain" value="<?= htmlspecialchars((string) ($an["domain"] ?? "")) ?>">
											<input type="hidden" name="anom_id" value="<?= htmlspecialchars((string) $an["id"]) ?>">
											<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Acknowledge", "Kapat") ?></button>
										</form>
									<?php else: ?>
										<span class="nx-ap-muted">—</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; endif; ?>
					</tbody>
				</table>
			</div>
		</section>

	<?php elseif ($active_tab === "operations"): ?>
		<!-- ==================== TAB 6: HEALTH, MAINTENANCE & UNIFIED ALERTS ==================== -->
		<?php
		$certs_list = $certs_data["certificates"] ?? [];
		$m_rep = $maintenance_data["report"] ?? null;
		$h_cfg = $healing_data["settings"] ?? ($healing_data["config"] ?? []);
		?>
		<div class="nx-ap-two-col">
			<!-- Heartbeat Watchdog -->
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head"><h2><?= __tr("External Heartbeat Watchdog", "Harici Heartbeat İzleyici") ?></h2></div>
				<?php if ($heartbeat_status !== ""): ?>
					<pre class="nx-ap-pre"><?= htmlspecialchars($heartbeat_status) ?></pre>
				<?php endif; ?>
				<form method="post" action="/list/autopilot/?tab=operations" class="nx-ap-form-grid">
					<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
					<input type="hidden" name="ap_action" value="save_heartbeat">
					<label><span><?= __tr("HTTPS Ping URL", "HTTPS Ping Adresi") ?></span><input type="url" name="hb_url" class="form-control" placeholder="https://hc-ping.com/..." required></label>
					<label><span><?= __tr("Interval (1–1440 min)", "Aralık (1–1440 dk)") ?></span><input type="number" name="hb_minutes" class="form-control" min="1" max="1440" value="5"></label>
					<div class="nx-ap-btn-row">
						<button type="submit" class="button"><?= __tr("Save Heartbeat", "Kaydet") ?></button>
					</div>
				</form>
				<form method="post" action="/list/autopilot/?tab=operations" class="nx-ap-mt-sm">
					<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
					<input type="hidden" name="ap_action" value="delete_heartbeat">
					<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Remove Watchdog", "İzleyiciyi Kaldır") ?></button>
				</form>
			</section>

			<!-- Safe System Maintenance Runner -->
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head"><h2><?= __tr("System Maintenance Runner", "Sistem Bakım Koşucusu") ?></h2></div>
				<form method="post" action="/list/autopilot/?tab=operations" class="nx-ap-stack">
					<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
					<input type="hidden" name="ap_action" value="run_maintenance">
					<label class="nx-ap-check"><input type="checkbox" name="skip_cache_purge" value="1" checked> <span><?= __tr("Preserve Nginx cache (avoid cold-cache origin spike)", "Nginx önbelleğini koru (ani yük sıçramasını önle)") ?></span></label>
					<label class="nx-ap-check"><input type="checkbox" name="security_updates" value="1"> <span><?= __tr("Also install Debian/Ubuntu security-only apt updates", "Sadece güvenlik amaçlı OS apt yamalarını da kur") ?></span></label>
					<div><button type="submit" class="button"><?= __tr("Run Maintenance Pass", "Bakımı Çalıştır") ?></button></div>
				</form>
				<?php if (is_array($m_rep) && !empty($m_rep["steps"])): ?>
					<div class="nx-ap-mt-sm">
						<small class="nx-ap-muted"><?= __tr("Last run:", "Son çalışma:") ?> <?= htmlspecialchars((string) ($m_rep["finished_at"] ?? "")) ?> (<?= (int) ($m_rep["duration_sec"] ?? 0) ?>s)</small>
						<ul class="nx-ap-step-list">
							<?php foreach ($m_rep["steps"] as $st): ?>
								<li>
									<span class="nx-ap-badge nx-ap-badge--<?= ($st["status"] ?? "") === "ok" ? "ok" : (($st["status"] ?? "") === "failed" ? "crit" : "muted") ?>"><?= htmlspecialchars((string) ($st["status"] ?? "")) ?></span>
									<strong><?= htmlspecialchars((string) ($st["name"] ?? "")) ?></strong>: <?= htmlspecialchars((string) ($st["detail"] ?? "")) ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endif; ?>
			</section>
		</div>

		<!-- Unified Notification Channels (Email + Telegram/Discord/Slack/Webhook) -->
		<div class="nx-ap-two-col">
			<section class="nx-ap-card">
				<div class="nx-ap-sec-head">
					<div>
						<h2><?= __tr("Email Alert Settings", "E-posta Bildirim Ayarları") ?></h2>
						<p><?= __tr("Daily digest at 09:00 Istanbul time. Critical events and repair results arrive as they happen.", "Günlük özet Türkiye saatiyle 09.00’da gelir. Kritik olaylar ve onarım sonuçları anında bildirilir.") ?></p>
					</div>
				</div>
				<form method="post" action="/list/autopilot/?tab=operations" class="nx-ap-form-grid">
					<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
					<input type="hidden" name="ap_action" value="save_email_notify">
					<label><span><?= __tr("Recipient Email(s) (comma-separated)", "Alıcı E-posta Adresleri (virgülle ayırın)") ?></span><input type="text" name="notify_email" class="form-control" placeholder="admin1@example.com, admin2@example.com" value="<?= htmlspecialchars((string) ($h_cfg["SYS_NOTIFY_EMAIL"] ?? "")) ?>"></label>
					<label>
						<span><?= __tr("Alert Level", "Seviye") ?></span>
						<select name="notify_level" class="form-select">
							<?php $cl = strtolower((string) ($h_cfg["SYS_NOTIFY_LEVEL"] ?? "warning")); ?>
							<option value="all" <?= in_array($cl, ["all", "info"], true) ? "selected" : "" ?>><?= __tr("All eligible alerts", "Tüm uygun uyarılar") ?></option>
							<option value="warning" <?= $cl === "warning" ? "selected" : "" ?>>WARNING+</option>
							<option value="critical" <?= $cl === "critical" ? "selected" : "" ?>>CRITICAL ONLY</option>
						</select>
					</label>
					<label class="nx-ap-check"><input type="checkbox" name="notify_enabled" value="1" <?= ($h_cfg["SYS_NOTIFY_ENABLED"] ?? "yes") === "yes" ? "checked" : "" ?>> <span><?= __tr("Enable Email Alerts", "E-posta Uyarılarını Etkinleştir") ?></span></label>
					<div><button type="submit" class="button"><?= __tr("Save Email Policy", "Kaydet") ?></button></div>
				</form>
				<form method="post" action="/list/autopilot/?tab=operations" class="nx-ap-mt-sm">
					<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
					<input type="hidden" name="ap_action" value="test_email_notify">
					<button type="submit" class="button button-secondary"><?= __tr("Send test to saved recipients", "Kayıtlı alıcılara test gönder") ?></button>
				</form>
			</section>

			<section class="nx-ap-card">
				<div class="nx-ap-sec-head"><h2><?= __tr("Chat & Webhook Channels", "Telegram / Discord / Slack / Webhook") ?></h2></div>
				<form method="post" action="/list/autopilot/?tab=operations" class="nx-ap-form-grid">
					<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
					<input type="hidden" name="ap_action" value="add_notify_channel">
					<label><span><?= __tr("Name", "Ad") ?></span><input type="text" name="ch_name" class="form-control" placeholder="ops-telegram" required></label>
					<label>
						<span><?= __tr("Type", "Tür") ?></span>
						<select name="ch_type" class="form-select">
							<option value="telegram">Telegram</option>
							<option value="discord">Discord</option>
							<option value="slack">Slack</option>
							<option value="webhook">Webhook</option>
						</select>
					</label>
					<label><span><?= __tr("Target (Webhook URL or bot_token:chat_id)", "Hedef (Webhook URL veya bot_token:chat_id)") ?></span><input type="text" name="ch_target" class="form-control" required></label>
					<input type="hidden" name="ch_events" value="all">
					<div><button type="submit" class="button"><?= __tr("Add Channel", "Kanal Ekle") ?></button></div>
				</form>
				<?php if (!empty($notify_channels)): ?>
					<div class="nx-ap-stack nx-ap-mt-sm">
						<?php foreach ($notify_channels as $ch_k => $ch):
							$cn = (string) ($ch["name"] ?? $ch_k);
						?>
							<div class="nx-ap-row-box">
								<div><strong><?= htmlspecialchars($cn) ?></strong> <span class="nx-ap-badge nx-ap-badge--muted"><?= htmlspecialchars(strtoupper((string) ($ch["type"] ?? ""))) ?></span></div>
								<div class="nx-ap-btn-row">
									<form method="post" action="/list/autopilot/?tab=operations">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="test_notify_channel">
										<input type="hidden" name="ch_name" value="<?= htmlspecialchars($cn) ?>">
										<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Test", "Test") ?></button>
									</form>
									<form method="post" action="/list/autopilot/?tab=operations">
										<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
										<input type="hidden" name="ap_action" value="delete_notify_channel">
										<input type="hidden" name="ch_name" value="<?= htmlspecialchars($cn) ?>">
										<button type="submit" class="button button-secondary nx-ap-btn-xs"><?= __tr("Delete", "Sil") ?></button>
									</form>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</section>
		</div>

		<!-- SSL Certificates Summary -->
		<section class="nx-ap-card">
			<div class="nx-ap-sec-head"><h2><?= __tr("SSL Certificates Posture", "SSL Sertifika Durumu") ?> (<?= count($certs_list) ?>)</h2></div>
			<div class="nx-ap-table-wrap" tabindex="0" role="region" aria-label="<?= htmlspecialchars(__tr("SSL certificates", "SSL sertifikaları")) ?>">
				<table class="nx-ap-table">
					<thead>
						<tr>
							<th><?= __tr("Domain", "Alan Adı") ?></th>
							<th><?= __tr("Expires", "Bitiş") ?></th>
							<th><?= __tr("Days Left", "Kalan Gün") ?></th>
							<th><?= __tr("Status", "Durum") ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if (empty($certs_list)): ?>
							<tr><td colspan="4" class="nx-ap-empty"><?= __tr("No SSL certificates indexed yet.", "Henüz SSL sertifikası taranmadı.") ?></td></tr>
						<?php else: foreach (array_slice($certs_list, 0, 30) as $ct):
							$dl = (int) ($ct["days_left"] ?? 0);
						?>
							<tr>
								<th><?= htmlspecialchars((string) ($ct["domain"] ?? $ct["name"] ?? "")) ?></th>
								<td><code><?= htmlspecialchars((string) ($ct["not_after"] ?? $ct["expires_at"] ?? "")) ?></code></td>
								<td><?= $dl ?></td>
								<td><span class="nx-ap-badge nx-ap-badge--<?= $dl <= 0 ? "crit" : ($dl <= 14 ? "warn" : "ok") ?>"><?= $dl <= 0 ? __tr("Expired", "Süresi Doldu") : ($dl <= 14 ? __tr("Expiring", "Yaklaşıyor") : __tr("Valid", "Geçerli")) ?></span></td>
							</tr>
						<?php endforeach; endif; ?>
					</tbody>
				</table>
			</div>
		</section>
	<?php endif; ?>
</div>

<!-- Native Modal Dialog: Safety Rails Configuration (Modern Web Guidance) -->
<dialog id="nx-ap-safety-dialog" class="nx-ap-dialog" closedby="any" aria-labelledby="nx-ap-safety-title">
	<div class="nx-ap-dialog-head">
		<h1 id="nx-ap-safety-title"><?= __tr("Autopilot Safety Rails", "Otopilot Güvenlik Sınırları") ?></h1>
		<form method="dialog"><button type="submit" class="button button-secondary nx-ap-btn-xs" aria-label="<?= htmlspecialchars(__tr("Close", "Kapat")) ?>">&times;</button></form>
	</div>
	<form method="post" action="/list/autopilot/?tab=<?= htmlspecialchars($active_tab) ?>" class="nx-ap-form-grid">
		<input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>">
		<input type="hidden" name="ap_action" value="save_safety">
		<label><span><?= __tr("Host RAM Budget Ceiling (%)", "Sunucu RAM Bütçe Tavanı (%)") ?></span><input type="number" name="host_ram_budget_pct" class="form-control" min="50" max="95" value="<?= (int) ($safety["host_ram_budget_pct"] ?? 85) ?>" autofocus></label>
		<label><span><?= __tr("Circuit Breaker Max Restarts", "Devre Kesici Maks. Yeniden Başlatma") ?></span><input type="number" name="circuit_breaker_max_restarts" class="form-control" min="1" max="10" value="<?= (int) ($safety["circuit_breaker_max_restarts"] ?? 3) ?>"></label>
		<label><span><?= __tr("Circuit Breaker Window (sec)", "Devre Kesici Penceresi (sn)") ?></span><input type="number" name="circuit_breaker_window_sec" class="form-control" min="300" max="86400" value="<?= (int) ($safety["circuit_breaker_window_sec"] ?? 1800) ?>"></label>
		<label><span><?= __tr("WAF Auto-Ban Threshold (403/429 in 5m)", "WAF Oto-Ban Eşiği (5dk'da 403/429)") ?></span><input type="number" name="waf_autoban_threshold" class="form-control" min="3" max="500" value="<?= (int) ($safety["waf_autoban_threshold"] ?? 15) ?>"></label>
		<label><span><?= __tr("Anomaly Robust Z-Score Threshold", "Anomali MAD Z-Skor Eşiği") ?></span><input type="number" step="0.1" name="anomaly_mad_threshold" class="form-control" min="2.0" max="10.0" value="<?= htmlspecialchars((string) ($safety["anomaly_mad_threshold"] ?? 3.5)) ?>"></label>
		<label>
			<span><?= __tr("Minimum Alert Severity", "Minimum Bildirim Önem Düzeyi") ?></span>
			<select name="notify_min_severity" class="form-select">
				<?php $ns = (string) ($safety["notify_min_severity"] ?? "warning"); ?>
				<?php foreach (["info", "warning", "high", "critical"] as $sv): ?>
					<option value="<?= $sv ?>" <?= $ns === $sv ? "selected" : "" ?>><?= strtoupper($sv) ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<div class="nx-ap-btn-row">
			<button type="submit" class="button"><?= __tr("Save Safety Rails", "Kaydet") ?></button>
		</div>
	</form>
</dialog>

<!-- Native Modal Dialog: XSS-Safe Log Telemetry Inspector -->
<dialog id="nx-ap-log-dialog" class="nx-ap-dialog" closedby="any" aria-labelledby="nx-ap-log-title">
	<div class="nx-ap-dialog-head">
		<h1 id="nx-ap-log-title"><?= __tr("Telemetry Log", "Telemetri Günlüğü") ?></h1>
		<form method="dialog"><button type="submit" class="button button-secondary nx-ap-btn-xs" aria-label="<?= htmlspecialchars(__tr("Close", "Kapat")) ?>">&times;</button></form>
	</div>
	<pre id="nx-ap-log-body" class="nx-ap-pre"></pre>
</dialog>

<script>
(() => {
	const safetyBtn = document.getElementById("nx-ap-open-safety");
	const safetyDlg = document.getElementById("nx-ap-safety-dialog");
	if (safetyBtn && safetyDlg) {
		safetyBtn.addEventListener("click", () => safetyDlg.showModal());
	}

	const logDlg = document.getElementById("nx-ap-log-dialog");
	const logTitle = document.getElementById("nx-ap-log-title");
	const logBody = document.getElementById("nx-ap-log-body");
	document.querySelectorAll(".nx-ap-log-btn").forEach((btn) => {
		btn.addEventListener("click", () => {
			if (!logDlg || !logTitle || !logBody) return;
			// Safe textContent assignment (zero XSS risk)
			logTitle.textContent = btn.dataset.title || "Telemetry Log";
			logBody.textContent = btn.dataset.log || "";
			logDlg.showModal();
		});
	});

	// Fallback light-dismiss for browsers without native dialog[closedby="any"]
	if (!("closedBy" in HTMLDialogElement.prototype)) {
		const outside = (e, dlg) => {
			const r = dlg.getBoundingClientRect();
			return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
		};
		document.querySelectorAll('dialog[closedby="any"]').forEach((dlg) => {
			let pressedOutside = false;
			dlg.addEventListener("pointerdown", (e) => { pressedOutside = outside(e, dlg); });
			dlg.addEventListener("pointerup", (e) => { if (pressedOutside && outside(e, dlg)) dlg.close(); });
		});
	}
})();
</script>
