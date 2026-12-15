<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

$TAB = "WEB";

if (($_SESSION["userContext"] ?? "") === "admin" && !empty($_GET["user"])) {
	$user = quoteshellarg($_GET["user"]);
}

$v_domain = quoteshellarg($_GET["domain"] ?? "");
$type = ($_GET["type"] ?? "") === "error" ? "error" : "access";
// Header
include $_SERVER["DOCUMENT_ROOT"] . "/templates/pages/list_weblog.php";

exec(HESTIA_CMD . "v-list-web-domain-" . $type . "log $user " . $v_domain, $output, $return_var);

if ($return_var == 0) {
	foreach ($output as $file) {
		echo htmlentities($file) . "\n";
	}
}

echo "</pre>\n</div>\n</main>\n";
include $_SERVER["DOCUMENT_ROOT"] . "/templates/includes/app-footer.php";
echo "</div>\n";
include $_SERVER["DOCUMENT_ROOT"] . "/templates/includes/jump-to-top-link.php";
echo "</body>\n</html>\n";
