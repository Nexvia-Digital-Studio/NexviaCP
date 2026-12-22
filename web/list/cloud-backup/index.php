<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

$TAB = "BACKUP";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

$is_tr = ($_SESSION["language"] ?? "") === "tr" || ($_SESSION["LANGUAGE"] ?? "") === "tr";

// Scope:
//   - Admin (not impersonating): manages global server cloud backup config (all accounts + docker configs)
//   - Customer (or admin impersonating a customer): strictly isolated per-user cloud backup config
$is_global_admin = ($_SESSION["userContext"] ?? "") === "admin" && empty($_SESSION["look"]);

// Customers whose package has 0 backup quota and 0 backups cannot use cloud backup
if (!$is_global_admin) {
	$u_panel = $GLOBALS["_nx_request_user_panel"]["data"][$user_plain] ?? null;
	if (
		is_array($u_panel) &&
		($u_panel["BACKUPS"] ?? "0") == "0" &&
		($u_panel["U_BACKUPS"] ?? "0") == "0" &&
		($u_panel["BACKUPS_INCREMENTAL"] ?? "no") !== "yes"
	) {
		header("Location: /list/web/");
		exit();
	}
}

$cloud_target_user = $is_global_admin ? "all" : $user_plain;
$q_cloud_user = quoteshellarg($cloud_target_user);

// AJAX: Live background sync status polling (GET read-only)
if (($_GET["ajax"] ?? "") === "status") {
	header("Content-Type: application/json; charset=utf-8");
	if (!verify_csrf($_GET, true)) {
		http_response_code(403);
		echo json_encode(["ok" => false, "error" => "csrf"]);
		exit();
	}
	exec(HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " status", $st_out, $st_rc);
	$st_data = $st_rc === 0 ? json_decode(implode("", $st_out), true) : null;
	if (!is_array($st_data)) {
		$st_data = [
			"running" => false,
			"status" => [
				"state" => "idle",
				"message" => "",
				"updated" => "",
				"uploaded" => 0,
				"skipped" => 0,
				"failed" => 0,
			],
			"log_tail" => "",
		];
	}
	echo json_encode(["ok" => true] + $st_data, JSON_UNESCAPED_UNICODE);
	exit();
}

// Load Cloud Backup Settings via root-owned CLI (masked secrets, supports both global & per-user)
$cloud_settings = [
	"SCOPE" => $is_global_admin ? "global" : "user",
	"PROVIDER" => "gdrive",
	"ENDPOINT" => "",
	"REGION" => "eu-central-1",
	"BUCKET" => "nexvia-backups",
	"REMOTE_PATH" => "",
	"ACCESS_KEY" => "",
	"SECRET_KEY" => "",
	"ACCOUNT_ID" => "",
	"STORAGE_CLASS" => "STANDARD",
	"FORCE_PATH_STYLE" => "no",
	"GDRIVE_AUTH_MODE" => "oauth",
	"GDRIVE_ROOT_FOLDER_ID" => "",
	"GDRIVE_TEAM_DRIVE" => "",
	"GDRIVE_SA_EMAIL" => "",
	"ENCRYPTION_ENABLED" => "yes",
	"ENCRYPTION_KEY" => "",
	"RETENTION_COUNT" => "14",
	"RETENTION_MODE" => "gfs",
	"AUTO_SYNC" => "daily",
	"STATUS" => "unconfigured",
	"LAST_SYNC" => "",
	"RCLONE_VERSION" => "",
];
$secret_set = false;
$enc_set = false;
$sa_set = false;
$token_set = false;

exec(HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " show-config", $cfg_out, $cfg_rc);
if ($cfg_rc === 0) {
	$cfg_json = json_decode(implode("", $cfg_out), true);
	if (is_array($cfg_json)) {
		foreach ($cloud_settings as $k => $_) {
			if (isset($cfg_json[$k]) && $k !== "SECRET_KEY" && $k !== "ENCRYPTION_KEY") {
				$cloud_settings[$k] = (string) $cfg_json[$k];
			}
		}
		$secret_set = !empty($cfg_json["SECRET_SET"]);
		$enc_set = !empty($cfg_json["ENC_SET"]);
		$sa_set = !empty($cfg_json["SA_SET"]);
		$token_set = !empty($cfg_json["TOKEN_SET"]);
	}
}
unset($cfg_out);

