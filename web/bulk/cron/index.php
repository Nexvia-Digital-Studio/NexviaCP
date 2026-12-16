<?php
use function Hestiacp\quoteshellarg\quoteshellarg;
ob_start();

include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

// Check token
verify_csrf($_POST);

if (empty($_POST["job"])) {
	header("Location: /list/cron/");
	exit();
}
$job = $_POST["job"];

if (empty($_POST["action"])) {
	header("Location: /list/cron/");
	exit();
}
$action = $_POST["action"];

if ($_SESSION["userContext"] === "admin") {
	switch ($action) {
		case "delete":
			$cmd = "v-delete-cron-job";
			break;
		case "suspend":
			$cmd = "v-suspend-cron-job";
			break;
		case "unsuspend":
			$cmd = "v-unsuspend-cron-job";
			break;
		case "delete-cron-reports":
			$cmd = "v-delete-cron-reports";
			exec(HESTIA_CMD . $cmd . " " . $user, $output, $return_var);
			$_SESSION["error_msg"] = _("Cron job email reporting has been successfully disabled.");
			unset($output);
			header("Location: /list/cron/");
			exit();
			break;
		case "add-cron-reports":
			$cmd = "v-add-cron-reports";
			exec(HESTIA_CMD . $cmd . " " . $user, $output, $return_var);
			$_SESSION["error_msg"] = _("Cron job email reporting has been successfully enabled.");
			unset($output);
			header("Location: /list/cron/");
			exit();
			break;
		default:
			header("Location: /list/cron/");
			exit();
	}
} else {
	switch ($action) {
		case "delete":
			$cmd = "v-delete-cron-job";
			break;
		case "delete-cron-reports":
			$cmd = "v-delete-cron-reports";
			exec(HESTIA_CMD . $cmd . " " . $user, $output, $return_var);
			$_SESSION["error_msg"] = _("Cron job email reporting has been successfully disabled.");
			unset($output);
			header("Location: /list/cron/");
			exit();
			break;
		case "add-cron-reports":
			$cmd = "v-add-cron-reports";
			exec(HESTIA_CMD . $cmd . " " . $user, $output, $return_var);
			$_SESSION["error_msg"] = _("Cron job email reporting has been successfully enabled.");
			unset($output);
			header("Location: /list/cron/");
			exit();
			break;
		default:
			header("Location: /list/cron/");
			exit();
	}
}

foreach ($job as $value) {
	$target_user = $user;
	$target_job = (string) $value;
	if (is_admin_overview() && strpos($target_job, ":") !== false) {
		[$owner_part, $job_part] = explode(":", $target_job, 2);
		if ($owner_part !== "" && $job_part !== "") {
			$target_user = quoteshellarg($owner_part);
			$target_job = $job_part;
		}
	}
	exec(
		HESTIA_CMD . $cmd . " " . $target_user . " " . quoteshellarg($target_job) . " no",
		$output,
		$return_var,
	);
	$restart = "yes";
}

if (!empty($restart)) {
	exec(HESTIA_CMD . "v-restart-cron", $output, $return_var);
}

header("Location: /list/cron/");
