<?php
$nx_is_tr = (($_SESSION["language"] ?? "") === "tr" || ($_SESSION["LANGUAGE"] ?? "") === "tr");
$nx_tr = static function (string $en, string $tr) use ($nx_is_tr): string {
	return $nx_is_tr ? $tr : _($en);
};
$nx_ver = defined("NEXVIA_VERSION") ? NEXVIA_VERSION : ($_SESSION["VERSION"] ?? "2.2.0");
$nx_is_admin = (($_SESSION["userContext"] ?? "") === "admin");
$nx_is_impersonating = isset($_SESSION["look"]) && $_SESSION["look"] !== "";
$nx_admin_overview = $nx_is_admin && !$nx_is_impersonating;
$nx_protected_admin_look =
	$nx_is_admin &&
	($_SESSION["look"] ?? "") === "admin" &&
	($_SESSION["POLICY_SYSTEM_PROTECTED_ADMIN"] ?? "") === "yes";

if ($nx_is_impersonating) {
	$user_icon = "fa-binoculars";
} elseif ($nx_is_admin) {
	$user_icon = "fa-user-tie";
} else {
	$user_icon = "fa-user";
}

/* NexviaCP: aggregated admin-overview metrics + docker-app backed API services & databases
   (sidebar counters; cached per-session + direct cache-file read so normal
   page navigation never blocks on sudo/bash/python/docker) */
$nx_api_extra = 0;
$nx_db_extra = 0;
$nx_need_api_badge = $nx_admin_overview && !isset($panel[$user]["U_API_SERVICES"]);
$nx_need_db_badge =
	isset($_SESSION["DB_SYSTEM"]) &&
	!empty($_SESSION["DB_SYSTEM"]) &&
	($nx_admin_overview || ($panel[$user]["DATABASES"] ?? "0") != "0");

$nx_sc_key = $user . "|" . ($nx_admin_overview ? "1" : "0");
$nx_sc_now = time();
$nx_sc_cached = $_SESSION["_nx_sidebar_counts"][$nx_sc_key] ?? null;
$nx_sc_force =
	($_SERVER["REQUEST_METHOD"] ?? "GET") !== "GET" ||
	in_array($TAB, ["API_SERVICES", "API", "DB", "DOCKER"], true);
$nx_sc_fresh =
	!$nx_sc_force &&
	is_array($nx_sc_cached) &&
	($nx_sc_now - (int) ($nx_sc_cached["ts"] ?? 0)) < 60;

if ($nx_sc_fresh) {
	$nx_api_extra = (int) ($nx_sc_cached["api"] ?? 0);
	$nx_db_extra = (int) ($nx_sc_cached["db"] ?? 0);
} else {
	if ($nx_need_api_badge) {
		if (isset($GLOBALS["_nx_web_domain_apps"]) && is_array($GLOBALS["_nx_web_domain_apps"])) {
			$nx_api_extra = count($GLOBALS["_nx_web_domain_apps"]);
		} else {
			exec(HESTIA_CMD . "v-list-web-domain-apps --fast json 2>/dev/null", $nx_a_out, $nx_a_rc);
			if ($nx_a_rc === 0) {
				$nx_a = json_decode(implode("", $nx_a_out) ?: "[]", true);
				if (is_array($nx_a)) {
					$nx_api_extra = count($nx_a);
				}
			}
			unset($nx_a_out);
		}
	}
	if ($nx_need_db_badge) {
		$nx_d = null;
		if (isset($GLOBALS["_nx_docker_dbs"]) && is_array($GLOBALS["_nx_docker_dbs"])) {
			$nx_d = $GLOBALS["_nx_docker_dbs"];
		} else {
			$nx_db_cache_file = "/var/lib/hestia/nexvia-docker-db-cache.json";
			if (@is_readable($nx_db_cache_file)) {
				$nx_raw_db = @file_get_contents($nx_db_cache_file);
				if (is_string($nx_raw_db) && $nx_raw_db !== "") {
					$nx_decoded_db = json_decode($nx_raw_db, true);
					if (is_array($nx_decoded_db)) {
						$nx_d = $nx_decoded_db;
					}
				}
			}
			if ($nx_d === null) {
				exec(HESTIA_CMD . "v-list-docker-app-databases --cached json 2>/dev/null", $nx_d_out, $nx_d_rc);
				if ($nx_d_rc === 0) {
					$nx_decoded_db = json_decode(implode("", $nx_d_out) ?: "[]", true);
					if (is_array($nx_decoded_db)) {
						$nx_d = $nx_decoded_db;
					}
				}
				unset($nx_d_out);
			}
		}
		if (is_array($nx_d)) {
			foreach ($nx_d as $nx_one) {
				$nx_owners = array_map("trim", explode(",", (string) ($nx_one["OWNER"] ?? "")));
				if ($nx_admin_overview || in_array($user, $nx_owners, true)) {
					$nx_db_extra++;
				}
			}
		}
	}
	$_SESSION["_nx_sidebar_counts"][$nx_sc_key] = [
		"api" => $nx_api_extra,
		"db" => $nx_db_extra,
		"ts" => $nx_sc_now,
	];
}

// v-list-web-domain-apps already enumerates both standalone systemd units
// (hestia-app-*) and docker-app domains; do not double-count via glob().
$nx_api_total = isset($panel[$user]["U_API_SERVICES"])
	? (int) $panel[$user]["U_API_SERVICES"]
	: $nx_api_extra;

// Workspace sidebar counts + footer usage:
// - Admin overview (not impersonating): server-wide totals matching the aggregated list pages
// - Customer login or admin impersonating a customer: strictly that account's own counts/quotas
$nx_users_count = (int) ($panel[$user]["U_USERS"] ?? 0);
$nx_users_suspended = (int) ($panel[$user]["SUSPENDED_USERS"] ?? 0);
$nx_web_count = (int) ($panel[$user]["U_WEB_DOMAINS"] ?? 0);
$nx_dns_count = (int) ($panel[$user]["U_DNS_DOMAINS"] ?? 0);
$nx_mail_count = (int) ($panel[$user]["U_MAIL_DOMAINS"] ?? 0);
$nx_mail_accounts_count = (int) ($panel[$user]["U_MAIL_ACCOUNTS"] ?? 0);
$nx_db_base_count = (int) ($panel[$user]["U_DATABASES"] ?? 0);
$nx_cron_count = (int) ($panel[$user]["U_CRON_JOBS"] ?? 0);
$nx_backup_count = (int) ($panel[$user]["U_BACKUPS"] ?? 0);
$nx_disk_raw = $panel[$user]["U_DISK"] ?? 0;
$nx_bw_raw = $panel[$user]["U_BANDWIDTH"] ?? 0;