// 1. Action: Save Cloud Backup Settings (via 0600 JSON temp file -> root CLI configure-file)
if (!empty($_POST["save_settings"])) {
	if (verify_csrf($_POST)) {
		$provider = strtolower(
			preg_replace("/[^a-zA-Z0-9_-]/", "", (string) ($_POST["provider"] ?? "gdrive")),
		);
		$allowed_providers = ["gdrive", "r2", "s3", "wasabi", "b2", "custom"];
		if (!in_array($provider, $allowed_providers, true)) {
			$provider = "gdrive";
		}

		$retention_count = intval($_POST["retention_count"] ?? 14);
		if ($retention_count < 1 || $retention_count > 365) {
			$retention_count = 14;
		}

		$payload = [
			"PROVIDER" => $provider,
			"BUCKET" => trim((string) ($_POST["bucket"] ?? "nexvia-backups")),
			"REMOTE_PATH" => trim((string) ($_POST["remote_path"] ?? "")),
			"ACCOUNT_ID" => trim((string) ($_POST["account_id"] ?? "")),
			"REGION" => trim((string) ($_POST["region"] ?? "")),
			"ENDPOINT" => trim((string) ($_POST["endpoint"] ?? "")),
			"ACCESS_KEY" => trim((string) ($_POST["access_key"] ?? "")),
			"SECRET_KEY" => trim((string) ($_POST["secret_key"] ?? "")),
			"STORAGE_CLASS" => trim((string) ($_POST["storage_class"] ?? "STANDARD")),
			"FORCE_PATH_STYLE" => !empty($_POST["force_path_style"]) ? "yes" : "no",
			"GDRIVE_AUTH_MODE" => trim((string) ($_POST["gdrive_auth_mode"] ?? "oauth")),
			"GDRIVE_ROOT_FOLDER_ID" => trim((string) ($_POST["gdrive_root_folder_id"] ?? "")),
			"GDRIVE_TEAM_DRIVE" => trim((string) ($_POST["gdrive_team_drive"] ?? "")),
			"GDRIVE_SA_JSON" => trim((string) ($_POST["gdrive_sa_json"] ?? "")),
			"GDRIVE_TOKEN_JSON" => trim((string) ($_POST["gdrive_token_json"] ?? "")),
			"ENCRYPTION_ENABLED" =>
				!empty($_POST["encryption_enabled"]) && $_POST["encryption_enabled"] === "yes"
					? "yes"
					: "no",
			"ENCRYPTION_KEY" => trim((string) ($_POST["encryption_key"] ?? "")),
			"RETENTION_COUNT" => (string) $retention_count,
			"RETENTION_MODE" => ($_POST["retention_mode"] ?? "gfs") === "count" ? "count" : "gfs",
			"AUTO_SYNC" => preg_replace(
				"/[^a-zA-Z0-9_-]/",
				"",
				(string) ($_POST["auto_sync"] ?? "daily"),
			),
		];

		// If user uploaded a Service Account JSON file, prefer file content over empty textarea
		if (
			$provider === "gdrive" &&
			$payload["GDRIVE_AUTH_MODE"] === "service_account" &&
			$payload["GDRIVE_SA_JSON"] === "" &&
			!empty($_FILES["gdrive_sa_file"]["tmp_name"]) &&
			is_uploaded_file($_FILES["gdrive_sa_file"]["tmp_name"]) &&
			(int) ($_FILES["gdrive_sa_file"]["size"] ?? 0) <= 65536
		) {
			$payload["GDRIVE_SA_JSON"] = trim(
				(string) file_get_contents($_FILES["gdrive_sa_file"]["tmp_name"]),
			);
		}

		$tmp_cfg = tempnam(sys_get_temp_dir(), "nxv_cb_");
		if ($tmp_cfg !== false) {
			@chmod($tmp_cfg, 0600);
			file_put_contents(
				$tmp_cfg,
				json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
			);

			exec(
				HESTIA_CMD .
					"v-backup-cloud-sync " .
					$q_cloud_user .
					" configure-file " .
					quoteshellarg($tmp_cfg) .
					" 2>&1",
				$save_out,
				$save_rc,
			);
			@unlink($tmp_cfg);

			if ($save_rc === 0) {
				$_SESSION["ok_msg"] = $is_tr
					? "Bulut yedekleme ayarları başarıyla kaydedildi. Şimdi 'Bağlantı Testi' ile doğrulayabilirsiniz."
					: _(
						"Cloud backup configuration saved successfully. Run 'Test Connection' to verify.",
					);
			} else {
				$_SESSION["error_msg"] =
					($is_tr ? "Kaydetme Hatası: " : _("Save Error: ")) . implode(" ", $save_out);
			}
		} else {
			$_SESSION["error_msg"] = $is_tr
				? "Geçici ayar dosyası oluşturulamadı."
				: _("Failed to create temporary configuration file.");
		}

		header("Location: /list/cloud-backup/");
		exit();
	}
}

// 2. Action: Test Connection (synchronous, fast probe)
if (isset($_GET["test_connection"]) || isset($_POST["test_connection"])) {
	if (verify_csrf($_REQUEST)) {
		exec(
			HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " test 2>&1",
			$test_output,
			$ret_code,
		);
		if ($ret_code === 0) {
			$_SESSION["ok_msg"] = $is_tr
				? "Bağlantı Başarılı: Bulut depolama doğrulandı ve yazma/silme yetkisi onaylandı."
				: _(
					"Connection Success: Cloud storage authentication and write permissions verified.",
				);
		} else {
			$_SESSION["error_msg"] =
				($is_tr ? "Bağlantı Hatası: " : _("Connection Error: ")) .
				implode(" ", $test_output);
		}
		header("Location: /list/cloud-backup/");
		exit();
	}
}

