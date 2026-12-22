<?php
use function Hestiacp\quoteshellarg\quoteshellarg;

ob_start();
$TAB = "AUTOPILOT";

include $_SERVER["DOCUMENT_ROOT"] . "/inc/main.php";

// Admin-only guard
if ($_SESSION["userContext"] !== "admin") {
	header("Location: /list/web/");
	exit();
}

$is_tr = ($_SESSION["language"] ?? ($_SESSION["LANGUAGE"] ?? "")) === "tr";
$valid_tabs = [
	"overview",
	"analytics",
	"security",
	"healing",
	"resources",
	"anomalies",
	"operations",
];
$active_tab = strtolower(trim((string) ($_GET["tab"] ?? ($_POST["active_tab"] ?? "overview"))));
if (!in_array($active_tab, $valid_tabs, true)) {
	$active_tab = "overview";
}

$redirect_url = "/list/autopilot/?tab=" . urlencode($active_tab);

// The CLI acknowledges queued work and records the result independently of the PHP session.
$launch_bg = static function (
	string $name,
	string $cycle = "normal",
	bool $first = false,
	bool $second = false,
): void {
	exec(
		HESTIA_CMD .
			"v-autopilot job " .
			quoteshellarg($name) .
			" " .
			quoteshellarg($cycle) .
			" " .
			(int) $first .
			" " .
			(int) $second .
			" 2>&1",
		$output,
		$rc,
	);
	$result = json_decode(implode("\n", $output), true);
	if ($rc !== 0 || !in_array($result["status"] ?? "", ["queued", "busy"], true)) {
		$_SESSION["error_msg"] = __tr(
			"The background operation could not be started.",
			"Arka plan işlemi başlatılamadı.",
		);
	} elseif ($result["status"] === "busy") {
		$_SESSION["ok_msg"] = __tr(
			"This operation is already in progress.",
			"Bu işlem zaten sürüyor.",
		);
	} else {
		$_SESSION["ok_msg"] = __tr(
			"Operation queued. The result will appear under Recent operations.",
			"İşlem sıraya alındı. Sonucu Son işlemler bölümünde görebilirsiniz.",
		);
	}
};

