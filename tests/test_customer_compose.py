#!/usr/bin/env python3
"""Customer compose allowlist: everything that reaches the host is refused."""
import importlib.util
import os
import tempfile
import unittest

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
spec = importlib.util.spec_from_file_location("cc", os.path.join(ROOT, "lib/nexvia-customer-compose.py"))
cc = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cc)


class CustomerCompose(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir = os.path.realpath(tmp.name)
        self.src, self.snap = os.path.join(self.dir, "src"), os.path.join(self.dir, "snap")
        os.makedirs(self.src)
        os.makedirs(os.path.join(self.snap, "conf"))
        for name, text in (("Dockerfile", "FROM node:22\nEXPOSE 8080\n"), ("conf/n.conf", "x")):
            with open(os.path.join(self.snap, name), "w") as fh:
                fh.write(text)

    def run_cfg(self, services, wanted=0, **top):
        return cc.convert({"services": services, **top}, self.src, self.snap, "nxc-1",
                          "20260101000000", 9100, "10.213.0.0/28", 1536, wanted)

    def refused(self, svc, **top):
        with self.assertRaises(cc.Rejected):
            self.run_cfg({"web": {"image": "nginx", "ports": [{"target": 80}], **svc}}, **top)

    def test_host_access_is_refused(self):
        for svc in (
            {"privileged": True}, {"network_mode": "host"}, {"pid": "host"}, {"ipc": "host"},
            {"cap_add": ["SYS_ADMIN"]}, {"devices": ["/dev/sda"]}, {"userns_mode": "host"},
            {"cgroup_parent": "/"}, {"security_opt": ["seccomp=unconfined"]}, {"sysctls": {"a": 1}},
            {"volumes_from": ["x"]}, {"secrets": [{"source": "a"}]}, {"configs": [{"source": "a"}]},
            {"post_start": [{"command": "id", "privileged": True}]}, {"runtime": "x"},
            {"some_future_option": True}, {"image": "nexvia-app-api"}, {"image": "nxc-abc-web:1"},
            {"volumes": [{"type": "bind", "source": "/", "target": "/h"}]},
            {"volumes": [{"type": "bind", "source": "/var/run/docker.sock", "target": "/s"}]},
            {"volumes": [{"type": "npipe", "source": "x", "target": "/s"}]},
        ):
            with self.subTest(svc=svc):
                self.refused(svc)

    def test_volume_driver_options_are_refused(self):
        vol = {"volumes": [{"type": "volume", "source": "d", "target": "/d"}]}
        for opts in ({"external": True}, {"driver": "nfs"},
                     {"driver_opts": {"type": "none", "o": "bind", "device": "/"}}):
            with self.subTest(opts=opts):
                self.refused(vol, volumes={"d": opts})

    def test_symlink_out_of_the_repo_is_refused(self):
        os.symlink("/etc", os.path.join(self.snap, "evil"))
        self.refused({"volumes": [{"type": "bind", "source": self.src + "/evil", "target": "/e"}]})
        self.refused({"build": {"context": self.src + "/evil"}})
        self.refused({"build": {"context": self.src, "dockerfile": "evil/passwd"}})

    def test_build_options(self):
        for build in ({"network": "host"}, {"privileged": True}, {"ssh": ["default"]},
                      {"secrets": [{"source": "a"}]}, {"additional_contexts": {"a": "/etc"}},
                      {"entitlements": ["security.insecure"]}, {"context": "https://x/y.git"}, {"context": "/etc"}):
            with self.subTest(build=build):
                self.refused({"build": {"context": self.src, **build}})

    def test_safe_output(self):
        out = self.run_cfg({
            "db": {"image": "postgres:17", "volumes": [{"type": "bind", "source": self.src + "/data", "target": "/var/lib/postgresql/data"}]},
            "web": {"build": {"context": self.src, "args": {"BUILDKIT_CACHE_MOUNT_NS": "other"}},
                    "container_name": "x", "ports": [{"target": 3000, "published": "80"}],
                    "volumes": [{"type": "bind", "source": self.src + "/conf/n.conf", "target": "/n.conf"}],
                    "depends_on": {"db": {"condition": "service_healthy", "required": True}}},
        })
        web, db = out["services"]["web"], out["services"]["db"]
        self.assertEqual(web["ports"][0]["host_ip"], "127.0.0.1")
        self.assertEqual(web["ports"][0]["published"], "9100")
        self.assertNotIn("ports", db)
        self.assertNotIn("container_name", web)
        self.assertEqual(web["build"]["args"]["BUILDKIT_CACHE_MOUNT_NS"], "nxc-1")
        self.assertTrue(web["volumes"][0]["read_only"])
        self.assertEqual(db["volumes"][0]["type"], "volume")
        for svc in (web, db):
            self.assertEqual(svc["cap_drop"], ["ALL"])
            self.assertIn("no-new-privileges:true", svc["security_opt"])
            self.assertEqual(svc["mem_limit"], "768m")

    def test_port_choice(self):
        one = {"app": {"build": {"context": self.src}}}
        self.assertEqual(self.run_cfg(one)["services"]["app"]["ports"][0]["target"], 8080)
        self.assertEqual(self.run_cfg(one, wanted=5000)["services"]["app"]["ports"][0]["target"], 5000)
        with self.assertRaises(cc.Rejected):
            self.run_cfg({"a": {"image": "x"}, "b": {"image": "y"}})


if __name__ == "__main__":
    unittest.main()
