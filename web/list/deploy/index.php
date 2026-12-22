<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

ob_start();
$TAB = "DEPLOY";

// Main include
include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

if (empty($_SESSION["WEB_SYSTEM"])) {
	header("Location: /list/web/");
	exit();
}

/**
 * Run a command with data piped strictly via stdin (never argv).
 *
 * @return array{0:int, 1:string, 2:string}
 */
function nx_deploy_run_stdin(string $cmd, string $stdin_data): array {
	$descriptors = [
		0 => ["pipe", "r"],
		1 => ["pipe", "w"],
		2 => ["pipe", "w"],
	];
	$proc = @proc_open($cmd, $descriptors, $pipes);
	if (!is_resource($proc)) {
		return [1, "", "Failed to start command"];
	}
	$written = 0;
	$len = strlen($stdin_data);
	while ($written < $len) {
		$chunk = fwrite($pipes[0], substr($stdin_data, $written));
		if ($chunk === false || $chunk === 0) {
			break;
		}
		$written += $chunk;
	}
	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[2]);
	$rc = proc_close($proc);
	return [$rc, (string) $stdout, (string) $stderr];
}

/**
 * Normalize JSON output from v-list-web-domain-deploy regardless of flat/nested casing.
 */
function nx_deploy_normalize_info($raw, string $domain, array $domain_info = []): array {
	if (!is_array($raw)) {
		$raw = [];
	}
	if (isset($raw[$domain]) && is_array($raw[$domain]) && count($raw) === 1) {
		$raw = $raw[$domain];
	}
	$conf_src = [];
	if (isset($raw["conf"]) && is_array($raw["conf"])) {
		$conf_src = $raw["conf"];
	} elseif (isset($raw["config"]) && is_array($raw["config"])) {
		$conf_src = $raw["config"];
	} else {
		$conf_src = $raw;
	}
	$get_conf = static function (string $key, string $default = "") use ($conf_src, $raw): string {
		$upper = strtoupper($key);
		$lower = strtolower($key);
		if (isset($conf_src[$upper]) && is_scalar($conf_src[$upper])) {
			return (string) $conf_src[$upper];
		}
		if (isset($conf_src[$lower]) && is_scalar($conf_src[$lower])) {
			return (string) $conf_src[$lower];
		}
		if (isset($raw[$upper]) && is_scalar($raw[$upper])) {
			return (string) $raw[$upper];
		}
		if (isset($raw[$lower]) && is_scalar($raw[$lower])) {
			return (string) $raw[$lower];
		}
		return $default;
	};

	$conf = [
		"repo" => $get_conf("repo"),
		"branch" => $get_conf("branch", "main") ?: "main",
		"app_type" => strtolower($get_conf("app_type", "auto") ?: "auto"),
		"root_dir" => $get_conf("root_dir"),
		"install_cmd" => $get_conf("install_cmd"),
		"build_cmd" => $get_conf("build_cmd"),
		"start_cmd" => $get_conf("start_cmd"),
		"output_dir" => $get_conf("output_dir"),
		"persist" => $get_conf("persist"),
		"node_version" => $get_conf("node_version"),
		"port" => $get_conf("port"),
	];

	$st_src = isset($raw["status"]) && is_array($raw["status"]) ? $raw["status"] : [];
	$state = strtolower((string) ($st_src["state"] ?? ($raw["state"] ?? "idle")));
	if (!in_array($state, ["idle", "queued", "building", "live", "failed"], true)) {
		$state = "idle";
	}
	$status = [
		"state" => $state,
		"step" => strtolower((string) ($st_src["step"] ?? "")),
		"release" => (string) ($st_src["release"] ?? ""),
		"commit" => (string) ($st_src["commit"] ?? ""),
		"message" => (string) ($st_src["message"] ?? ""),
		"trigger" => (string) ($st_src["trigger"] ?? ""),
		"started" => (int) ($st_src["started"] ?? 0),
		"finished" => (int) ($st_src["finished"] ?? 0),
		"type" => (string) ($st_src["type"] ?? ""),
		"error" => (string) ($st_src["error"] ?? ""),
		"live_release" => (string) ($st_src["live_release"] ?? ""),
	];

	$releases = [];
	$rel_src = isset($raw["releases"]) && is_array($raw["releases"]) ? $raw["releases"] : [];
	foreach ($rel_src as $entry) {
		if (is_string($entry) && $entry !== "") {
			$releases[] = [
				"id" => $entry,
				"live" => $status["live_release"] !== "" && $entry === $status["live_release"],
				"commit" => "",
				"message" => "",
				"created" => "",
			];
		} elseif (is_array($entry)) {
			$rid = (string) ($entry["id"] ?? ($entry["release"] ?? ($entry["name"] ?? "")));
			if ($rid === "") {
				continue;
			}
			$is_live =
				!empty($entry["live"]) ||
				!empty($entry["current"]) ||
				($status["live_release"] !== "" && $rid === $status["live_release"]);
			$releases[] = [
				"id" => $rid,
				"live" => $is_live,
				"commit" => (string) ($entry["commit"] ?? ""),
				"message" => (string) ($entry["message"] ?? ""),
				"created" => (string) ($entry["created"] ?? ($entry["date"] ?? "")),
			];
		}
	}

	$has_token_raw = $raw["HAS_TOKEN"] ?? ($raw["has_token"] ?? ($conf_src["HAS_TOKEN"] ?? false));
	$has_token =
		$has_token_raw === true ||
		$has_token_raw === 1 ||
		$has_token_raw === "1" ||
		strtolower((string) $has_token_raw) === "yes" ||
		strtolower((string) $has_token_raw) === "true";

	$webhook_secret =
		(string) ($raw["WEBHOOK_SECRET"] ??
			($raw["webhook_secret"] ?? ($domain_info["GIT_DEPLOY_SECRET"] ?? "")));

	return [
		"connected" => $conf["repo"] !== "",
		"conf" => $conf,
		"status" => $status,
		"releases" => $releases,
		"has_token" => $has_token,
		"webhook_secret" => $webhook_secret,
	];
}