if ($nx_admin_overview) {
	$nx_ov_cached = $_SESSION["_nx_sidebar_overview"] ?? null;
	$nx_ov_force =
		($_SERVER["REQUEST_METHOD"] ?? "GET") !== "GET" ||
		isset($GLOBALS["_nx_all_users"]) ||
		in_array($TAB, ["USER", "WEB", "DNS", "MAIL", "DB", "CRON", "BACKUP", "STATS"], true);
	$nx_ov_fresh =
		!$nx_ov_force &&
		is_array($nx_ov_cached) &&
		($nx_sc_now - (int) ($nx_ov_cached["ts"] ?? 0)) < 30;

	if ($nx_ov_fresh) {
		$nx_ov = $nx_ov_cached;
	} else {
		$nx_all_users = null;
		if (isset($GLOBALS["_nx_all_users"]) && is_array($GLOBALS["_nx_all_users"])) {
			$nx_all_users = $GLOBALS["_nx_all_users"];
		} else {
			exec(HESTIA_CMD . "v-list-users json 2>/dev/null", $nx_u_out, $nx_u_rc);
			if ($nx_u_rc === 0) {
				$nx_u_dec = json_decode(implode("", $nx_u_out) ?: "[]", true);
				if (is_array($nx_u_dec)) {
					$nx_all_users = $nx_u_dec;
					$GLOBALS["_nx_all_users"] = $nx_all_users;
				}
			}
			unset($nx_u_out, $nx_u_rc);
		}
		$nx_ov = null;
		if (is_array($nx_all_users) && count($nx_all_users) > 0) {
			$hide_admin =
				($_SESSION["user"] ?? "") !== ($_SESSION["ROOT_USER"] ?? "admin") &&
				($_SESSION["POLICY_SYSTEM_HIDE_ADMIN"] ?? "") === "yes";
			$nx_ov = [
				"users" => 0,
				"suspended_users" => 0,
				"web" => 0,
				"dns" => 0,
				"mail" => 0,
				"mail_accounts" => 0,
				"db" => 0,
				"cron" => 0,
				"backups" => 0,
				"disk" => 0.0,
				"bw" => 0.0,
				"ts" => $nx_sc_now,
			];
			foreach ($nx_all_users as $nx_uname => $nx_uinfo) {
				if (!is_array($nx_uinfo)) {
					continue;
				}
				if (!($hide_admin && $nx_uname === ($_SESSION["ROOT_USER"] ?? "admin"))) {
					$nx_ov["users"]++;
					if (($nx_uinfo["SUSPENDED"] ?? "no") === "yes") {
						$nx_ov["suspended_users"]++;
					}
				}
				$nx_ov["web"] += (int) ($nx_uinfo["U_WEB_DOMAINS"] ?? 0);
				$nx_ov["dns"] += (int) ($nx_uinfo["U_DNS_DOMAINS"] ?? 0);
				$nx_ov["mail"] += (int) ($nx_uinfo["U_MAIL_DOMAINS"] ?? 0);
				$nx_ov["mail_accounts"] += (int) ($nx_uinfo["U_MAIL_ACCOUNTS"] ?? 0);
				$nx_ov["db"] += (int) ($nx_uinfo["U_DATABASES"] ?? 0);
				$nx_ov["cron"] += (int) ($nx_uinfo["U_CRON_JOBS"] ?? 0);
				$nx_ov["backups"] += (int) ($nx_uinfo["U_BACKUPS"] ?? 0);
				$nx_ov["disk"] += (float) ($nx_uinfo["U_DISK"] ?? 0);
				$nx_ov["bw"] += (float) ($nx_uinfo["U_BANDWIDTH"] ?? 0);
			}
			$_SESSION["_nx_sidebar_overview"] = $nx_ov;
		}
	}

	if (is_array($nx_ov)) {
		$nx_users_count = (int) $nx_ov["users"];
		$nx_users_suspended = (int) $nx_ov["suspended_users"];
		$nx_web_count = (int) $nx_ov["web"];
		$nx_dns_count = (int) $nx_ov["dns"];
		$nx_mail_count = (int) $nx_ov["mail"];
		$nx_mail_accounts_count = (int) $nx_ov["mail_accounts"];
		$nx_db_base_count = (int) $nx_ov["db"];
		$nx_cron_count = (int) $nx_ov["cron"];
		$nx_backup_count = (int) $nx_ov["backups"];
		$nx_disk_raw = $nx_ov["disk"];
		$nx_bw_raw = $nx_ov["bw"];
	} elseif (
		($_SESSION["user"] ?? "") !== ($_SESSION["ROOT_USER"] ?? "admin") &&
		($_SESSION["POLICY_SYSTEM_HIDE_ADMIN"] ?? "") === "yes"
	) {
		$nx_users_count = max(0, $nx_users_count - 1);
	}
}

$nx_db_total = $nx_db_base_count + $nx_db_extra;

$nx_disk_used = humanize_usage_size($nx_disk_raw) . " " . humanize_usage_measure($nx_disk_raw);
$nx_disk_quota =
	$nx_admin_overview ||
	($panel[$user]["DISK_QUOTA"] ?? "unlimited") == "unlimited" ||
	($panel[$user]["DISK_QUOTA"] ?? "0") == "0"
		? "∞"
		: humanize_usage_size($panel[$user]["DISK_QUOTA"]) . " " . humanize_usage_measure($panel[$user]["DISK_QUOTA"]);
$nx_bw_used = humanize_usage_size($nx_bw_raw) . " " . humanize_usage_measure($nx_bw_raw);
$nx_bw_quota =
	$nx_admin_overview ||
	($panel[$user]["BANDWIDTH"] ?? "unlimited") == "unlimited" ||
	($panel[$user]["BANDWIDTH"] ?? "0") == "0"
		? "∞"
		: humanize_usage_size($panel[$user]["BANDWIDTH"]) . " " . humanize_usage_measure($panel[$user]["BANDWIDTH"]);

