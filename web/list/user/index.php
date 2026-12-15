<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

$TAB = "USER";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

// Do not show the users list for regular users
if ($_SESSION["userContext"] === "user") {
	header("Location: /login/");
	exit();
}

// Do not show the users list if user is impersonating another user
if (!empty($_SESSION["look"])) {
	header("Location: /login/");
	exit();
}

$is_tr = ($_SESSION["language"] ?? "") === "tr" || ($_SESSION["LANGUAGE"] ?? "") === "tr";

// Helper: Validate username format strictly
function nx_is_valid_username(string $u): bool {
	return (bool) preg_match('/^[a-zA-Z0-9_.-]{1,32}$/', $u);
}

// Helper: Guard ROOT_USER password resets for non-root admins
function nx_can_manage_target_user(string $target): bool {
	if (
		!empty($_SESSION["ROOT_USER"]) &&
		$target === $_SESSION["ROOT_USER"] &&
		($_SESSION["user"] ?? "") !== $_SESSION["ROOT_USER"]
	) {
		return false;
	}
	return true;
}

// AJAX 1: Fetch complete customer overview (Profile, Web, Mail Accounts, Databases)
if (($_GET["ajax"] ?? "") === "user_overview" && ($_SESSION["userContext"] ?? "") === "admin") {
	header("Content-Type: application/json; charset=utf-8");
	if (!verify_csrf($_GET)) {
		http_response_code(403);
		echo json_encode(["ok" => false, "error" => "csrf"], JSON_UNESCAPED_UNICODE);
		exit();
	}
	$target = trim((string) ($_GET["user"] ?? ""));
	if (!nx_is_valid_username($target)) {
		http_response_code(400);
		echo json_encode(["ok" => false, "error" => "invalid-user"], JSON_UNESCAPED_UNICODE);
		exit();
	}
	if (!nx_can_manage_target_user($target)) {
		http_response_code(403);
		echo json_encode(["ok" => false, "error" => "forbidden"], JSON_UNESCAPED_UNICODE);
		exit();
	}

	$q_target = quoteshellarg($target);

	exec(HESTIA_CMD . "v-list-user " . $q_target . " json", $u_out, $u_rc);
	$u_json = json_decode(implode("", $u_out), true);
	unset($u_out);
	if ($u_rc !== 0 || !is_array($u_json) || empty($u_json[$target])) {
		http_response_code(404);
		echo json_encode(["ok" => false, "error" => "not-found"], JSON_UNESCAPED_UNICODE);
		exit();
	}
	$u_info = $u_json[$target];

	// Web domains
	$web_domains = [];
	exec(HESTIA_CMD . "v-list-web-domains " . $q_target . " json 2>/dev/null", $w_out, $w_rc);
	$w_json = $w_rc === 0 ? json_decode(implode("", $w_out), true) : [];
	unset($w_out);
	if (is_array($w_json)) {
		foreach ($w_json as $dom => $w) {
			$web_domains[] = [
				"domain" => $dom,
				"ip" => $w["IP"] ?? "",
				"ssl" => ($w["SSL"] ?? "no") === "yes",
				"suspended" => ($w["SUSPENDED"] ?? "no") === "yes",
				"git_repo" => $w["GIT_REPO"] ?? "",
				"tpl" => $w["TPL"] ?? "default",
			];
		}
	}

	// Mail domains & accounts
	$mail_accounts = [];
	$mail_domains = [];
	exec(HESTIA_CMD . "v-list-mail-domains " . $q_target . " json 2>/dev/null", $md_out, $md_rc);
	$md_json = $md_rc === 0 ? json_decode(implode("", $md_out), true) : [];
	unset($md_out);
	if (is_array($md_json)) {
		foreach ($md_json as $mdom => $mval) {
			$webmail_alias = !empty($mval["WEBMAIL_ALIAS"]) ? $mval["WEBMAIL_ALIAS"] : "webmail";
			$mail_domains[] = [
				"domain" => $mdom,
				"ssl" => ($mval["SSL"] ?? "no") === "yes",
				"webmail_alias" => $webmail_alias,
				"suspended" => ($mval["SUSPENDED"] ?? "no") === "yes",
			];
			exec(
				HESTIA_CMD .
					"v-list-mail-accounts " .
					$q_target .
					" " .
					quoteshellarg($mdom) .
					" json 2>/dev/null",
				$ma_out,
				$ma_rc,
			);
			$ma_json = $ma_rc === 0 ? json_decode(implode("", $ma_out), true) : [];
			unset($ma_out);
			if (is_array($ma_json)) {
				foreach ($ma_json as $acc => $aval) {
					$full_email = $acc . "@" . $mdom;
					$mail_accounts[] = [
						"account" => $acc,
						"domain" => $mdom,
						"email" => $full_email,
						"smtp_host" => "mail." . $mdom,
						"webmail_url" =>
							"https://" .
							$webmail_alias .
							"." .
							$mdom .
							"/?_user=" .
							rawurlencode($full_email) .
							"&email=" .
							rawurlencode($full_email),
						"quota" => $aval["QUOTA"] ?? "unlimited",
						"disk" => $aval["U_DISK"] ?? "0",
						"suspended" => ($aval["SUSPENDED"] ?? "no") === "yes",
					];
				}
			}
		}
	}

	// Databases
	$databases = [];
	exec(HESTIA_CMD . "v-list-databases " . $q_target . " json 2>/dev/null", $db_out, $db_rc);
	$db_json = $db_rc === 0 ? json_decode(implode("", $db_out), true) : [];
	unset($db_out);
	if (is_array($db_json)) {
		foreach ($db_json as $dbname => $dbval) {
			$databases[] = [
				"database" => $dbname,
				"dbuser" => $dbval["DBUSER"] ?? "",
				"type" => $dbval["TYPE"] ?? "mysql",
				"host" => $dbval["HOST"] ?? "localhost",
				"disk" => $dbval["U_DISK"] ?? "0",
			];
		}
	}

	$scheme = !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off" ? "https" : "http";
	$host = $_SERVER["HTTP_HOST"] ?? get_hostname();
	$panel_url = $scheme . "://" . $host . "/login/";

	echo json_encode(
		[
			"ok" => true,
			"panel_url" => $panel_url,
			"can_reset_password" => nx_can_manage_target_user($target),
			"user" => [
				"username" => $target,
				"name" => $u_info["NAME"] ?? "",
				"email" => $u_info["CONTACT"] ?? "",
				"package" => $u_info["PACKAGE"] ?? "",
				"role" => $u_info["ROLE"] ?? "user",
				"suspended" => ($u_info["SUSPENDED"] ?? "no") === "yes",
				"twofa" => !empty($u_info["TWOFA"]),
				"login_disabled" => ($u_info["LOGIN_DISABLED"] ?? "no") === "yes",
				"shell" => $u_info["SHELL"] ?? "nologin",
				"disk_used" =>
					humanize_usage_size($u_info["U_DISK"] ?? 0, 1) .
					" " .
					humanize_usage_measure($u_info["U_DISK"] ?? 0),
				"disk_quota" =>
					($u_info["DISK_QUOTA"] ?? "unlimited") === "unlimited"
						? "∞"
						: humanize_usage_size($u_info["DISK_QUOTA"], 1) .
							" " .
							humanize_usage_measure($u_info["DISK_QUOTA"]),
				"bw_used" =>
					humanize_usage_size($u_info["U_BANDWIDTH"] ?? 0, 1) .
					" " .
					humanize_usage_measure($u_info["U_BANDWIDTH"] ?? 0),
				"bw_quota" =>
					($u_info["BANDWIDTH"] ?? "unlimited") === "unlimited"
						? "∞"
						: humanize_usage_size($u_info["BANDWIDTH"], 1) .
							" " .
							humanize_usage_measure($u_info["BANDWIDTH"]),
				"created" => trim(($u_info["DATE"] ?? "") . " " . ($u_info["TIME"] ?? "")),
			],
			"web_domains" => $web_domains,
			"mail_domains" => $mail_domains,
			"mail_accounts" => $mail_accounts,
			"databases" => $databases,
		],
		JSON_UNESCAPED_UNICODE,
	);
	exit();
}

