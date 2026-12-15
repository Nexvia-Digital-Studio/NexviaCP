<?php
$TAB = "SERVER";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

// Check user (admin only)
if (($_SESSION["userContext"] ?? "") !== "admin") {
	header("Location: /list/web/");
	exit();
}

// Render page
render_page($user, $TAB, "list_server_preview");

// Back uri
$_SESSION["back"] = $_SERVER["REQUEST_URI"];
