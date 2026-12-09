<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

$TAB = "DB";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

$is_tr = ($_SESSION["language"] ?? "") === "tr" || ($_SESSION["LANGUAGE"] ?? "") === "tr";

// SSO signing keys are masked out of the session (load_hestia_config keeps
// only <KEY>_SET booleans); pages that sign tokens read the raw value on
// demand through this root-side helper.
$v_pma_sso_key = "";
if (!empty($_SESSION["PHPMYADMIN_KEY_SET"])) {
	exec(HESTIA_CMD . "v-get-sys-sso-key pma", $k_out, $k_rc);
	if ($k_rc === 0 && !empty($k_out[0])) {
		$v_pma_sso_key = trim($k_out[0]);
	}
}
$v_pga_sso_key = "";
if (!empty($_SESSION["PGA_SSO_KEY_SET"])) {
	$k_out = [];
	exec(HESTIA_CMD . "v-get-sys-sso-key pga", $k_out, $k_rc);
	if ($k_rc === 0 && !empty($k_out[0])) {
		$v_pga_sso_key = trim($k_out[0]);
	}
}
unset($k_out, $k_rc);

// Action 1: Sync & Auto-Discover Unmapped Databases (admin only — adopting
// databases into an account must never be triggerable by regular users)
if (!empty($_POST["action_sync_db"])) {
	verify_csrf($_POST);
	if ($_SESSION["userContext"] != "admin") {
		$_SESSION["error_msg"] = $is_tr
			? "Bu işlem yalnızca yönetici tarafından yapılabilir."
			: _("Access denied: administrator only.");
		header("Location: /list/db/");
		exit();
	}
	exec(HESTIA_CMD . "v-sync-sys-databases " . $user, $s_out, $s_code);
	if ($s_code === 0) {
		$_SESSION["ok_msg"] = $is_tr
			? "Veritabanları tarandı ve tüm aktif veritabanları sisteme eşitlendi."
			: _("Databases scanned and all active databases synchronized successfully.");
	} else {
		$err_text = trim(implode(" ", $s_out));
		if (
			stripos($err_text, "doesn't exist") !== false ||
			stripos($err_text, "bulunamadı") !== false
		) {
			// $user is shell-quoted — strip quotes for display only.
			$user_disp = preg_match("/^'(.*)'$/s", $user, $m) ? $m[1] : $user;
			$_SESSION["error_msg"] = $is_tr
				? "Hesap henüz oluşturulmamış veya sistemde bulunamadı ($user_disp)."
				: sprintf(_("User account '%s' does not exist yet."), $user_disp);
		} else {
			$_SESSION["error_msg"] =
				$err_text ?:
				($is_tr
					? "Veritabanları taranırken bir hata oluştu."
					: _("An error occurred while scanning databases."));
		}
	}
	header("Location: /list/db/");
	exit();
}

// Action 2: DB Studio AJAX Explorer Endpoint (POST only + CSRF; the backend
// script additionally verifies the database belongs to the requesting user)
if (!empty($_POST["action_explore_db"])) {
	verify_csrf($_POST);

	$target_db = $_POST["db_name"] ?? "";
	$target_table = $_POST["table_name"] ?? "";
	$target_sql = $_POST["custom_sql"] ?? "";

	// Defense in depth: reject anything the backend sanitizer would mangle
	if (
		!preg_match('/^[a-zA-Z0-9_-]*$/', $target_db) ||
		!preg_match('/^[a-zA-Z0-9_-]*$/', $target_table)
	) {
		header("Content-Type: application/json; charset=utf-8");
		echo json_encode(["status" => "error", "error" => "Invalid database or table name."]);
		exit();
	}

	header("Content-Type: application/json; charset=utf-8");
	exec(
		HESTIA_CMD .
			"v-explore-sys-database " .
			$user .
			" " .
			quoteshellarg($target_db) .
			" " .
			quoteshellarg($target_table) .
			" " .
			quoteshellarg($target_sql),
		$exp_out,
		$exp_code,
	);
	echo implode("\n", $exp_out);
	exit();
}

// Database auto-discovery is intentionally NOT auto-run anymore: silently
// adopting unmapped server databases into whoever opens the page was a
// cross-tenant takeover vector. Admins can run it explicitly via the button.
if (is_admin_overview()) {
	$data = list_records_for_all_users("v-list-databases");
} else {
	exec(HESTIA_CMD . "v-list-databases " . $user . " json", $output, $return_var);
	$data = json_decode(implode("", $output), true) ?: [];
}

// Docker app databases (informational rows; managed by their compose stack)
exec(HESTIA_CMD . "v-list-docker-app-databases json 2>/dev/null", $dd_out, $dd_rc);
if ($dd_rc === 0) {
	$docker_dbs = json_decode(implode("", $dd_out) ?: "[]", true) ?: [];
	$GLOBALS["_nx_docker_dbs"] = $docker_dbs;
	foreach ($docker_dbs as $dd_key => $dd) {
		$dd_owners = array_map("trim", explode(",", (string) ($dd["OWNER"] ?? "")));
		// $user may be shell-quoted in impersonation mode (quoteshellarg);
		// strip the wrapping quotes before comparing with registry owners
		$dd_user_plain = (string) $user;
		if (preg_match("/^'(.*)'$/s", $dd_user_plain, $dd_m)) {
			$dd_user_plain = $dd_m[1];
		}
		if (!is_admin_overview() && !in_array($dd_user_plain, $dd_owners, true)) {
			continue;
		}
		$data["docker:" . $dd_key] = [
			"DATABASE" => $dd["DATABASE"] ?? $dd_key,
			"DBUSER" => "postgres",
			"TYPE" => $dd["TYPE"] ?? "pgsql",
			"HOST" => "nexvia-" . ($dd["APP"] ?? "app") . "/" . ($dd["SERVICE"] ?? "db"),
			"CHARSET" => "UTF8",
			"U_DISK" => (int) ($dd["DISK_MB"] ?? 0),
			"SUSPENDED" => "no",
			"TIME" => "00:00:00",
			"DATE" => "1970-01-01",
			"DOCKER" => "yes",
			"APP" => (string) ($dd["APP"] ?? ""),
			"_owner" => $dd_owners[0] ?? "",
		];
	}
}
unset($dd_out);

if ($_SESSION["userSortOrder"] == "name") {
	ksort($data);
} else {
	$data = array_reverse($data, true);
}
unset($output);

// Render page
render_page($user, $TAB, "list_db");

// Back uri
$_SESSION["back"] = $_SERVER["REQUEST_URI"];
