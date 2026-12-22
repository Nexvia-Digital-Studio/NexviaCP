<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

$TAB = "MAIL";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

// Kapsam: admin (taklit etmeden) sunucudaki tüm posta kutularını, diğer kullanıcılar
// yalnızca kendi posta kutularını görür. Sahiplik kontrolü root betikte tekrar yapılır.
$q_nexmail_user = quoteshellarg($user_plain);

// 1. Kod oluştur
if (!empty($_POST["create_code"])) {
	verify_csrf($_POST);
	$picked = $_POST["emails"] ?? [];
	if (!is_array($picked)) {
		$picked = [];
	}
	$clean = [];
	foreach ($picked as $e) {
		$e = strtolower(trim((string) $e));
		if (preg_match('/^[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z0-9-]{2,}$/', $e)) {
			$clean[$e] = true;
		}
	}
	$ttl = (int) ($_POST["ttl"] ?? 1440);
	$uses = (int) ($_POST["uses"] ?? 1);
	if (count($clean) === 0) {
		$_SESSION["error_msg"] = __tr(
			"Select at least one mailbox.",
			"En az bir posta kutusu seçin.",
		);
	} else {
		exec(
			HESTIA_CMD .
				"v-nexmail-provision " .
				$q_nexmail_user .
				" create " .
				quoteshellarg(implode(",", array_keys($clean))) .
				" " .
				quoteshellarg((string) $ttl) .
				" " .
				quoteshellarg((string) $uses),
			$out,
			$rc,
		);
		$res = json_decode(implode("", $out), true);
		if ($rc === 0 && is_array($res) && !empty($res["code"])) {
			$_SESSION["nexmail_code"] = [
				"code" => (string) $res["code"],
				"expiresAt" => (string) ($res["expiresAt"] ?? ""),
				"accounts" => array_map("strval", $res["accounts"] ?? []),
				"uses" => $uses,
			];
		} else {
			$_SESSION["error_msg"] =
				__tr("Code could not be created: ", "Kod oluşturulamadı: ") . implode(" ", $out);
		}
	}
	header("Location: /list/nexmail/");
	exit();
}

// 2. Erişimi iptal et
if (!empty($_POST["revoke_email"])) {
	verify_csrf($_POST);
	exec(
		HESTIA_CMD .
			"v-nexmail-provision " .
			$q_nexmail_user .
			" revoke " .
			quoteshellarg((string) $_POST["revoke_email"]),
		$out,
		$rc,
	);
	if ($rc === 0) {
		$_SESSION["ok_msg"] = __tr(
			"Nexmail access revoked. Devices linked with a code can no longer use this mailbox.",
			"Nexmail erişimi iptal edildi. Bu posta kutusunu kodla ekleyen cihazlar artık bağlanamaz.",
		);
	} else {
		$_SESSION["error_msg"] = __tr("Revoke failed: ", "İptal edilemedi: ") . implode(" ", $out);
	}
	header("Location: /list/nexmail/");
	exit();
}

// Liste
exec(HESTIA_CMD . "v-nexmail-provision " . $q_nexmail_user . " list", $list_out, $list_rc);
$mailboxes = $list_rc === 0 ? json_decode(implode("", $list_out), true) : null;
$nexmail_error = null;
if (!is_array($mailboxes)) {
	$mailboxes = [];
	$nexmail_error = implode(" ", $list_out);
}
unset($list_out);

$nexmail_code = $_SESSION["nexmail_code"] ?? null;
unset($_SESSION["nexmail_code"]);

$nexmail_is_admin =
	$user_plain === "admin" ||
	(($_SESSION["userContext"] ?? "") === "admin" && empty($_SESSION["look"]));

render_page($user, $TAB, "list_nexmail");
