<?php
// Cloud Backup Manager Template — Multi-Provider (Google Drive, R2, AWS S3, Wasabi, Backblaze B2, Custom S3)
// Supports both Admin Global Server Backup and Isolated Per-User Customer Cloud Backup
$cb_provider = $cloud_settings["PROVIDER"] ?? "gdrive";
$cb_is_configured = ($cloud_settings["STATUS"] ?? "unconfigured") === "configured";
$cb_auth_mode = $cloud_settings["GDRIVE_AUTH_MODE"] ?? "oauth";
$cb_scope_global = !empty($is_global_admin);

$provider_meta = [
	"gdrive" => ["label" => "Google Drive", "icon" => "fab fa-google-drive", "color" => "#4285f4"],
	"r2" => ["label" => "Cloudflare R2", "icon" => "fab fa-cloudflare", "color" => "#f38020"],
	"s3" => ["label" => "Amazon AWS S3", "icon" => "fab fa-aws", "color" => "#ff9900"],
	"wasabi" => ["label" => "Wasabi S3", "icon" => "fas fa-cloud", "color" => "#00c853"],
	"b2" => ["label" => "Backblaze B2", "icon" => "fas fa-fire", "color" => "#e21e29"],
	"custom" => ["label" => "Custom S3 / MinIO", "icon" => "fas fa-server", "color" => "#3b82f6"],
];
$cur_p = $provider_meta[$cb_provider] ?? $provider_meta["gdrive"];
$cb_running = !empty($sync_status["running"]);
$cb_st_info = $sync_status["status"] ?? [];
$cb_ym_now = date("Y-m");
$cb_date_now = date("Y-m-d_05-10-00");
?>