/**
 * Fetch deploy state for a single domain.
 */
function nx_deploy_fetch_info(string $user_arg, string $domain, array $domain_info = []): array {
	exec(
		HESTIA_CMD .
			"v-list-web-domain-deploy " .
			$user_arg .
			" " .
			quoteshellarg($domain) .
			" json",
		$out,
		$rc,
	);
	$decoded = $rc === 0 ? json_decode(implode("\n", $out), true) : [];
	return nx_deploy_normalize_info($decoded, $domain, $domain_info);
}

/**
 * Fetch build log tail for a single domain.
 */
function nx_deploy_fetch_log(string $user_arg, string $domain, int $lines = 200): string {
	$lines = max(20, min(1000, $lines));
	exec(
		HESTIA_CMD .
			"v-list-web-domain-deploy-log " .
			$user_arg .
			" " .
			quoteshellarg($domain) .
			" " .
			quoteshellarg((string) $lines),
		$out,
		$rc,
	);
	if ($rc !== 0) {
		return "";
	}
	return implode("\n", $out);
}

/**
 * Fetch DNS check result for a single domain.
 */
function nx_deploy_fetch_dns(string $user_arg, string $domain, string $fallback_ip = ""): array {
	exec(
		HESTIA_CMD . "v-check-web-domain-dns " . $user_arg . " " . quoteshellarg($domain) . " json",
		$out,
		$rc,
	);
	$decoded = $rc === 0 ? json_decode(implode("\n", $out), true) : null;
	if (!is_array($decoded)) {
		$decoded = [];
	}
	$expected = [];
	if (isset($decoded["expected"]) && is_array($decoded["expected"])) {
		foreach ($decoded["expected"] as $ip) {
			if (is_string($ip) && $ip !== "") {
				$expected[] = $ip;
			}
		}
	}
	if (!$expected && $fallback_ip !== "") {
		$expected[] = $fallback_ip;
	}
	$resolved = [];
	if (isset($decoded["resolved"]) && is_array($decoded["resolved"])) {
		foreach ($decoded["resolved"] as $ip) {
			if (is_string($ip) && $ip !== "") {
				$resolved[] = $ip;
			}
		}
	}
	return [
		"domain" => (string) ($decoded["domain"] ?? $domain),
		"expected" => array_values(array_unique($expected)),
		"resolved" => array_values(array_unique($resolved)),
		"points_here" => !empty($decoded["points_here"]),
		"cloudflare" => !empty($decoded["cloudflare"]),
		"ssl" => !empty($decoded["ssl"]),
		"message" => (string) ($decoded["message"] ?? ""),
		"resolved_aliases" =>
			isset($decoded["resolved_aliases"]) && is_array($decoded["resolved_aliases"])
				? $decoded["resolved_aliases"]
				: null,
	];
}