/* Breadcrumb & standard list page header metadata */
$nx_uri = $_SERVER["REQUEST_URI"] ?? "/";
$nx_tab_meta = [
	"USER" => [_("Users"), "/list/user/", _("Users"), $nx_tr("Manage accounts, packages, and quotas", "Hesapları, paketleri ve kotaları yönetin")],
	"WEB" => [_("Web"), "/list/web/", _("Web Domains"), $nx_tr("Domains, SSL certificates, and web routing", "Alan adları, SSL sertifikaları ve web yönlendirme")],
	"DEPLOY" => [$nx_tr("Deploy", "Yayınla"), "/list/deploy/", $nx_tr("Deployments", "Yayınlama"), $nx_tr("Connect GitHub repositories, builds, environment variables, and SSL", "GitHub depoları, derlemeler, ortam değişkenleri ve SSL yönetimi")],
	"DNS" => [_("DNS"), "/list/dns/", _("DNS Zones"), $nx_tr("DNS zones and authoritative records", "DNS bölgeleri ve kayıt yönetimi")],
	"MAIL" => [_("Mail"), "/list/mail/", _("Mail Domains"), $nx_tr("Mail domains, accounts, and anti-spam settings", "Posta alan adları, hesaplar ve yönlendirmeler")],
	"DB" => [_("Databases"), "/list/db/", _("Databases"), $nx_tr("Database instances and user credentials", "Veritabanları ve erişim bilgileri")],
	"CRON" => [_("Cron"), "/list/cron/", _("Cron Jobs"), $nx_tr("Scheduled tasks and background automation", "Zamanlanmış görevler ve otomasyon")],
	"BACKUP" => [_("Backups"), "/list/backup/", _("Backups"), $nx_tr("Archives, snapshots, and restore points", "Yedekler ve geri yükleme noktaları")],
	"API_SERVICES" => [_("API"), "/list/api/", $nx_tr("API & Backend Services", "API & Arka Plan Servisleri"), $nx_tr("Standalone backend services and runtime ports", "Bağımsız API servisleri ve çalışma portları")],
	"API" => [_("API"), "/list/api/", $nx_tr("API & Backend Services", "API & Arka Plan Servisleri"), $nx_tr("Standalone backend services and runtime ports", "Bağımsız API servisleri ve çalışma portları")],
	"DOCKER" => [_("Docker"), "/list/docker/", $nx_tr("Docker Manager", "Docker Yönetimi"), $nx_tr("Containers, stacks, and runtime orchestration", "Konteynerler ve servis orkestrasyonu")],
	"AUTOPILOT" => [$nx_tr("Autopilot Center", "Otopilot Merkezi"), "/list/autopilot/", $nx_tr("Smart Autopilot Control Center", "Akıllı Otopilot Kontrol Merkezi"), $nx_tr("Unified autonomous security, self-healing, resource governance, anomalies & operations", "Tek çatı altında oto-güvenlik, oto-onarım, akıllı kaynak, anomali ve operasyon yönetimi")],
	"RESOURCES" => [$nx_tr("Resources", "Kaynaklar"), "/list/autopilot/?tab=resources", $nx_tr("Resource Governance", "Kaynak Yönetimi"), $nx_tr("Live CPU/RAM monitoring and per-domain limits", "Anlık CPU/RAM izleme ve domain kaynak limitleri")],
	"GOVERNANCE" => [$nx_tr("Resources", "Kaynaklar"), "/list/resources/", $nx_tr("Resource Governance", "Kaynak Yönetimi"), $nx_tr("Live CPU/RAM monitoring and per-domain limits", "Anlık CPU/RAM izleme ve domain kaynak limitleri")],
	"CACHE" => [$nx_tr("Cache", "Önbellek"), "/list/cache/", $nx_tr("Cache & Performance", "Önbellek & Performans"), $nx_tr("Redis isolation, Nginx microcache, and SQL query insights", "Redis izolasyonu, Nginx önbelleği ve yavaş SQL analizi")],
	"PERFORMANCE" => [$nx_tr("Cache", "Önbellek"), "/list/cache/", $nx_tr("Cache & Performance", "Önbellek & Performans"), $nx_tr("Redis isolation, Nginx microcache, and SQL query insights", "Redis izolasyonu, Nginx önbelleği ve yavaş SQL analizi")],
	"WAF" => [$nx_tr("Security", "Güvenlik"), "/list/waf/", $nx_tr("Threat Shield & WAF", "Güvenlik & WAF"), $nx_tr("Web application firewall, malware scanning, and GeoIP rules", "WAF koruması, zararlı kod taraması ve GeoIP kuralları")],
	"SECURITY" => [$nx_tr("Security", "Güvenlik"), "/list/waf/", $nx_tr("Threat Shield & WAF", "Güvenlik & WAF"), $nx_tr("Web application firewall, malware scanning, and GeoIP rules", "WAF koruması, zararlı kod taraması ve GeoIP kuralları")],
	"THREATS" => [$nx_tr("Security", "Güvenlik"), "/list/waf/", $nx_tr("Threat Shield & WAF", "Güvenlik & WAF"), $nx_tr("Web application firewall, malware scanning, and GeoIP rules", "WAF koruması, zararlı kod taraması ve GeoIP kuralları")],
	"AI_HEALING" => [$nx_tr("AI Healing", "AI Onarım"), "/list/ai-healing/", $nx_tr("AI Ops & Self-Healing", "AI Ops & Oto-Onarım"), $nx_tr("Automated anomaly remediation and incident notifications", "Otomatik arıza tespiti, oto-onarım ve bildirim merkezi")],
	"HEALING" => [$nx_tr("AI Healing", "AI Onarım"), "/list/ai-healing/", $nx_tr("AI Ops & Self-Healing", "AI Ops & Oto-Onarım"), $nx_tr("Automated anomaly remediation and incident notifications", "Otomatik arıza tespiti, oto-onarım ve bildirim merkezi")],
	"TEMPLATES" => [$nx_tr("Templates", "Şablonlar"), "/list/templates/", $nx_tr("Web & Proxy Templates", "Web & Proxy Şablonları"), ""],
	"GITHUB" => ["GitHub & CI/CD", "/edit/server/github/", "GitHub & CI/CD", ""],
	"ANOMALIES" => [$nx_tr("Anomalies", "Anomali İzleme"), "/list/anomalies/", $nx_tr("Domain Anomaly Monitor", "Domain Anomali İzleme"), $nx_tr("Traffic spikes, HTTP error bursts, and uptime anomalies", "Trafik sıçramaları, HTTP hata patlamaları ve anomali takibi")],
	"HEALTH" => [$nx_tr("Health", "Sağlık"), "/list/health/", $nx_tr("Health & Certificates", "Sağlık ve Sertifikalar"), $nx_tr("Endpoint availability checks and SSL expiry monitoring", "Servis sağlığı, erişilebilirlik ve SSL sertifika takibi")],
	"NOTIFY" => [$nx_tr("Notifications", "Bildirim Kanalları"), "/list/notify/", $nx_tr("Notification Channels", "Bildirim Kanalları"), $nx_tr("SMTP, Telegram, Slack, and webhook alert routing", "E-posta, Telegram, Slack ve webhook bildirim kanalları")],
	"DOMAIN_EXPIRY" => [$nx_tr("Expirations", "Domain Süreleri"), "/list/domain-expiry/", $nx_tr("Domain Expirations", "Domain Süreleri"), ""],
	"CVES" => [$nx_tr("CVE Scan", "CVE Taraması"), "/list/cves/", $nx_tr("Security & CVE Scan", "Güvenlik ve CVE Taraması"), $nx_tr("System package vulnerability audit and patch posture", "Sistem paket güvenlik açığı taraması ve yama durumu")],
	"MAINTENANCE" => [$nx_tr("Maintenance", "Sistem Bakımı"), "/list/maintenance/", $nx_tr("System Maintenance", "Sistem Bakımı"), $nx_tr("Cleanup tasks, log rotation, and service diagnostics", "Temizlik görevleri, günlük döndürme ve sistem tanılama")],
	"MAIL_QUEUE" => [$nx_tr("Mail Queue", "Mail Kuyruğu"), "/list/mail_queue/", $nx_tr("Mail Queue", "Mail Kuyruğu"), $nx_tr("Deferred outbound mail queue inspection and delivery", "Bekleyen giden e-posta kuyruğu ve teslimat yönetimi")],
	"API_AUDIT" => [$nx_tr("API Audit", "API Denetimi"), "/list/api-audit/", $nx_tr("API Audit", "API Denetimi"), $nx_tr("Access keys, rate limits, and API request history", "Erişim anahtarları, hız limitleri ve API istek geçmişi")],
	"SERVERS" => [$nx_tr("Remote Servers", "Uzak Sunucular"), "/list/servers/", $nx_tr("Remote Servers", "Uzak Sunucular"), $nx_tr("Connected cluster nodes and remote management", "Bağlı sunucu düğümleri ve uzak yönetim")],
	"SERVER" => [_("Server"), "/list/server/", _("Server Settings"), $nx_tr("Services, system info, and configuration", "Servisler, sistem durumu ve yapılandırma")],
	"IP" => [_("IP"), "/list/ip/", _("IP Addresses"), $nx_tr("Network interfaces and assigned IPs", "Ağ arayüzleri ve IP adresleri")],
	"FIREWALL" => [_("Firewall"), "/list/firewall/", _("Firewall"), $nx_tr("Network rules, fail2ban, and IP sets", "Güvenlik duvarı kuralları ve yasaklı IP listeleri")],
	"RRD" => [_("Graphs"), "/list/rrd/", _("Graphs"), $nx_tr("System resource telemetry", "Sistem kaynak grafikleri")],
	"PACKAGE" => [_("Packages"), "/list/package/", _("Packages"), $nx_tr("Hosting plans and resource limits", "Barındırma paketleri ve limitler")],
	"STATS" => [_("Statistics"), "/list/stats/", _("Statistics"), $nx_tr("Monthly disk, bandwidth, and service usage", "Aylık disk, trafik ve servis kullanımı")],
	"LOG" => [_("Logs"), "/list/log/", _("Logs"), $nx_tr("Audit trail and account activity", "Denetim kayıtları ve hesap hareketleri")],
	"LOG_SEARCH" => [$nx_tr("Log Search", "Log Arama"), "/list/log-search/", $nx_tr("Log Search", "Log Arama"), ""],
	"DEMO" => [$nx_tr("Demo Sites", "Demo Siteler"), "/list/demo/", $nx_tr("Demo Sites", "Demo Siteler"), ""],
	"FM" => [_("File manager"), "/fm/", _("File manager"), ""],
	"TERMINAL" => [_("Web terminal"), "/list/terminal/", _("Web terminal"), ""],
	"SEARCH" => [_("Search"), "/search/", _("Search Results"), $nx_tr("Matching resources across your account", "Hesabınızdaki eşleşen kaynaklar")],
	"UPDATES" => [_("Updates"), "/list/updates/", _("Updates"), $nx_tr("System package versions and updates", "Sistem paket sürümleri ve güncellemeler")],
];

