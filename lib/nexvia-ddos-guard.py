#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
NexviaCP Cloudflare DDoS Guard
==============================
Distress-first, baseline-learning DDoS detector with automatic Cloudflare
"Under Attack" escalation. Companion philosophy to lib/nexvia-demand-engine.py:
never a single hard request threshold — the decision emerges from multiple
signals compared against the server's OWN learned normal.

Signals (weighted into a 0-100 attack score):
  40%  request-wave deviation from hour-of-day baseline (log-scaled ratio)
  20%  client concentration (single real client dominating traffic)
  35%  system distress (CPU/mem PSI, load vs cores, response-time regression)
  15%  error burst (4xx/5xx share during abnormal load)
  +    emergency SYN flood booster (bypasses debate, caps the score)

Decision machine (hysteretic, anti-flapping):
  calm -> attack : score >= ATTACK_ON (55) or SYN emergency
  attack -> calm : score < ATTACK_OFF (25) sustained RELEASE_MIN (10 min)
                   AND at least STAY_MIN (15 min) in attack mode

Cloudflare actions:
  ON  : snapshot current security_level per zone, then PATCH all zones to
        under_attack (zones discovered dynamically from the API)
  OFF : restore the snapshotted levels (fallback: medium)

State    : /var/lib/hestia/governance/ddos-guard.json
History  : /var/lib/hestia/governance/ddos-history.jsonl (retained 8 days)
Log      : /var/log/hestia/ddos-guard.log  (+ v-log-action + panel notification)

Usage:
  v-ddos-guard --run         cron entry: measure, decide, act
  v-ddos-guard --status      human-readable state/score report
  v-ddos-guard --force-on    manual: engage under attack NOW (marker, --auto clears)
  v-ddos-guard --force-off   manual: disengage and restore levels
  v-ddos-guard --auto        clear manual override, return to automatic
  v-ddos-guard --self-test   synthetic scenarios, no network/system changes
"""

import fcntl
import glob
import ipaddress
import json
import math
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.request
from collections import Counter
from datetime import datetime, timedelta, timezone

LIB_DIR = os.path.dirname(os.path.abspath(__file__))
if LIB_DIR not in sys.path:
    sys.path.insert(0, LIB_DIR)

try:
    from nexvia_autopilot.store import clear_attack_lock as _ap_clear_attack_lock
except Exception:
    _ap_clear_attack_lock = None

HESTIA = "/usr/local/hestia"
GOV_DIR = "/var/lib/hestia/governance"
STATE_FILE = os.path.join(GOV_DIR, "ddos-guard.json")
HISTORY_FILE = os.path.join(GOV_DIR, "ddos-history.jsonl")
LOG_FILE = "/var/log/hestia/ddos-guard.log"
CONF_FILE = os.path.join(HESTIA, "conf", "hestia.conf")

CF_API = "https://api.cloudflare.com/client/v4"
NGINX_LOGS = ["/var/log/nginx/access.log"] + sorted(
    glob.glob("/var/log/nginx/domains/*.log")
)

ATTACK_ON = 55.0
ATTACK_OFF = 25.0
RELEASE_MIN = 10 * 60        # sustained calm seconds required to release
STAY_MIN = 15 * 60           # minimum time in attack mode
HISTORY_RETENTION = 8 * 86400
FORCE_TTL = 6 * 3600         # manual override expires after 6h

# Two nginx formats seen on this stack (status quoted vs unquoted).
LINE_RE_QUOTED_STATUS = re.compile(
    r'^(?P<ip>\S+) \S+ \S+ \[(?P<ts>[^\]]+)\] (?P<req>\S+) (?P<path>\S+) [^"]+ "(?P<status>\d{3})" '
    r'(?P<bytes>\S+) "(?P<ref>[^"]*)" "(?P<ua>[^"]*)" "(?P<xff>[^"]*)" (?P<rt>[\d.]+)'
)
LINE_RE_PLAIN_STATUS = re.compile(
    r'^(?P<ip>\S+) \S+ \S+ \[(?P<ts>[^\]]+)\] (?P<req>\S+) (?P<path>\S+) [^"]* (?P<status>\d{3}) '
    r'(?P<bytes>\S+) "(?P<ref>[^"]*)" "(?P<ua>[^"]*)" "(?P<xff>[^"]*)" (?P<rt>[\d.]+)'
)


def log(msg):
    line = "[%s] %s" % (datetime.now().strftime("%Y-%m-%d %H:%M:%S"), msg)
    try:
        with open(LOG_FILE, "a") as fh:
            fh.write(line + "\n")
    except OSError:
        pass
    print(line)


def load_state():
    try:
        with open(STATE_FILE) as fh:
            return json.load(fh)
    except Exception:
        return {}


def save_state(state):
    os.makedirs(GOV_DIR, exist_ok=True)
    tmp = STATE_FILE + ".tmp"
    with open(tmp, "w") as fh:
        json.dump(state, fh, indent=2)
    os.replace(tmp, STATE_FILE)


# ----------------------------------------------------------------------------
# Signal collection
# ----------------------------------------------------------------------------

def _is_private(ip):
    try:
        return ipaddress.ip_address(ip).is_private
    except ValueError:
        return True


def _client_of(remote, forwarded):
    """The visitor. X-Forwarded-For is written by the visitor and therefore only
    believed when the connection came from a proxy on this server or its network:
    otherwise a flood could hide its source or get somebody else's address banned."""
    if _is_private(remote):
        for part in forwarded.split(","):
            if part.strip() and not _is_private(part.strip()):
                return part.strip()
    return remote


