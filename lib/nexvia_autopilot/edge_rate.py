"""Maintain one temporary Cloudflare rate limit per zone for confirmed abuse."""

from collections import Counter
import json
from pathlib import Path
import re
import time
from urllib.error import HTTPError
from urllib.request import Request, urlopen
from uuid import uuid4

from .policy import atomic_write_json, file_lock, get_hestia_dir, get_module_mode, get_state_dir, load_policy, read_json
from .telemetry import read_recent_log_events

PHASE = "http_ratelimit"
API_ROOT = "https://api.cloudflare.com/client/v4"
SAFE_PATH = re.compile(r"/[A-Za-z0-9_.~/-]{1,140}")
OBSERVE_SECONDS = 120
BURST_SECONDS = 10
MIN_REJECTIONS = 40
REQUEST_LIMIT = 30
TTL_SECONDS = 15 * 60


def find_candidates(log_dir: Path, now: float) -> list[dict]:
    candidates = []
    for log in log_dir.glob("*.log"):
        domain = log.name[:-4]
        try:
            if domain.endswith(".error") or log.stat().st_mtime < now - OBSERVE_SECONDS:
                continue
        except FileNotFoundError:
            continue
        accepted = set()
        bursts = {}
        for event in read_recent_log_events(
            log, OBSERVE_SECONDS, now, 256 * 1024, include_native_request=True
        ):
            path = event.uri.split("?", 1)[0]
            if not SAFE_PATH.fullmatch(path) or path.startswith(("/.well-known/", "//")):
                continue
            if 200 <= event.status < 400:
                accepted.add(path)
            if event.status in (403, 429):
                bursts.setdefault((path, event.ip), []).append(event.ts_utc)
        best = Counter()
        for (path, _), timestamps in bursts.items():
            if path in accepted or len(timestamps) < MIN_REJECTIONS:
                continue
            start = 0
            timestamps.sort()
            for end, stamp in enumerate(timestamps):
                while stamp - timestamps[start] >= BURST_SECONDS:
                    start += 1
                best[path] = max(best[path], end - start + 1)
        if best:
            path, rejected = max(best.items(), key=lambda pair: (pair[1], pair[0]))
            if rejected >= MIN_REJECTIONS:
                candidates.append({"domain": domain, "path": path, "rejections_in_10s": rejected})
    return sorted(candidates, key=lambda item: item["rejections_in_10s"], reverse=True)


class Cloudflare:
    def __init__(self):
        config = get_hestia_dir() / "conf" / "hestia.conf"
        self.token = next(
            (line.partition("=")[2].strip().strip("'\"") for line in config.read_text().splitlines()
             if line.startswith("CF_API_TOKEN=")),
            "",
        )
        if not self.token:
            raise ValueError("CF_API_TOKEN is unavailable")

    def call(self, method: str, path: str, data: dict | None = None, *, missing_ok: bool = False):
        request = Request(API_ROOT + path, method=method,
                          data=json.dumps(data).encode() if data is not None else None,
                          headers={"Authorization": f"Bearer {self.token}", "Content-Type": "application/json"})
        try:
            with urlopen(request, timeout=8) as response:
                return json.load(response)["result"]
        except HTTPError as error:
            if missing_ok and error.code == 404:
                return None
            codes = [item.get("code") for item in json.load(error).get("errors", [])]
            raise RuntimeError(f"Cloudflare HTTP {error.code}, codes {codes}") from None

    def zones(self) -> dict:
        zones = {}
        page = 1
        while True:
            rows = self.call("GET", f"/zones?status=active&per_page=50&page={page}")
            zones.update({row["name"]: row["id"] for row in rows})
            if len(rows) < 50:
                return zones
            page += 1


