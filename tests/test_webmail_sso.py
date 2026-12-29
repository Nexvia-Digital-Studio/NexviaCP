"""Webmail SSO plugin: the master suffix must reach IMAP/SMTP exactly once."""
import json
import pathlib
import subprocess
import unittest

PLUGIN = pathlib.Path(__file__).resolve().parents[1] / (
    "install/deb/roundcube/plugins/nexvia_sso/nexvia_sso.php"
)

HARNESS = r"""
class rcube_plugin { public function add_hook($n, $c) {} }
class rcube {
    public static $name = '';
    public static function get_instance() { return new self(); }
    public function get_user_name() { return self::$name; }
}
require $argv[1];
$_SESSION = [];
$p = new nexvia_sso();
$smtp = fn() => $p->smtp_connect(['smtp_user' => '%u'])['smtp_user'];
$imap = fn($u) => $p->storage_connect(['user' => $u])['user'];
rcube::$name = 'info@example.com';
$out = ['password' => [$imap('info@example.com'), $smtp()]];

$creds = new ReflectionProperty('nexvia_sso', 'creds');
$creds->setAccessible(true);
$creds->setValue(null, ['user' => 'info@example.com', 'pass' => 'x']);
$out['login_user'] = $p->authenticate(['user' => '', 'pass' => ''])['user'];
$out['login_imap'] = $imap($out['login_user']);
$_SESSION['username'] = $out['login_user'];
$p->after_login([]);
$out['flag'] = $_SESSION['nexvia_sso'];
$out['session'] = [$imap('info@example.com'), $smtp()];
rcube::$name = 'info@example.com*nexviamaster';
$out['old_session'] = [$imap('info@example.com'), $smtp()];
echo json_encode($out);
"""


class WebmailSsoTest(unittest.TestCase):
    def test_master_suffix_is_sent_exactly_once(self):
        run = subprocess.run(
            ["php", "-d", "error_reporting=E_ALL & ~E_DEPRECATED", "-r", HARNESS, "--", str(PLUGIN)],
            capture_output=True, text=True, check=True,
        )
        out = json.loads(run.stdout)
        plain, master = "info@example.com", "info@example.com*nexviamaster"
        self.assertEqual(out["password"], [plain, "%u"])
        # Roundcube stores this name as user record and sender identity.
        self.assertEqual(out["login_user"], plain)
        self.assertEqual(out["login_imap"], master)
        self.assertTrue(out["flag"])
        self.assertEqual(out["session"], [master, master])
        self.assertEqual(out["old_session"], [master, master])


if __name__ == "__main__":
    unittest.main()