<style>
.nx-cb-grid-providers {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
	gap: 10px;
}
.nx-cb-provider-card {
	padding: 12px 14px;
	border-radius: 8px;
	cursor: pointer;
	border: 1.5px solid var(--border-color, #cbd5e1);
	background: var(--bg-card, transparent);
	display: flex;
	align-items: flex-start;
	gap: 10px;
	transition: border-color .15s ease, box-shadow .15s ease;
}
.nx-cb-provider-card.is-selected {
	border-color: #2563eb;
	box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.14);
}
.nx-cb-field-grid {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
	gap: 16px;
}
.nx-cb-box {
	padding: 16px 18px;
	border-radius: 8px;
	border: 1px solid var(--border-color, #cbd5e1);
	background: var(--bg-card, transparent);
}
.nx-cb-guide {
	padding: 14px 16px;
	border-radius: 8px;
	border: 1px solid rgba(59, 130, 246, 0.28);
	background: rgba(59, 130, 246, 0.06);
	font-size: 12.5px;
	line-height: 1.55;
}
.nx-cb-tree {
	font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
	font-size: 12px;
	line-height: 1.65;
	padding: 12px 14px;
	border-radius: 6px;
	border: 1px solid var(--border-color, #cbd5e1);
	background: rgba(148, 163, 184, 0.08);
	white-space: pre-wrap;
	word-break: break-all;
}
.nx-cb-auth-tabs {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-bottom: 14px;
}
.nx-cb-auth-tab {
	padding: 8px 14px;
	border-radius: 6px;
	border: 1.5px solid var(--border-color, #cbd5e1);
	cursor: pointer;
	font-size: 12.5px;
	font-weight: 600;
	display: inline-flex;
	align-items: center;
	gap: 8px;
	background: transparent;
	color: inherit;
}
.nx-cb-auth-tab.is-active {
	border-color: #2563eb;
	background: rgba(37, 99, 235, 0.1);
	color: #2563eb;
}
.nx-cb-hidden {
	display: none !important;
}
.nx-cb-hint {
	font-size: 11.5px;
	opacity: 0.78;
	margin-top: 4px;
	display: block;
}
</style>

<!-- Begin toolbar -->
<div class="toolbar">
	<div class="toolbar-inner">
		<div class="toolbar-buttons">
			<a href="/list/backup/" class="button button-secondary button-back js-button-back">
				<i class="fas fa-arrow-left icon-blue"></i><?= tohtml(__tr("Back to Local Backups", "Yerel Yedeklere Dön")) ?>
			</a>
			<a href="/list/backup/exclusions/" class="button button-secondary">
				<i class="fas fa-folder-minus icon-orange"></i><?= tohtml(__tr("Backup Exclusions", "Yedekleme Hariç Tutmaları")) ?>
			</a>
		</div>
		<div class="toolbar-right">
			<?php if ($read_only !== "true"): ?>
				<div class="toolbar-buttons">
					<a href="/list/cloud-backup/?test_connection=1&token=<?= tohtml($_SESSION["token"]) ?>" class="button button-secondary" title="<?= tohtml(__tr("Test Cloud Connection", "Bağlantıyı Test Et")) ?>">
						<i class="fas fa-plug-circle-check icon-green"></i><?= tohtml(__tr("Test Connection", "Bağlantı Testi")) ?>
					</a>
					<a href="/list/cloud-backup/?sync_now=1&token=<?= tohtml($_SESSION["token"]) ?>" class="button button-secondary" title="<?= tohtml(__tr("Upload existing local backups to cloud", "Mevcut yerel yedekleri buluta aktar")) ?>">
						<i class="fas fa-cloud-arrow-up icon-blue"></i><?= tohtml(__tr("Sync to Cloud", "Buluta Senkronize Et")) ?>
					</a>
					<form action="/list/cloud-backup/" method="post" style="display: inline-block; margin: 0;">
						<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
						<input type="hidden" name="backup_and_sync" value="1">
						<button type="submit" class="button button-primary">
							<i class="fas fa-circle-plus"></i><?= tohtml(__tr("Create & Sync Backup", "Yedek Al ve Buluta Yükle")) ?>
						</button>
					</form>
				</div>
			<?php endif; ?>
		</div>
	</div>
</div>
<!-- End toolbar -->

<div class="container u-mt20">

	<div class="u-flex u-flex-wrap u-justify-between u-items-center u-mb20" style="gap: 15px;">
		<div>
			<h1 class="u-mb5" style="font-size: 1.4rem; font-weight: 700; display: flex; align-items: center; gap: 10px;">
				<i class="fas fa-cloud-arrow-up icon-blue"></i>
				<?= tohtml(__tr("Cloud Backup & Disaster Recovery", "Bulut Yedekleme & Felaket Kurtarma")) ?>
				<span class="badge <?= $cb_scope_global ? "badge-info" : "badge-secondary" ?>" style="font-size: 11px;">
					<?= $cb_scope_global
						? tohtml(__tr("Admin Global Scope (All Accounts)", "Yönetici Genel Kapsam (Tüm Hesaplar)"))
						: tohtml(__tr("Isolated Account Scope", "İzole Hesap Kapsamı")) . ": " . tohtml($user_plain) ?>
				</span>
			</h1>
			<p class="u-text-muted" style="font-size: 13px; margin: 0;">
				<?= $cb_scope_global
					? tohtml(__tr("Back up every user account, website, database, mail domain and Docker app config to Google Drive, Cloudflare R2, AWS S3, Wasabi, Backblaze B2, or MinIO in structured folders.", "Tüm kullanıcı hesaplarını, siteleri, veritabanlarını, posta ve Docker ayarlarını Google Drive, Cloudflare R2, AWS S3, Wasabi, Backblaze B2 veya MinIO üzerine düzenli klasör yapısıyla yedekleyin."))
					: tohtml(__tr("Connect your own Google Drive, Cloudflare R2, AWS S3, Wasabi, Backblaze B2, or MinIO account. Your credentials and backups are strictly isolated to your account.", "Kendi Google Drive, Cloudflare R2, AWS S3, Wasabi, Backblaze B2 veya MinIO hesabınızı bağlayın. Anahtarlarınız ve yedekleriniz yalnızca hesabınıza özel izole edilir.")) ?>
			</p>
		</div>
		<div>
			<button type="button" class="button button-secondary" onclick="toggleConfigPanel()">
				<i class="fas fa-gear icon-orange u-mr5"></i><?= tohtml(__tr("Configure Cloud Settings", "Bulut Ayarlarını Düzenle")) ?>
			</button>
		</div>
	</div>

	<?php show_alert_message($_SESSION); ?>

	<!-- Live Background Sync Status Banner -->
	<div id="nx-cb-live-banner" class="nx-cb-box u-mb20" style="<?= ($cb_running || !empty($cb_st_info["message"])) ? "" : "display:none;" ?> border-color: <?= $cb_running ? "#2563eb" : (($cb_st_info["state"] ?? "") === "error" ? "#ef4444" : "#22c55e") ?>;">
		<div class="u-flex u-flex-wrap u-justify-between u-items-center" style="gap: 10px;">
			<div style="display:flex; align-items:center; gap:10px;">
				<i id="nx-cb-live-icon" class="fas <?= $cb_running ? "fa-spinner fa-spin icon-blue" : (($cb_st_info["state"] ?? "") === "error" ? "fa-circle-exclamation icon-red" : "fa-circle-check icon-green") ?>"></i>
				<div>
					<strong id="nx-cb-live-title">
						<?= $cb_running
							? tohtml(__tr("Cloud Synchronization Running...", "Bulut Senkronizasyonu Devam Ediyor..."))
							: tohtml(__tr("Last Sync Task Result", "Son Senkronizasyon Sonucu")) ?>
					</strong>
					<div id="nx-cb-live-msg" class="u-text-muted" style="font-size: 12.5px;">
						<?= tohtml((string) ($cb_st_info["message"] ?? "")) ?>
						<?php if (!empty($cb_st_info["updated"])): ?>
							(<?= tohtml($cb_st_info["updated"]) ?>)
						<?php endif; ?>
					</div>
				</div>
			</div>
			<?php if (!empty($sync_status["log_tail"])): ?>
				<button type="button" class="button button-secondary button-small" onclick="const l=document.getElementById('nx-cb-log-tail'); l.style.display = l.style.display === 'none' ? 'block' : 'none';">
					<i class="fas fa-terminal"></i> <?= tohtml(__tr("Sync Log", "İşlem Günlüğü")) ?>
				</button>
			<?php endif; ?>
		</div>
		<pre id="nx-cb-log-tail" class="nx-cb-tree u-mt10" style="display: <?= $cb_running ? "block" : "none" ?>; max-height: 180px; overflow: auto; margin-bottom: 0;"><?= tohtml((string) ($sync_status["log_tail"] ?? "")) ?></pre>
	</div>

	<!-- Overview KPI Cards -->
	<div class="u-mb20" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 14px;">
		<!-- Provider Card -->
		<div class="nx-cb-box">
			<div class="u-text-muted u-mb5" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">
				<?= tohtml(__tr("Storage Provider", "Depolama Sağlayıcı")) ?>
			</div>
			<div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
				<div style="font-size: 1.05rem; font-weight: 700; display: flex; align-items: center; gap: 8px;">
					<i class="<?= tohtml($cur_p["icon"]) ?>" style="color: <?= tohtml($cur_p["color"]) ?>; font-size: 1.25rem;"></i>
					<?= tohtml($cur_p["label"]) ?>
				</div>
				<span class="badge <?= $cb_is_configured ? "badge-success" : "badge-secondary" ?>" style="font-size: 10px;">
					<?= $cb_is_configured ? tohtml(__tr("CONFIGURED", "HAZIR")) : tohtml(__tr("UNCONFIGURED", "AYARLANMADI")) ?>
				</span>
			</div>
			<div class="u-text-muted u-mt10" style="font-size: 12px;">
				<?php if ($cb_provider === "gdrive"): ?>
					<?= tohtml(__tr("Mode:", "Mod:")) ?> <strong><?= $cb_auth_mode === "service_account" ? "Service Account" : "OAuth2 Token" ?></strong>
					<?php if (!empty($cloud_settings["GDRIVE_ROOT_FOLDER_ID"])): ?>
						· ID: <code><?= tohtml(substr($cloud_settings["GDRIVE_ROOT_FOLDER_ID"], 0, 12)) ?>…</code>
					<?php endif; ?>
				<?php else: ?>
					Bucket: <strong><?= tohtml($cloud_settings["BUCKET"] ?: "nexvia-backups") ?></strong>
					<?php if (!empty($cloud_settings["REMOTE_PATH"])): ?>
						/ <code><?= tohtml($cloud_settings["REMOTE_PATH"]) ?></code>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		</div>

		<!-- Encryption Card -->
		<div class="nx-cb-box">
			<div class="u-text-muted u-mb5" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">
				<?= tohtml(__tr("Encryption Security", "Şifreleme Güvenliği")) ?>
			</div>
			<div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
				<?php if (($cloud_settings["ENCRYPTION_ENABLED"] ?? "yes") === "yes"): ?>
					<div style="font-size: 1.05rem; font-weight: 700; color: #16a34a; display: flex; align-items: center; gap: 8px;">
						<i class="fas fa-shield-halved"></i> AES-256-CBC
					</div>
					<span class="badge badge-success" style="font-size: 10px;"><?= tohtml(__tr("Zero-Knowledge", "Sıfır Bilgi")) ?></span>
				<?php else: ?>
					<div style="font-size: 1.05rem; font-weight: 700; display: flex; align-items: center; gap: 8px;">
						<i class="fas fa-lock-open icon-orange"></i> <?= tohtml(__tr("Plain Archive", "Şifresiz (.tar)")) ?>
					</div>
					<span class="badge badge-secondary" style="font-size: 10px;"><?= tohtml(__tr("Direct Read", "Doğrudan Açılır")) ?></span>
				<?php endif; ?>
			</div>
			<div class="u-text-muted u-mt10" style="font-size: 12px;">
				<?= ($cloud_settings["ENCRYPTION_ENABLED"] ?? "yes") === "yes"
					? tohtml(__tr("PBKDF2 100k + SHA-256 Checksum", "100k PBKDF2 + SHA-256 Bütünlük"))
					: tohtml(__tr("Encrypted in transit via HTTPS/TLS", "Aktarım sırasında HTTPS/TLS korumalı")) ?>
			</div>
		</div>

		<!-- Schedule / Last Sync Card -->
		<div class="nx-cb-box">
			<div class="u-text-muted u-mb5" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">
				<?= tohtml(__tr("Last Cloud Sync", "Son Bulut Eşitlemesi")) ?>
			</div>
			<div style="font-size: 1.02rem; font-weight: 700; display: flex; align-items: center; gap: 8px;">
				<i class="fas fa-clock-rotate-left icon-purple"></i>
				<?= !empty($cloud_settings["LAST_SYNC"]) ? tohtml($cloud_settings["LAST_SYNC"]) : tohtml(__tr("Never", "Henüz Yapılmadı")) ?>
			</div>
			<div class="u-text-muted u-mt10" style="font-size: 12px;">
				<?= tohtml(__tr("Schedule:", "Zamanlama:")) ?> <strong><?= tohtml(ucfirst($cloud_settings["AUTO_SYNC"] ?? "daily")) ?></strong>
			</div>
		</div>

		<!-- Stored Copies Card -->
		<div class="nx-cb-box">
			<div class="u-text-muted u-mb5" style="font-size: 11px; text-transform: uppercase; font-weight: 700;">
				<?= tohtml(__tr("Stored Copies", "Kayıtlı Kopyalar")) ?>
			</div>
			<div style="font-size: 1.05rem; font-weight: 700; display: flex; align-items: center; gap: 8px;">
				<i class="fas fa-cloud icon-blue"></i>
				<span><?= count($cloud_backups) ?> <?= tohtml(__tr("Cloud", "Bulut")) ?></span>
				<span class="u-text-muted" style="font-weight: 400; font-size: 13px;">/ <?= count($local_backups) ?> <?= tohtml(__tr("Local", "Yerel")) ?></span>
			</div>
			<div class="u-text-muted u-mt10" style="font-size: 12px;">
				<?= tohtml(__tr("Retention:", "Saklama:")) ?> <strong><?= ($cloud_settings["RETENTION_MODE"] ?? "gfs") === "count" ? tohtml(($cloud_settings["RETENTION_COUNT"] ?? "14") . " " . __tr("versions / account", "sürüm / hesap")) : tohtml(__tr("7 daily + 4 weekly + 1 monthly", "7 günlük + 4 haftalık + 1 aylık")) ?></strong>
			</div>
		</div>
	</div>

	<!-- Cloud Configuration Form Panel -->
	<div id="cloud-config-panel" class="nx-cb-box u-mb25" style="padding: 22px; display: <?= !$cb_is_configured ? "block" : "none" ?>;">
		<div class="u-flex u-justify-between u-items-center u-mb20" style="border-bottom: 1px solid var(--border-color, #cbd5e1); padding-bottom: 12px;">
			<h2 style="font-size: 1.15rem; font-weight: 700; margin: 0; display: flex; align-items: center; gap: 8px;">
				<i class="fas fa-sliders icon-blue"></i>
				<?= tohtml(__tr("Cloud Storage & Folder Organization Settings", "Bulut Depolama & Klasörleme Ayarları")) ?>
			</h2>
			<button type="button" class="button button-secondary button-small" onclick="toggleConfigPanel()">
				<i class="fas fa-times"></i>
			</button>
		</div>

		<form id="nx-cb-form" action="/list/cloud-backup/" method="post" enctype="multipart/form-data">
			<input type="hidden" name="token" value="<?= tohtml($_SESSION["token"]) ?>">
			<input type="hidden" name="save_settings" value="1">
			<input type="hidden" id="gdrive-auth-mode-input" name="gdrive_auth_mode" value="<?= tohtml($cb_auth_mode) ?>">

			<!-- 1. Provider Selector (Google Drive First!) -->
			<div class="u-mb20">
				<label class="form-label u-mb10 u-text-bold"><?= tohtml(__tr("1. Select Cloud Storage Provider", "1. Bulut Depolama Sağlayıcısını Seçin")) ?></label>
				<div class="nx-cb-grid-providers">
					<?php
					$provider_cards = [
						"gdrive" => ["Google Drive", "fab fa-google-drive", "#4285f4", __tr("Personal & Workspace / Shared Drive", "Bireysel, Workspace & Ortak Drive")],
						"r2" => ["Cloudflare R2", "fab fa-cloudflare", "#f38020", __tr("Zero Egress Fees, Fast S3", "Sıfır Trafik Ücreti, Hızlı S3")],
						"s3" => ["Amazon AWS S3", "fab fa-aws", "#ff9900", __tr("AWS S3 Regions & Storage Classes", "AWS Bölgeleri & Depolama Sınıfları")],
						"wasabi" => ["Wasabi S3", "fas fa-cloud", "#00c853", __tr("Hot Cloud Storage, Zero Egress", "Yüksek Hızlı S3, Sıfır Çıkış")],
						"b2" => ["Backblaze B2", "fas fa-fire", "#e21e29", __tr("Native B2 API, Cost-Effective", "Doğrudan B2 API, Ekonomik")],
						"custom" => ["Custom S3 / MinIO", "fas fa-server", "#3b82f6", __tr("MinIO, Hetzner, DigitalOcean, Ceph", "MinIO, Hetzner, Spaces, Ceph")],
					];
					foreach ($provider_cards as $p_key => $p_info):
					?>
						<label class="nx-cb-provider-card <?= $cb_provider === $p_key ? "is-selected" : "" ?>" data-provider-card="<?= tohtml($p_key) ?>">
							<input type="radio" name="provider" value="<?= tohtml($p_key) ?>" <?= $cb_provider === $p_key ? "checked" : "" ?> onchange="updateProviderFields('<?= tohtml($p_key) ?>')">
							<div>
								<strong style="display: block; font-size: 13px;">
									<i class="<?= tohtml($p_info[1]) ?>" style="color: <?= tohtml($p_info[2]) ?>;"></i> <?= tohtml($p_info[0]) ?>
								</strong>
								<span class="nx-cb-hint" style="margin-top:2px;"><?= tohtml($p_info[3]) ?></span>
							</div>
						</label>
					<?php endforeach; ?>
				</div>
			</div>

			<!-- 2A. GOOGLE DRIVE SPECIFIC SECTION -->
			<div id="section-gdrive" class="u-mb20 <?= $cb_provider !== "gdrive" ? "nx-cb-hidden" : "" ?>">
				<label class="form-label u-mb10 u-text-bold">
					<i class="fab fa-google-drive" style="color:#4285f4;"></i>
					<?= tohtml(__tr("2. Google Drive Connection Method", "2. Google Drive Bağlantı Yöntemi")) ?>
				</label>

				<div class="nx-cb-auth-tabs">
					<button type="button" class="nx-cb-auth-tab <?= $cb_auth_mode === "oauth" ? "is-active" : "" ?>" data-gdrive-tab="oauth" onclick="setGdriveAuthMode('oauth')">
						<i class="fas fa-key"></i>
						<?= tohtml(__tr("OAuth2 Token (Personal & Workspace Drive — Recommended)", "OAuth2 Token (Bireysel & Workspace Drive — Önerilen)")) ?>
					</button>
					<button type="button" class="nx-cb-auth-tab <?= $cb_auth_mode === "service_account" ? "is-active" : "" ?>" data-gdrive-tab="service_account" onclick="setGdriveAuthMode('service_account')">
						<i class="fas fa-robot"></i>
						<?= tohtml(__tr("Service Account JSON (Google Cloud / Shared Drive)", "Service Account JSON (Google Cloud / Ortak Drive)")) ?>
					</button>
				</div>

				<!-- OAuth2 Sub-section -->
				<div id="gdrive-mode-oauth" class="<?= $cb_auth_mode !== "oauth" ? "nx-cb-hidden" : "" ?>">
					<div class="nx-cb-guide u-mb15">
						<strong><i class="fas fa-circle-info icon-blue"></i> <?= tohtml(__tr("How to get a Google Drive OAuth2 Token (2 minutes):", "Google Drive OAuth2 Token Nasıl Alınır? (2 dk):")) ?></strong>
						<ol style="margin: 6px 0 0 18px; padding: 0;">
							<li><?= tohtml(__tr("On your computer (Mac/Windows/Linux) with rclone installed, run:", "Bilgisayarınızda (Mac/Windows/Linux) terminalde şu komutu çalıştırın:")) ?>
								<code style="padding:2px 6px; border-radius:4px; background:rgba(0,0,0,0.08); font-weight:600;">rclone authorize "drive"</code>
							</li>
							<li><?= tohtml(__tr("Sign in with the Google account you want to store backups in and grant Drive access.", "Yedeklerin kaydedileceği Google hesabınızla giriş yapıp Drive iznini onaylayın.")) ?></li>
							<li><?= tohtml(__tr("Copy the JSON block between ---> and <--- (starting with {\"access_token\":...}) and paste it below.", "Terminalde ---> ve <--- arasında çıkan JSON bloğunu ({\"access_token\":...}) kopyalayıp aşağıya yapıştırın.")) ?></li>
						</ol>
					</div>

					<div class="u-mb15">
						<label class="form-label u-mb5 u-text-bold">
							<?= tohtml(__tr("Google Drive OAuth2 Token JSON", "Google Drive OAuth2 Token JSON")) ?>
							<?= !empty($token_set) ? '<span class="badge badge-success" style="font-size:10px; margin-left:6px;">' . tohtml(__tr("Saved", "Kayıtlı")) . "</span>" : "*" ?>
						</label>
						<textarea id="input-gdrive-token" class="form-control" name="gdrive_token_json" rows="3" style="font-family: monospace; font-size: 12px;" placeholder='<?= !empty($token_set) ? tohtml(__tr("Saved token on server — leave blank to keep existing token, or paste a new one to replace", "Kayıtlı token sunucuda güvenli saklanıyor — değiştirmemek için boş bırakın veya yeni JSON yapıştırın")) : '{"access_token":"ya29...","token_type":"Bearer","refresh_token":"1//...","expiry":"2026-..."}' ?>'></textarea>
					</div>

					<details class="u-mb15">
						<summary style="cursor:pointer; font-size:12.5px; font-weight:600; opacity:0.85;">
							<i class="fas fa-sliders u-mr5"></i><?= tohtml(__tr("Optional: Custom Google Cloud OAuth Client ID & Secret (for higher API quota)", "İsteğe Bağlı: Kendi Google Cloud Client ID & Secret Bilgileriniz (Daha yüksek hız limiti için)")) ?>
						</summary>
						<div class="nx-cb-field-grid u-mt10">
							<div>
								<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("OAuth Client ID (Optional)", "OAuth Client ID (İsteğe Bağlı)")) ?></label>
								<input type="text" class="form-control" data-for="gdrive-oauth" name="access_key" value="<?= $cb_provider === "gdrive" ? tohtml($cloud_settings["ACCESS_KEY"]) : "" ?>" placeholder="123456789-xxxx.apps.googleusercontent.com">
							</div>
							<div>
								<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("OAuth Client Secret (Optional)", "OAuth Client Secret (İsteğe Bağlı)")) ?></label>
								<input type="password" class="form-control" data-for="gdrive-oauth" name="secret_key" value="" autocomplete="new-password" placeholder="<?= !empty($secret_set) && $cb_provider === "gdrive" ? tohtml(__tr("•••••••• (saved) — leave empty to keep", "•••••••• (kayıtlı) — değiştirmemek için boş bırakın")) : "GOCSPX-..." ?>">
							</div>
						</div>
					</details>
				</div>

				<!-- Service Account Sub-section -->
				<div id="gdrive-mode-sa" class="<?= $cb_auth_mode !== "service_account" ? "nx-cb-hidden" : "" ?>">
					<div class="nx-cb-guide u-mb15">
						<strong><i class="fas fa-circle-info icon-blue"></i> <?= tohtml(__tr("How to use Google Service Account (Headless / Shared Drive):", "Google Service Account Nasıl Kurulur?")) ?></strong>
						<ol style="margin: 6px 0 0 18px; padding: 0;">
							<li><?= tohtml(__tr("In Google Cloud Console -> APIs & Services, enable 'Google Drive API'.", "Google Cloud Console -> APIs & Services altından 'Google Drive API' servisini etkinleştirin.")) ?></li>
							<li><?= tohtml(__tr("Create a Service Account -> Keys -> Create new JSON key, then upload or paste it below.", "IAM & Admin -> Service Accounts üzerinden bir hesap oluşturup JSON anahtarı indirin ve aşağıya yükleyin/yapıştırın.")) ?></li>
							<li><?= tohtml(__tr("Open your target folder in Google Drive, click Share, and add the Service Account's client_email as Editor.", "Google Drive'da yedek klasörünü açın -> Paylaş deyin ve Service Account e-posta adresini 'Düzenleyici (Editor)' olarak ekleyin.")) ?></li>
						</ol>
						<?php if (!empty($cloud_settings["GDRIVE_SA_EMAIL"])): ?>
							<div class="u-mt10" style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
								<span><strong><?= tohtml(__tr("Active Service Account Email:", "Aktif Service Account E-postası:")) ?></strong></span>
								<code id="nx-sa-email" style="padding:3px 8px; border-radius:4px; background:rgba(0,0,0,0.08);"><?= tohtml($cloud_settings["GDRIVE_SA_EMAIL"]) ?></code>
								<button type="button" class="button button-secondary button-small" onclick="navigator.clipboard.writeText(document.getElementById('nx-sa-email').textContent.trim())">
									<i class="fas fa-copy"></i> <?= tohtml(__tr("Copy", "Kopyala")) ?>
								</button>
							</div>
						<?php endif; ?>
					</div>

					<div class="nx-cb-field-grid u-mb15">
						<div style="grid-column: 1 / -1;">
							<label class="form-label u-mb5 u-text-bold">
								<?= tohtml(__tr("Service Account JSON Key", "Service Account JSON Anahtarı")) ?>
								<?= !empty($sa_set) ? '<span class="badge badge-success" style="font-size:10px; margin-left:6px;">' . tohtml(__tr("Saved", "Kayıtlı")) . "</span>" : "*" ?>
							</label>
							<textarea id="input-gdrive-sa" class="form-control" name="gdrive_sa_json" rows="4" style="font-family: monospace; font-size: 12px;" placeholder='<?= !empty($sa_set) ? tohtml(__tr("Saved Service Account JSON on server — leave blank to keep existing key", "Service Account anahtarı kayıtlı — değiştirmemek için boş bırakın")) : '{"type": "service_account", "project_id": "...", "private_key": "...", "client_email": "...@....iam.gserviceaccount.com"}' ?>'></textarea>
						</div>
						<div style="grid-column: 1 / -1;">
							<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("Or Upload .json Key File", "Veya .json Anahtar Dosyasını Yükleyin")) ?></label>
							<input type="file" class="form-control" name="gdrive_sa_file" accept=".json,application/json">
						</div>
					</div>
				</div>

				<!-- Common Google Drive Folder Fields -->
				<div class="nx-cb-field-grid">
					<div>
						<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("Google Drive Folder ID or URL (Recommended)", "Google Drive Klasör ID veya Bağlantısı (Önerilen)")) ?></label>
						<input type="text" id="input-gdrive-folder" class="form-control" name="gdrive_root_folder_id" value="<?= tohtml($cloud_settings["GDRIVE_ROOT_FOLDER_ID"]) ?>" placeholder="https://drive.google.com/drive/folders/1AbCdEf... veya 1AbCdEf..." oninput="refreshFolderPreview()">
						<span class="nx-cb-hint"><?= tohtml(__tr("Paste the folder URL or ID — NexviaCP extracts the ID automatically and limits access to that folder only.", "Klasör linkini veya ID'sini yapıştırın; sistem ID'yi otomatik ayıklar ve erişimi sadece bu klasörle sınırlar.")) ?></span>
					</div>
					<div>
						<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("Shared Drive / Team Drive ID (Optional)", "Ortak Drive (Shared Drive) ID (İsteğe Bağlı)")) ?></label>
						<input type="text" class="form-control" name="gdrive_team_drive" value="<?= tohtml($cloud_settings["GDRIVE_TEAM_DRIVE"]) ?>" placeholder="0APaB3... (Workspace Shared Drive)">
						<span class="nx-cb-hint"><?= tohtml(__tr("Only fill if storing inside a Google Workspace Shared Drive.", "Yalnızca Google Workspace Ortak Drive kullanıyorsanız doldurun.")) ?></span>
					</div>
					<div>
						<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("Subfolder Name inside Drive (Optional)", "Drive İçi Alt Klasör Adı (İsteğe Bağlı)")) ?></label>
						<input type="text" id="input-remote-path-gdrive" class="form-control" data-for="gdrive" name="remote_path" value="<?= tohtml($cloud_settings["REMOTE_PATH"]) ?>" placeholder="<?= $cb_scope_global ? "NexviaCP-Sunucu-Yedekleri" : "NexviaCP-Yedeklerim" ?>" oninput="refreshFolderPreview()">
						<span class="nx-cb-hint"><?= tohtml(__tr("If Folder ID is empty, defaults to 'NexviaCP-Yedekler'.", "Klasör ID boşsa varsayılan olarak 'NexviaCP-Yedekler' klasörü oluşturulur.")) ?></span>
					</div>
				</div>
			</div>

			<!-- 2B. OBJECT STORAGE (R2 / S3 / WASABI / B2 / CUSTOM S3) SECTION -->
			<div id="section-object" class="u-mb20 <?= $cb_provider === "gdrive" ? "nx-cb-hidden" : "" ?>">
				<label class="form-label u-mb10 u-text-bold" id="object-section-title">
					<?= tohtml(__tr("2. Storage Credentials & Bucket", "2. Depolama Erişim Bilgileri & Bucket")) ?>
				</label>

				<div class="nx-cb-field-grid">
					<!-- Bucket Name -->
					<div id="wrap-bucket">
						<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("Bucket Name", "Bucket Adı")) ?> *</label>
						<input type="text" id="input-bucket" class="form-control" data-for="object" name="bucket" value="<?= tohtml($cloud_settings["BUCKET"] ?: "nexvia-backups") ?>" placeholder="nexvia-backups" oninput="refreshFolderPreview()">
					</div>

					<!-- Cloudflare Account ID (R2 only) -->
					<div id="wrap-account-id" class="<?= $cb_provider !== "r2" ? "nx-cb-hidden" : "" ?>">
						<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("Cloudflare Account ID", "Cloudflare Account ID")) ?> *</label>
						<input type="text" id="input-account-id" class="form-control" data-for="r2" name="account_id" value="<?= tohtml($cloud_settings["ACCOUNT_ID"]) ?>" placeholder="7f938a192b8d4c...">
						<span class="nx-cb-hint"><?= tohtml(__tr("Found in Cloudflare Dashboard -> R2 -> Overview. Endpoint is generated automatically.", "Cloudflare Paneli -> R2 -> Overview bölümünde yer alır. Endpoint otomatik oluşturulur.")) ?></span>
					</div>

					<!-- Region Selector (AWS S3 / Wasabi / Custom S3) -->
					<div id="wrap-region" class="<?= !in_array($cb_provider, ["s3", "wasabi", "custom"], true) ? "nx-cb-hidden" : "" ?>">
						<label class="form-label u-mb5 u-text-bold" id="label-region"><?= tohtml(__tr("Region", "Bölge (Region)")) ?> *</label>
						<select id="select-region-s3" class="form-select <?= $cb_provider !== "s3" ? "nx-cb-hidden" : "" ?>" data-for="s3" name="region">
							<?php
							$aws_regions = [
								"eu-central-1" => "eu-central-1 (Frankfurt)",
								"eu-west-1" => "eu-west-1 (Ireland)",
								"eu-west-2" => "eu-west-2 (London)",
								"eu-north-1" => "eu-north-1 (Stockholm)",
								"eu-south-1" => "eu-south-1 (Milan)",
								"me-central-1" => "me-central-1 (UAE)",
								"us-east-1" => "us-east-1 (N. Virginia)",
								"us-east-2" => "us-east-2 (Ohio)",
								"us-west-2" => "us-west-2 (Oregon)",
								"ap-southeast-1" => "ap-southeast-1 (Singapore)",
							];
							foreach ($aws_regions as $rk => $rl):
							?>
								<option value="<?= tohtml($rk) ?>" <?= ($cloud_settings["REGION"] ?: "eu-central-1") === $rk ? "selected" : "" ?>><?= tohtml($rl) ?></option>
							<?php endforeach; ?>
						</select>
						<select id="select-region-wasabi" class="form-select <?= $cb_provider !== "wasabi" ? "nx-cb-hidden" : "" ?>" data-for="wasabi" name="region">
							<?php
							$wasabi_regions = [
								"eu-central-1" => "eu-central-1 (Amsterdam)",
								"eu-central-2" => "eu-central-2 (Frankfurt)",
								"eu-west-1" => "eu-west-1 (London)",
								"eu-west-2" => "eu-west-2 (Paris)",
								"us-east-1" => "us-east-1 (N. Virginia)",
								"us-east-2" => "us-east-2 (N. Virginia 2)",
								"us-central-1" => "us-central-1 (Texas)",
								"us-west-1" => "us-west-1 (Oregon)",
								"ap-northeast-1" => "ap-northeast-1 (Tokyo)",
							];
							foreach ($wasabi_regions as $rk => $rl):
							?>
								<option value="<?= tohtml($rk) ?>" <?= ($cloud_settings["REGION"] ?: "eu-central-1") === $rk ? "selected" : "" ?>><?= tohtml($rl) ?></option>
							<?php endforeach; ?>
						</select>
						<input type="text" id="input-region-custom" class="form-control <?= $cb_provider !== "custom" ? "nx-cb-hidden" : "" ?>" data-for="custom" name="region" value="<?= tohtml($cloud_settings["REGION"] ?: "us-east-1") ?>" placeholder="us-east-1">
					</div>

					<!-- AWS Storage Class (AWS S3 only) -->
					<div id="wrap-storage-class" class="<?= $cb_provider !== "s3" ? "nx-cb-hidden" : "" ?>">
						<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("S3 Storage Class", "S3 Depolama Sınıfı")) ?></label>
						<select class="form-select" data-for="s3" name="storage_class">
							<option value="STANDARD" <?= ($cloud_settings["STORAGE_CLASS"] ?? "") === "STANDARD" ? "selected" : "" ?>>STANDARD</option>
							<option value="STANDARD_IA" <?= ($cloud_settings["STORAGE_CLASS"] ?? "") === "STANDARD_IA" ? "selected" : "" ?>>STANDARD_IA (Infrequent Access)</option>
							<option value="INTELLIGENT_TIERING" <?= ($cloud_settings["STORAGE_CLASS"] ?? "") === "INTELLIGENT_TIERING" ? "selected" : "" ?>>INTELLIGENT_TIERING</option>
							<option value="GLACIER_IR" <?= ($cloud_settings["STORAGE_CLASS"] ?? "") === "GLACIER_IR" ? "selected" : "" ?>>GLACIER_IR (Instant Retrieval)</option>
						</select>
					</div>

					<!-- Custom Endpoint URL (Custom S3 only; optional override for R2) -->
					<div id="wrap-endpoint" class="<?= $cb_provider !== "custom" ? "nx-cb-hidden" : "" ?>" style="grid-column: 1 / -1;">
						<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("S3 Endpoint URL (HTTPS)", "Özel S3 Endpoint URL (HTTPS)")) ?> *</label>
						<input type="url" id="input-endpoint" class="form-control" data-for="custom" name="endpoint" value="<?= tohtml($cloud_settings["ENDPOINT"]) ?>" placeholder="https://fsn1.your-objectstorage.com or https://minio.example.com">
						<label style="display:inline-flex; align-items:center; gap:6px; margin-top:8px; font-size:12px; cursor:pointer;">
							<input type="checkbox" data-for="custom" name="force_path_style" value="yes" <?= ($cloud_settings["FORCE_PATH_STYLE"] ?? "no") === "yes" ? "checked" : "" ?>>
							<?= tohtml(__tr("Force Path-Style URLs (recommended for MinIO / self-hosted S3)", "Path-Style URL kullan (MinIO / self-hosted S3 için önerilir)")) ?>
						</label>
					</div>

					<!-- Access Key ID -->
					<div>
						<label class="form-label u-mb5 u-text-bold" id="label-access-key">
							<?= $cb_provider === "b2" ? tohtml(__tr("Backblaze Application Key ID (keyID)", "Backblaze Application Key ID (keyID)")) : tohtml(__tr("Access Key ID", "Access Key ID")) ?> *
						</label>
						<input type="text" id="input-access-key" class="form-control" data-for="object" name="access_key" value="<?= $cb_provider !== "gdrive" ? tohtml($cloud_settings["ACCESS_KEY"]) : "" ?>" placeholder="AKIA... / R2 Access Key / B2 keyID">
					</div>

					<!-- Secret Access Key -->
					<div>
						<label class="form-label u-mb5 u-text-bold" id="label-secret-key">
							<?= $cb_provider === "b2" ? tohtml(__tr("Backblaze Application Key", "Backblaze Application Key")) : tohtml(__tr("Secret Access Key", "Secret Access Key")) ?>
							<?= !empty($secret_set) && $cb_provider !== "gdrive" ? '<span class="badge badge-success" style="font-size:10px; margin-left:6px;">' . tohtml(__tr("Saved", "Kayıtlı")) . "</span>" : "*" ?>
						</label>
						<input type="password" id="input-secret-key" class="form-control" data-for="object" name="secret_key" value="" autocomplete="new-password" placeholder="<?= !empty($secret_set) && $cb_provider !== "gdrive" ? tohtml(__tr("•••••••• (saved) — leave empty to keep", "•••••••• (kayıtlı) — değiştirmemek için boş bırakın")) : "••••••••" ?>">
					</div>

					<!-- Optional Subfolder Prefix -->
					<div>
						<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("Folder Prefix inside Bucket (Optional)", "Bucket İçi Klasör Öneki (İsteğe Bağlı)")) ?></label>
						<input type="text" id="input-remote-path-object" class="form-control" data-for="object" name="remote_path" value="<?= tohtml($cloud_settings["REMOTE_PATH"]) ?>" placeholder="prod-server" oninput="refreshFolderPreview()">
					</div>
				</div>
			</div>

			<!-- 3. Folder & Site Organization Preview -->
			<div class="u-mb20">
				<label class="form-label u-mb5 u-text-bold">
					<i class="fas fa-folder-tree icon-blue"></i>
					<?= tohtml(__tr("3. Cloud Folder & Site Organization (Automatic)", "3. Bulut Klasörleme & Site Düzeni (Otomatik)")) ?>
				</label>
				<div id="nx-cb-folder-preview" class="nx-cb-tree"></div>
				<span class="nx-cb-hint">
					<?= tohtml(__tr("Each account's backups are grouped under its username + primary site domain + year-month, along with a siteler.txt manifest listing all websites, mail domains, and databases.", "Her hesabın yedeği kullanıcı adı + ana site domaini + yıl-ay klasörü altında düzenlenir; klasörde ayrıca tüm web siteleri, posta alan adları ve veritabanlarını listeleyen siteler.txt dosyası bulunur.")) ?>
				</span>
			</div>

			<!-- 4. Zero-Knowledge AES-256 Encryption -->
			<div class="u-mb20" style="padding: 16px; border-radius: 8px; background: rgba(34, 197, 94, 0.06); border: 1px solid rgba(34, 197, 94, 0.28);">
				<div class="u-flex u-flex-wrap u-items-center u-justify-between u-mb10" style="gap:8px;">
					<div style="display: flex; align-items: center; gap: 8px;">
						<i class="fas fa-lock" style="color: #16a34a; font-size: 1.05rem;"></i>
						<strong style="font-size: 13.5px;"><?= tohtml(__tr("4. Zero-Knowledge Encryption (AES-256-CBC)", "4. Sıfır Bilgi Şifreleme (AES-256-CBC)")) ?></strong>
					</div>
					<label style="display: flex; align-items: center; gap: 6px; cursor: pointer; font-size: 12.5px; font-weight: 600;">
						<input type="checkbox" id="chk-encryption" name="encryption_enabled" value="yes" <?= ($cloud_settings["ENCRYPTION_ENABLED"] ?? "yes") === "yes" ? "checked" : "" ?> onchange="toggleEncryptionKeyField()">
						<?= tohtml(__tr("Enable AES-256 Encryption before upload", "Yüklemeden önce AES-256 ile şifrele")) ?>
					</label>
				</div>
				<p style="font-size: 12px; opacity: 0.82; line-height: 1.5; margin-bottom: 12px;">
					<?= tohtml(__tr("When enabled, backups are encrypted on your server with OpenSSL AES-256-CBC + PBKDF2 (100,000 iterations) before upload and uploaded as .tar.aes + .sha256. Uncheck if you prefer plain .tar archives directly downloadable from Google Drive.", "Açıkken yedekler yüklenmeden önce sunucuda OpenSSL AES-256-CBC + PBKDF2 (100.000 iterasyon) ile şifrelenip .tar.aes + .sha256 olarak aktarılır. Google Drive'dan doğrudan .tar indirmek isterseniz kapatabilirsiniz.")) ?>
				</p>
				<div id="wrap-enc-key" class="<?= ($cloud_settings["ENCRYPTION_ENABLED"] ?? "yes") !== "yes" ? "nx-cb-hidden" : "" ?>">
					<label class="form-label u-mb5 u-text-bold" style="font-size: 12px;">
						<?= tohtml(__tr("Master Encryption Passphrase", "Ana Şifreleme Parolası (Master Key)")) ?>
						<?= !empty($enc_set) ? '<span class="badge badge-success" style="font-size:10px; margin-left:6px;">' . tohtml(__tr("Saved", "Kayıtlı")) . "</span>" : "*" ?>
					</label>
					<div style="display: flex; gap: 8px; flex-wrap: wrap;">
						<input type="password" id="enc-key-input" class="form-control" style="flex:1; min-width:220px;" name="encryption_key" value="" autocomplete="new-password" placeholder="<?= !empty($enc_set) ? tohtml(__tr("•••••••• (saved) — leave empty to keep", "•••••••• (kayıtlı) — değiştirmemek için boş bırakın")) : tohtml(__tr("Enter or generate a strong master passphrase", "Güçlü bir şifreleme parolası girin veya üretin")) ?>">
						<button type="button" class="button button-secondary" onclick="togglePassVisibility('enc-key-input')" title="<?= tohtml(__tr("Show/Hide", "Göster/Gizle")) ?>">
							<i class="fas fa-eye"></i>
						</button>
						<button type="button" class="button button-secondary" onclick="generateRandomPass('enc-key-input')" title="<?= tohtml(__tr("Generate Secure Key", "Güvenli Anahtar Üret")) ?>">
							<i class="fas fa-dice"></i> <?= tohtml(__tr("Generate", "Üret")) ?>
						</button>
					</div>
				</div>
			</div>

			<!-- 5. Retention & Schedule -->
			<div class="nx-cb-field-grid u-mb20">
				<div>
					<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("5. Automated Sync Frequency", "5. Otomatik Eşitleme Sıklığı")) ?></label>
					<select class="form-select" name="auto_sync">
						<option value="daily" <?= ($cloud_settings["AUTO_SYNC"] ?? "") === "daily" ? "selected" : "" ?>><?= tohtml(__tr("Daily (Every morning at 06:15, after local backups)", "Günlük (Her sabah 06:15 — yerel yedek sonrası)")) ?></option>
						<option value="weekly" <?= ($cloud_settings["AUTO_SYNC"] ?? "") === "weekly" ? "selected" : "" ?>><?= tohtml(__tr("Weekly (Every Sunday at 06:15)", "Haftalık (Her Pazar 06:15)")) ?></option>
						<option value="monthly" <?= ($cloud_settings["AUTO_SYNC"] ?? "") === "monthly" ? "selected" : "" ?>><?= tohtml(__tr("Monthly (1st of each month at 06:15)", "Aylık (Her Ayın 1'i 06:15)")) ?></option>
						<option value="manual" <?= ($cloud_settings["AUTO_SYNC"] ?? "") === "manual" ? "selected" : "" ?>><?= tohtml(__tr("Manual Only", "Yalnızca Manuel")) ?></option>
					</select>
				</div>

				<div>
					<label class="form-label u-mb5 u-text-bold" for="retention_mode"><?= tohtml(__tr("Cloud Retention", "Bulut Saklama Biçimi")) ?></label>
					<select class="form-select" name="retention_mode" id="retention_mode">
						<option value="gfs" <?= ($cloud_settings["RETENTION_MODE"] ?? "gfs") !== "count" ? "selected" : "" ?>><?= tohtml(__tr("7 daily + 4 weekly + 1 monthly", "7 günlük + 4 haftalık + 1 aylık")) ?></option>
						<option value="count" <?= ($cloud_settings["RETENTION_MODE"] ?? "gfs") === "count" ? "selected" : "" ?>><?= tohtml(__tr("Newest backups by count", "Sayıya göre en yeni yedekler")) ?></option>
					</select>
				</div>

				<div>
					<label class="form-label u-mb5 u-text-bold"><?= tohtml(__tr("Cloud Retention Count (Per Account)", "Bulut Saklama Sayısı (Hesap Başına)")) ?></label>
					<input type="number" class="form-control" name="retention_count" min="1" max="365" value="<?= tohtml($cloud_settings["RETENTION_COUNT"] ?? "14") ?>" placeholder="14">
					<span class="nx-cb-hint"><?= tohtml(__tr("Used when retention is by count: older cloud backups are pruned after sync.", "Saklama sayıya göreyse kullanılır: bu sayıyı aşan eski bulut yedekleri eşitleme sonrası silinir.")) ?></span>
				</div>
			</div>

			<!-- Form Submit Action -->
			<div class="u-flex u-justify-end" style="gap: 10px;">
				<button type="button" class="button button-secondary" onclick="toggleConfigPanel()">
					<?= tohtml(__tr("Cancel", "İptal")) ?>
				</button>
				<button type="submit" class="button button-primary">
					<i class="fas fa-floppy-disk"></i> <?= tohtml(__tr("Save Cloud Settings", "Bulut Ayarlarını Kaydet")) ?>
				</button>
			</div>
		</form>
	</div>

	<!-- Remote Cloud Backups Table -->
	<div class="units-table js-units-container">
		<div class="units-table-header">
			<div class="units-table-cell"><?= tohtml(__tr("Backup Archive & Folder", "Bulut Yedek Arşivi & Klasör")) ?></div>
			<div class="units-table-cell"><?= tohtml(__tr("Account & Sites", "Hesap & Siteler")) ?></div>
			<div class="units-table-cell u-text-center"><?= tohtml(__tr("Provider", "Sağlayıcı")) ?></div>
			<div class="units-table-cell u-text-center"><?= tohtml(__tr("Size", "Boyut")) ?></div>
			<div class="units-table-cell u-text-center"><?= tohtml(__tr("Security", "Güvenlik")) ?></div>
			<div class="units-table-cell u-text-center"><?= tohtml(__tr("Timestamp", "Tarih")) ?></div>
			<div class="units-table-cell u-text-center"><?= tohtml(__tr("Actions", "İşlemler")) ?></div>
		</div>

		<?php if (empty($cloud_backups)): ?>
			<div class="nx-cb-box" style="padding: 40px 20px; text-align: center; border-radius: 0 0 8px 8px; border-top: 0;">
				<i class="<?= tohtml($cur_p["icon"]) ?> fa-3x u-mb15" style="color: <?= tohtml($cur_p["color"]) ?>; opacity: 0.75;"></i>
				<h3 style="font-size: 1.05rem; font-weight: 600; margin-bottom: 8px;">
					<?= $cb_is_configured
						? tohtml(__tr("No cloud backups found yet", "Bulut alanında henüz kayıtlı yedek bulunmuyor"))
						: tohtml(__tr("Cloud backup is not configured yet", "Bulut yedekleme henüz yapılandırılmadı")) ?>
				</h3>
				<p class="u-text-muted" style="max-width: 500px; margin: 0 auto 16px auto; font-size: 13px;">
					<?= $cb_is_configured
						? tohtml(__tr("Click 'Sync to Cloud' above to upload your local backups into organized user/site folders.", "Yerel yedeklerinizi düzenli kullanıcı/site klasörleri halinde buluta aktarmak için yukarıdaki 'Buluta Senkronize Et' butonuna tıklayın."))
						: tohtml(__tr("Choose Google Drive, Cloudflare R2, AWS S3, Wasabi, Backblaze B2, or Custom S3 above, save your credentials, and test the connection.", "Yukarıdan Google Drive, Cloudflare R2, AWS S3, Wasabi, Backblaze B2 veya Özel S3 seçip bilgilerinizi kaydedin ve bağlantıyı test edin.")) ?>
				</p>
				<?php if ($cb_is_configured && $read_only !== "true"): ?>
					<a href="/list/cloud-backup/?sync_now=1&token=<?= tohtml($_SESSION["token"]) ?>" class="button button-primary">
						<i class="fas fa-cloud-arrow-up"></i> <?= tohtml(__tr("Run First Sync Now", "İlk Eşitlemeyi Başlat")) ?>
					</a>
				<?php endif; ?>
			</div>
		<?php else: ?>
			<?php foreach ($cloud_backups as $cb):
				$cb_path = (string) ($cb["Path"] ?? ($cb["Name"] ?? ""));
				$cb_name = (string) ($cb["Name"] ?? basename($cb_path));
				$cb_folder = (string) ($cb["Folder"] ?? "/");
				$cb_owner = (string) ($cb["Owner"] ?? "");
				$cb_domains = is_array($cb["Domains"] ?? null) ? $cb["Domains"] : [];
				$cb_bytes = (int) ($cb["Size"] ?? 0);
				$cb_size = $cb_bytes > 0
					? humanize_usage_size(max(1, round($cb_bytes / 1024 / 1024, 2))) . " " . humanize_usage_measure(max(1, round($cb_bytes / 1024 / 1024, 2)))
					: "-";
				$cb_date = (string) ($cb["ModTime"] ?? "");
				$is_enc = !empty($cb["Encrypted"]) || str_ends_with($cb_name, ".aes") || str_ends_with($cb_name, ".enc");
				$row_p = $provider_meta[$cb["Provider"] ?? $cb_provider] ?? $cur_p;
			?>
				<div class="units-table-row">
					<div class="units-table-cell units-table-heading-cell">
						<div class="u-text-bold">
							<i class="fas fa-file-zipper icon-blue u-mr5"></i><?= tohtml($cb_name) ?>
						</div>
						<div class="u-text-muted" style="font-size: 11.5px; margin-top: 2px;">
							<i class="fas fa-folder-open u-mr5"></i><?= tohtml($cb_folder) ?>
						</div>
					</div>

					<div class="units-table-cell">
						<div class="u-text-bold" style="font-size: 12.5px;"><?= tohtml($cb_owner ?: "-") ?></div>
						<?php if (!empty($cb_domains)): ?>
							<div style="display:flex; flex-wrap:wrap; gap:4px; margin-top:3px;">
								<?php foreach (array_slice($cb_domains, 0, 3) as $dom): ?>
									<span class="badge badge-secondary" style="font-size: 10px;"><?= tohtml($dom) ?></span>
								<?php endforeach; ?>
								<?php if (count($cb_domains) > 3): ?>
									<span class="badge badge-secondary" style="font-size: 10px;">+<?= count($cb_domains) - 3 ?></span>
								<?php endif; ?>
							</div>
						<?php endif; ?>
					</div>

					<div class="units-table-cell u-text-center">
						<span class="badge badge-secondary" style="font-size: 11px;">
							<i class="<?= tohtml($row_p["icon"]) ?>" style="color: <?= tohtml($row_p["color"]) ?>;"></i>
							<?= tohtml($row_p["label"]) ?>
						</span>
					</div>

					<div class="units-table-cell u-text-center">
						<strong><?= tohtml($cb_size) ?></strong>
					</div>

					<div class="units-table-cell u-text-center">
						<?php if ($is_enc): ?>
							<span class="badge badge-success" style="font-size: 11px;">
								<i class="fas fa-lock u-mr5"></i>AES-256
							</span>
						<?php else: ?>
							<span class="badge badge-secondary" style="font-size: 11px;">
								<i class="fas fa-unlock u-mr5"></i>Plain
							</span>
						<?php endif; ?>
					</div>

					<div class="units-table-cell u-text-center u-text-muted" style="font-size: 12px;">
						<?= tohtml($cb_date) ?>
					</div>

					<div class="units-table-cell u-text-center">
						<?php if ($read_only !== "true"): ?>
							<a href="/list/cloud-backup/?restore_file=<?= urlencode($cb_path) ?>&token=<?= tohtml($_SESSION["token"]) ?>" class="button button-secondary button-small" title="<?= tohtml(__tr("Download to local /backup/ directory", "Yerel yedeklere indir ve hazırla")) ?>" onclick="return confirm('<?= tohtml(__tr("Download this backup to local storage (and decrypt if encrypted)?", "Bu yedeği yerel sunucuya indirip (şifreliyse çözüp) geri yüklemeye hazır hale getirmek istiyor musunuz?")) ?>');">
								<i class="fas fa-cloud-arrow-down icon-green"></i> <?= tohtml(__tr("Restore", "Geri Yükle")) ?>
							</a>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
		<?php endif; ?>
	</div>

