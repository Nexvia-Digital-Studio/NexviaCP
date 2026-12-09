<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

// Demo sites: publish git repositories (plain HTML / PHP, no build step)
// under secret panel-domain URLs like /<name>-<random16>/ so clients can
// browse a demo that outsiders cannot guess.
ob_start();
$TAB = "DEMO";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

$v_is_admin = ($_SESSION["userContext"] ?? "") === "admin";

// Demo sites are an agency tool (publish a repo for a client to preview).
// Publishing clones with the panel's GitHub token, runs repo build/install
// commands on the server under a build user shared by every demo and serves
// PHP from one shared demo pool, so a customer account must never reach it:
// it would grant private-repo access and cross-tenant code execution.
if (!$v_is_admin) {
	header("Location: /list/web/");
	exit();
}
$v_host = $_SERVER["HTTP_HOST"] ?? "";

// Check POST requests
if (!empty($_POST["action"])) {
	verify_csrf($_POST);

	switch ($_POST["action"]) {
		case "add":
			$v_repo_input = $_POST["demo_repo_name"] ?? "";
			$v_repo_url = trim($_POST["demo_repo_url"] ?? "");
			$v_branch = trim($_POST["demo_branch"] ?? "main");
			$v_name = strtolower(trim($_POST["demo_name"] ?? ""));
			$v_subdir = trim($_POST["demo_subdir"] ?? "");
			$v_db = !empty($_POST["demo_db"]);
			$v_db_prefix = strtoupper(trim($_POST["demo_db_prefix"] ?? ""));
			$v_install = trim($_POST["demo_install"] ?? "");
			$v_build = !empty($_POST["demo_build"]);
			$v_build_cmd = trim($_POST["demo_build_cmd"] ?? "");
			$v_dist = trim($_POST["demo_dist"] ?? "");
			$v_docker_engine = $v_is_admin && !empty($_POST["demo_docker"]);
			$v_docker_port = trim($_POST["demo_docker_port"] ?? "");
			$v_repo = "";

			if ($v_repo_input === "__custom__") {
				if (
					preg_match(
						'#^(?:https?://)?(?:www\.)?github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?(?:/(?:tree|blob)/([A-Za-z0-9._-]+))?/?$#i',
						$v_repo_url,
						$m,
					)
				) {
					if (!empty($m[3]) && ($v_branch === "" || $v_branch === "main")) {
						$v_branch = $m[3];
					}
					$v_repo = "https://github.com/{$m[1]}/{$m[2]}.git";
				} else {
					$_SESSION["error_msg"] = _(
						"Geçersiz GitHub linki. Örnek: https://github.com/kullanici/proje",
					);
					break;
				}
			} elseif ($v_repo_input !== "") {
				// Bare org repo name from the admin select.
				$v_repo = $v_repo_input;
			} else {
				$_SESSION["error_msg"] = _("Lütfen bir repo seçin ya da GitHub linkini girin.");
				break;
			}
			if ($v_branch !== "" && !preg_match("#^[A-Za-z0-9._/-]{1,100}$#", $v_branch)) {
				$_SESSION["error_msg"] = _("Geçersiz dal (branch) adı.");
				break;
			}
			if ($v_branch === "") {
				$v_branch = "main";
			}
			if ($v_name !== "" && !preg_match("/^[a-z0-9][a-z0-9-]{0,29}$/", $v_name)) {
				$_SESSION["error_msg"] = _(
					"Demo adı: küçük harf, rakam ve tire (en fazla 30 karakter) olmalı.",
				);
				break;
			}
			if (
				$v_subdir !== "" &&
				(strpos($v_subdir, "..") !== false ||
					!preg_match("#^[A-Za-z0-9._/-]{1,200}$#", $v_subdir))
			) {
				$_SESSION["error_msg"] = _("Geçersiz alt klasör (SUBDIR).");
				break;
			}
			if ($v_db_prefix !== "" && !preg_match("/^[A-Z][A-Z0-9_]{0,30}$/", $v_db_prefix)) {
				$_SESSION["error_msg"] = _(
					"Geçersiz ortam değişkeni öneki (harf/rakam/alt çizgi, ör. URBANA).",
				);
				break;
			}
			if (
				$v_install !== "" &&
				(strpos($v_install, "'") !== false ||
					strpbrk($v_install, "\r\n") !== false ||
					strlen($v_install) > 300)
			) {
				$_SESSION["error_msg"] = _(
					"Geçersiz kurulum komutu (tırnak/satır sonu yok, en fazla 300 karakter).",
				);
				break;
			}
			if ($v_build && $v_build_cmd === "") {
				$v_build_cmd = "npm ci && npm run build";
			}
			if (
				$v_build_cmd !== "" &&
				(strpos($v_build_cmd, "'") !== false ||
					strpbrk($v_build_cmd, "\r\n") !== false ||
					strlen($v_build_cmd) > 300)
			) {
				$_SESSION["error_msg"] = _(
					"Geçersiz derleme komutu (tırnak/satır sonu yok, en fazla 300 karakter).",
				);
				break;
			}
			if (!$v_build) {
				$v_build_cmd = "";
				$v_dist = "";
			}
			if (
				$v_dist !== "" &&
				(strpos($v_dist, "..") !== false ||
					!preg_match("#^[A-Za-z0-9._/-]{1,200}$#", $v_dist))
			) {
				$_SESSION["error_msg"] = _("Geçersiz çıktı klasörü (örn. dist, out, public).");
				break;
			}
			if ($v_dist !== "" && $v_build_cmd === "") {
				$_SESSION["error_msg"] = _("Çıktı klasörü yalnızca derleme adımı ile kullanılır.");
				break;
			}
			if ($v_subdir !== "" && $v_build_cmd !== "") {
				$_SESSION["error_msg"] = _(
					"Alt klasör ve derleme adımı birlikte kullanılamaz (derleme repo kökünde çalışır).",
				);
				break;
			}

			if ($v_docker_engine) {
				if ($v_docker_port !== "" && !preg_match("/^[0-9]{2,5}$/", $v_docker_port)) {
					$_SESSION["error_msg"] = _("Geçersiz konteyner portu (ör. 3000 veya 8080).");
					break;
				}
				$v_cmd =
					HESTIA_CMD .
					"v-add-demo-site " .
					$user .
					" " .
					quoteshellarg($v_repo) .
					" " .
					quoteshellarg($v_branch) .
					" " .
					quoteshellarg($v_name) .
					" --engine=docker";
				if ($v_docker_port !== "") {
					$v_cmd .= " --port=" . quoteshellarg($v_docker_port);
				}
			} else {
				$v_cmd =
					HESTIA_CMD .
					"v-add-demo-site " .
					$user .
					" " .
					quoteshellarg($v_repo) .
					" " .
					quoteshellarg($v_branch) .
					" " .
					quoteshellarg($v_name) .
					" " .
					quoteshellarg($v_subdir);
				if ($v_db) {
					$v_cmd .=
						$v_db_prefix !== "" ? " --db=" . quoteshellarg($v_db_prefix) : " --db";
				}
				if ($v_install !== "") {
					$v_cmd .= " --install=" . quoteshellarg($v_install);
				}
				if ($v_build_cmd !== "") {
					$v_cmd .= " --build=" . quoteshellarg($v_build_cmd);
				}
				if ($v_dist !== "") {
					$v_cmd .= " --dist=" . quoteshellarg($v_dist);
				}
			}
			exec($v_cmd, $output, $return_var);
			if ($return_var === 0) {
				$v_path = "";
				$v_hints = [];
				foreach ($output ?: [] as $line) {
					if (strpos($line, "URL_PATH:") === 0) {
						$v_path = substr($line, strlen("URL_PATH:"));
					} elseif (strpos($line, "[!") === 0) {
						$v_hints[] = $line;
					}
				}
				if ($v_path !== "" && $v_path[0] === "/") {
					$_SESSION["ok_msg"] =
						_("Demo sitesi yayınlandı 🎉") .
						"\n" .
						"https://" .
						$v_host .
						$v_path .
						(empty($v_hints) ? "" : "\n" . implode("\n", $v_hints));
				} else {
					$_SESSION["ok_msg"] = implode("\n", $output ?: []);
				}
			} else {
				$_SESSION["error_msg"] = implode("\n", $output ?: []) ?: _("Demo oluşturulamadı.");
			}
			unset($output, $return_var);
			break;

		case "update":
			$v_slug = $_POST["slug"] ?? "";
			if (!preg_match("/^[a-z0-9][a-z0-9-]{0,40}-[a-f0-9]{16}$/", $v_slug)) {
				$_SESSION["error_msg"] = _("Geçersiz demo kimliği.");
				break;
			}
			exec(
				HESTIA_CMD . "v-update-demo-site " . $user . " " . quoteshellarg($v_slug),
				$output,
				$return_var,
			);
			if ($return_var === 0) {
				$_SESSION["ok_msg"] =
					implode("\n", array_filter($output ?: [], fn($l) => strpos($l, "OK:") === 0)) ?:
					_("Demo güncellendi.");
			} else {
				$_SESSION["error_msg"] = implode("\n", $output ?: []) ?: _("Demo güncellenemedi.");
			}
			unset($output, $return_var);
			break;

		case "delete":
			$v_slug = $_POST["slug"] ?? "";
			if (!preg_match("/^[a-z0-9][a-z0-9-]{0,40}-[a-f0-9]{16}$/", $v_slug)) {
				$_SESSION["error_msg"] = _("Geçersiz demo kimliği.");
				break;
			}
			exec(
				HESTIA_CMD . "v-delete-demo-site " . $user . " " . quoteshellarg($v_slug),
				$output,
				$return_var,
			);
			if ($return_var === 0) {
				$_SESSION["ok_msg"] = _("Demo silindi: ") . $v_slug;
			} else {
				$_SESSION["error_msg"] = implode("\n", $output ?: []) ?: _("Demo silinemedi.");
			}
			unset($output, $return_var);
			break;
	}
	unset($_POST);
}

// List: admins see every user's demos, regular users see their own.
exec(
	HESTIA_CMD . "v-list-demo-sites " . ($v_is_admin ? "all" : $user) . " json",
	$output,
	$return_var,
);
$data = json_decode(implode("", $output ?: []), true) ?: [];
unset($output, $return_var);

// GitHub repos for the add modal (admins get the org repo dropdown when token is configured).
$github_repos = [];
if ($v_is_admin && !empty($_SESSION["GITHUB_TOKEN_SET"])) {
	exec(HESTIA_CMD . "v-list-github-repos json", $gh_output, $gh_return);
	$github_repos = json_decode(implode("", $gh_output ?: []), true) ?: [];
	unset($gh_output, $gh_return);
}

// Render page
render_page($user, $TAB, "list_demo");

// Back uri
$_SESSION["back"] = $_SERVER["REQUEST_URI"];
