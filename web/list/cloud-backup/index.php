<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

$TAB = "BACKUP";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

// Security Guard: Admin only — cloud backup runs rclone/aws/v-backup-user as root
// with user-supplied endpoints/buckets, so regular customers must never reach it.
if (($_SESSION["userContext"] ?? "") !== "admin") {
	header("Location: /list/backup/");
	exit();
}

$is_tr = ($_SESSION["language"] ?? "") === "tr" || ($_SESSION["LANGUAGE"] ?? "") === "tr";

// Scope:
//   - Admin (not impersonating): manages global server cloud backup config (admin scope)
//   - Regular user (or impersonated user): manages their own isolated per-user cloud backup config
$is_global_admin = ($_SESSION["userContext"] ?? "") === "admin" && empty($_SESSION["look"]);
$cloud_target_user = $is_global_admin ? "admin" : $user_plain;
$q_cloud_user = quoteshellarg($cloud_target_user);

// Load Cloud Backup Settings via root-owned CLI (masked secrets, supports both admin & per-user)
$cloud_settings = [
	"SCOPE" => $is_global_admin ? "global" : "user",
	"PROVIDER" => "r2",
	"ENDPOINT" => "",
	"BUCKET" => "nexvia-backups",
	"ACCESS_KEY" => "",
	"SECRET_KEY" => "",
	"ACCOUNT_ID" => "",
	"ENCRYPTION_ENABLED" => "yes",
	"ENCRYPTION_KEY" => "",
	"RETENTION_COUNT" => "14",
	"AUTO_SYNC" => "daily",
	"STATUS" => "unconfigured",
	"LAST_SYNC" => "",
];
$secret_set = false;
$enc_set = false;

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
	}
}
unset($cfg_out);

// 1. Action: Save Cloud Backup Settings (via 0600 temp file -> root CLI configure-file)
if (!empty($_POST["save_settings"])) {
	if (verify_csrf($_POST)) {
		$provider = preg_replace("/[^a-zA-Z0-9_-]/", "", $_POST["provider"] ?? "r2");
		$endpoint = trim($_POST["endpoint"] ?? "");
		$bucket = trim($_POST["bucket"] ?? "nexvia-backups");
		$access_key = trim($_POST["access_key"] ?? "");
		$secret_key = trim($_POST["secret_key"] ?? "");
		$account_id = trim($_POST["account_id"] ?? "");
		$encryption_enabled =
			!empty($_POST["encryption_enabled"]) && $_POST["encryption_enabled"] === "yes"
				? "yes"
				: "no";
		$encryption_key = trim($_POST["encryption_key"] ?? "");
		$retention_count = intval($_POST["retention_count"] ?? 14);
		if ($retention_count < 1) {
			$retention_count = 14;
		}
		$auto_sync = preg_replace("/[^a-zA-Z0-9_-]/", "", $_POST["auto_sync"] ?? "daily");

		$tmp_cfg = tempnam("/tmp", "nxv_cb_");
		if ($tmp_cfg !== false) {
			@chmod($tmp_cfg, 0600);
			$payload =
				"PROVIDER=" .
				str_replace(["\r", "\n"], "", $provider) .
				"\n" .
				"ENDPOINT=" .
				str_replace(["\r", "\n"], "", $endpoint) .
				"\n" .
				"BUCKET=" .
				str_replace(["\r", "\n"], "", $bucket) .
				"\n" .
				"ACCESS_KEY=" .
				str_replace(["\r", "\n"], "", $access_key) .
				"\n" .
				"SECRET_KEY=" .
				str_replace(["\r", "\n"], "", $secret_key) .
				"\n" .
				"ACCOUNT_ID=" .
				str_replace(["\r", "\n"], "", $account_id) .
				"\n" .
				"ENCRYPTION_ENABLED=" .
				$encryption_enabled .
				"\n" .
				"ENCRYPTION_KEY=" .
				str_replace(["\r", "\n"], "", $encryption_key) .
				"\n" .
				"RETENTION_COUNT=" .
				$retention_count .
				"\n" .
				"AUTO_SYNC=" .
				str_replace(["\r", "\n"], "", $auto_sync) .
				"\n";
			file_put_contents($tmp_cfg, $payload);

			exec(
				HESTIA_CMD .
					"v-backup-cloud-sync " .
					$q_cloud_user .
					" configure-file " .
					quoteshellarg($tmp_cfg),
				$save_out,
				$save_rc,
			);
			@unlink($tmp_cfg);

			if ($save_rc === 0) {
				$_SESSION["ok_msg"] = $is_tr
					? "Bulut yedekleme ayarları başarıyla kaydedildi."
					: _("Cloud backup configuration has been saved successfully.");
			} else {
				$_SESSION["error_msg"] =
					($is_tr ? "Kaydetme Hatası: " : _("Save Error: ")) . implode(" ", $save_out);
			}
		} else {
			$_SESSION["error_msg"] = $is_tr
				? "Geçici ayar dosyası oluşturulamadı."
				: _("Failed to create temp config file.");
		}

		header("Location: /list/cloud-backup/");
		exit();
	}
}