</div>

<script>
const NX_CB_SCOPE_GLOBAL = <?= $cb_scope_global ? "true" : "false" ?>;
const NX_CB_SAMPLE_SLUG = <?= json_encode($sample_folder_slug) ?>;
const NX_CB_USER_PLAIN = <?= json_encode($user_plain) ?>;
const NX_CB_YM = <?= json_encode($cb_ym_now) ?>;
const NX_CB_DATE = <?= json_encode($cb_date_now) ?>;
const NX_CB_TOKEN = <?= json_encode($_SESSION["token"] ?? "") ?>;
const NX_CB_IS_TR = <?= !empty($is_tr) ? "true" : "false" ?>;

function toggleConfigPanel() {
	const panel = document.getElementById('cloud-config-panel');
	if (!panel) return;
	if (panel.style.display === 'none' || panel.style.display === '') {
		panel.style.display = 'block';
		panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
	} else {
		panel.style.display = 'none';
	}
}

function getSelectedProvider() {
	const checked = document.querySelector('input[name="provider"]:checked');
	return checked ? checked.value : 'gdrive';
}

function setGdriveAuthMode(mode) {
	const hidden = document.getElementById('gdrive-auth-mode-input');
	if (hidden) hidden.value = mode;
	document.querySelectorAll('[data-gdrive-tab]').forEach((btn) => {
		btn.classList.toggle('is-active', btn.getAttribute('data-gdrive-tab') === mode);
	});
	const oauthEl = document.getElementById('gdrive-mode-oauth');
	const saEl = document.getElementById('gdrive-mode-sa');
	if (oauthEl) oauthEl.classList.toggle('nx-cb-hidden', mode !== 'oauth');
	if (saEl) saEl.classList.toggle('nx-cb-hidden', mode !== 'service_account');
	syncDisabledInputs();
}

