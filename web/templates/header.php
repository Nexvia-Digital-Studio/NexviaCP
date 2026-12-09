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
<script>
try {
	var nxSavedTheme = localStorage.getItem('nx_theme');
	if (nxSavedTheme === 'dark' || nxSavedTheme === 'default') {
		document.documentElement.setAttribute('data-theme', nxSavedTheme);
		var nxDarkLink = document.querySelector('link[href*="/css/themes/dark.min.css"]');
		if (nxDarkLink) nxDarkLink.disabled = nxSavedTheme !== 'dark';
	}
} catch (e) {}
</script>
</head>

<body class="page-<?= strtolower($TAB) ?> lang-<?= $_SESSION["language"] ?>">
	<div class="app">
