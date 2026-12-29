<?php

/**
 * Nexvia SSO — passwordless webmail login via panel-issued HMAC token.
 *
 * The panel (only for an authenticated panel session that owns the mail
 * domain) redirects the browser to:  ?_nxvsso=<token>
 *
 * Token payload: "<account>@<domain>;<expiry-unixts>", base64url, signed
 * HMAC-SHA256 with a server-side key. The token NEVER contains any
 * password. IMAP login happens via a Dovecot master user whose secret
 * lives only on this server.
 */
class nexvia_sso extends rcube_plugin {
	private const MASTER_SUFFIX = "*nexviamaster";

	private static ?array $creds = null;

	// True while this request is an SSO login; $_SESSION is not usable yet.
	private static bool $sso_login = false;

	public function init() {
		$this->add_hook("startup", [$this, "startup"]);
		$this->add_hook("authenticate", [$this, "authenticate"]);
		$this->add_hook("login_after", [$this, "after_login"]);
		$this->add_hook("storage_connect", [$this, "storage_connect"]);
		$this->add_hook("smtp_connect", [$this, "smtp_connect"]);
	}

	public function startup($args) {
		if (!isset($_GET["_nxvsso"])) {
			return $args;
		}

		$rcmail = rcube::get_instance();
		$data = $this->verify($_GET["_nxvsso"]);

		if ($data === false) {
			if (empty($_SESSION["user_id"]) && $rcmail->task == "login") {
				$rcmail->output->show_message(
					"Oturum bağlantısı geçersiz veya süresi geçmiş. Lütfen giriş yapın.",
					"error",
				);
			}
			return $args;
		}

		$master = @file_get_contents("/etc/roundcube/nexvia-sso.secret");
		$master = $master === false ? "" : trim($master);
		if ($master === "") {
			return $args;
		}

		// A valid token always wins over whatever session the browser holds:
		// a stale/broken session must not lock the user out of the SSO button.
		if (!empty($_SESSION["user_id"])) {
			$rcmail->kill_session();
		}

		// Stage credentials in-process: index.php purges the session before
		// the authenticate hook fires, so $_SESSION would be wiped here.
		self::$creds = [
			"user" => $data["account"],
			"pass" => $master,
		];

		$args["task"] = "login";
		$args["action"] = "login";

		return $args;
	}

	public function authenticate($args) {
		if (empty(self::$creds) || !empty($_SESSION["user_id"])) {
			return $args;
		}

		$args["user"] = self::$creds["user"];
		$args["pass"] = self::$creds["pass"];
		$args["valid"] = true;
		$args["cookiecheck"] = false;
		self::$creds = null;
		self::$sso_login = true;

		return $args;
	}

	public function after_login($args) {
		// Roundcube only ever knows the real account name, so the user record
		// and sender identity match a normal password login. The master suffix
		// is added on the wire only — see storage_connect and smtp_connect.
		// $_SESSION['password'] already holds rcmail::encrypt(master secret)
		// at this point; encrypting again would corrupt every reconnect.
		if (self::$sso_login) {
			$_SESSION["nexvia_sso"] = true;
			self::$sso_login = false;
		}

		return $args;
	}

	public function storage_connect($args) {
		// Roundcube 1.7 fires 'storage_connect' (NOT 'imap_connect') for every
		// IMAP connection, including reconnects on later requests.
		if ($this->is_sso() && isset($args["user"])) {
			$args["user"] = $this->master_login($args["user"]);
		}
		return $args;
	}

	public function smtp_connect($args) {
		// Resolve '%u' here: Roundcube expands it from the user record, which
		// for sessions opened by older plugin versions already has the suffix.
		// Appending blindly sent it twice and SMTP answered 535.
		if ($this->is_sso() && !empty($args["smtp_user"])) {
			$user = str_replace(
				"%u",
				(string) rcube::get_instance()->get_user_name(),
				$args["smtp_user"],
			);
			$args["smtp_user"] = $this->master_login($user);
		}
		return $args;
	}

	private function is_sso() {
		return self::$sso_login || !empty($_SESSION["nexvia_sso"]);
	}

	private function master_login($user) {
		return str_replace(self::MASTER_SUFFIX, "", $user) . self::MASTER_SUFFIX;
	}

	/**
	 * Verify HMAC token. Returns ['account'=>..,'exp'=>..] or false.
	 */
	private function verify($token) {
		if (!is_string($token) || strlen($token) > 512 || substr_count($token, ".") !== 1) {
			return false;
		}

		[$b64, $sig] = explode(".", $token);

		if (!preg_match('/^[A-Za-z0-9_-]+$/', $b64) || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
			return false;
		}

		$key = @file_get_contents("/etc/roundcube/nexvia-sso-hmac.key");
		$key = $key === false ? "" : trim($key);
		if ($key === "") {
			return false;
		}

		$b = $b64 . str_repeat("=", (4 - (strlen($b64) % 4)) % 4);
		$payload = @base64_decode(strtr($b, "-_", "+/"), true);
		if ($payload === false || substr_count($payload, ";") !== 1) {
			return false;
		}

		[$account, $exp] = explode(";", $payload);
		if (
			!filter_var($account, FILTER_VALIDATE_EMAIL) ||
			!ctype_digit($exp) ||
			(int) $exp < time()
		) {
			return false;
		}

		$calc = hash_hmac("sha256", $payload, $key);
		if (!hash_equals($calc, $sig)) {
			return false;
		}

		return ["account" => $account, "exp" => (int) $exp];
	}
}