// AJAX 2: Instant User Panel Password Reset (+ optional email dispatch)
if (
	$_SERVER["REQUEST_METHOD"] === "POST" &&
	($_POST["ajax"] ?? "") === "reset_user_password" &&
	($_SESSION["userContext"] ?? "") === "admin"
) {
	header("Content-Type: application/json; charset=utf-8");
	if (!verify_csrf($_POST)) {
		http_response_code(403);
		echo json_encode(
			["ok" => false, "error" => "CSRF doğrulaması başarısız."],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}
	$target = trim((string) ($_POST["user"] ?? ""));
	$new_pass = (string) ($_POST["password"] ?? "");
	$send_mail = !empty($_POST["send_email"]);

	if (!nx_is_valid_username($target) || !nx_can_manage_target_user($target)) {
		http_response_code(403);
		echo json_encode(
			[
				"ok" => false,
				"error" => $is_tr
					? "Bu kullanıcı üzerinde işlem yetkiniz yok."
					: "Permission denied.",
			],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}
	if (!validate_password($new_pass)) {
		http_response_code(422);
		echo json_encode(
			[
				"ok" => false,
				"error" => $is_tr
					? "Şifre en az 8 karakter, büyük/küçük harf ve rakam içermelidir."
					: _("Password does not match the minimum requirements."),
			],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}

	$tmp_pass = tempnam("/tmp", "vst");
	if ($tmp_pass === false) {
		http_response_code(500);
		echo json_encode(
			["ok" => false, "error" => "Geçici dosya oluşturulamadı."],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}
	try {
		@chmod($tmp_pass, 0600);
		file_put_contents($tmp_pass, $new_pass . "\n");
		exec(
			HESTIA_CMD .
				"v-change-user-password " .
				quoteshellarg($target) .
				" " .
				quoteshellarg($tmp_pass),
			$p_out,
			$p_rc,
		);
	} finally {
		@unlink($tmp_pass);
	}

	if ($p_rc !== 0) {
		http_response_code(500);
		echo json_encode(
			["ok" => false, "error" => implode(" ", $p_out) ?: "Şifre güncellenemedi."],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}

	$emailed = false;
	if ($send_mail) {
		exec(HESTIA_CMD . "v-list-user " . quoteshellarg($target) . " json", $u_out, $u_rc);
		$u_json = $u_rc === 0 ? json_decode(implode("", $u_out), true) : [];
		$contact = $u_json[$target]["CONTACT"] ?? "";
		$display_name = !empty($u_json[$target]["NAME"]) ? $u_json[$target]["NAME"] : $target;
		[$mail_valid] = validate_ascii_email($contact);
		if ($mail_valid) {
			$scheme = !empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off" ? "https" : "http";
			$host = $_SERVER["HTTP_HOST"] ?? get_hostname();
			$panel_url = $scheme . "://" . $host . "/login/";
			$from = !empty($_SESSION["NEXVIA_WELCOME_FROM"])
				? $_SESSION["NEXVIA_WELCOME_FROM"]
				: (!empty($_SESSION["FROM_EMAIL"])
					? $_SESSION["FROM_EMAIL"]
					: "noreply@" . get_hostname());
			$from_name = !empty($_SESSION["FROM_NAME"])
				? $_SESSION["FROM_NAME"]
				: $_SESSION["APP_NAME"];
			$subject = $is_tr
				? $_SESSION["APP_NAME"] . " — Panel Giriş Bilgileriniz Güncellendi"
				: $_SESSION["APP_NAME"] . " — Your Panel Password Has Been Updated";
			$body = $is_tr
				? "Merhaba {$display_name},\n\nKontrol paneli giriş şifreniz yönetici tarafından güncellendi.\n\nPanel Adresi: {$panel_url}\nKullanıcı Adı: {$target}\nYeni Şifre: {$new_pass}\n\nGüvenliğiniz için ilk girişten sonra şifrenizi değiştirmeniz önerilir.\n\nSaygılarımızla,\n{$from_name}"
				: "Hello {$display_name},\n\nYour control panel password has been updated by an administrator.\n\nPanel URL: {$panel_url}\nUsername: {$target}\nNew Password: {$new_pass}\n\nBest regards,\n{$from_name}";
			send_email($contact, $subject, $body, $from, $from_name, $display_name);
			$emailed = true;
		}
	}

	echo json_encode(
		["ok" => true, "username" => $target, "password" => $new_pass, "emailed" => $emailed],
		JSON_UNESCAPED_UNICODE,
	);
	exit();
}

// AJAX 3: Instant Mail Account Password Reset from User Card
if (
	$_SERVER["REQUEST_METHOD"] === "POST" &&
	($_POST["ajax"] ?? "") === "reset_mail_password" &&
	($_SESSION["userContext"] ?? "") === "admin"
) {
	header("Content-Type: application/json; charset=utf-8");
	if (!verify_csrf($_POST)) {
		http_response_code(403);
		echo json_encode(
			["ok" => false, "error" => "CSRF doğrulaması başarısız."],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}
	$target = trim((string) ($_POST["user"] ?? ""));
	$domain = trim((string) ($_POST["domain"] ?? ""));
	$account = trim((string) ($_POST["account"] ?? ""));
	$new_pass = (string) ($_POST["password"] ?? "");

	if (
		!nx_is_valid_username($target) ||
		!preg_match('/^[a-zA-Z0-9.-]{3,253}$/', $domain) ||
		!preg_match('/^[a-zA-Z0-9._+-]{1,64}$/', $account)
	) {
		http_response_code(400);
		echo json_encode(["ok" => false, "error" => "Geçersiz parametre."], JSON_UNESCAPED_UNICODE);
		exit();
	}
	if (!validate_password($new_pass)) {
		http_response_code(422);
		echo json_encode(
			[
				"ok" => false,
				"error" => $is_tr
					? "Şifre en az 8 karakter, büyük/küçük harf ve rakam içermelidir."
					: _("Password does not match the minimum requirements."),
			],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}

	$tmp_pass = tempnam("/tmp", "vst");
	if ($tmp_pass === false) {
		http_response_code(500);
		echo json_encode(
			["ok" => false, "error" => "Geçici dosya oluşturulamadı."],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}
	try {
		@chmod($tmp_pass, 0600);
		file_put_contents($tmp_pass, $new_pass . "\n");
		exec(
			HESTIA_CMD .
				"v-change-mail-account-password " .
				quoteshellarg($target) .
				" " .
				quoteshellarg($domain) .
				" " .
				quoteshellarg($account) .
				" " .
				quoteshellarg($tmp_pass),
			$m_out,
			$m_rc,
		);
	} finally {
		@unlink($tmp_pass);
	}

	if ($m_rc !== 0) {
		http_response_code(500);
		echo json_encode(
			["ok" => false, "error" => implode(" ", $m_out) ?: "Mail şifresi güncellenemedi."],
			JSON_UNESCAPED_UNICODE,
		);
		exit();
	}

	echo json_encode(
		["ok" => true, "email" => $account . "@" . $domain, "password" => $new_pass],
		JSON_UNESCAPED_UNICODE,
	);
	exit();
}

// Data
if ($_SESSION["userContext"] === "admin") {
	exec(HESTIA_CMD . "v-list-users json", $output, $return_var);
} else {
	exec(HESTIA_CMD . "v-list-user " . $user . " json", $output, $return_var);
}
$data = json_decode(implode("", $output), true) ?: [];
if ($_SESSION["userContext"] === "admin" && $return_var === 0) {
	$GLOBALS["_nx_all_users"] = $data;
}
if ($_SESSION["userSortOrder"] == "name") {
	ksort($data);
} else {
	$data = array_reverse($data, true);
}

// Render page
render_page($user, $TAB, "list_user");

// Back uri
$_SESSION["back"] = $_SERVER["REQUEST_URI"];
