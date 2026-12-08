<?php
$nx_active_theme = !empty($_SESSION["userTheme"])
	? $_SESSION["userTheme"]
	: ($_SESSION["THEME"] ?? "default");
?>
<!doctype html>
<html class="no-js" lang="<?= tohtml($_SESSION["LANGUAGE"] ?? "en") ?>" data-theme="<?= tohtml($nx_active_theme) ?>">

<head>
<?php
require $_SERVER["HESTIA"] . "/web/templates/includes/title.php";
require $_SERVER["HESTIA"] . "/web/templates/includes/css.php";
require $_SERVER["HESTIA"] . "/web/templates/includes/js.php";
?>
</head>

<body class="page-<?= strtolower($TAB) ?> lang-<?= $_SESSION["language"] ?>">
	<div class="app">