/**
 * Return domain aliases that currently resolve to one of $expected_ips.
 */
function nx_deploy_resolving_aliases(
	string $domain,
	string $alias_csv,
	array $expected_ips,
	?array $dns_resolved_aliases = null,
): array {
	$raw_aliases = array_filter(
		array_map("trim", explode(",", $alias_csv)),
		static fn($a) => $a !== "" && strtolower($a) !== strtolower($domain),
	);
	if (!$raw_aliases) {
		return [];
	}
	if (is_array($dns_resolved_aliases)) {
		$allowed = array_map("strtolower", array_filter($dns_resolved_aliases, "is_string"));
		return array_values(
			array_filter($raw_aliases, static fn($a) => in_array(strtolower($a), $allowed, true)),
		);
	}
	if (!$expected_ips) {
		return [];
	}
	$valid = [];
	foreach ($raw_aliases as $alias) {
		if (!preg_match('/^[A-Za-z0-9.\-]{3,253}$/', $alias)) {
			continue;
		}
		$ips_found = [];
		if (function_exists("dns_get_record")) {
			$recs = @dns_get_record($alias, DNS_A);
			if (is_array($recs)) {
				foreach ($recs as $r) {
					if (!empty($r["ip"])) {
						$ips_found[] = $r["ip"];
					}
				}
			}
		}
		if (!$ips_found && function_exists("gethostbynamel")) {
			$hosts = @gethostbynamel($alias);
			if (is_array($hosts)) {
				$ips_found = $hosts;
			}
		}
		if (array_intersect($ips_found, $expected_ips)) {
			$valid[] = $alias;
		}
	}
	return array_values(array_unique($valid));
}

// Ownership & user handling (same rules as web/edit/web/index.php)
$is_admin = ($_SESSION["userContext"] ?? "") === "admin";
$target_user_arg = $user;
$target_user_plain = $user_plain;
$query_user = "";

if ($is_admin && !empty($_GET["user"]) && is_string($_GET["user"])) {
	$req_user = trim($_GET["user"]);
	if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $req_user)) {
		$target_user_plain = $req_user;
		$target_user_arg = quoteshellarg($req_user);
		$query_user = $req_user;
	}
}

$can_docker = $is_admin || ($_SESSION["CUSTOMER_DOCKER"] ?? "") === "yes";
$is_read_only_session = !empty($_SESSION["NEXVIA_READ_ONLY"]);

$v_domain = isset($_GET["domain"]) && is_string($_GET["domain"]) ? trim($_GET["domain"]) : "";

// ---------------------------------------------------------------------------
// Mode A: No domain specified -> list web domains with deploy state
// ---------------------------------------------------------------------------
if ($v_domain === "") {
	if (isset($_GET["ajax"])) {
		header("Content-Type: application/json; charset=utf-8");
		http_response_code(400);
		echo json_encode(["ok" => false, "error" => "missing-domain"]);
		exit();
	}

	if (is_admin_overview() && $query_user === "") {
		$raw_domains = list_records_for_all_users("v-list-web-domains");
	} else {
		exec(HESTIA_CMD . "v-list-web-domains " . $target_user_arg . " json", $doms_out, $doms_rc);
		$raw_domains = json_decode(implode("", $doms_out), true) ?: [];
		unset($doms_out);
	}
	if (($_SESSION["userSortOrder"] ?? "name") === "name") {
		ksort($raw_domains);
	} else {
		$raw_domains = array_reverse($raw_domains, true);
	}

	$deploy_domains = [];
	$deploy_by_owner = [];
	foreach ($raw_domains as $d_name => $d_info) {
		if (!is_array($d_info)) {
			continue;
		}
		$owner = (string) ($d_info["_owner"] ?? $target_user_plain);
		// One call per customer instead of one per domain
		if (!isset($deploy_by_owner[$owner])) {
			$all_out = [];
			exec(
				HESTIA_CMD . "v-list-web-domain-deploy " . quoteshellarg($owner) . " all json",
				$all_out,
				$all_rc,
			);
			$deploy_by_owner[$owner] =
				$all_rc === 0 ? (json_decode(implode("\n", $all_out), true) ?: []) : [];
		}
		$d_deploy = nx_deploy_normalize_info(
			$deploy_by_owner[$owner][$d_name] ?? [],
			(string) $d_name,
			$d_info,
		);
		$deploy_domains[$d_name] = [
			"domain" => (string) $d_name,
			"owner" => $owner,
			"ssl" => ($d_info["SSL"] ?? "no") === "yes",
			"suspended" => ($d_info["SUSPENDED"] ?? "no") === "yes",
			"ip" => (string) ($d_info["IP"] ?? ""),
			"deploy" => $d_deploy,
		];
	}

	$deploy_mode = "list";
	$admin_overview = is_admin_overview() && $query_user === "";
	render_page($user, $TAB, "list_deploy");
	unset($_SESSION["error_msg"], $_SESSION["ok_msg"]);
	$_SESSION["back"] = $_SERVER["REQUEST_URI"];
	exit();
}