// 3. Action: Manual Sync (runs asynchronously so multi-GB backups never hit HTTP 504)
if (isset($_GET["sync_now"]) || isset($_POST["sync_now"])) {
	if (verify_csrf($_REQUEST)) {
		exec(
			HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " sync-async 2>&1",
			$sync_output,
			$ret_code,
		);
		if ($ret_code === 0) {
			$_SESSION["ok_msg"] = $is_tr
				? "Bulut eşitlemesi arka planda başlatıldı. İlerlemeyi aşağıdan canlı izleyebilirsiniz."
				: _(
					"Cloud synchronization started in the background. You can monitor live progress below.",
				);
		} else {
			$_SESSION["error_msg"] =
				($is_tr ? "Senkronizasyon Hatası: " : _("Sync Error: ")) .
				implode(" ", $sync_output);
		}
		header("Location: /list/cloud-backup/");
		exit();
	}
}

// 4. Action: Create Local Backup & Sync to Cloud (async)
if (isset($_POST["backup_and_sync"])) {
	if (verify_csrf($_POST)) {
		exec(
			HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " backup-and-sync-async 2>&1",
			$sync_output,
			$ret_code,
		);
		if ($ret_code === 0) {
			$_SESSION["ok_msg"] = $is_tr
				? "Yeni yedek alma ve buluta aktarım görevi arka planda başlatıldı."
				: _("New local backup and cloud sync job started in the background.");
		} else {
			$_SESSION["error_msg"] =
				($is_tr ? "Yedekleme Hatası: " : _("Backup Error: ")) . implode(" ", $sync_output);
		}
		header("Location: /list/cloud-backup/");
		exit();
	}
}

// 5. Action: Restore Cloud Backup to Local Storage
if (!empty($_GET["restore_file"])) {
	if (verify_csrf($_GET)) {
		$v_file = quoteshellarg((string) $_GET["restore_file"]);
		exec(
			HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " restore " . $v_file . " 2>&1",
			$res_output,
			$ret_code,
		);
		if ($ret_code === 0) {
			$_SESSION["ok_msg"] =
				($is_tr
					? "Bulut yedeği indirildi ve yerel yedeklere aktarıldı (Yedekler sayfasından geri yükleyebilirsiniz): "
					: _(
						"Cloud backup downloaded to local storage (ready to restore from Backups): ",
					)) . htmlspecialchars(basename((string) $_GET["restore_file"]));
		} else {
			$_SESSION["error_msg"] =
				($is_tr ? "Geri Yükleme Hatası: " : _("Restore Error: ")) .
				implode(" ", $res_output);
		}
		header("Location: /list/cloud-backup/");
		exit();
	}
}

// Fetch live background sync status
$sync_status = [
	"running" => false,
	"status" => [
		"state" => "idle",
		"message" => "",
		"updated" => "",
		"uploaded" => 0,
		"skipped" => 0,
		"failed" => 0,
	],
	"log_tail" => "",
];
exec(HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " status", $st_out, $st_rc);
if ($st_rc === 0) {
	$st_dec = json_decode(implode("", $st_out), true);
	if (is_array($st_dec)) {
		$sync_status = $st_dec;
	}
}
unset($st_out);

// Fetch Remote Cloud Backups (only when configured)
$cloud_backups = [];
if (($cloud_settings["STATUS"] ?? "unconfigured") === "configured") {
	exec(
		HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " list json",
		$list_output,
		$ret_val,
	);
	$cloud_backups = json_decode(implode("\n", $list_output), true) ?: [];
	unset($list_output);
}

// Fetch Local Backups count (matches scope: all users for admin global, own for customer)
if ($is_global_admin) {
	$local_backups = list_records_for_all_users("v-list-user-backups");
} else {
	exec(
		HESTIA_CMD . "v-list-user-backups " . quoteshellarg($user_plain) . " json",
		$local_b_out,
		$ret_val,
	);
	$local_backups = json_decode(implode("", $local_b_out), true) ?: [];
	unset($local_b_out);
}

// Preview primary domain for folder-layout illustration
$sample_folder_slug = $user_plain;
if (!$is_global_admin) {
	exec(
		HESTIA_CMD . "v-list-web-domains " . quoteshellarg($user_plain) . " json",
		$wd_out,
		$wd_rc,
	);
	$wd_arr = $wd_rc === 0 ? json_decode(implode("", $wd_out), true) : [];
	unset($wd_out);
	if (is_array($wd_arr) && count($wd_arr) > 0) {
		$first_dom = array_key_first($wd_arr);
		if (is_string($first_dom) && $first_dom !== "") {
			$sample_folder_slug = $user_plain . "__" . $first_dom;
		}
	}
}

// Render page
render_page($user, $TAB, "list_cloud_backup");