$nx_cur_meta = $nx_tab_meta[$TAB] ?? [ucfirst(strtolower((string) $TAB)), "/", ucfirst(strtolower((string) $TAB)), ""];
$nx_section_label = $nx_cur_meta[0];
$nx_section_href = $nx_cur_meta[1];
$nx_page_title = $nx_cur_meta[2];
$nx_page_subtitle = $nx_cur_meta[3];

$nx_sub_context = "";
foreach (["domain", "app", "backup", "database", "service", "user", "package", "ip", "q"] as $nx_param) {
	if (!empty($_GET[$nx_param]) && is_string($_GET[$nx_param])) {
		$nx_sub_context = trim($_GET[$nx_param]);
		break;
	}
}

/* Specific sub-view title refinement (e.g., Mail Accounts for a domain, DNS Records for a domain) */
if ($TAB === "MAIL" && !empty($_GET["domain"])) {
	if (isset($_GET["dns"])) {
		$nx_page_title = _("DNS Records");
		$nx_page_subtitle = $_GET["domain"];
	} else {
		$nx_page_title = $_GET["domain"];
		$nx_page_subtitle = $nx_tr("Mail accounts, quotas, and forwarding", "Posta hesapları, kotalar ve yönlendirmeler");
	}
} elseif ($TAB === "DNS" && !empty($_GET["domain"])) {
	$nx_page_title = $_GET["domain"];
	$nx_page_subtitle = $nx_tr("DNS records for this zone", "Bu bölgeye ait DNS kayıtları");
} elseif ($TAB === "BACKUP" && !empty($_GET["backup"])) {
	$nx_page_title = $_GET["backup"];
	$nx_page_subtitle = $nx_tr("Backup contents and selective restore", "Yedek içeriği ve seçici geri yükleme");
}

$nx_std_list_tabs = [
	"USER",
	"WEB",
	"DNS",
	"MAIL",
	"DB",
	"CRON",
	"BACKUP",
	"PACKAGE",
	"IP",
	"FIREWALL",
	"SERVER",
	"RRD",
	"STATS",
	"LOG",
	"LOG_SEARCH",
	"SEARCH",
	"API_SERVICES",
	"API",
	"UPDATES",
	"AUTOPILOT",
	"RESOURCES",
	"GOVERNANCE",
	"WAF",
	"SECURITY",
	"THREATS",
	"CACHE",
	"PERFORMANCE",
	"AI_HEALING",
	"HEALING",
	"HEALTH",
	"ANOMALIES",
	"CVES",
	"MAIL_QUEUE",
	"API_AUDIT",
	"NOTIFY",
	"MAINTENANCE",
	"SERVERS",
];
$nx_is_list_route = strpos($nx_uri, "/list/") === 0 || strpos($nx_uri, "/search/") === 0;
$nx_is_docker_list = ($TAB === "DOCKER" && empty($_GET["app"]));
$nx_show_page_head =
	$nx_is_list_route &&
	(in_array($TAB, $nx_std_list_tabs, true) || $nx_is_docker_list) &&
	strpos($nx_uri, "/list/cloud-backup") !== 0 &&
	strpos($nx_uri, "/list/logs") !== 0;

$nx_user_initial = strtoupper(substr((string) $user, 0, 1) ?: "N");
$nx_is_github_active = $TAB == "GITHUB" || ($TAB == "SERVER" && strpos($nx_uri, "/edit/server/github") !== false);
?>
<div id="token" token="<?= $_SESSION["token"] ?>"></div>
<script>
try {
	if (window.innerWidth >= 1024 && localStorage.getItem('nx_sidebar_collapsed') === '1') {
		document.documentElement.classList.add('nx-sidebar-collapsed');
	}
} catch (e) {}
</script>

<!-- Mobile Sidebar Backdrop -->
<div class="nx-sidebar-backdrop" data-close-sidebar hidden></div>