// ---------------------------------------------------------------------------
// Mode B: Single domain view -> enforce strict ownership first!
// ---------------------------------------------------------------------------
$is_ajax = isset($_GET["ajax"]);
if (!preg_match('/^[A-Za-z0-9.\-]{3,253}$/', $v_domain)) {
	if ($is_ajax) {
		header("Content-Type: application/json; charset=utf-8");
		http_response_code(403);
		echo json_encode(["ok" => false, "error" => "invalid-domain"]);
		exit();
	}
	header("Location: /list/deploy/");
	exit();
}

exec(
	HESTIA_CMD . "v-list-web-domain " . $target_user_arg . " " . quoteshellarg($v_domain) . " json",
	$dom_out,
	$dom_rc,
);
$dom_data = $dom_rc === 0 ? json_decode(implode("", $dom_out), true) : null;
if ($dom_rc !== 0 || !is_array($dom_data) || !isset($dom_data[$v_domain])) {
	if ($is_ajax) {
		header("Content-Type: application/json; charset=utf-8");
		http_response_code(403);
		echo json_encode(["ok" => false, "error" => "forbidden"]);
		exit();
	}
	check_return_code_redirect(
		$dom_rc !== 0 ? $dom_rc : 3,
		$dom_out ?: [__tr("Domain not found.", "Alan adı bulunamadı.")],
		"/list/deploy/",
	);
}
unset($dom_out);
$domain_info = $dom_data[$v_domain];
$domain_suspended = ($domain_info["SUSPENDED"] ?? "no") === "yes";

$self_params = ["domain" => $v_domain];
if ($is_admin && $query_user !== "") {
	$self_params["user"] = $query_user;
}
$self_url = "/list/deploy/?" . http_build_query($self_params);

// AJAX polling endpoint (read-only status + log tail)
if ($is_ajax && ($_GET["ajax"] ?? "") === "status") {
	header("Content-Type: application/json; charset=utf-8");
	header("Cache-Control: no-cache, no-store, must-revalidate");
	$info = nx_deploy_fetch_info($target_user_arg, $v_domain, $domain_info);
	$log = nx_deploy_fetch_log($target_user_arg, $v_domain, 200);
	echo json_encode([
		"ok" => true,
		"connected" => $info["connected"],
		"state" => $info["status"]["state"],
		"step" => $info["status"]["step"],
		"release" => $info["status"]["release"],
		"live_release" => $info["status"]["live_release"],
		"commit" => $info["status"]["commit"],
		"message" => $info["status"]["message"],
		"trigger" => $info["status"]["trigger"],
		"type" => $info["status"]["type"],
		"error" => $info["status"]["error"],
		"started" => $info["status"]["started"],
		"finished" => $info["status"]["finished"],
		"releases" => $info["releases"],
		"log" => $log,
	]);
	exit();
}