function syncDisabledInputs() {
	const provider = getSelectedProvider();
	const isGdrive = provider === 'gdrive';
	const gdriveMode = (document.getElementById('gdrive-auth-mode-input')?.value || 'oauth');

	// Enable/disable fields by data-for so hidden duplicate-named inputs are never submitted
	document.querySelectorAll('#nx-cb-form [data-for]').forEach((el) => {
		const target = el.getAttribute('data-for');
		let active = false;
		if (target === 'gdrive') active = isGdrive;
		else if (target === 'gdrive-oauth') active = isGdrive && gdriveMode === 'oauth';
		else if (target === 'object') active = !isGdrive;
		else active = (target === provider);
		el.disabled = !active;
	});
}

function updateProviderFields(provider) {
	document.querySelectorAll('[data-provider-card]').forEach((card) => {
		card.classList.toggle('is-selected', card.getAttribute('data-provider-card') === provider);
	});

	const isGdrive = provider === 'gdrive';
	document.getElementById('section-gdrive')?.classList.toggle('nx-cb-hidden', !isGdrive);
	document.getElementById('section-object')?.classList.toggle('nx-cb-hidden', isGdrive);

	if (!isGdrive) {
		document.getElementById('wrap-account-id')?.classList.toggle('nx-cb-hidden', provider !== 'r2');
		document.getElementById('wrap-region')?.classList.toggle('nx-cb-hidden', !['s3', 'wasabi', 'custom'].includes(provider));
		document.getElementById('select-region-s3')?.classList.toggle('nx-cb-hidden', provider !== 's3');
		document.getElementById('select-region-wasabi')?.classList.toggle('nx-cb-hidden', provider !== 'wasabi');
		document.getElementById('input-region-custom')?.classList.toggle('nx-cb-hidden', provider !== 'custom');
		document.getElementById('wrap-storage-class')?.classList.toggle('nx-cb-hidden', provider !== 's3');
		document.getElementById('wrap-endpoint')?.classList.toggle('nx-cb-hidden', provider !== 'custom');

		const akLabel = document.getElementById('label-access-key');
		const skLabel = document.getElementById('label-secret-key');
		const akInput = document.getElementById('input-access-key');
		if (provider === 'b2') {
			if (akLabel) akLabel.textContent = 'Backblaze Application Key ID (keyID) *';
			if (skLabel) skLabel.textContent = 'Backblaze Application Key';
			if (akInput) akInput.placeholder = '005a1b2c3d4e5f60000000001';
		} else if (provider === 'r2') {
			if (akLabel) akLabel.textContent = 'R2 Access Key ID *';
			if (skLabel) skLabel.textContent = 'R2 Secret Access Key';
			if (akInput) akInput.placeholder = 'Cloudflare R2 Access Key ID';
		} else if (provider === 's3') {
			if (akLabel) akLabel.textContent = 'AWS Access Key ID *';
			if (skLabel) skLabel.textContent = 'AWS Secret Access Key';
			if (akInput) akInput.placeholder = 'AKIAIOSFODNN7EXAMPLE';
		} else if (provider === 'wasabi') {
			if (akLabel) akLabel.textContent = 'Wasabi Access Key *';
			if (skLabel) skLabel.textContent = 'Wasabi Secret Key';
			if (akInput) akInput.placeholder = 'Wasabi Access Key';
		} else {
			if (akLabel) akLabel.textContent = 'S3 Access Key ID *';
			if (skLabel) skLabel.textContent = 'S3 Secret Access Key';
			if (akInput) akInput.placeholder = 'MinIO / S3 Access Key';
		}
	}

	syncDisabledInputs();
	refreshFolderPreview();
}