def _parse_nginx_ts_utc(ts_str):
    try:
        return datetime.strptime(ts_str.strip(), "%d/%b/%Y:%H:%M:%S %z").astimezone(timezone.utc)
    except ValueError:
        try:
            local_tz = datetime.now().astimezone().tzinfo
            return datetime.strptime(ts_str.strip(), "%d/%b/%Y:%H:%M:%S").replace(tzinfo=local_tz).astimezone(timezone.utc)
        except ValueError:
            return None


def collect_nginx(window=60, max_tail_bytes=2 * 1024 * 1024):
    """Aggregate the last `window` seconds of nginx logs across all domains (tail-only, TZ-aware)."""
    cutoff = datetime.now(timezone.utc) - timedelta(seconds=window + 5)
    m = {
        "req": 0, "clients": Counter(), "rt": [], "err": 0,
        "err4": 0, "err5": 0, "bot_ua": 0, "by_domain": Counter(),
    }
    log_paths = ["/var/log/nginx/access.log"] + sorted(glob.glob("/var/log/nginx/domains/*.log"))
    for path in log_paths:
        if path.endswith(".error.log") or path.endswith(".bytes"):
            continue
        dom_name = os.path.basename(path)[:-4] if "/domains/" in path and path.endswith(".log") else None
        try:
            if os.path.getmtime(path) < cutoff.timestamp():
                continue  # nothing was written inside the window
            size = os.path.getsize(path)
            start = max(0, size - max_tail_bytes)
            with open(path, "rb") as fh:
                fh.seek(start)
                if start > 0:
                    fh.readline()
                chunk = fh.read().decode("utf-8", errors="replace")
            for line in reversed(chunk.splitlines()):
                if "[" not in line or "]" not in line:
                    continue
                ts_part = line.split("[", 1)[1].split("]", 1)[0]
                ts_dt = _parse_nginx_ts_utc(ts_part)
                if ts_dt is None:
                    continue
                if ts_dt < cutoff:
                    break  # the log is in time order: only older lines follow
                mo = LINE_RE_QUOTED_STATUS.match(line) or LINE_RE_PLAIN_STATUS.match(line)
                if not mo:
                    continue
                m["req"] += 1
                if dom_name:
                    m["by_domain"][dom_name] += 1
                m["clients"][_client_of(mo.group("ip"), mo.group("xff"))] += 1
                try:
                    m["rt"].append(float(mo.group("rt")))
                except ValueError:
                    pass
                status = mo.group("status")
                if status.startswith("4"):
                    m["err4"] += 1
                    m["err"] += 1
                elif status.startswith("5"):
                    m["err5"] += 1
                    m["err"] += 1
                ua = mo.group("ua").lower()
                if any(k in ua for k in ("python-requests", "curl/", "wget", "go-http-client", "libwww")):
                    m["bot_ua"] += 1
        except OSError:
            continue
    rts = sorted(m["rt"])
    m["rt_med"] = rts[len(rts) // 2] if rts else 0.0
    m["uniq"] = len(m["clients"])
    top_client = m["clients"].most_common(1)[0] if m["clients"] else (None, 0)
    m["top_client"] = top_client[0]
    m["top_share"] = (top_client[1] / m["req"]) if m["req"] else 0.0
    m["err_rate"] = (m["err"] / m["req"]) if m["req"] else 0.0
    m["top_domains"] = m["by_domain"].most_common(5)
    del m["clients"]
    del m["rt"]
    del m["by_domain"]
    return m


def _parse_psi_line(text, metric="avg60", level="some"):
    target = metric + "="
    for line in (text or "").splitlines():
        parts = line.strip().split()
        if not parts or parts[0] != level:
            continue
        for token in parts[1:]:
            if token.startswith(target):
                try:
                    return float(token.split("=", 1)[1])
                except ValueError:
                    return 0.0
    return 0.0


def collect_system():
    def psi(name):
        try:
            with open("/proc/pressure/%s" % name) as fh:
                return _parse_psi_line(fh.read(), metric="avg60", level="some")
        except Exception:
            return 0.0

    syn = 0
    try:
        out = subprocess.run(["ss", "-H", "-t", "state", "syn-recv"],
                             capture_output=True, text=True, timeout=10).stdout
        syn = len([l for l in out.splitlines() if l.strip()])
    except Exception:
        pass
    load1 = 0.0
    try:
        with open("/proc/loadavg") as fh:
            load1 = float(fh.readline().split()[0])
    except Exception:
        pass
    cores = os.cpu_count() or 1
    return {
        "psi_cpu": psi("cpu"),
        "psi_mem": psi("memory"),
        "syn_recv": syn,
        "load1": load1,
        "cores": cores,
    }


# ----------------------------------------------------------------------------
# Baseline (hour-of-day, learned from history)
# ----------------------------------------------------------------------------

def load_history():
    rows = []
    try:
        with open(HISTORY_FILE) as fh:
            for line in fh:
                try:
                    rows.append(json.loads(line))
                except Exception:
                    continue
    except OSError:
        pass
    return rows


def append_history(sample):
    os.makedirs(GOV_DIR, exist_ok=True)
    cutoff = time.time() - HISTORY_RETENTION
    rows = load_history()
    rows.append(sample)
    tmp = HISTORY_FILE + ".tmp"
    with open(tmp, "w") as fh:
        for r in rows:
            if r.get("ts", 0) >= cutoff:
                fh.write(json.dumps(r) + "\n")
    os.replace(tmp, HISTORY_FILE)


def baseline_for(rows, now=None):
    """Median of same-hour samples (±2h window) from the last 7 days."""
    now = now or datetime.now()
    refs = []
    for r in rows:
        ts = r.get("ts", 0)
        if ts < time.time() - 7 * 86400:
            continue
        dt = datetime.fromtimestamp(ts)
        delta = abs(dt.hour - now.hour)
        if min(delta, 24 - delta) <= 2:
            refs.append(r)
    def med(key, default):
        vals = sorted(v for v in (r.get(key) for r in refs) if v is not None)
        return vals[len(vals) // 2] if vals else default
    n = len(refs)
    return {
        "req": med("req", 45.0),          # cold-start virtual normal (low-traffic box)
        "rt_med": med("rt_med", 0.05),
        "syn_recv": med("syn_recv", 0.0),
        "load1": med("load1", None),
        "samples": n,
    }


# ----------------------------------------------------------------------------
# Scoring
# ----------------------------------------------------------------------------

def _calc_distress(m, s, base):
    distress = 0.0
    distress += min(10.0, s["psi_cpu"] / 10.0 * 5.0)         # 20% some-CPU -> 10
    distress += min(10.0, s["psi_mem"] / 10.0 * 5.0)
    lr = s["load1"] / s["cores"]
    distress += min(8.0, max(0.0, lr - 1.0) * 8.0)           # saturated cores
    rt_ratio = m["rt_med"] / max(base["rt_med"], 0.05)
    distress += min(7.0, max(0.0, rt_ratio - 2.0) / 10.0 * 7.0)  # 12x slower -> 7
    return distress, rt_ratio


def compute_score(m, s, base):
    reasons = []

    # 1) request-wave deviation (0-40), log-scaled: 1x=0, ~5.5x=20, >=30x=40
    # Floor at 40 req/min so low-traffic/idle boxes do not inflate tiny bursts into 70x spikes.
    ratio = m["req"] / max(base["req"], 40.0)
    spike = max(0.0, min(40.0, 40.0 * math.log10(max(ratio, 1.0)) / math.log10(30.0)))
    if ratio >= 3:
        reasons.append("istek dalgası x%.1f (baseline %.0f/dk)" % (ratio, base["req"]))

    # 2) client concentration (0-20)
    conc = 0.0
    if m["req"] >= 60:
        if m["top_share"] >= 0.8:
            conc = 20.0
        elif m["top_share"] >= 0.5:
            conc = 12.0
        if conc and m["uniq"] <= 3 and ratio >= 2:
            conc = 20.0
    if conc >= 12:
        reasons.append("tek istemci trafiğin %%%.0f'i" % (m["top_share"] * 100))

    # 3) system distress (0-25)
    distress, rt_ratio = _calc_distress(m, s, base)
    if distress >= 12:
        reasons.append("sistem sıkışması (PSI cpu %.0f mem %.0f load %.1f RT x%.1f)"
                       % (s["psi_cpu"], s["psi_mem"], s["load1"], rt_ratio))

    # 4) error burst (0-15) — prioritize 5xx; dampen 404/403 scanner noise when origin is healthy
    err = 0.0
    err4 = m.get("err4", 0)
    err5 = m.get("err5", 0)
    err4_rate = (err4 / m["req"]) if m["req"] else 0.0
    if ratio >= 2 and m["req"] >= 100:
        if err4 + err5 > 0 and m["req"] > 0:
            err5_rate = err5 / m["req"]
            w4 = 0.5 if distress >= 8.0 else 0.15
            eff_err_rate = min(1.0, err5_rate + err4_rate * w4)
        else:
            eff_err_rate = m["err_rate"]
        err = min(15.0, max(0.0, eff_err_rate - 0.25) / 0.5 * 15.0)
    if err >= 8:
        reasons.append("hata patlaması %%%.0f" % (m["err_rate"] * 100))

    # component maxima already encode the weights: 40+20+25+15 = 100
    score = spike + conc + distress + err

    # Single-IP/low-volume 4xx vulnerability scanner burst with zero origin distress and zero 5xx
    # should not escalate Cloudflare Under Attack Mode or trigger critical DDoS alerts.
    if (
        distress < 5.0
        and s["syn_recv"] < 100
        and m["req"] < 1000
        and err5 == 0
        and err4_rate >= 0.50
        and score >= ATTACK_ON
    ):
        score = 45.0
        reasons.append("tarayıcı bot patlaması (4xx ağırlıklı, sistem rahat)")

    # 5) SYN flood emergency booster
    syn = s["syn_recv"]
    if syn >= 1000:
        score += 60
        reasons.append("SYN flood (%d SYN_RECV)" % syn)
    elif syn >= 200 and syn >= max(base["syn_recv"] * 20, 100):
        score += 20
        reasons.append("SYN yığılması (%d)" % syn)

    score = min(100.0, score)
    return score, reasons


# ----------------------------------------------------------------------------
# Cloudflare
# ----------------------------------------------------------------------------

def cf_token():
    try:
        with open(CONF_FILE) as fh:
            for line in fh:
                if line.startswith("CF_API_TOKEN="):
                    return line.split("=", 1)[1].strip().strip("'")
    except OSError:
        pass
    return None


def cf_request(method, path, body=None, retries=2):
    token = cf_token()
    if not token:
        raise RuntimeError("CF_API_TOKEN not configured")
    data = json.dumps(body).encode() if body is not None else None
    last_err = None
    for _ in range(retries + 1):
        req = urllib.request.Request(CF_API + path, data=data, method=method)
        req.add_header("Authorization", "Bearer " + token)
        req.add_header("Content-Type", "application/json")
        try:
            with urllib.request.urlopen(req, timeout=20) as resp:
                out = json.load(resp)
                if out.get("success"):
                    return out.get("result")
                raise RuntimeError("CF API error: %s" % out.get("errors"))
        except urllib.error.HTTPError as e:
            last_err = "HTTP %s: %s" % (e.code, e.read()[:200])
        except Exception as e:
            last_err = str(e)
        time.sleep(1)
    raise RuntimeError("CF API failed (%s %s): %s" % (method, path, last_err))


def cf_zones():
    zones, page = [], 1
    while True:
        batch = cf_request("GET", "/zones?status=active&per_page=50&page=%d" % page)
        zones += [(z["id"], z["name"]) for z in batch]
        if len(batch) < 50:
            return zones
        page += 1


def cf_get_level(zone_id):
    return cf_request("GET", "/zones/%s/settings/security_level" % zone_id)["value"]


def cf_set_level(zone_id, level):
    return cf_request("PATCH", "/zones/%s/settings/security_level" % zone_id, {"value": level})


def engage(state, target_domains=None, persist=False):
    zones = cf_zones()
    # Targeted zone selection: if a single/subset of domains accounts for >=65% of traffic,
    # only escalate matching Cloudflare zone(s) instead of impacting unrelated sites.
    selected = zones
    if target_domains:
        matched = [
            (zid, zname)
            for zid, zname in zones
            if any(d == zname or d.endswith("." + zname) for d in target_domains)
        ]
        if matched:
            selected = matched

    prev = state.get("prev_levels") or {}
    changed, kept, failed = [], [], 0
    for zid, zname in selected:
        try:
            cur = cf_get_level(zid)
            if cur == "under_attack":
                kept.append(zname)
                continue
            if zid not in prev:
                prev[zid] = cur
                state["prev_levels"] = prev
                if persist:
                    save_state(state)
            cf_set_level(zid, "under_attack")
            changed.append(zname)
        except Exception as e:
            failed += 1
            log("ERROR: under_attack uygulanamadı %s: %s" % (zname, e))
    state["prev_levels"] = prev
    # zones already under_attack (kept) also prove the API works
    return changed, kept, failed


def engage_local_fallback(state, metrics):
    """Track only bans applied by this guard, so they can be reverted."""
    ip = metrics.get("top_client")
    if not ip or metrics.get("top_share", 0) < 0.45 or metrics.get("req", 0) < 80:
        return []
    banlist = os.path.join(HESTIA, "data", "firewall", "banlist.conf")
    try:
        if os.path.exists(banlist):
            with open(banlist) as source:
                if any(line.startswith(f"IP='{ip}' CHAIN='WEB' ") for line in source):
                    return []
        result = subprocess.run(
            [os.path.join(HESTIA, "bin", "v-add-firewall-ban"), ip, "WEB"],
            timeout=20, capture_output=True, text=True,
        )
        if result.returncode == 0 and "BAN_ACTIVE" in result.stdout.splitlines():
            state["local_ip"] = ip
            return [ip]
    except (OSError, subprocess.TimeoutExpired):
        pass
    return []


def release(state):
    prev = state.get("prev_levels") or {}
    restored, failed = [], 0
    for zid, target in list(prev.items()):
        try:
            # Preserve any levels changed independently since activation.
            if cf_get_level(zid) == "under_attack":
                cf_set_level(zid, target)
            restored.append(zid)
            del prev[zid]
        except Exception as e:
            failed += 1
            log("ERROR: geri yükleme başarısız %s: %s" % (zid, e))
    state["prev_levels"] = prev
    if state.get("local_ip"):
        try:
            subprocess.run(
                [os.path.join(HESTIA, "bin", "v-delete-firewall-ban"), state["local_ip"], "WEB"],
                timeout=20, check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            )
            restored.append(state.pop("local_ip"))
        except (OSError, subprocess.SubprocessError):
            failed += 1
    return restored, failed


# ----------------------------------------------------------------------------
# Main decision loop
# ----------------------------------------------------------------------------

def run(once=True, dry=False, target_zone=None, return_to_auto=False, retry_apply=False):
    state = load_state()
    m = collect_nginx()
    s = collect_system()
    base = baseline_for(load_history())
    score, reasons = compute_score(m, s, base)
    now = int(time.time())
    forced = state.get("forced")  # "on" | "off" | None
    if forced and now - state.get("forced_at", 0) > FORCE_TTL:
        forced = None
        state["forced"] = None
        log("Manuel mod süresi doldu, otomatik moda dönüldü.")

    mode = state.get("mode", "calm")
    since = state.get("since", now)
    calm_since = state.get("calm_since")
    attack_streak = int(state.get("attack_streak", 0) or 0)
    distress_val, _ = _calc_distress(m, s, base)

    if forced == "on":
        want = "attack"
    elif forced == "off":
        want = "calm"
        attack_streak = 0
    else:
        raw_attack = score >= ATTACK_ON or s["syn_recv"] >= 1000
        if raw_attack:
            attack_streak += 1
        else:
            attack_streak = 0
        # Require 2 consecutive elevated minutes for calm->attack when there is no system distress
        # so brief 1-10s bursts do not lock Cloudflare under_attack for 15 minutes.
        urgent = distress_val >= 10.0 or s["syn_recv"] >= 200 or score >= 85.0
        if mode == "calm" and raw_attack and not urgent and attack_streak < 2:
            want = "calm"
        else:
            want = "attack" if raw_attack else "calm"
        if want == "calm" and mode == "attack" and not return_to_auto:
            # hysteretic release: score must stay under ATTACK_OFF for
            # RELEASE_MIN, and the attack mode must have lasted STAY_MIN
            if score >= ATTACK_OFF:
                want = "attack"
                calm_since = None
            else:
                if calm_since is None:
                    calm_since = now
                if (now - calm_since) < RELEASE_MIN or (now - since) < STAY_MIN:
                    want = "attack"

    # Identify concentrated target domains for targeted mitigation
    target_domains = [target_zone] if target_zone else None
    if not target_domains and m.get("top_domains") and m.get("req", 0) > 0:
        top_dom, top_cnt = m["top_domains"][0]
        if (top_cnt / max(1, m["req"])) >= 0.65:
            target_domains = [top_dom]

    if not dry:
        if want == "attack" and (mode == "calm" or (retry_apply and state.get("outcome") == "partial")):
            try:
                if cf_token():
                    changed, kept, failed = engage(state, target_domains=target_domains, persist=True)
                    local = []
                else:
                    changed, kept, failed = [], [], 0
                    local = engage_local_fallback(state, m)
                state["cloudflare_zones"] = len(changed) + len(kept)
                state["failed_zones"] = failed
                if changed or kept or local or state.get("local_ip"):
                    state.update({"mode": "attack", "since": now, "last_reasons": reasons,
                                  "target_domains": target_domains or [],
                                  "outcome": "partial" if failed else "applied"})
                    calm_since = None
                    log("DDoS protection applied: %d Cloudflare zones, %d local bans, %d failed zones"
                        % (len(changed) + len(kept), len(local), failed))
                else:
                    state["outcome"] = "apply_failed" if failed else "no_mitigation"
                    log("No DDoS protection applied")
            except Exception as e:
                state["outcome"] = "apply_failed"
                log("ERROR: engage başarısız: %s" % e)
        elif want == "calm" and (mode == "attack" or state.get("prev_levels") or state.get("local_ip")):
            restored, failed = release(state)
            state["outcome"] = "restore_failed" if failed else "restored"
            state["failed_zones"] = failed
            state["cloudflare_zones"] = len(state.get("prev_levels") or {})
            if not failed:
                state.update({"mode": "calm", "since": now, "target_domains": []})
                calm_since = None
                if _ap_clear_attack_lock:
                    try:
                        _ap_clear_attack_lock()
                    except Exception:
                        pass
            log("DDoS restore: %d restored, %d failed" % (len(restored), failed))
        else:
            # hold: maintain the calm counter for the attack-mode release timer
            if mode == "attack":
                if score >= ATTACK_OFF:
                    calm_since = None
                elif calm_since is None:
                    calm_since = now
            state["last_score"] = round(score, 1)
        state["calm_since"] = calm_since
        state["attack_streak"] = attack_streak
        state["updated"] = now
        state["score"] = round(score, 1)
        state["signals"] = {"req_1m": m["req"], "uniq": m["uniq"], "psi_cpu": s["psi_cpu"],
                            "psi_mem": s["psi_mem"], "syn_recv": s["syn_recv"], "load1": s["load1"],
                            "top_domains": m.get("top_domains", [])[:3]}
        save_state(state)
        append_history({
            "ts": now, "req": m["req"], "uniq": m["uniq"], "top_share": round(m["top_share"], 3),
            "rt_med": m["rt_med"], "err_rate": round(m["err_rate"], 3),
            "syn_recv": s["syn_recv"], "load1": s["load1"], "score": round(score, 1),
        })
    return {"score": round(score, 1), "mode": state.get("mode", "calm"), "want": want,
            "forced": forced, "outcome": state.get("outcome"), "cloudflare_zones": state.get("cloudflare_zones"),
            "reasons": reasons, "metrics": m, "system": s, "base": base}


def status():
    state = load_state()
    r = run(dry=True)
    print("== NexviaCP DDoS Guard ==")
    print("Mod           : %s%s" % (state.get("mode", "calm"),
          " (manuel: %s)" % state["forced"] if state.get("forced") else ""))
    print("Şu anki skor  : %.1f / 100  (açılma >=%d, kapanma <%d)" % (r["score"], ATTACK_ON, ATTACK_OFF))
    print("Karar         : %s" % r["want"])
    if r["reasons"]:
        print("Sinyaller     :")
        for x in r["reasons"]:
            print("  - " + x)
    m, s, b = r["metrics"], r["system"], r["base"]
    print("Ölçüm (1 dk)  : %d istek, %d tekil istemci, en yoğun %%%.0f, hata %%%.0f" %
          (m["req"], m["uniq"], m["top_share"] * 100, m["err_rate"] * 100))
    print("Sistem        : load %.2f/%d çekirdek, PSI cpu %.1f mem %.1f, SYN_RECV %d" %
          (s["load1"], s["cores"], s["psi_cpu"], s["psi_mem"], s["syn_recv"]))
    print("Baseline      : %.0f istek/dk, RT %.3fs (%d örnek)" % (b["req"], b["rt_med"], b["samples"]))
    if state.get("prev_levels"):
        print("Kayıtlı eski seviyeler: %s" % state["prev_levels"])


# ----------------------------------------------------------------------------
# Self-test (synthetic scenarios, CF mocked, no writes)
# ----------------------------------------------------------------------------

class FakeCF:
    def __init__(self):
        self.levels = {"z1": "medium", "z2": "high"}
        self.calls = []
    def zones(self): return [("z1", "a.test"), ("z2", "b.test")]
    def get(self, z): return self.levels[z]
    def set(self, z, v): self.levels[z] = v; self.calls.append((z, v))


def self_test():
    global cf_zones, cf_get_level, cf_set_level
    fake = FakeCF()
    cf_zones, cf_get_level, cf_set_level = fake.zones, fake.get, fake.set

    ok = [0, 0]
    def check(name, cond):
        ok[0] += 1
        ok[1] += 1 if cond else 0
        print("  [%s] %s" % ("PASS" if cond else "FAIL", name))

    base = {"req": 40.0, "rt_med": 0.05, "syn_recv": 0.0, "load1": None, "samples": 200}
    def M(req=40, top=0.1, uniq=30, rt=0.05, err=0.0, psi_cpu=0, psi_mem=0, syn=0, load=0.5):
        return ({"req": req, "uniq": uniq, "top_share": top, "rt_med": rt,
                 "err_rate": err, "err4": 0, "err5": 0, "bot_ua": 0},
                {"psi_cpu": psi_cpu, "psi_mem": psi_mem, "syn_recv": syn,
                 "load1": load, "cores": 8})

    print("Senaryo 1: sakin düşük trafik → skor düşük, tetiklenmez")
    sc, rs = compute_score(*M(), base)
    check("skor < 20 (%.1f)" % sc, sc < 20)

    print("Senaryo 2: yüksek ama çok-istemcili meşru dalga → tek istemci cezası yok")
    sc, rs = compute_score(*M(req=400, uniq=200, top=0.05), base)
    check("skor < 55 (%.1f)" % sc, sc < ATTACK_ON)

    print("Senaryo 3: tek IP bot dalgası (30x, %95 pay) → saldırı")
    sc, rs = compute_score(*M(req=1200, uniq=3, top=0.95), base)
    check("skor >= 55 (%.1f)" % sc, sc >= ATTACK_ON)

    print("Senaryo 4: SYN flood acil yol → saldırı")
    sc, rs = compute_score(*M(syn=1500), base)
    check("skor >= 55 (%.1f)" % sc, sc >= ATTACK_ON)

    print("Senaryo 5: hacim orta ama sistem boğuluyor → saldırı")
    sc, rs = compute_score(*M(req=300, rt=0.6, psi_cpu=25, psi_mem=20, load=14), base)
    check("skor >= 55 (%.1f)" % sc, sc >= ATTACK_ON)

    print("Senaryo 6: error burst → katkı")
    sc1, _ = compute_score(*M(req=500, err=0.1), base)
    sc2, _ = compute_score(*M(req=500, err=0.8), base)
    check("hata skoru yükseltiyor (%.1f < %.1f)" % (sc1, sc2), sc2 > sc1 + 5)

    print("Senaryo 7: engage → under_attack + eski seviye kaydı")
    fake.levels = {"z1": "medium", "z2": "high"}
    st = {}
    changed, kept, _f = engage(st)
    check("her iki zone under_attack", fake.levels == {"z1": "under_attack", "z2": "under_attack"})
    check("eski seviyeler kaydedildi", st["prev_levels"] == {"z1": "medium", "z2": "high"})
    restored, _f2 = release(st)
    check("release geri yükler", fake.levels == {"z1": "medium", "z2": "high"})
    check("prev temizlendi", st["prev_levels"] == {})

    print("Senaryo 8: düşük baseline tek IP 404/403 tarayıcı bot → DDoS tetiklenmez")
    idle_base = {"req": 0.0, "rt_med": 0.05, "syn_recv": 0.0, "load1": None, "samples": 200}
    m_scan1, s_scan1 = M(req=383, uniq=4, top=0.99, err=0.95)
    m_scan1["err4"] = 365
    sc_s1, _ = compute_score(m_scan1, s_scan1, idle_base)
    check("383 istek 4xx tarayıcı < 55 (%.1f)" % sc_s1, sc_s1 < ATTACK_ON)
    m_scan2, s_scan2 = M(req=763, uniq=6, top=0.99, err=0.99)
    m_scan2["err4"] = 760
    sc_s2, _ = compute_score(m_scan2, s_scan2, idle_base)
    check("763 istek 4xx tarayıcı < 55 (%.1f)" % sc_s2, sc_s2 < ATTACK_ON)

    print("Senaryo 9: düşük baseline 1200 istek 200-OK flood → saldırı")
    sc_f, _ = compute_score(*M(req=1200, uniq=3, top=0.95, err=0.0), idle_base)
    check("1200 istek 200-OK flood >= 55 (%.1f)" % sc_f, sc_f >= ATTACK_ON)

    print("\nSELF-TEST: %d/%d PASS" % (ok[1], ok[0]))
    return 0 if ok[1] == ok[0] else 1


def main():
    args = sys.argv[1:]
    arg = args[0] if args else "--run"
    dry = "--dry-run" in args
    target_zone = None
    if "--zone" in args:
        idx = args.index("--zone")
        if idx + 1 < len(args):
            target_zone = args[idx + 1]
    if arg == "--self-test":
        sys.exit(self_test())
    if arg == "--status":
        status()
        return
    if arg == "--json":
        print(json.dumps(run(dry=True, target_zone=target_zone), ensure_ascii=False))
        return
    os.makedirs(GOV_DIR, exist_ok=True)
    with open(os.path.join(GOV_DIR, ".ddos-guard.lock"), "a") as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            print(json.dumps({"busy": True}))
            return 75
        state = load_state()
        was_forced = bool(state.get("forced"))
        if arg in ("--force-on", "--force-off", "--auto") and not dry:
            state["forced"] = {"--force-on": "on", "--force-off": "off", "--auto": None}[arg]
            state["forced_at"] = int(time.time())
            if arg == "--force-off" and state.get("mode") != "attack" and not state.get("prev_levels"):
                state["outcome"] = "restored"
            save_state(state)
        result = run(
            dry=dry, target_zone=target_zone,
            return_to_auto=arg == "--auto" and was_forced,
            retry_apply=arg == "--force-on",
        )
        print(json.dumps(result, ensure_ascii=False))
        return 0


if __name__ == "__main__":
    sys.exit(main())
