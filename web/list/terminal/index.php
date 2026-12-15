<?php

$TAB = "TERMINAL";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

if (
	($_SESSION["WEB_TERMINAL"] ?? "") !== "true" ||
	($_SESSION["login_shell"] ?? "nologin") == "nologin" ||
	!empty($_SESSION["NEXVIA_READ_ONLY"]) ||
	(($_SESSION["userContext"] ?? "") === "admin" &&
		($_SESSION["look"] ?? "") === "admin" &&
		($_SESSION["POLICY_SYSTEM_PROTECTED_ADMIN"] ?? "") === "yes")
) {
	header("Location: /list/web/");
	exit();
}

// Render page
render_page($user, $TAB, "list_terminal");
