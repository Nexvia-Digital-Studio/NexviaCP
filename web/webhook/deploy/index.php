<?php
// Per-domain Customer GitHub Push Webhook Endpoint
// Unauthenticated endpoint: delegates HMAC-SHA256 verification, replay check,
// and branch matching to root-side v-check-web-domain-webhook via stdin.
// Never reveals whether a domain exists.

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

if (strtoupper((string) ($_SERVER["REQUEST_METHOD"] ?? "")) !== "POST") {
	header("Allow: POST");
	http_response_code(405);
	echo json_encode(["status" => "error", "message" => "Method not allowed"]);
	exit();
}

$max_body_bytes = 5 * 1024 * 1024; // 5 MB
if (isset($_SERVER["CONTENT_LENGTH"]) && (int) $_SERVER["CONTENT_LENGTH"] > $max_body_bytes) {
	http_response_code(413);
	echo json_encode(["status" => "error", "message" => "Payload too large"]);
	exit();
}

$payload_raw = file_get_contents("php://input", false, null, 0, $max_body_bytes + 1);
if ($payload_raw === false) {
	http_response_code(403);
	echo json_encode(["status" => "error", "message" => "Forbidden"]);
	exit();
}
if (strlen($payload_raw) > $max_body_bytes) {
	http_response_code(413);
	echo json_encode(["status" => "error", "message" => "Payload too large"]);
	exit();
}
if ($payload_raw === "") {
	http_response_code(403);
	echo json_encode(["status" => "error", "message" => "Forbidden"]);
	exit();
}

// Read headers case-insensitively
$headers = [];
if (function_exists("getallheaders")) {
	foreach (getallheaders() ?: [] as $hk => $hv) {
		$headers[strtolower((string) $hk)] = trim((string) $hv);
	}
}

$domain = strtolower(trim((string) ($_GET["domain"] ?? "")));
$signature =
	$headers["x-hub-signature-256"] ?? trim((string) ($_SERVER["HTTP_X_HUB_SIGNATURE_256"] ?? ""));
$delivery =
	$headers["x-github-delivery"] ?? trim((string) ($_SERVER["HTTP_X_GITHUB_DELIVERY"] ?? ""));

$domain_ok =
	$domain !== "" &&
	preg_match(
		'/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',
		$domain,
	) === 1;
$signature_ok = preg_match('/^sha256=[0-9a-fA-F]{64}$/', $signature) === 1;
$delivery_ok = preg_match('/^[A-Za-z0-9\-]{8,64}$/', $delivery) === 1;

if (!$domain_ok || !$signature_ok || !$delivery_ok) {
	http_response_code(403);
	echo json_encode(["status" => "error", "message" => "Forbidden"]);
	exit();
}

$cmd =
	"/usr/bin/sudo /usr/local/hestia/bin/v-check-web-domain-webhook " .
	escapeshellarg($domain) .
	" " .
	escapeshellarg($signature) .
	" " .
	escapeshellarg($delivery);

$descriptors = [
	0 => ["pipe", "r"],
	1 => ["pipe", "w"],
	2 => ["pipe", "w"],
];
$proc = @proc_open($cmd, $descriptors, $pipes);
if (!is_resource($proc)) {
	http_response_code(403);
	echo json_encode(["status" => "error", "message" => "Forbidden"]);
	exit();
}

$written = 0;
$len = strlen($payload_raw);
while ($written < $len) {
	$chunk = fwrite($pipes[0], substr($payload_raw, $written));
	if ($chunk === false || $chunk === 0) {
		break;
	}
	$written += $chunk;
}
fclose($pipes[0]);
stream_get_contents($pipes[1]);
fclose($pipes[1]);
stream_get_contents($pipes[2]);
fclose($pipes[2]);
$rc = proc_close($proc);

if ($rc === 0) {
	http_response_code(202);
	echo json_encode(["status" => "accepted"]);
	exit();
}

http_response_code(403);
echo json_encode(["status" => "error", "message" => "Forbidden"]);
exit();