// ---------------------------------------------------------------------------
// POST state-changing actions (all require CSRF + non-readonly + unsuspended)
// ---------------------------------------------------------------------------
if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
	verify_csrf($_POST);

	if ($is_read_only_session || ($domain_suspended && !$is_admin)) {
		$_SESSION["error_msg"] = __tr(
			"This account or domain is suspended and cannot be modified.",
			"Bu hesap veya alan adı askıda olduğu için değişiklik yapılamaz.",
		);
		header("Location: " . $self_url);
		exit();
	}

	$action = (string) ($_POST["deploy_action"] ?? "");

	if ($action === "save_deploy" || $action === "save_and_deploy") {
		$repo = trim((string) ($_POST["repo"] ?? ""));
		$branch = trim((string) ($_POST["branch"] ?? "main"));
		if ($branch === "") {
			$branch = "main";
		}
		$app_type = strtolower(trim((string) ($_POST["app_type"] ?? "auto")));
		$root_dir = trim((string) ($_POST["root_dir"] ?? ""));
		$install_cmd = trim((string) ($_POST["install_cmd"] ?? ""));
		$build_cmd = trim((string) ($_POST["build_cmd"] ?? ""));
		$start_cmd = trim((string) ($_POST["start_cmd"] ?? ""));
		$output_dir = trim((string) ($_POST["output_dir"] ?? ""));
		$persist = trim((string) ($_POST["persist"] ?? ""));
		$node_version = trim((string) ($_POST["node_version"] ?? ""));
		$port = trim((string) ($_POST["port"] ?? ""));
		$clear_token = ($_POST["clear_token"] ?? "") === "1";
		$raw_git_token = (string) ($_POST["git_token"] ?? "");
		$git_token_payload = $clear_token ? "-" : trim($raw_git_token);

		// Enforce Docker permission server-side
		if ($app_type === "docker" && !$can_docker) {
			$_SESSION["error_msg"] = __tr(
				"Docker deployments are not enabled for your account.",
				"Docker dağıtımı hesabınız için etkin değil.",
			);
			header("Location: " . $self_url);
			exit();
		}

		$allowed_types = ["auto", "node", "static", "php", "dotnet", "python"];
		if ($can_docker) {
			$allowed_types[] = "docker";
		}
		if (!in_array($app_type, $allowed_types, true)) {
			$_SESSION["error_msg"] = __tr("Invalid application type.", "Geçersiz uygulama türü.");
			header("Location: " . $self_url);
			exit();
		}

		if ($repo === "" || !preg_match('#^https?://[^\s\x00-\x1F]+$#i', $repo)) {
			$_SESSION["error_msg"] = __tr(
				"Please enter a valid HTTPS repository URL.",
				"Lütfen geçerli bir HTTPS depo adresi girin.",
			);
			header("Location: " . $self_url);
			exit();
		}

		if (
			!preg_match('/^[A-Za-z0-9._\/\-]{1,128}$/', $branch) ||
			strpos($branch, "..") !== false
		) {
			$_SESSION["error_msg"] = __tr("Invalid branch name.", "Geçersiz dal (branch) adı.");
			header("Location: " . $self_url);
			exit();
		}

		if ($node_version !== "" && !in_array($node_version, ["20", "22", "24"], true)) {
			$_SESSION["error_msg"] = __tr(
				"Unsupported Node.js version.",
				"Desteklenmeyen Node.js sürümü.",
			);
			header("Location: " . $self_url);
			exit();
		}

		if ($port !== "" && (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535)) {
			$_SESSION["error_msg"] = __tr("Invalid port number.", "Geçersiz port numarası.");
			header("Location: " . $self_url);
			exit();
		}

		if (
			$git_token_payload !== "" &&
			(strpos($git_token_payload, "\n") !== false ||
				strpos($git_token_payload, "\r") !== false)
		) {
			$_SESSION["error_msg"] = __tr(
				"Token must be a single line.",
				"Token tek satır olmalıdır.",
			);
			header("Location: " . $self_url);
			exit();
		}

		$settings_json = json_encode(
			[
				"repo" => $repo,
				"branch" => $branch,
				"token" => $git_token_payload,
				"app_type" => $app_type,
				"root_dir" => $root_dir,
				"install_cmd" => $install_cmd,
				"build_cmd" => $build_cmd,
				"start_cmd" => $start_cmd,
				"output_dir" => $output_dir,
				"persist" => $persist,
				"node_version" => $node_version,
				"port" => $port,
			],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
		);

		$save_cmd =
			HESTIA_CMD .
			"v-save-web-domain-deploy " .
			$target_user_arg .
			" " .
			quoteshellarg($v_domain);
		[$save_rc, $save_out, $save_err] = nx_deploy_run_stdin($save_cmd, (string) $settings_json);
		unset($settings_json, $raw_git_token, $git_token_payload);

		if ($save_rc !== 0) {
			$detail = trim($save_err !== "" ? $save_err : $save_out);
			$_SESSION["error_msg"] =
				$detail !== ""
					? $detail
					: __tr(
						"Failed to save deployment settings.",
						"Yayınlama ayarları kaydedilemedi.",
					);
		} elseif ($action === "save_and_deploy") {
			exec(
				HESTIA_CMD .
					"v-schedule-web-domain-deploy " .
					$target_user_arg .
					" " .
					quoteshellarg($v_domain) .
					" " .
					quoteshellarg("panel"),
				$sch_out,
				$sch_rc,
			);
			if ($sch_rc === 0) {
				$_SESSION["ok_msg"] = __tr(
					"Settings saved and deployment queued.",
					"Ayarlar kaydedildi ve yayınlama kuyruğa alındı.",
				);
			} else {
				$err_text = trim(implode(" ", $sch_out));
				$_SESSION["error_msg"] =
					$err_text !== ""
						? $err_text
						: __tr(
							"Settings saved, but deployment failed to start.",
							"Ayarlar kaydedildi ancak yayınlama başlatılamadı.",
						);
			}
		} else {
			$_SESSION["ok_msg"] = __tr(
				"Deployment settings saved.",
				"Yayınlama ayarları kaydedildi.",
			);
		}
		header("Location: " . $self_url);
		exit();
	}

	if ($action === "redeploy") {
		exec(
			HESTIA_CMD .
				"v-schedule-web-domain-deploy " .
				$target_user_arg .
				" " .
				quoteshellarg($v_domain) .
				" " .
				quoteshellarg("manual"),
			$out,
			$rc,
		);
		if ($rc === 0) {
			$_SESSION["ok_msg"] = __tr("Deployment queued.", "Yeniden yayınlama kuyruğa alındı.");
		} else {
			$err_text = trim(implode(" ", $out));
			$_SESSION["error_msg"] =
				$err_text !== ""
					? $err_text
					: __tr("Could not schedule deployment.", "Yayınlama kuyruğa alınamadı.");
		}
		header("Location: " . $self_url);
		exit();
	}

	if ($action === "rollback") {
		$release = trim((string) ($_POST["release"] ?? ""));
		if ($release === "" || !preg_match('/^[A-Za-z0-9._\-]{4,64}$/', $release)) {
			$_SESSION["error_msg"] = __tr("Invalid release identifier.", "Geçersiz sürüm kimliği.");
			header("Location: " . $self_url);
			exit();
		}
		exec(
			HESTIA_CMD .
				"v-rollback-web-domain-release " .
				$target_user_arg .
				" " .
				quoteshellarg($v_domain) .
				" " .
				quoteshellarg($release),
			$out,
			$rc,
		);
		if ($rc === 0) {
			$_SESSION["ok_msg"] = sprintf(
				__tr("Rolled back to release %s.", "%s sürümüne geri dönüldü."),
				$release,
			);
		} else {
			$err_text = trim(implode(" ", $out));
			$_SESSION["error_msg"] =
				$err_text !== ""
					? $err_text
					: __tr("Rollback failed.", "Geri alma işlemi başarısız oldu.");
		}
		header("Location: " . $self_url);
		exit();
	}

	if ($action === "issue_ssl") {
		exec(HESTIA_CMD . "v-list-user-ips " . $target_user_arg . " json", $ip_out, $ip_rc);
		$user_ips = json_decode(implode("", $ip_out), true) ?: [];
		unset($ip_out);
		$dom_ip = (string) ($domain_info["IP"] ?? "");
		$fallback_ip = !empty($user_ips[$dom_ip]["NAT"])
			? (string) $user_ips[$dom_ip]["NAT"]
			: $dom_ip;
		$dns_now = nx_deploy_fetch_dns($target_user_arg, $v_domain, $fallback_ip);
		$resolving_aliases = nx_deploy_resolving_aliases(
			$v_domain,
			(string) ($domain_info["ALIAS"] ?? ""),
			$dns_now["expected"],
			$dns_now["resolved_aliases"],
		);
		$aliases_csv = implode(",", $resolving_aliases);
		exec(
			HESTIA_CMD .
				"v-add-letsencrypt-domain " .
				$target_user_arg .
				" " .
				quoteshellarg($v_domain) .
				" " .
				quoteshellarg($aliases_csv),
			$out,
			$rc,
		);
		if ($rc === 0) {
			$_SESSION["ok_msg"] = __tr(
				"Let's Encrypt SSL certificate installed.",
				"Let's Encrypt SSL sertifikası başarıyla alındı.",
			);
		} else {
			$err_text = trim(implode(" ", $out));
			$_SESSION["error_msg"] =
				$err_text !== ""
					? $err_text
					: __tr("Failed to obtain SSL certificate.", "SSL sertifikası alınamadı.");
		}
		header("Location: " . $self_url);
		exit();
	}

	if ($action === "env_set") {
		$env_key = strtoupper(trim((string) ($_POST["env_key"] ?? "")));
		$env_val = (string) ($_POST["env_value"] ?? "");
		if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $env_key)) {
			$_SESSION["error_msg"] = __tr(
				"Invalid environment variable key. Use letters, digits, and underscores.",
				"Geçersiz ortam değişkeni adı. Yalnızca harf, rakam ve alt çizgi kullanın.",
			);
			header("Location: " . $self_url);
			exit();
		}
		if (strpos($env_val, "\n") !== false || strpos($env_val, "\r") !== false) {
			$_SESSION["error_msg"] = __tr(
				"Environment variable value must be a single line.",
				"Ortam değişkeni değeri tek satır olmalıdır.",
			);
			header("Location: " . $self_url);
			exit();
		}
		$env_cmd =
			HESTIA_CMD .
			"v-set-web-domain-env " .
			$target_user_arg .
			" " .
			quoteshellarg($v_domain) .
			" " .
			quoteshellarg($env_key) .
			" '-'";
		[$rc, $out_s, $err_s] = nx_deploy_run_stdin($env_cmd, $env_val . "\n");
		unset($env_val);
		if ($rc === 0) {
			$_SESSION["ok_msg"] = sprintf(
				__tr(
					"Saved %s. Redeploy to apply environment variable changes.",
					"%s kaydedildi. Değişikliklerin geçerli olması için yeniden yayınlayın.",
				),
				$env_key,
			);
		} else {
			$detail = trim($err_s !== "" ? $err_s : $out_s);
			$_SESSION["error_msg"] =
				$detail !== ""
					? $detail
					: __tr(
						"Failed to save environment variable.",
						"Ortam değişkeni kaydedilemedi.",
					);
		}
		header("Location: " . $self_url);
		exit();
	}

	if ($action === "env_bulk") {
		$bulk_raw = (string) ($_POST["env_bulk_text"] ?? "");
		$lines = preg_split('/\r\n|\n|\r/', $bulk_raw) ?: [];
		$saved_count = 0;
		$failed_count = 0;
		$limit = 200;
		foreach ($lines as $line) {
			$trimmed = trim($line);
			if ($trimmed === "" || $trimmed[0] === "#") {
				continue;
			}
			if (strpos($trimmed, "export ") === 0) {
				$trimmed = trim(substr($trimmed, 7));
			}
			if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]{0,127})=(.*)$/', $trimmed, $m)) {
				$failed_count++;
				continue;
			}
			if ($saved_count >= $limit) {
				break;
			}
			$k = strtoupper($m[1]);
			$v = $m[2];
			$vlen = strlen($v);
			if ($vlen >= 2 && $v[0] === '"' && $v[$vlen - 1] === '"') {
				$v = str_replace(['\"', "\\\\"], ['"', "\\"], substr($v, 1, -1));
			} elseif ($vlen >= 2 && $v[0] === "'" && $v[$vlen - 1] === "'") {
				$v = substr($v, 1, -1);
			}
			$env_cmd =
				HESTIA_CMD .
				"v-set-web-domain-env " .
				$target_user_arg .
				" " .
				quoteshellarg($v_domain) .
				" " .
				quoteshellarg($k) .
				" '-'";
			[$rc] = nx_deploy_run_stdin($env_cmd, $v . "\n");
			unset($v);
			if ($rc === 0) {
				$saved_count++;
			} else {
				$failed_count++;
			}
		}
		unset($bulk_raw, $lines);

		if ($saved_count > 0) {
			$_SESSION["ok_msg"] = sprintf(
				__tr(
					"Saved %d environment variable(s). Redeploy to apply changes.",
					"%d ortam değişkeni kaydedildi. Değişikliklerin geçerli olması için yeniden yayınlayın.",
				),
				$saved_count,
			);
			if ($failed_count > 0) {
				$_SESSION["ok_msg"] .=
					" " .
					sprintf(__tr("(%d line(s) skipped)", "(%d satır atlandı)"), $failed_count);
			}
		} else {
			$_SESSION["error_msg"] = __tr(
				"No valid KEY=VALUE lines found.",
				"Geçerli ANAHTAR=DEĞER satırı bulunamadı.",
			);
		}
		header("Location: " . $self_url);
		exit();
	}

	if ($action === "env_delete") {
		$env_key = strtoupper(trim((string) ($_POST["env_key"] ?? "")));
		if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $env_key)) {
			$_SESSION["error_msg"] = __tr(
				"Invalid environment variable key.",
				"Geçersiz ortam değişkeni adı.",
			);
			header("Location: " . $self_url);
			exit();
		}
		exec(
			HESTIA_CMD .
				"v-delete-web-domain-env " .
				$target_user_arg .
				" " .
				quoteshellarg($v_domain) .
				" " .
				quoteshellarg($env_key),
			$out,
			$rc,
		);
		if ($rc === 0) {
			$_SESSION["ok_msg"] = sprintf(
				__tr(
					"Deleted %s. Redeploy to apply environment variable changes.",
					"%s silindi. Değişikliklerin geçerli olması için yeniden yayınlayın.",
				),
				$env_key,
			);
		} else {
			$err_text = trim(implode(" ", $out));
			$_SESSION["error_msg"] =
				$err_text !== ""
					? $err_text
					: __tr("Failed to delete environment variable.", "Ortam değişkeni silinemedi.");
		}
		header("Location: " . $self_url);
		exit();
	}

	if ($action === "disconnect") {
		exec(
			HESTIA_CMD .
				"v-delete-web-domain-deploy " .
				$target_user_arg .
				" " .
				quoteshellarg($v_domain),
			$out,
			$rc,
		);
		if ($rc === 0) {
			$_SESSION["ok_msg"] = __tr(
				"Deployment disconnected and domain reset to standard web hosting.",
				"Yayınlama bağlantısı kaldırıldı ve alan adı standart web barındırmaya döndürüldü.",
			);
		} else {
			$err_text = trim(implode(" ", $out));
			$_SESSION["error_msg"] =
				$err_text !== ""
					? $err_text
					: __tr("Failed to disconnect repository.", "Bağlantı kaldırılamadı.");
		}
		header("Location: " . $self_url);
		exit();
	}

	$_SESSION["error_msg"] = __tr("Unknown action.", "Bilinmeyen işlem.");
	header("Location: " . $self_url);
	exit();
}

