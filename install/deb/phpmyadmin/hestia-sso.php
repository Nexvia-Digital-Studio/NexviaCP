<?php

/* Hestia way to enable support for SSO to PHPmyAdmin */
/* To install please run v-add-sys-pma-sso */

/* Following keys will get replaced when calling v-add-sys-pma-sso */
define("PHPMYADMIN_KEY", "%PHPMYADMIN_KEY%");
define("API_HOST_NAME", "%API_HOST_NAME%");
define("API_HESTIA_PORT", "%API_HESTIA_PORT%");
define("API_KEY", "%API_KEY%");

// Keep IP resolution in sync with the panel: it gates CF-Connecting-IP on
// the Cloudflare edge validator, so SSO must use the exact same rule.
if (is_file("/usr/local/hestia/web/inc/vendor/divinity76/cloudflare-ip-validator/src/CloudflareIpValidator.php")) {
	require_once "/usr/local/hestia/web/inc/vendor/divinity76/cloudflare-ip-validator/src/CloudflareIpValidator.php";
}

class Hestia_API {
	/** @var string */
	public $hostname;
	/** @var string */
	public $key;
	/** @var string */
	public $pma_key;
	/** @var string */
	private $api_url;
	public function __construct() {
		$this->hostname = "https://" . API_HOST_NAME . ":" . API_HESTIA_PORT . "/api/";
		$this->key = API_KEY;
		$this->pma_key = PHPMYADMIN_KEY;
	}

	/* Creates curl request */
	public function request($postvars) {
		$postdata = http_build_query($postvars);
		$curl = curl_init();
		curl_setopt($curl, CURLOPT_URL, $this->hostname);
		curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
		curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
		curl_setopt($curl, CURLOPT_POST, true);
		curl_setopt($curl, CURLOPT_POSTFIELDS, $postdata);
		$answer = curl_exec($curl);
		return $answer;
	}

	/* Creates an new temp user in mysql */
	public function create_temp_user($database, $user, $host) {
		$post_request = [
			"hash" => $this->key,
			"returncode" => "no",
			"cmd" => "v-add-database-temp-user",
			"arg1" => $user,
			"arg2" => $database,
			"arg3" => "mysql",
			"arg4" => $host,
		];
		$request = $this->request($post_request);
		$json = json_decode($request);
		if (json_last_error() == JSON_ERROR_NONE) {
			return $json;
		} else {
			trigger_error("Unable to connect over API please check api connection", E_USER_WARNING);
			return false;
		}
	}

	/* Delete an new temp user in mysql */
	public function delete_temp_user($database, $user, $dbuser, $host) {
		$post_request = [
			"hash" => $this->key,
			"returncode" => "yes",
			"cmd" => "v-delete-database-temp-user",
			"arg1" => $user,
			"arg2" => $database,
			"arg3" => $dbuser,
			"arg4" => "mysql",
			"arg5" => $host,
		];
		$request = $this->request($post_request);
		if (is_numeric($request) && $request == 0) {
			return true;
		} else {
			return false;
		}
	}

	public function get_user_ip() {
		// Must return the same single real client IP as the panel's
		// get_real_user_ip() (web/inc/helpers.php): list_db.php signs the
		// SSO token with that value, so a combined "proxy|client" string
		// never verifies behind Cloudflare.
		$ip = "";
		if (!empty($_SERVER["REMOTE_ADDR"]) && filter_var($_SERVER["REMOTE_ADDR"], FILTER_VALIDATE_IP)) {
			$ip = $_SERVER["REMOTE_ADDR"];
		}
		// CF-Connecting-IP carries the real client IP, but trust it only
		// when the connection really originates from a Cloudflare edge —
		// mirroring the panel's get_real_user_ip() one to one. A local
		// tunnel (e.g. cloudflared) makes REMOTE_ADDR 127.0.0.1; then the
		// panel signs with 127.0.0.1 and so must we, or tokens never verify.
		$cf_ip = $_SERVER["HTTP_CF_CONNECTING_IP"] ?? "";
		if (
			$ip !== "" &&
			filter_var($cf_ip, FILTER_VALIDATE_IP) &&
			class_exists("\Divinity76\CloudflareIpValidator\CloudflareIpValidator") &&
			\Divinity76\CloudflareIpValidator\CloudflareIpValidator::isCloudflareIp($ip)
		) {
			$ip = $cf_ip;
		}
		// Handling IPv4-mapped IPv6 address
		if (strpos($ip, ":") === 0 && strpos($ip, ".") > 0) {
			$ip = substr($ip, strrpos($ip, ":") + 1);
		}
		return $ip;
	}
}