function toggleEncryptionKeyField() {
	const on = document.getElementById('chk-encryption')?.checked;
	document.getElementById('wrap-enc-key')?.classList.toggle('nx-cb-hidden', !on);
	refreshFolderPreview();
}

function refreshFolderPreview() {
	const box = document.getElementById('nx-cb-folder-preview');
	if (!box) return;
	const provider = getSelectedProvider();
	const enc = document.getElementById('chk-encryption')?.checked;
	const ext = enc ? '.tar.aes (+ .sha256)' : '.tar';
	let rootLabel = '';

	if (provider === 'gdrive') {
		const folderId = (document.getElementById('input-gdrive-folder')?.value || '').trim();
		const sub = (document.getElementById('input-remote-path-gdrive')?.value || '').trim().replace(/^\/+|\/+$/g, '');
		rootLabel = folderId
			? 'Google Drive / [Klasör ID]' + (sub ? '/' + sub : '')
			: 'Google Drive / ' + (sub || 'NexviaCP-Yedekler');
	} else {
		const bucket = (document.getElementById('input-bucket')?.value || 'nexvia-backups').trim();
		const sub = (document.getElementById('input-remote-path-object')?.value || '').trim().replace(/^\/+|\/+$/g, '');
		rootLabel = provider.toUpperCase() + '://' + bucket + (sub ? '/' + sub : '');
	}

	if (NX_CB_SCOPE_GLOBAL) {
		box.textContent =
			rootLabel + '/\n' +
			'├── kullanicilar/\n' +
			'│   ├── ornek__ornek-site.com/\n' +
			'│   │   ├── siteler.txt  (web, posta & veritabanı listesi)\n' +
			'│   │   └── ' + NX_CB_YM + '/\n' +
			'│   │       └── ornek.' + NX_CB_DATE + ext + '\n' +
			'└── sistem/\n' +
			'    └── docker-apps/' + NX_CB_YM + '/docker-apps-configs.' + NX_CB_DATE + (enc ? '.tar.gz.aes' : '.tar.gz');
	} else {
		box.textContent =
			rootLabel + '/\n' +
			'└── ' + NX_CB_SAMPLE_SLUG + '/\n' +
			'    ├── siteler.txt  (web, posta & veritabanı listeniz)\n' +
			'    └── ' + NX_CB_YM + '/\n' +
			'        └── ' + NX_CB_USER_PLAIN + '.' + NX_CB_DATE + ext;
	}
}