def rule_payload(rule: dict) -> dict:
    return {
        "ref": rule["ref"],
        "description": "NexviaCP temporary automated rate limit",
        "expression": f'(http.request.uri.path eq {json.dumps(rule["path"])} and not cf.client.bot)',
        "action": "block",
        "enabled": True,
        "ratelimit": {
            "characteristics": ["cf.colo.id", "ip.src"],
            "period": BURST_SECONDS,
            "requests_per_period": REQUEST_LIMIT,
            "mitigation_timeout": BURST_SECONDS,
        },
    }


def reconcile(client: Cloudflare, entry: dict, now: float, enabled: bool) -> str:
    base = f'/zones/{entry["zone_id"]}/rulesets'
    phase = f"{base}/phases/{PHASE}/entrypoint"
    ruleset = client.call("GET", phase, missing_ok=True)
    rules = ruleset.get("rules", []) if ruleset else []
    owned = next((rule for rule in rules if rule.get("ref") == entry["ref"]), None)
    if not enabled or now >= entry["expires_at"]:
        if owned:
            client.call("DELETE", f'{base}/{ruleset["id"]}/rules/{owned["id"]}', missing_ok=True)
        return "removed"
    if owned:
        return "active"
    if entry.get("active"):
        # An operator removed our rule. Respect that decision until cooldown expires.
        return "removed"
    if rules:
        return "occupied"
    payload = rule_payload(entry)
    if ruleset:
        response = client.call("POST", f'{base}/{ruleset["id"]}/rules', payload)
    else:
        response = client.call("POST", base, {"name": "default", "kind": "zone", "phase": PHASE, "rules": [payload]})
    if not any(rule.get("ref") == entry["ref"] and rule.get("enabled") for rule in response.get("rules", [])):
        raise RuntimeError("Cloudflare did not confirm the new rate rule")
    return "created"


def tick(*, dry_run: bool = False) -> list[dict]:
    now = time.time()
    state_path = get_state_dir() / "edge-rate.json"
    if dry_run:
        return find_candidates(Path("/var/log/nginx/domains"), now)
    pol = load_policy()
    enabled = pol.get("enabled", True) and get_module_mode("waf", pol) == "auto"
    with file_lock("edge-rate", blocking=False) as acquired:
        if not acquired:
            return []
        state = read_json(state_path, {})
        candidates = find_candidates(Path("/var/log/nginx/domains"), now) if enabled else []
        pending = {name: entry for name, entry in state.items()
                   if "cooldown_until" not in entry and (not entry.get("active") or not enabled or now >= entry["expires_at"])}
        if not pending and not candidates:
            return []
        client = Cloudflare()
        results = []
        def save():
            atomic_write_json(state_path, state, mode=0o600)

        if candidates:
            try:
                zones = client.zones()
            except (OSError, RuntimeError, ValueError) as error:
                zones = {}
                results.append({"status": "error", "reason": str(error)})
            for candidate in candidates:
                domain = candidate["domain"]
                zone = max((name for name in zones if domain == name or domain.endswith("." + name)),
                           key=len, default=None)
                if not zone or zone in pending:
                    continue
                existing = state.get(zone)
                if existing and existing.get("cooldown_until", now + 1) > now:
                    continue
                entry = {**candidate, "zone_id": zones[zone], "expires_at": int(now) + TTL_SECONDS,
                         "ref": "nexvia_autopilot_rate_" + uuid4().hex}
                pending[zone] = state[zone] = entry
                save()

        for zone, entry in pending.items():
            result = {"zone": zone, "source_domain": entry["domain"], "path": entry["path"],
                      "expires_at": entry["expires_at"], "rejections_in_10s": entry["rejections_in_10s"]}
            try:
                status = reconcile(client, entry, now, enabled)
                if status in ("created", "active"):
                    entry["active"] = True
                else:
                    state[zone] = {"cooldown_until": int(now) + TTL_SECONDS}
                result["status"] = status
            except (OSError, RuntimeError, ValueError) as error:
                result.update(status="error", reason=str(error))
            results.append(result)
            save()
        return results