<!-- Persistent Collapsible Left Sidebar -->
<aside id="nx-sidebar" class="nx-sidebar" aria-label="<?= $nx_tr("Primary Navigation", "Ana Navigasyon") ?>">

	<!-- Brand Header -->
	<div class="nx-sidebar-brand">
		<a href="/" class="nx-brand-link" title="<?= htmlentities($_SESSION["APP_NAME"]) ?>">
			<img src="/images/logo.webp" alt="<?= htmlentities($_SESSION["APP_NAME"]) ?>" width="24" height="24">
			<span class="nx-brand-name">Nexvia</span>
			<span class="nx-brand-ver">v<?= tohtml($nx_ver) ?></span>
		</a>
		<button type="button" class="nx-sidebar-close-mobile" data-close-sidebar aria-label="<?= $nx_tr("Close menu", "Menüyü kapat") ?>">
			<i class="fas fa-xmark"></i>
		</button>
	</div>

	<!-- Sidebar Search / Command Palette Trigger -->
	<div class="nx-sidebar-search">
		<button
			type="button"
			class="nx-cmd-trigger"
			data-open-cmd-palette
			title="<?= $nx_tr("Search (Ctrl+K / ⌘K)", "Ara (Ctrl+K / ⌘K)") ?>"
		>
			<i class="fas fa-magnifying-glass"></i>
			<span class="nx-cmd-trigger-text"><?= $nx_tr("Search", "Ara") ?></span>
			<kbd class="nx-kbd">⌘K</kbd>
		</button>
	</div>

	<!-- Grouped Navigation (keeps .main-menu & .main-menu-item on Workspace for keyboard shortcuts 1-7) -->
	<nav class="nx-sidebar-nav main-menu" aria-label="<?= $nx_tr("Sidebar Navigation", "Kenar Çubuğu Menüsü") ?>">

		<!-- Group 1: Workspace -->
		<div class="nx-nav-group" data-group-label="<?= $nx_tr("Workspace", "Çalışma Alanı") ?>">
			<div class="nx-nav-group-title"><?= $nx_tr("Workspace", "Çalışma Alanı") ?></div>
			<ul class="nx-nav-list main-menu-list">

				<!-- 1. Users -->
				<?php if ($nx_admin_overview) { ?>
					<li class="nx-nav-item main-menu-item">
						<a
							class="nx-nav-link main-menu-item-link <?php if ($TAB === "USER") { echo "active"; } ?>"
							href="/list/user/"
							title="<?= _("Users") ?>: <?= $nx_users_count ?> · <?= _("Suspended") ?>: <?= $nx_users_suspended ?>"
							<?= $TAB === "USER" ? 'aria-current="page"' : "" ?>
						>
							<i class="fas fa-users nx-nav-icon"></i>
							<span class="nx-nav-label main-menu-item-label"><?= _("Users") ?></span>
							<span class="nx-nav-badge"><?= htmlspecialchars((string) $nx_users_count) ?></span>
						</a>
					</li>
				<?php } ?>

				<!-- 2. Web -->
				<?php if (isset($_SESSION["WEB_SYSTEM"]) && !empty($_SESSION["WEB_SYSTEM"])) { ?>
					<?php if ($nx_admin_overview || ($panel[$user]["WEB_DOMAINS"] ?? "0") != "0") { ?>
						<li class="nx-nav-item main-menu-item">
							<a
								class="nx-nav-link main-menu-item-link <?php if ($TAB == "WEB") { echo "active"; } ?>"
								href="/list/web/"
								title="<?= _("Web Domains") ?>: <?= $nx_web_count ?><?= $nx_admin_overview ? "" : " / " . (($panel[$user]["WEB_DOMAINS"] ?? "") == "unlimited" ? "∞" : ($panel[$user]["WEB_DOMAINS"] ?? "0")) ?>"
								<?= $TAB == "WEB" ? 'aria-current="page"' : "" ?>
							>
								<i class="fas fa-globe nx-nav-icon"></i>
								<span class="nx-nav-label main-menu-item-label"><?= _("Web") ?></span>
								<span class="nx-nav-badge"><?= htmlspecialchars((string) $nx_web_count) ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

				<!-- 3. DNS -->
				<?php if (isset($_SESSION["DNS_SYSTEM"]) && !empty($_SESSION["DNS_SYSTEM"]) && $_SESSION["DNS_SYSTEM"] !== "no") { ?>
					<?php if ($nx_admin_overview || ($panel[$user]["DNS_DOMAINS"] ?? "0") != "0") { ?>
						<li class="nx-nav-item main-menu-item">
							<a
								class="nx-nav-link main-menu-item-link <?php if ($TAB == "DNS") { echo "active"; } ?>"
								href="/list/dns/"
								title="<?= _("DNS") ?>: <?= $nx_dns_count ?><?= $nx_admin_overview ? "" : " / " . (($panel[$user]["DNS_DOMAINS"] ?? "") == "unlimited" ? "∞" : ($panel[$user]["DNS_DOMAINS"] ?? "0")) ?>"
								<?= $TAB == "DNS" ? 'aria-current="page"' : "" ?>
							>
								<i class="fas fa-book-atlas nx-nav-icon"></i>
								<span class="nx-nav-label main-menu-item-label"><?= _("DNS") ?></span>
								<span class="nx-nav-badge"><?= htmlspecialchars((string) $nx_dns_count) ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

				<!-- 4. Mail -->
				<?php if (isset($_SESSION["MAIL_SYSTEM"]) && !empty($_SESSION["MAIL_SYSTEM"])) { ?>
					<?php if ($nx_admin_overview || ($panel[$user]["MAIL_DOMAINS"] ?? "0") != "0") { ?>
						<li class="nx-nav-item main-menu-item">
							<a
								class="nx-nav-link main-menu-item-link <?php if ($TAB == "MAIL") { echo "active"; } ?>"
								href="/list/mail/"
								title="<?= _("Mail") ?>: <?= $nx_mail_count ?> · <?= _("Accounts") ?>: <?= $nx_mail_accounts_count ?>"
								<?= $TAB == "MAIL" ? 'aria-current="page"' : "" ?>
							>
								<i class="fas fa-envelope nx-nav-icon"></i>
								<span class="nx-nav-label main-menu-item-label"><?= _("Mail") ?></span>
								<span class="nx-nav-badge"><?= htmlspecialchars((string) $nx_mail_count) ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

				<!-- 5. Databases -->
				<?php if (isset($_SESSION["DB_SYSTEM"]) && !empty($_SESSION["DB_SYSTEM"])) { ?>
					<?php if ($nx_admin_overview || ($panel[$user]["DATABASES"] ?? "0") != "0") { ?>
						<li class="nx-nav-item main-menu-item">
							<a
								class="nx-nav-link main-menu-item-link <?php if ($TAB == "DB") { echo "active"; } ?>"
								href="/list/db/"
								title="<?= _("Databases") ?>: <?= $nx_db_total ?>"
								<?= $TAB == "DB" ? 'aria-current="page"' : "" ?>
							>
								<i class="fas fa-database nx-nav-icon"></i>
								<span class="nx-nav-label main-menu-item-label"><?= _("Databases") ?></span>
								<span class="nx-nav-badge"><?= htmlspecialchars((string) $nx_db_total) ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

				<!-- 6. Cron -->
				<?php if (isset($_SESSION["CRON_SYSTEM"]) && !empty($_SESSION["CRON_SYSTEM"])) { ?>
					<?php if ($nx_admin_overview || ($panel[$user]["CRON_JOBS"] ?? "0") != "0") { ?>
						<li class="nx-nav-item main-menu-item">
							<a
								class="nx-nav-link main-menu-item-link <?php if ($TAB == "CRON") { echo "active"; } ?>"
								href="/list/cron/"
								title="<?= _("Cron Jobs") ?>: <?= $nx_cron_count ?>"
								<?= $TAB == "CRON" ? 'aria-current="page"' : "" ?>
							>
								<i class="fas fa-clock nx-nav-icon"></i>
								<span class="nx-nav-label main-menu-item-label"><?= _("Cron") ?></span>
								<span class="nx-nav-badge"><?= htmlspecialchars((string) $nx_cron_count) ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

				<!-- 7. Backups -->
				<?php if (isset($_SESSION["BACKUP_SYSTEM"]) && !empty($_SESSION["BACKUP_SYSTEM"])) { ?>
					<?php if ($nx_admin_overview || ($panel[$user]["BACKUPS"] ?? "0") != "0" || ($panel[$user]["U_BACKUPS"] ?? "0") != "0" || ($panel[$user]["BACKUPS_INCREMENTAL"] ?? "no") == "yes") { ?>
						<li class="nx-nav-item main-menu-item">
							<a
								class="nx-nav-link main-menu-item-link <?php if ($TAB == "BACKUP") { echo "active"; } ?>"
								href="/list/backup/"
								title="<?= _("Backups") ?>: <?= $nx_backup_count ?><?= $nx_admin_overview ? "" : " / " . (($panel[$user]["BACKUPS"] ?? "") == "unlimited" ? "∞" : ($panel[$user]["BACKUPS"] ?? "0")) ?>"
								<?= $TAB == "BACKUP" ? 'aria-current="page"' : "" ?>
							>
								<i class="fas fa-box-archive nx-nav-icon"></i>
								<span class="nx-nav-label main-menu-item-label"><?= _("Backups") ?></span>
								<span class="nx-nav-badge"><?= htmlspecialchars((string) $nx_backup_count) ?><?= $nx_admin_overview || ($panel[$user]["BACKUPS"] ?? "") == "unlimited" ? "" : "/" . htmlspecialchars((string) ($panel[$user]["BACKUPS"] ?? "0")) ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

			</ul>
		</div>

		<!-- Group 2: Tools -->
		<div class="nx-nav-group" data-group-label="<?= $nx_tr("Tools", "Araçlar") ?>">
			<div class="nx-nav-group-title"><?= $nx_tr("Tools", "Araçlar") ?></div>
			<ul class="nx-nav-list">

				<!-- Deploy (customers & admins) -->
				<?php if (isset($_SESSION["WEB_SYSTEM"]) && !empty($_SESSION["WEB_SYSTEM"]) && ($nx_admin_overview || ($panel[$user]["WEB_DOMAINS"] ?? "0") != "0")) { ?>
					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "DEPLOY") { echo "active"; } ?>" href="/list/deploy/" title="<?= $nx_tr("Deploy", "Yayınla") ?>" <?= $TAB == "DEPLOY" ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-rocket nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("Deploy", "Yayınla") ?></span>
						</a>
					</li>
				<?php } ?>

				<!-- File Manager -->
				<?php if (isset($_SESSION["FILE_MANAGER"]) && !empty($_SESSION["FILE_MANAGER"]) && $_SESSION["FILE_MANAGER"] == "true") { ?>
					<?php if (!$nx_protected_admin_look) { ?>
						<li class="nx-nav-item">
							<a class="nx-nav-link <?php if ($TAB == "FM") { echo "active"; } ?>" href="/fm/" title="<?= _("File manager") ?>" <?= $TAB == "FM" ? 'aria-current="page"' : "" ?>>
								<i class="fas fa-folder-open nx-nav-icon"></i>
								<span class="nx-nav-label"><?= _("File manager") ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

				<!-- Web Terminal -->
				<?php if (isset($_SESSION["WEB_TERMINAL"]) && !empty($_SESSION["WEB_TERMINAL"]) && $_SESSION["WEB_TERMINAL"] == "true") { ?>
					<?php if (!$nx_protected_admin_look && ($_SESSION["login_shell"] ?? "") != "nologin" && empty($_SESSION["NEXVIA_READ_ONLY"])) { ?>
						<li class="nx-nav-item">
							<a class="nx-nav-link <?php if ($TAB == "TERMINAL") { echo "active"; } ?>" href="/list/terminal/" title="<?= _("Web terminal") ?>" <?= $TAB == "TERMINAL" ? 'aria-current="page"' : "" ?>>
								<i class="fas fa-terminal nx-nav-icon"></i>
								<span class="nx-nav-label"><?= _("Web terminal") ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

				<!-- Log Search -->
				<li class="nx-nav-item">
					<a class="nx-nav-link <?php if ($TAB == "LOG_SEARCH") { echo "active"; } ?>" href="/list/log-search/" title="<?= $nx_tr("Log Search", "Log Arama") ?>" <?= $TAB == "LOG_SEARCH" ? 'aria-current="page"' : "" ?>>
						<i class="fas fa-file-lines nx-nav-icon"></i>
						<span class="nx-nav-label"><?= $nx_tr("Log Search", "Log Arama") ?></span>
					</a>
				</li>

				<!-- Demo Sites (admin overview only) -->
				<?php if ($nx_admin_overview) { ?>
					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "DEMO") { echo "active"; } ?>" href="/list/demo/" title="<?= $nx_tr("Demo Sites", "Demo Siteler") ?>" <?= $TAB == "DEMO" ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-flask nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("Demo Sites", "Demo Siteler") ?></span>
						</a>
					</li>
				<?php } ?>

				<!-- Statistics -->
				<li class="nx-nav-item">
					<a class="nx-nav-link <?php if ($TAB == "STATS") { echo "active"; } ?>" href="/list/stats/" title="<?= _("Statistics") ?>" <?= $TAB == "STATS" ? 'aria-current="page"' : "" ?>>
						<i class="fas fa-chart-line nx-nav-icon"></i>
						<span class="nx-nav-label"><?= _("Statistics") ?></span>
					</a>
				</li>

				<?php if (!$nx_protected_admin_look) { ?>
					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "LOG" && strpos($nx_uri, "/list/logs") !== 0) { echo "active"; } ?>" href="/list/log/" title="<?= _("Logs") ?>" <?= ($TAB == "LOG" && strpos($nx_uri, "/list/logs") !== 0) ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-clock-rotate-left nx-nav-icon"></i>
							<span class="nx-nav-label"><?= _("Logs") ?></span>
						</a>
					</li>
					<?php if (isset($_SESSION["WEB_SYSTEM"]) && !empty($_SESSION["WEB_SYSTEM"]) && ($nx_admin_overview || ($panel[$user]["WEB_DOMAINS"] ?? "0") != "0")) { ?>
						<li class="nx-nav-item">
							<a class="nx-nav-link <?php if (strpos($nx_uri, "/list/logs") === 0) { echo "active"; } ?>" href="/list/logs/" title="<?= $nx_tr("Live Stream Logs", "Canlı Günlük Akışı") ?>" <?= strpos($nx_uri, "/list/logs") === 0 ? 'aria-current="page"' : "" ?>>
								<i class="fas fa-wave-square nx-nav-icon"></i>
								<span class="nx-nav-label"><?= $nx_tr("Live Logs", "Canlı Loglar") ?></span>
							</a>
						</li>
					<?php } ?>
				<?php } ?>

			</ul>
		</div>

		<!-- Group 3: Infrastructure (Admin Overview Only) -->
		<?php if ($nx_admin_overview) { ?>
			<div class="nx-nav-group" data-group-label="<?= $nx_tr("Infrastructure", "Altyapı") ?>">
				<div class="nx-nav-group-title"><?= $nx_tr("Infrastructure", "Altyapı") ?></div>
				<ul class="nx-nav-list">

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "API_SERVICES" || $TAB == "API") { echo "active"; } ?>" href="/list/api/" title="<?= $nx_tr("API & Backend Services", "API ve Arka Plan Servisleri") ?>" <?= ($TAB == "API_SERVICES" || $TAB == "API") ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-bolt nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("API Services", "API Servisleri") ?></span>
							<span class="nx-nav-badge"><?= htmlspecialchars((string) $nx_api_total) ?></span>
						</a>
					</li>

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "DOCKER") { echo "active"; } ?>" href="/list/docker/" title="<?= _("Docker Manager (Portainer)") ?>" <?= $TAB == "DOCKER" ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-cubes nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("Docker", "Docker") ?></span>
						</a>
					</li>

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "SERVERS") { echo "active"; } ?>" href="/list/servers/" title="<?= $nx_tr("Remote Servers", "Uzak Sunucular") ?>" <?= $TAB == "SERVERS" ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-server nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("Remote Servers", "Uzak Sunucular") ?></span>
						</a>
					</li>

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "CACHE" || $TAB == "PERFORMANCE") { echo "active"; } ?>" href="/list/cache/" title="<?= $nx_tr("Cache & Performance Optimizer", "Önbellek & Performans") ?>" <?= ($TAB == "CACHE" || $TAB == "PERFORMANCE") ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-gauge-high nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("Cache", "Önbellek") ?></span>
						</a>
					</li>

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "TEMPLATES") { echo "active"; } ?>" href="/list/templates/" title="<?= $nx_tr("Web & Proxy Templates", "Web & Proxy Şablonları") ?>" <?= $TAB == "TEMPLATES" ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-layer-group nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("Templates", "Şablonlar") ?></span>
						</a>
					</li>

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($nx_is_github_active) { echo "active"; } ?>" href="/edit/server/github/" title="<?= $nx_tr("GitHub & CI/CD Integration", "GitHub & CI/CD Entegrasyonu") ?>" <?= $nx_is_github_active ? 'aria-current="page"' : "" ?>>
							<i class="fab fa-github nx-nav-icon"></i>
							<span class="nx-nav-label">GitHub & CI/CD</span>
						</a>
					</li>

				</ul>
			</div>

			<!-- Group 4: Manage & Autonomous Control (Admin Only) -->
			<div class="nx-nav-group" data-group-label="<?= $nx_tr("Manage", "Yönetim") ?>">
				<div class="nx-nav-group-title"><?= $nx_tr("Manage", "Yönetim") ?></div>
				<ul class="nx-nav-list">
					<?php
					$nx_autopilot_tabs = ["AUTOPILOT", "WAF", "SECURITY", "THREATS", "AI_HEALING", "HEALING", "HEALTH", "ANOMALIES", "CVES", "NOTIFY", "MAINTENANCE", "RESOURCES", "GOVERNANCE"];
					$nx_is_autopilot_active = in_array($TAB, $nx_autopilot_tabs, true);
					?>
					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($nx_is_autopilot_active) { echo "active"; } ?>" href="/list/autopilot/" title="<?= $nx_tr("Smart Autopilot Control Center (Security, Healing, Resources, Anomalies, Ops)", "Akıllı Otopilot Kontrol Merkezi (Güvenlik, Onarım, Kaynak, Anomali, Bakım)") ?>" <?= $nx_is_autopilot_active ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-radar nx-nav-icon fa-shield-halved"></i>
							<span class="nx-nav-label"><?= $nx_tr("Autopilot Center", "Otopilot Merkezi") ?></span>
						</a>
					</li>

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "DOMAIN_EXPIRY") { echo "active"; } ?>" href="/list/domain-expiry/" title="<?= $nx_tr("Domain Validity & Expiry", "Domain Süreleri") ?>" <?= $TAB == "DOMAIN_EXPIRY" ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-hourglass-half nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("Expirations", "Domain Süreleri") ?></span>
						</a>
					</li>

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "MAIL_QUEUE") { echo "active"; } ?>" href="/list/mail_queue/" title="<?= $nx_tr("Mail Queue", "Mail Kuyruğu") ?>" <?= $TAB == "MAIL_QUEUE" ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-inbox nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("Mail Queue", "Mail Kuyruğu") ?></span>
						</a>
					</li>

					<li class="nx-nav-item">
						<a class="nx-nav-link <?php if ($TAB == "API_AUDIT") { echo "active"; } ?>" href="/list/api-audit/" title="<?= $nx_tr("API Audit", "API Denetimi") ?>" <?= $TAB == "API_AUDIT" ? 'aria-current="page"' : "" ?>>
							<i class="fas fa-key nx-nav-icon"></i>
							<span class="nx-nav-label"><?= $nx_tr("API Audit", "API Denetimi") ?></span>
						</a>
					</li>

					<?php if (($_SESSION["POLICY_SYSTEM_HIDE_SERVICES"] !== "yes" || $_SESSION["user"] === ($_SESSION["ROOT_USER"] ?? "admin")) && !$nx_is_impersonating) { ?>
						<li class="nx-nav-item">
							<a class="nx-nav-link <?php if (in_array($TAB, ["SERVER", "IP", "RRD", "FIREWALL"]) && !$nx_is_github_active) { echo "active"; } ?>" href="/list/server/" title="<?= _("Server settings") ?>" <?= (in_array($TAB, ["SERVER", "IP", "RRD", "FIREWALL"]) && !$nx_is_github_active) ? 'aria-current="page"' : "" ?>>
								<i class="fas fa-gear nx-nav-icon"></i>
								<span class="nx-nav-label"><?= _("Server settings") ?></span>
							</a>
						</li>
					<?php } ?>

				</ul>
			</div>
		<?php } ?>

	</nav>

	<!-- Sidebar Footer: Compact Quota + User Pill + Logout + Collapse Toggle -->
	<div class="nx-sidebar-footer">
		<div class="nx-sidebar-usage" title="<?= _("Disk") ?>: <?= tohtml($nx_disk_used) ?> / <?= tohtml($nx_disk_quota) ?> · <?= _("Bandwidth") ?>: <?= tohtml($nx_bw_used) ?> / <?= tohtml($nx_bw_quota) ?>">
			<span class="nx-usage-chip">
				<i class="fas fa-hard-drive"></i>
				<span><strong><?= tohtml($nx_disk_used) ?></strong> <span class="nx-usage-dim">/ <?= tohtml($nx_disk_quota) ?></span></span>
			</span>
			<span class="nx-usage-chip">
				<i class="fas fa-right-left"></i>
				<span><strong><?= tohtml($nx_bw_used) ?></strong> <span class="nx-usage-dim">/ <?= tohtml($nx_bw_quota) ?></span></span>
			</span>
		</div>

		<div class="nx-sidebar-user-row">
			<?php if (!($_SESSION["userContext"] === "admin" && ($_SESSION["look"] !== "" && $user == "admin")) && ($panel[$user]["SUSPENDED"] ?? "no") === "no") { ?>
				<a
					class="nx-user-pill"
					href="/edit/user/?user=<?= urlencode((string) $user) ?>&token=<?= $_SESSION["token"] ?>"
					title="<?= htmlspecialchars((string) $user) ?> (<?= htmlspecialchars((string) ($panel[$user]["NAME"] ?? "")) ?>)"
				>
					<span class="nx-user-avatar"><?= tohtml($nx_user_initial) ?></span>
					<span class="nx-user-meta">
						<span class="nx-user-name"><?= htmlspecialchars((string) $user) ?></span>
						<span class="nx-user-role">
							<?= $nx_is_impersonating ? $nx_tr("Viewing as", "Görüntülenen") : ($nx_is_admin ? "Admin" : $nx_tr("Account", "Hesap")) ?>
						</span>
					</span>
				</a>
			<?php } else { ?>
				<div class="nx-user-pill is-static" title="<?= htmlspecialchars((string) $user) ?>">
					<span class="nx-user-avatar"><?= tohtml($nx_user_initial) ?></span>
					<span class="nx-user-meta">
						<span class="nx-user-name"><?= htmlspecialchars((string) $user) ?></span>
						<span class="nx-user-role"><?= $nx_is_impersonating ? $nx_tr("Viewing as", "Görüntülenen") : ($nx_is_admin ? "Admin" : $nx_tr("Read-only", "Salt okunur")) ?></span>
					</span>
				</div>
			<?php } ?>

			<?php if ($nx_is_impersonating) { ?>
				<a
					class="nx-footer-icon-btn nx-logout-btn"
					href="/logout/?token=<?= $_SESSION["token"] ?>"
					title="<?= _("Log out") ?> (<?= htmlspecialchars((string) $user) ?>)"
					aria-label="<?= _("Log out") ?> (<?= htmlspecialchars((string) $user) ?>)"
				>
					<i class="fas fa-arrow-up-from-bracket"></i>
				</a>
			<?php } else { ?>
				<a
					class="nx-footer-icon-btn nx-logout-btn"
					href="/logout/?token=<?= $_SESSION["token"] ?>"
					title="<?= _("Log out") ?>"
					aria-label="<?= _("Log out") ?>"
				>
					<i class="fas fa-right-from-bracket"></i>
				</a>
			<?php } ?>

			<button
				type="button"
				class="nx-footer-icon-btn nx-collapse-btn"
				data-toggle-sidebar
				title="<?= $nx_tr("Toggle sidebar", "Kenar çubuğunu daralt/genişlet") ?>"
				aria-label="<?= $nx_tr("Toggle sidebar", "Kenar çubuğunu daralt/genişlet") ?>"
			>
				<i class="fas fa-table-columns"></i>
			</button>
		</div>
	</div>

</aside>

<!-- Slim Sticky Top Breadcrumb Header -->
<header class="app-header top-bar nx-topbar">
	<div class="nx-topbar-inner">

		<div class="nx-topbar-left">
			<button
				type="button"
				class="nx-mobile-menu-btn"
				data-open-sidebar
				aria-label="<?= $nx_tr("Open menu", "Menüyü aç") ?>"
				aria-expanded="false"
				aria-controls="nx-sidebar"
			>
				<i class="fas fa-bars"></i>
			</button>

			<nav class="nx-breadcrumb" aria-label="Breadcrumb">
				<span class="nx-crumb nx-crumb-user" title="<?= _("Logged in as") ?>: <?= htmlspecialchars((string) ($panel[$user]["NAME"] ?? $user)) ?>">
					<i class="fas <?= $user_icon ?>"></i>
					<span><?= htmlspecialchars((string) $user) ?></span>
				</span>
				<span class="nx-crumb-sep" aria-hidden="true">/</span>
				<a class="nx-crumb <?= empty($nx_sub_context) ? "is-current" : "" ?>" href="<?= tohtml($nx_section_href) ?>">
					<?= tohtml($nx_section_label) ?>
				</a>
				<?php if (!empty($nx_sub_context)) { ?>
					<span class="nx-crumb-sep" aria-hidden="true">/</span>
					<span class="nx-crumb is-current"><?= tohtml($nx_sub_context) ?></span>
				<?php } ?>
			</nav>
		</div>

		<div class="nx-topbar-right">

			<?php if ($nx_is_impersonating) { ?>
				<a class="nx-impersonate-pill" href="/logout/?token=<?= $_SESSION["token"] ?>" title="<?= $nx_tr("Exit user view", "Kullanıcı görünümünden çık") ?>">
					<i class="fas fa-arrow-left"></i>
					<span><?= $nx_tr("Exit", "Çık") ?>: <?= htmlspecialchars((string) $user) ?></span>
				</a>
			<?php } ?>

			<!-- Compact Metrics (visible on desktop when sidebar is collapsed) -->
			<div class="nx-topbar-metrics" aria-hidden="true">
				<span><i class="fas fa-hard-drive"></i> <?= tohtml($nx_disk_used) ?> / <?= tohtml($nx_disk_quota) ?></span>
				<span><i class="fas fa-right-left"></i> <?= tohtml($nx_bw_used) ?> / <?= tohtml($nx_bw_quota) ?></span>
			</div>

			<!-- Instant Light / Dark Theme Toggle -->
			<button
				type="button"
				class="nx-topbar-icon-btn nx-theme-toggle"
				data-toggle-theme
				title="<?= $nx_tr("Switch Light / Dark theme", "Açık / Koyu tema değiştir") ?>"
				aria-label="<?= $nx_tr("Switch Light / Dark theme", "Açık / Koyu tema değiştir") ?>"
			>
				<i class="fas fa-sun nx-theme-icon-light"></i>
				<i class="fas fa-moon nx-theme-icon-dark"></i>
			</button>

			<!-- Notifications Popover (preserves Alpine.js x-data="notifications") -->
			<?php
			$impersonatingAdmin = $_SESSION["userContext"] === "admin" && ($_SESSION["look"] !== "" && $user == "admin");
			if (!$impersonatingAdmin) { ?>
				<div x-data="notifications" class="top-bar-notifications">
					<button
						x-on:click="toggle()"
						x-bind:class="open && 'active'"
						class="nx-topbar-icon-btn"
						type="button"
						title="<?= _("Notifications") ?>"
						aria-label="<?= _("Notifications") ?>"
					>
						<i
							x-bind:class="{
								'animate__animated animate__swing icon-orange': (!initialized && <?= $panel[$user]["NOTIFICATIONS"] == "yes" ? "true" : "false" ?>) || notifications.length != 0,
								'fas fa-bell': true
							}"
						></i>
					</button>
					<div
						x-cloak
						x-show="open"
						x-on:click.outside="open = false"
						class="top-bar-notifications-panel"
					>
						<template x-if="!initialized">
							<div class="top-bar-notifications-empty">
								<i class="fas fa-circle-notch fa-spin icon-dim"></i>
								<p><?= _("Loading...") ?></p>
							</div>
						</template>
						<template x-if="initialized && notifications.length == 0">
							<div class="top-bar-notifications-empty">
								<i class="fas fa-bell-slash icon-dim"></i>
								<p><?= _("No notifications") ?></p>
							</div>
						</template>
						<template x-if="initialized && notifications.length > 0">
							<ul>
								<template x-for="notification in notifications" :key="notification.ID">
									<li
										x-bind:id="`notification-${notification.ID}`"
										x-bind:class="notification.ACK && 'unseen'"
										class="top-bar-notification-item"
										x-data="{ open: true }"
										x-show="open"
										x-collapse
									>
										<div class="top-bar-notification-inner">
											<div class="top-bar-notification-header">
												<p x-text="notification.TOPIC" class="top-bar-notification-title"></p>
												<button
													x-on:click="open = false; setTimeout(() => remove(notification.ID), 300);"
													type="button"
													class="top-bar-notification-delete"
													title="<?= _("Delete notification") ?>"
												>
													<i class="fas fa-xmark"></i>
													<span class="u-hidden-visually"><?= _("Delete notification") ?></span>
												</button>
											</div>
											<div class="top-bar-notification-content" x-html="notification.NOTICE"></div>
											<p class="top-bar-notification-timestamp">
												<time
													:datetime="`${notification.TIMESTAMP_ISO}`"
													x-bind:title="`${notification.TIMESTAMP_TITLE}`"
													x-text="`${notification.TIMESTAMP_TEXT}`"
												></time>
											</p>
										</div>
									</li>
								</template>
							</ul>
						</template>
						<template x-if="initialized && notifications.length > 2">
							<button
								x-on:click="removeAll()"
								type="button"
								class="top-bar-notifications-delete-all"
							>
								<i class="fas fa-check"></i>
								<?= _("Delete all notifications") ?>
							</button>
						</template>
					</div>
				</div>
			<?php } ?>

			<?php if (($_SESSION["HIDE_DOCS"] ?? "") !== "yes") { ?>
				<a
					title="<?= _("Help") ?>"
					aria-label="<?= _("Help") ?>"
					class="nx-topbar-icon-btn"
					href="https://hestiacp.com/docs/"
					target="_blank"
					rel="noopener"
				>
					<i class="fas fa-circle-question"></i>
				</a>
			<?php } ?>

		</div>
	</div>
</header>

<main class="app-content">
<?php if ($nx_show_page_head) { ?>
	<div class="nx-page-head">
		<div class="nx-page-head-inner">
			<div class="nx-page-head-copy">
				<h1 class="nx-page-title"><?= tohtml($nx_page_title) ?></h1>
				<?php if (!empty($nx_page_subtitle)) { ?>
					<p class="nx-page-subtitle"><?= tohtml($nx_page_subtitle) ?></p>
				<?php } ?>
			</div>
			<div class="nx-page-head-actions"></div>
		</div>
	</div>
<?php } ?>
