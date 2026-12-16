<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

// Check token
verify_csrf($_GET);

if (($_SESSION["userContext"] ?? "") === "admin" && !empty($_GET["user"])) {
	$user = quoteshellarg($_GET["user"]);
}

$type = ($_GET["type"] ?? "") === "error" ? "error" : "access";
$v_domain = (string) ($_GET["domain"] ?? "");
$safe_domain = preg_replace("/[^a-zA-Z0-9._-]/", "_", $v_domain);

header("Cache-Control: public");
header("Content-Description: File Transfer");
header("Content-Disposition: attachment; filename=\"" . $safe_domain . "." . $type . "-log.txt\"");
header("Content-Type: application/octet-stream; ");
header("Content-Transfer-Encoding: binary");

$cmd = implode(" ", [
	"/usr/bin/sudo " . quoteshellarg(HESTIA_DIR_BIN . "v-list-web-domain-" . $type . "log"),
	// $user is already shell-escaped
	$user,
	quoteshellarg($v_domain),
	"5000",
]);

passthru($cmd, $return_var);
if ($return_var != 0) {
	$errstr = "Internal server error: command returned non-zero: {$return_var}: {$cmd}";
	echo $errstr;
	throw new Exception($errstr); // make sure it ends up in an errorlog somewhere
}