function verify_token($database, $user, $ip, $time, $token) {
	// Hestia 1.10.10 hardening: use HMAC-SHA256 (avoids bcrypt 72-byte key truncation
	// forgery) + strict identifier validation and constant-time comparison.
	if (
		!is_string($database) ||
		!is_string($user) ||
		!is_string($token) ||
		!preg_match('/^[a-zA-Z0-9_.-]{1,64}$/', $database) ||
		!preg_match('/^[a-zA-Z0-9_.-]{1,32}$/', $user) ||
		!preg_match('/^[a-f0-9]{64}$/', $token)
	) {
		session_invalid();
	}
	$expected = hash_hmac("sha256", $database . "|" . $user . "|" . $ip . "|" . $time, PHPMYADMIN_KEY);
	$expected_srv = hash_hmac(
		"sha256",
		$database . "|" . $user . "|" . ($_SERVER["SERVER_ADDR"] ?? "") . "|" . $ip . "|" . $time,
		PHPMYADMIN_KEY,
	);
	if (!hash_equals($expected, $token) && !hash_equals($expected_srv, $token)) {
		trigger_error("Access denied: There is a security token mismatch " . $time, E_USER_WARNING);
		session_invalid();
	}
	return;
}
/* Need to have cookie visible from parent directory */
session_set_cookie_params(0, "/", "", true, true);
/* Create signon session */
$session_name = "SignonSession";
session_name($session_name);
@session_start();

function session_invalid() {
	global $session_name;
	//delete all current sessions
	session_destroy();
	setcookie($session_name, null, -1, "/");
	header("Location: " . dirname($_SERVER["PHP_SELF"]) . "/index.php");
	die();
}

$api = new Hestia_API();
if (!empty($_GET)) {
	if (isset($_GET["logout"])) {
		$api->delete_temp_user(
			$_SESSION["HESTIA_sso_database"],
			$_SESSION["HESTIA_sso_user"],
			$_SESSION["PMA_single_signon_user"],
			$_SESSION["HESTIA_sso_host"],
		);
		//remove session
		session_invalid();
	} else {
		if (isset($_GET["user"]) && isset($_GET["hestia_token"])) {
			$database = $_GET["database"];
			$user = $_GET["user"];
			$host = "localhost";
			$token = $_GET["hestia_token"];
			if (is_numeric($_GET["exp"])) {
				$time = $_GET["exp"];
			} else {
				$time = 0;
			}

			if ($time + 60 > time()) {
				//note: Possible issues with cloudflare due to ip obfuscation
				$ip = $api->get_user_ip();
				verify_token($database, $user, $ip, $time, $token);
				$id = session_id();
				//create a new temp user
				$data = $api->create_temp_user($database, $user, $host);
				if ($data) {
					$_SESSION["PMA_single_signon_user"] = $data->login->user;
					$_SESSION["PMA_single_signon_password"] = $data->login->password;
					$_SESSION["PMA_single_signon_host"] = $host;
					//save database / username to be used for sending logout notification.
					$_SESSION["HESTIA_sso_user"] = $user;
					$_SESSION["HESTIA_sso_database"] = $database;
					$_SESSION["HESTIA_sso_host"] = $host;

					@session_write_close();
					setcookie($session_name, $id, 0, "/");
					header("Location: " . dirname($_SERVER["PHP_SELF"]) . "/index.php");
					die();
				} else {
					session_invalid();
				}
			} else {
				trigger_error(
					"Link has been expired: System time: " .
						time() .
						" / Time provided in link: " .
						$time,
					E_USER_WARNING,
				);
				session_invalid();
			}
		}
	}
} else {
	session_invalid();
}