function togglePassVisibility(inputId) {
	const input = document.getElementById(inputId);
	if (!input) return;
	input.type = input.type === 'password' ? 'text' : 'password';
}

function generateRandomPass(inputId) {
	const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_@#$%';
	const arr = new Uint32Array(32);
	window.crypto.getRandomValues(arr);
	let pass = '';
	for (let i = 0; i < arr.length; i++) {
		pass += chars.charAt(arr[i] % chars.length);
	}
	const input = document.getElementById(inputId);
	if (input) {
		input.value = pass;
		input.type = 'text';
	}
}

document.addEventListener('DOMContentLoaded', () => {
	updateProviderFields(getSelectedProvider());
	setGdriveAuthMode(document.getElementById('gdrive-auth-mode-input')?.value || 'oauth');
	toggleEncryptionKeyField();

	<?php if ($cb_running): ?>
	// Poll background sync status every 4 seconds until finished
	const pollTimer = setInterval(async () => {
		try {
			const res = await fetch('/list/cloud-backup/?ajax=status&token=' + encodeURIComponent(NX_CB_TOKEN));
			if (!res.ok) return;
			const data = await res.json();
			const msgEl = document.getElementById('nx-cb-live-msg');
			const logEl = document.getElementById('nx-cb-log-tail');
			const titleEl = document.getElementById('nx-cb-live-title');
			const iconEl = document.getElementById('nx-cb-live-icon');
			if (msgEl && data.status?.message) msgEl.textContent = data.status.message + (data.status.updated ? ' (' + data.status.updated + ')' : '');
			if (logEl && data.log_tail) {
				logEl.textContent = data.log_tail;
				logEl.scrollTop = logEl.scrollHeight;
			}
			if (!data.running) {
				clearInterval(pollTimer);
				if (titleEl) titleEl.textContent = NX_CB_IS_TR ? 'Senkronizasyon Tamamlandı' : 'Synchronization Completed';
				if (iconEl) iconEl.className = data.status?.state === 'error' ? 'fas fa-circle-exclamation icon-red' : 'fas fa-circle-check icon-green';
				setTimeout(() => window.location.reload(), 1200);
			}
		} catch (e) {}
	}, 4000);
	<?php endif; ?>
});
</script>