// ---------------------------------------------------------------------------
// POST Action Handlers (All CSRF-verified + PRG redirect)
// ---------------------------------------------------------------------------
if ($_SERVER["REQUEST_METHOD"] === "POST") {
	verify_csrf($_POST);
	$act = trim((string) ($_POST["ap_action"] ?? ""));
	$actor = $_SESSION["user"] ?? "admin";

	if ($act === "toggle_global") {
		$val = !empty($_POST["enabled"]) && $_POST["enabled"] === "1" ? "on" : "off";
		exec(HESTIA_CMD . "v-autopilot policy set-global " . quoteshellarg($val), $out, $rc);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Autopilot master switch updated.", "Otopilot ana anahtarı güncellendi.")
				: implode(" ", $out);
		header("Location: " . $redirect_url);
		exit();
	}

	if ($act === "set_module_mode") {
		$mod = trim((string) ($_POST["module"] ?? ""));
		$mode = trim((string) ($_POST["mode"] ?? "observe"));
		exec(
			HESTIA_CMD .
				"v-autopilot policy set-module " .
				quoteshellarg($mod) .
				" " .
				quoteshellarg($mode),
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Module autonomy mode updated: ", "Modül otonomi modu güncellendi: ") .
					htmlspecialchars($mod . " -> " . strtoupper($mode))
				: implode(" ", $out);
		header("Location: " . $redirect_url);
		exit();
	}

	if ($act === "save_safety") {
		$patch = [
			"host_ram_budget_pct" => max(50, min(95, (int) ($_POST["host_ram_budget_pct"] ?? 85))),
			"circuit_breaker_max_restarts" => max(
				1,
				min(10, (int) ($_POST["circuit_breaker_max_restarts"] ?? 3)),
			),
			"circuit_breaker_window_sec" => max(
				300,
				min(86400, (int) ($_POST["circuit_breaker_window_sec"] ?? 1800)),
			),
			"waf_autoban_threshold" => max(
				3,
				min(500, (int) ($_POST["waf_autoban_threshold"] ?? 15)),
			),
			"anomaly_mad_threshold" => max(
				2.0,
				min(10.0, (float) ($_POST["anomaly_mad_threshold"] ?? 3.5)),
			),
			"notify_min_severity" => in_array(
				$_POST["notify_min_severity"] ?? "warning",
				["info", "warning", "high", "critical"],
				true,
			)
				? $_POST["notify_min_severity"]
				: "warning",
		];
		exec(
			HESTIA_CMD . "v-autopilot policy set-safety " . quoteshellarg(json_encode($patch)),
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Safety rails saved.", "Güvenlik sınırları kaydedildi.")
				: implode(" ", $out);
		header("Location: " . $redirect_url);
		exit();
	}

	if ($act === "run_cycle") {
		$cycle = in_array($_POST["cycle"] ?? "normal", ["fast", "normal", "deep"], true)
			? $_POST["cycle"]
			: "normal";
		$launch_bg("cycle", $cycle, !empty($_POST["dry_run"]));
		session_write_close();
		header("Location: " . $redirect_url);
		exit();
	}

	if ($act === "approve_action" || $act === "reject_action") {
		$aid = trim((string) ($_POST["approval_id"] ?? ""));
		$sub = $act === "approve_action" ? "approve" : "reject";
		exec(
			HESTIA_CMD .
				"v-autopilot " .
				$sub .
				" " .
				quoteshellarg($aid) .
				" --actor " .
				quoteshellarg($actor),
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? ($act === "approve_action"
					? __tr("Action approved and executed.", "Aksiyon onaylandı ve uygulandı.")
					: __tr("Action rejected.", "Aksiyon reddedildi."))
				: implode(" ", $out);
		header("Location: " . $redirect_url);
		exit();
	}

	if ($act === "rollback_action") {
		$act_id = trim((string) ($_POST["action_id"] ?? ""));
		exec(
			HESTIA_CMD .
				"v-autopilot rollback " .
				quoteshellarg($act_id) .
				" --actor " .
				quoteshellarg($actor),
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Action rolled back successfully.", "Aksiyon başarıyla geri alındı.")
				: implode(" ", $out);
		header("Location: " . $redirect_url);
		exit();
	}

	if ($act === "resolve_incident") {
		$iid = trim((string) ($_POST["incident_id"] ?? ""));
		exec(
			HESTIA_CMD .
				"v-autopilot resolve-incident " .
				quoteshellarg($iid) .
				" --actor " .
				quoteshellarg($actor),
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Incident marked as resolved.", "Olay çözüldü olarak işaretlendi.")
				: implode(" ", $out);
		header("Location: " . $redirect_url);
		exit();
	}

	if ($act === "reset_breaker") {
		$bkey = trim((string) ($_POST["breaker_key"] ?? ""));
		exec(HESTIA_CMD . "v-autopilot breaker-reset " . quoteshellarg($bkey), $out, $rc);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Circuit breaker reset.", "Devre kesici sıfırlandı.")
				: implode(" ", $out);
		header("Location: " . $redirect_url);
		exit();
	}

	if ($act === "clear_attack_lock") {
		$target = trim((string) ($_POST["lock_target"] ?? ""));
		exec(HESTIA_CMD . "v-autopilot attack-lock clear " . quoteshellarg($target), $out, $rc);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Attack lock cleared.", "Saldırı kilidi temizlendi.")
				: implode(" ", $out);
		header("Location: " . $redirect_url);
		exit();
	}

	// ---- Security Tab Actions ----
	if ($act === "ddos_control") {
		$dcmd = trim((string) ($_POST["ddos_mode"] ?? "run"));
		$flag_map = [
			"force-on" => "--force-on",
			"force-off" => "--force-off",
			"auto" => "--auto",
			"run" => "--run",
		];
		$flag = $flag_map[$dcmd] ?? "--run";
		exec(HESTIA_CMD . "v-ddos-guard " . $flag . " 2>&1", $out, $rc);
		$result = json_decode((string) end($out), true);
		if ($rc === 75) {
			$_SESSION["error_msg"] = __tr(
				"A shield check is in progress. Try again shortly.",
				"Kalkan şu anda ölçüm yapıyor. Biraz sonra yeniden deneyin.",
			);
		} elseif ($rc !== 0 || !is_array($result)) {
			$_SESSION["error_msg"] = __tr(
				"The shield command did not complete.",
				"Kalkan işlemi tamamlanamadı.",
			);
		} else {
			$outcome = $result["outcome"] ?? "";
			$warning = in_array(
				$outcome,
				["apply_failed", "no_mitigation", "partial", "restore_failed"],
				true,
			);
			$_SESSION[$warning ? "error_msg" : "ok_msg"] = match ($dcmd) {
				"force-on" => $warning
					? __tr(
						"Manual attack mode selected. Review the protection result below.",
						"Manuel saldırı modu seçildi. Uygulanan korumayı karttan kontrol edin.",
					)
					: __tr("Manual attack mode is active.", "Manuel saldırı modu etkin."),
				"force-off" => $warning
					? __tr(
						"Manual mode set to Off. Some protections could not be restored yet.",
						"Manuel mod kapalıya alındı. Bazı korumalar henüz geri alınamadı.",
					)
					: __tr(
						"Manual mode set to Off. Guard-managed protection was released.",
						"Manuel mod kapalı. Kalkanın uyguladığı koruma kaldırıldı.",
					),
				"auto" => __tr(
					"Automatic mode restored. Current protection depends on measured traffic.",
					"Otomatik moda dönüldü. Geçerli koruma ölçülen trafiğe göre belirlenir.",
				),
				default => __tr(
					"Traffic measured. See score and protection below.",
					"Trafik ölçüldü. Skor ve koruma durumu kartta gösteriliyor.",
				),
			};
		}
		header("Location: /list/autopilot/?tab=security");
		exit();
	}

	if ($act === "waf_mode") {
		$u = trim((string) ($_POST["waf_user"] ?? $actor));
		$d = trim((string) ($_POST["waf_domain"] ?? ""));
		$m = strtolower(trim((string) ($_POST["waf_mode"] ?? "block")));
		if ($d !== "") {
			exec(
				HESTIA_CMD .
					"v-add-web-domain-waf " .
					quoteshellarg($u) .
					" " .
					quoteshellarg($d) .
					" " .
					quoteshellarg($m) .
					" 'yes'",
				$out,
				$rc,
			);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0
					? __tr("WAF mode updated: ", "WAF modu güncellendi: ") .
						htmlspecialchars($d) .
						" -> " .
						strtoupper($m)
					: implode(" ", $out);
		}
		header("Location: /list/autopilot/?tab=security");
		exit();
	}

	if ($act === "scan_malware") {
		$u = trim((string) ($_POST["scan_user"] ?? $actor));
		$d = trim((string) ($_POST["scan_domain"] ?? ""));
		$q = !empty($_POST["quarantine"]) && $_POST["quarantine"] === "yes" ? "yes" : "no";
		if ($d !== "") {
			exec(
				HESTIA_CMD .
					"v-scan-web-domain-malware " .
					quoteshellarg($u) .
					" " .
					quoteshellarg($d) .
					" " .
					quoteshellarg($q) .
					" 'json'",
				$out,
				$rc,
			);
			$res = json_decode(implode("\n", $out), true);
			$found = (int) ($res["threats_found"] ?? 0);
			$_SESSION[$rc === 0 && is_array($res) ? "ok_msg" : "error_msg"] =
				$rc !== 0 || !is_array($res)
					? __tr(
						"Malware scan could not complete.",
						"Zararlı yazılım taraması tamamlanamadı.",
					)
					: ($found > 0
						? sprintf(
							__tr(
								"Scan finished on %s: %d threat(s) found.",
								"%s tarandı: %d tehdit tespit edildi.",
							),
							htmlspecialchars($d),
							$found,
						)
						: sprintf(__tr("Scan finished on %s: Clean.", "%s tarandı: Temiz."), $d));
		}
		header("Location: /list/autopilot/?tab=security");
		exit();
	}

	if ($act === "scan_config") {
		$u = trim((string) ($_POST["scan_user"] ?? $actor));
		$d = trim((string) ($_POST["scan_domain"] ?? ""));
		$mode = !empty($_POST["fix_mode"]) && $_POST["fix_mode"] === "fix" ? "fix" : "report";
		if ($d !== "") {
			exec(
				HESTIA_CMD .
					"v-scan-web-domain-config " .
					quoteshellarg($u) .
					" " .
					quoteshellarg($d) .
					" " .
					quoteshellarg($mode),
				$out,
				$rc,
			);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] = htmlspecialchars(
				implode(" | ", array_slice($out, 0, 5)),
			);
		}
		header("Location: /list/autopilot/?tab=security");
		exit();
	}

	if ($act === "unban_ip") {
		$ip = trim((string) ($_POST["ban_ip"] ?? ""));
		$chain = trim((string) ($_POST["ban_chain"] ?? "WEB"));
		if ($ip !== "") {
			exec(
				HESTIA_CMD .
					"v-delete-firewall-ban " .
					quoteshellarg($ip) .
					" " .
					quoteshellarg($chain),
				$out,
				$rc,
			);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0
					? __tr("IP unbanned: ", "IP engeli kaldırıldı: ") . htmlspecialchars($ip)
					: implode(" ", $out);
		}
		header("Location: /list/autopilot/?tab=security");
		exit();
	}

	if ($act === "ban_ip_quick" || $act === "unban_ip_quick") {
		$ip = trim((string) ($_POST["ban_ip"] ?? ""));
		$ret_dom = trim((string) ($_POST["analytics_domain"] ?? "all"));
		$ret_per = trim((string) ($_POST["analytics_period"] ?? "24h"));
		$unban = $act === "unban_ip_quick";
		if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
			$_SESSION["error_msg"] = __tr(
				"Enter a valid IPv4 address.",
				"Geçerli bir IPv4 adresi girin.",
			);
		} elseif (!$unban && $ip === ($_SERVER["REMOTE_ADDR"] ?? "")) {
			$_SESSION["error_msg"] = __tr(
				"Your current connection cannot be blocked here.",
				"Bu ekrandan kendi bağlantınızı engelleyemezsiniz.",
			);
		} else {
			$command = $unban ? "v-delete-firewall-ban" : "v-add-firewall-ban";
			exec(HESTIA_CMD . $command . " " . quoteshellarg($ip) . " WEB 2>&1", $out, $rc);
			if ($rc !== 0) {
				$_SESSION["error_msg"] =
					__tr(
						"Firewall could not complete the operation. ",
						"Güvenlik duvarı işlemi tamamlayamadı. ",
					) . implode(" ", $out);
			} else {
				$message = $unban
					? __tr(
						"%s: direct-web firewall rule removed.",
						"%s: doğrudan web erişimi engeli kaldırıldı.",
					)
					: (in_array("ALREADY_BANNED", $out, true)
						? __tr(
							"%s already has an active web firewall rule.",
							"%s için web güvenlik duvarı kuralı zaten aktif.",
						)
						: __tr(
							"%s: direct-web firewall rule is active.",
							"%s: doğrudan web erişimi engellendi.",
						));
				$_SESSION["ok_msg"] = sprintf($message, $ip);
			}
		}
		session_write_close();
		header(
			"Location: /list/autopilot/?tab=analytics&domain=" .
				urlencode($ret_dom) .
				"&period=" .
				urlencode($ret_per),
		);
		exit();
	}

	if ($act === "whitelist_save") {
		$mode = trim((string) ($_POST["wl_mode"] ?? "set"));
		$ips =
			$mode === "add_my_ip"
				? $_SERVER["REMOTE_ADDR"] ?? ""
				: trim((string) ($_POST["wl_ips"] ?? ""));
		$cli_mode = $mode === "add_my_ip" ? "add" : "set";
		exec(
			HESTIA_CMD .
				"v-set-sys-global-whitelist " .
				quoteshellarg($cli_mode) .
				" " .
				quoteshellarg($ips),
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Global IP whitelist updated.", "Global IP beyaz listesi güncellendi.")
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=security");
		exit();
	}

	if (in_array($act, ["aide_check", "aide_rebaseline", "aide_setup", "cve_rescan"], true)) {
		$launch_bg($act === "cve_rescan" ? "cve" : $act, "normal", !empty($_POST["refresh_apt"]));
		session_write_close();
		header("Location: /list/autopilot/?tab=security");
		exit();
	}

	if ($act === "queue_security_patch") {
		exec(
			HESTIA_CMD .
				"v-autopilot dispatch --module maintenance --action-type security_patch --target system" .
				" --title " .
				quoteshellarg("Install OS Security Updates") .
				" --summary " .
				quoteshellarg(
					"Install pending Debian/Ubuntu security-only apt updates (skipping Nginx cache purge).",
				) .
				" --severity high",
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr(
					"Security patch routed via Autopilot policy.",
					"Güvenlik yaması Otopilot politikasına iletildi.",
				)
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=security");
		exit();
	}

	// ---- Healing Tab Actions ----
	if ($act === "healing_scan") {
		$mode = ($_POST["scan_mode"] ?? "force") === "observe" ? "observe" : "force";
		exec(HESTIA_CMD . "v-monitor-sys-healing " . quoteshellarg($mode), $out, $rc);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Self-healing scan finished.", "Oto-onarım taraması tamamlandı.")
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=healing");
		exit();
	}

	if ($act === "healing_clear") {
		exec(HESTIA_CMD . "v-monitor-sys-healing clear", $out, $rc);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Healing event history cleared.", "Onarım olay geçmişi temizlendi.")
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=healing");
		exit();
	}

	// ---- Resources & DB Tab Actions ----
	if ($act === "tune_resources") {
		$dry = !empty($_POST["dry_run"]) ? " --dry-run" : "";
		exec(HESTIA_CMD . "v-tune-sys-resources" . $dry, $out, $rc);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr(
					"Smart resource tuning completed.",
					"Akıllı kaynak optimizasyonu tamamlandı.",
				)
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=resources");
		exit();
	}

	if ($act === "change_priority") {
		$u = trim((string) ($_POST["target_user"] ?? $actor));
		$d = trim((string) ($_POST["target_domain"] ?? ""));
		$p = max(0, min(5, (int) ($_POST["priority"] ?? 0)));
		if ($d !== "") {
			exec(
				HESTIA_CMD .
					"v-set-web-domain-priority " .
					quoteshellarg($u) .
					" " .
					quoteshellarg($d) .
					" " .
					quoteshellarg((string) $p),
				$out,
				$rc,
			);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0
					? __tr("Priority updated for ", "Öncelik güncellendi: ") . htmlspecialchars($d)
					: implode(" ", $out);
		}
		header("Location: /list/autopilot/?tab=resources");
		exit();
	}

	if ($act === "service_action") {
		$svc = trim((string) ($_POST["service_name"] ?? ""));
		$op = in_array($_POST["service_op"] ?? "restart", ["start", "stop", "restart"], true)
			? $_POST["service_op"]
			: "restart";
		if ($svc !== "") {
			exec(HESTIA_CMD . "v-" . $op . "-service " . quoteshellarg($svc) . " no", $out, $rc);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0 ? htmlspecialchars($svc) . " -> " . strtoupper($op) : implode(" ", $out);
		}
		header("Location: /list/autopilot/?tab=resources");
		exit();
	}

	if ($act === "docker_action") {
		$app = trim((string) ($_POST["app_name"] ?? ""));
		$op = in_array($_POST["docker_op"] ?? "restart", ["restart", "suspend", "unsuspend"], true)
			? $_POST["docker_op"]
			: "restart";
		if ($app !== "") {
			exec(HESTIA_CMD . "v-" . $op . "-docker-app " . quoteshellarg($app), $out, $rc);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0
					? "Docker " . htmlspecialchars($app) . " -> " . strtoupper($op)
					: implode(" ", $out);
		}
		header("Location: /list/autopilot/?tab=resources");
		exit();
	}

	if ($act === "apply_sql_index") {
		$u = trim((string) ($_POST["db_user"] ?? $actor));
		$db = trim((string) ($_POST["db_name"] ?? ""));
		$sql = trim((string) ($_POST["index_sql"] ?? ""));
		$via_policy = !empty($_POST["via_policy"]);
		if ($db !== "" && $sql !== "") {
			if ($via_policy) {
				$payload = json_encode(["user" => $u, "database" => $db, "sql" => $sql]);
				exec(
					HESTIA_CMD .
						"v-autopilot dispatch --module db_optimizer --action-type apply_sql_index --target " .
						quoteshellarg($db) .
						" --title " .
						quoteshellarg("Apply EXPLAIN Index on $db") .
						" --summary " .
						quoteshellarg($sql) .
						" --payload " .
						quoteshellarg($payload) .
						" --severity warning",
					$out,
					$rc,
				);
			} else {
				exec(
					HESTIA_CMD .
						"v-apply-mysql-index " .
						quoteshellarg($u) .
						" " .
						quoteshellarg($db) .
						" " .
						quoteshellarg($sql),
					$out,
					$rc,
				);
			}
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0
					? __tr("Index operation processed.", "İndeks işlemi işlendi.")
					: htmlspecialchars(implode(" ", $out));
		}
		header("Location: /list/autopilot/?tab=resources");
		exit();
	}

	if ($act === "toggle_slow_log") {
		$op = ($_POST["slow_op"] ?? "on") === "reset" ? "reset" : "on 1";
		exec(HESTIA_CMD . "v-change-sys-mysql-slowlog " . $op, $out, $rc);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("MySQL slow query log updated.", "MySQL yavaş sorgu günlüğü güncellendi.")
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=resources");
		exit();
	}

	// ---- Anomalies Tab Actions ----
	if ($act === "collect_anomalies") {
		exec(HESTIA_CMD . "v-collect-domain-metrics all", $o1, $r1);
		exec(HESTIA_CMD . "v-detect-domain-anomalies all", $o2, $r2);
		$_SESSION["ok_msg"] = __tr(
			"Seasonal anomaly metrics collected and analyzed.",
			"Mevsimsel anomali metrikleri toplandı ve analiz edildi.",
		);
		header("Location: /list/autopilot/?tab=anomalies");
		exit();
	}

	if ($act === "ack_anomaly") {
		$dom = trim((string) ($_POST["anom_domain"] ?? ""));
		$aid = trim((string) ($_POST["anom_id"] ?? ""));
		if ($dom !== "" && $aid !== "") {
			exec(
				HESTIA_CMD .
					"v-detect-domain-anomalies ack " .
					quoteshellarg($dom) .
					" " .
					quoteshellarg($aid),
				$out,
				$rc,
			);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0
					? __tr("Anomaly acknowledged and closed.", "Anomali onaylandı ve kapatıldı.")
					: __tr("Could not acknowledge anomaly.", "Anomali kapatılamadı.");
		}
		header("Location: /list/autopilot/?tab=anomalies");
		exit();
	}

	// ---- Operations Tab Actions ----
	if ($act === "save_heartbeat") {
		$url = trim((string) ($_POST["hb_url"] ?? ""));
		$mins = max(1, min(1440, (int) ($_POST["hb_minutes"] ?? 5)));
		if ($url !== "" && preg_match("#^https://#i", $url)) {
			exec(
				HESTIA_CMD .
					"v-set-sys-heartbeat " .
					quoteshellarg($url) .
					" " .
					quoteshellarg((string) $mins),
				$out,
				$rc,
			);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0
					? __tr("Heartbeat watchdog saved.", "Heartbeat izleyici kaydedildi.")
					: implode(" ", $out);
		} else {
			$_SESSION["error_msg"] = __tr(
				"Heartbeat URL must start with https://",
				"Heartbeat URL'si https:// ile başlamalıdır.",
			);
		}
		header("Location: /list/autopilot/?tab=operations");
		exit();
	}

	if ($act === "delete_heartbeat") {
		exec(HESTIA_CMD . "v-set-sys-heartbeat delete", $out, $rc);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Heartbeat watchdog removed.", "Heartbeat izleyici kaldırıldı.")
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=operations");
		exit();
	}

	if ($act === "run_maintenance") {
		$launch_bg(
			"maintenance",
			"normal",
			!empty($_POST["security_updates"]),
			!empty($_POST["skip_cache_purge"]),
		);
		session_write_close();
		header("Location: /list/autopilot/?tab=operations");
		exit();
	}

	if ($act === "save_email_notify") {
		$email = trim((string) ($_POST["notify_email"] ?? ""));
		$level = in_array($_POST["notify_level"] ?? "warning", ["all", "warning", "critical"], true)
			? $_POST["notify_level"]
			: "warning";
		$sname = trim((string) ($_POST["sender_name"] ?? "NexviaCP Autopilot"));
		$semail = trim((string) ($_POST["sender_email"] ?? ""));
		$enabled = !empty($_POST["notify_enabled"]) ? "yes" : "no";
		exec(
			HESTIA_CMD .
				"v-set-sys-notification-email " .
				quoteshellarg($email) .
				" " .
				quoteshellarg($level) .
				" " .
				quoteshellarg($sname) .
				" " .
				quoteshellarg($semail) .
				" " .
				quoteshellarg($enabled),
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr(
					"Email notification settings updated.",
					"E-posta bildirim ayarları güncellendi.",
				)
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=operations");
		exit();
	}

	if ($act === "test_email_notify") {
		exec(
			HESTIA_CMD .
				"v-send-sys-notification " .
				quoteshellarg(
					__tr("[NexviaCP] Email notification test", "[NexviaCP] E-posta bildirim testi"),
				) .
				" " .
				quoteshellarg(
					__tr(
						"This message verifies your Autopilot notification settings.",
						"Bu mesaj Otopilot bildirim ayarlarını doğrulamak için gönderildi.",
					),
				) .
				" INFO '' test 2>&1",
			$out,
			$rc,
		);
		$accepted = $rc === 0 && str_starts_with(implode("\n", $out), "[+] SUCCESS:");
		$_SESSION[$accepted ? "ok_msg" : "error_msg"] = $accepted
			? __tr(
				"The mail service accepted the test for delivery.",
				"Test e-postası teslim edilmek üzere posta hizmetine iletildi.",
			)
			: __tr(
				"The mail service could not accept the test. Check recipient settings.",
				"Posta hizmeti testi kabul etmedi. Alıcı ayarlarını kontrol edin.",
			);
		header("Location: /list/autopilot/?tab=operations");
		exit();
	}

	if ($act === "add_notify_channel") {
		$cname = trim((string) ($_POST["ch_name"] ?? ""));
		$ctype = in_array(
			$_POST["ch_type"] ?? "telegram",
			["telegram", "discord", "slack", "webhook"],
			true,
		)
			? $_POST["ch_type"]
			: "telegram";
		$ctarget = trim((string) ($_POST["ch_target"] ?? ""));
		$cevents = trim((string) ($_POST["ch_events"] ?? "all"));
		if ($cname !== "" && $ctarget !== "") {
			exec(
				HESTIA_CMD .
					"v-set-sys-notify-channel " .
					quoteshellarg($cname) .
					" " .
					quoteshellarg($ctype) .
					" " .
					quoteshellarg($ctarget) .
					" " .
					quoteshellarg($cevents),
				$out,
				$rc,
			);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0
					? __tr("Notification channel saved.", "Bildirim kanalı kaydedildi.")
					: implode(" ", $out);
		}
		header("Location: /list/autopilot/?tab=operations");
		exit();
	}

	if ($act === "delete_notify_channel") {
		$cname = trim((string) ($_POST["ch_name"] ?? ""));
		if ($cname !== "") {
			exec(HESTIA_CMD . "v-delete-sys-notify-channel " . quoteshellarg($cname), $out, $rc);
			$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
				$rc === 0 ? __tr("Channel removed.", "Kanal silindi.") : implode(" ", $out);
		}
		header("Location: /list/autopilot/?tab=operations");
		exit();
	}

	if ($act === "test_notify_channel") {
		$cname = trim((string) ($_POST["ch_name"] ?? ""));
		exec(
			HESTIA_CMD .
				"v-notify-sys-channel " .
				quoteshellarg("NexviaCP Autopilot test alert") .
				" " .
				quoteshellarg($cname !== "" ? $cname : "all") .
				" " .
				quoteshellarg("Test: " . $cname),
			$out,
			$rc,
		);
		$_SESSION[$rc === 0 ? "ok_msg" : "error_msg"] =
			$rc === 0
				? __tr("Test notification sent.", "Test bildirimi gönderildi.")
				: implode(" ", $out);
		header("Location: /list/autopilot/?tab=operations");
		exit();
	}
}

// ---------------------------------------------------------------------------
// Data Loading: Unified Autopilot Snapshot + Active Tab Subsystem Details
// ---------------------------------------------------------------------------
$ap_out = [];
exec(HESTIA_CMD . "v-autopilot status json", $ap_out, $ap_rc);
$autopilot = json_decode(implode("\n", $ap_out), true);
if (!is_array($autopilot)) {
	$autopilot = [
		"policy" => ["enabled" => true, "modules" => [], "safety" => []],
		"modules" => [],
		"scores" => [
			"health_score" => 100,
			"shield_score" => 100,
			"health_reasons" => [],
			"shield_reasons" => [],
		],
		"host" => [
			"memory" => ["total_mb" => 0, "used_mb" => 0, "used_pct" => 0],
			"ram_budget_pct" => 85,
			"ram_budget_mb" => 0,
			"allocated_mb" => 0,
			"psi_cpu_avg60" => 0,
			"psi_mem_avg60" => 0,
			"loadavg" => [0, 0, 0],
		],
		"subsystems" => [],
		"counts" => [
			"pending_approvals" => 0,
			"active_incidents" => 0,
			"open_breakers" => 0,
			"attack_locks" => 0,
			"rollbackable_actions" => 0,
		],
		"approvals" => [],
		"incidents" => [],
		"actions" => [],
		"circuit_breakers" => [],
		"attack_locks" => [],
	];
}

// Tab-scoped lazy data fetches (keeps every tab fast)
$security_data = [];
$global_whitelist = [];
$cve_data = [];
$healing_data = [];
$gov_data = [];
$services_data = [];
$docker_apps = [];
$slow_queries_data = [];
$anomalies_data = [];
$raw_period = (string) ($_GET["period"] ?? "7d");
$anom_period = in_array($raw_period, ["24h", "7d", "30d", "90d", "all"], true) ? $raw_period : "7d";
$analytics_domain = preg_replace("/[^a-zA-Z0-9._-]/", "", (string) ($_GET["domain"] ?? "all"));
if ($analytics_domain === "") {
	$analytics_domain = "all";
}
$raw_aperiod = (string) ($_GET["period"] ?? "24h");
$analytics_period = in_array($raw_aperiod, ["1h", "24h", "7d", "30d"], true) ? $raw_aperiod : "24h";
$analytics_data = [];
$heartbeat_status = "";
$certs_data = [];
$maintenance_data = [];
$notify_channels = [];

if ($active_tab === "analytics") {
	exec(
		HESTIA_CMD .
			"v-autopilot analytics --domain " .
			quoteshellarg($analytics_domain) .
			" --period " .
			quoteshellarg($analytics_period),
		$o_ana,
		$r_ana,
	);
	$analytics_data = json_decode(implode("\n", $o_ana), true) ?: [];
} elseif ($active_tab === "security") {
	exec(HESTIA_CMD . "v-list-sys-security-threats all json", $o_sec, $r_sec);
	$security_data = json_decode(implode("", $o_sec), true) ?: [];
	exec(HESTIA_CMD . "v-set-sys-global-whitelist list", $o_wl, $r_wl);
	$global_whitelist = array_values(array_filter(array_map("trim", $o_wl)));
	$cve_data = $autopilot["subsystems"]["cves"]["raw"] ?? [];
} elseif ($active_tab === "healing") {
	exec(HESTIA_CMD . "v-list-sys-healing-events json", $o_heal, $r_heal);
	$healing_data = json_decode(implode("", $o_heal), true) ?: [];
} elseif ($active_tab === "resources") {
	exec(HESTIA_CMD . "v-list-resource-governance json", $o_gov, $r_gov);
	$gov_data = json_decode(implode("", $o_gov), true) ?: [];
	exec(HESTIA_CMD . "v-list-sys-services json", $o_svc, $r_svc);
	$services_data = json_decode(implode("", $o_svc), true) ?: [];
	exec(HESTIA_CMD . "v-list-docker-apps json", $o_dck, $r_dck);
	$docker_apps = json_decode(implode("", $o_dck), true) ?: [];
	exec(HESTIA_CMD . "v-analyze-mysql-queries auto 10 json", $o_sql, $r_sql);
	$slow_queries_data = json_decode(implode("", $o_sql), true) ?: [];
} elseif ($active_tab === "anomalies") {
	exec(
		HESTIA_CMD . "v-list-domain-anomalies all " . quoteshellarg($anom_period) . " json",
		$o_an,
		$r_an,
	);
	$anomalies_data = json_decode(implode("", $o_an), true) ?: [];
} elseif ($active_tab === "operations") {
	exec(HESTIA_CMD . "v-ping-sys-heartbeat status", $o_hb, $r_hb);
	$heartbeat_status = implode("\n", $o_hb);
	exec(HESTIA_CMD . "v-check-sys-certs json", $o_ct, $r_ct);
	$certs_data = json_decode(implode("", $o_ct), true) ?: [];
	exec(HESTIA_CMD . "v-list-sys-maintenance json", $o_mt, $r_mt);
	$maintenance_data = json_decode(implode("", $o_mt), true) ?: [];
	exec(HESTIA_CMD . "v-list-sys-notify-channels json", $o_nc, $r_nc);
	$notify_channels = json_decode(implode("", $o_nc), true) ?: [];
	exec(HESTIA_CMD . "v-list-sys-healing-events json", $o_he, $r_he);
	$healing_data = json_decode(implode("", $o_he), true) ?: [];
}

render_page($user, $TAB, "list_autopilot");
flush();
unset($_SESSION["error_msg"]);
unset($_SESSION["ok_msg"]);