// ---------------------------------------------------------------------------
// GET single domain page data
// ---------------------------------------------------------------------------
exec(HESTIA_CMD . "v-list-user-ips " . $target_user_arg . " json", $ip_out, $ip_rc);
$user_ips = json_decode(implode("", $ip_out), true) ?: [];
unset($ip_out);
$dom_ip = (string) ($domain_info["IP"] ?? "");
$fallback_ip = !empty($user_ips[$dom_ip]["NAT"]) ? (string) $user_ips[$dom_ip]["NAT"] : $dom_ip;

$deploy_info = nx_deploy_fetch_info($target_user_arg, $v_domain, $domain_info);
$deploy_log = nx_deploy_fetch_log($target_user_arg, $v_domain, 200);
$dns_info = nx_deploy_fetch_dns($target_user_arg, $v_domain, $fallback_ip);

exec(
	HESTIA_CMD .
		"v-list-web-domain-env " .
		$target_user_arg .
		" " .
		quoteshellarg($v_domain) .
		" json",
	$env_out,
	$env_rc,
);
$env_raw = $env_rc === 0 ? json_decode(implode("\n", $env_out), true) : [];
unset($env_out);
$env_keys = [];
if (is_array($env_raw)) {
	foreach ($env_raw as $k => $v) {
		$key_name = is_array($v) && !empty($v["KEY"]) ? (string) $v["KEY"] : (string) $k;
		if ($key_name !== "" && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key_name)) {
			$env_keys[] = $key_name;
		}
	}
	$env_keys = array_values(array_unique($env_keys));
	sort($env_keys);
}

$http_host = (string) ($_SERVER["HTTP_HOST"] ?? "");
if ($http_host === "" || !preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $http_host)) {
	try {
		$http_host = get_hostname();
	} catch (Throwable $e) {
		$http_host = "localhost";
	}
}
$webhook_url = "https://" . $http_host . "/webhook/deploy/?domain=" . rawurlencode($v_domain);

$ajax_status_params = array_merge($self_params, ["ajax" => "status"]);
$ajax_status_url = "/list/deploy/?" . http_build_query($ajax_status_params);

$deploy_mode = "detail";
$edit_web_url =
	"/edit/web/?" .
	http_build_query(
		array_filter([
			"domain" => $v_domain,
			"user" => $is_admin ? $query_user : "",
			"token" => $_SESSION["token"],
		]),
	);

render_page($user, $TAB, "list_deploy");

unset($_SESSION["error_msg"], $_SESSION["ok_msg"]);
$_SESSION["back"] = $_SERVER["REQUEST_URI"];