// 2. Action: Test Connection
if (isset($_GET["test_connection"]) || isset($_POST["test_connection"])) {
	if (verify_csrf($_REQUEST)) {
		exec(
			HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " test",
			$test_output,
			$ret_code,
		);
		if ($ret_code === 0) {
			$_SESSION["ok_msg"] = $is_tr
				? "Bağlantı Başarılı: Bulut depolama alanı doğrulandı ve yazma yetkisi onaylandı."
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

// 3. Action: Manual Sync
if (isset($_GET["sync_now"]) || isset($_POST["sync_now"])) {
	if (verify_csrf($_REQUEST)) {
		exec(
			HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " sync",
			$sync_output,
			$ret_code,
		);
		if ($ret_code === 0) {
			$_SESSION["ok_msg"] = $is_tr
				? "Bulut senkronizasyonu tamamlandı: Yerel yedekler şifrelenerek buluta aktarıldı."
				: _(
					"Cloud synchronization completed: Local backups encrypted and uploaded to cloud.",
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

// 4. Action: Backup & Sync
if (isset($_POST["backup_and_sync"])) {
	if (verify_csrf($_POST)) {
		exec(
			HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " backup-and-sync",
			$sync_output,
			$ret_code,
		);
		if ($ret_code === 0) {
			$_SESSION["ok_msg"] = $is_tr
				? "Yeni yedek alındı ve güvenli şekilde bulut depolamaya aktarıldı."
				: _("New backup generated and securely synchronized to cloud storage.");
		} else {
			$_SESSION["error_msg"] =
				($is_tr ? "Yedekleme Hatası: " : _("Backup Error: ")) . implode(" ", $sync_output);
		}
		header("Location: /list/cloud-backup/");
		exit();
	}
}

// 5. Action: Restore Cloud Backup
if (!empty($_GET["restore_file"])) {
	if (verify_csrf($_GET)) {
		$v_file = quoteshellarg($_GET["restore_file"]);
		exec(
			HESTIA_CMD . "v-backup-cloud-sync " . $q_cloud_user . " restore " . $v_file,
			$res_output,
			$ret_code,
		);
		if ($ret_code === 0) {
			$_SESSION["ok_msg"] = $is_tr
				? "Bulut yedeği indirildi ve şifresi çözülerek yerel sisteme aktarıldı: " .
					htmlspecialchars($_GET["restore_file"])
				: _("Cloud backup downloaded and decrypted to local storage: ") .
					htmlspecialchars($_GET["restore_file"]);
		} else {
			$_SESSION["error_msg"] =
				($is_tr ? "Geri Yükleme Hatası: " : _("Restore Error: ")) .
				implode(" ", $res_output);
		}
		header("Location: /list/cloud-backup/");
		exit();
	}
}

// Fetch Remote Cloud Backups (only if configured so fresh users see a clean state)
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

// Fetch Local Backups count
exec(HESTIA_CMD . "v-list-user-backups " . $q_cloud_user . " json", $local_b_out, $ret_val);
$local_backups = json_decode(implode("", $local_b_out), true) ?: [];

// Render page
render_page($user, $TAB, "list_cloud_backup");
