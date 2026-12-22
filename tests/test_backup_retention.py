import datetime
import importlib.util
import pathlib
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("retention", ROOT / "lib/nexvia-backup-retention.py")
retention = importlib.util.module_from_spec(spec)
spec.loader.exec_module(retention)


def item(day, owner="alice"):
    name = f"{owner}.{day}_05-10-13.tar.aes"
    return {"Path": f"kullanicilar/{owner}/{day:%Y-%m}/{name}", "Name": name, "ModTime": "2030-01-01T00:00:00Z"}


class Retention(unittest.TestCase):
    def test_nightly_runs_leave_seven_days_and_four_weeks(self):
        start = datetime.date(2026, 1, 1)
        cloud = []
        for n in range(120):
            today = start + datetime.timedelta(days=n)
            cloud.append(item(today))
            gone = set(retention.prune(cloud, 14, "gfs", "global", "all", today))
            cloud = [i for i in cloud if i["Path"] not in gone]
            if n < 40:
                continue
            ages = [(today - retention.backup_date(i["Name"], "")).days for i in cloud]
            self.assertTrue(set(range(7)) <= set(ages), (today, ages))
            self.assertGreaterEqual(max(ages), 21, (today, ages))
            self.assertIn(len([a for a in ages if a > 6]), (3, 4, 5), (today, ages))

    def test_count_uses_the_backup_time_not_the_upload_time(self):
        today = datetime.date(2026, 5, 10)
        items = [item(today - datetime.timedelta(days=n)) for n in range(5)]
        items[4]["ModTime"] = "2031-01-01T00:00:00Z"
        gone = retention.prune(items, 3, "count", "global", "all", today)
        self.assertEqual(sorted(gone), sorted(i["Path"] for i in items[3:]))

    def test_unreadable_date_deletes_nothing(self):
        items = [{"Path": "a.old.tar", "ModTime": ""}] + [
            item(datetime.date(2020, 1, d), "a") for d in range(1, 9)
        ]
        self.assertEqual(retention.prune(items, 1, "gfs", "global", "all", datetime.date(2026, 1, 1)), [])

    def test_user_scope_never_lists_other_accounts(self):
        today = datetime.date(2026, 5, 10)
        items = [item(datetime.date(2020, 1, d), o) for d in range(1, 9) for o in ("alice", "bob")]
        gone = retention.prune(items, 1, "count", "user", "alice", today)
        self.assertEqual(len(gone), 7)
        self.assertTrue(all("alice." in p for p in gone))


if __name__ == "__main__":
    unittest.main()
