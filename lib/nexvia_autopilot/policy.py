"""Unified policy, autonomy modes, and safety rails for Nexvia Autopilot."""

from __future__ import annotations

import copy
import fcntl
import json
import os
import tempfile
from contextlib import contextmanager
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, Iterator

VALID_MODES = ("off", "observe", "approve", "auto")

MODULE_META: Dict[str, Dict[str, str]] = {
    "healing": {
        "name_en": "Self-Healing",
        "name_tr": "Oto-Onarım",
        "category": "healing",
        "default_mode": "auto",
    },
    "resources": {
        "name_en": "Smart Resource Governance",
        "name_tr": "Akıllı Kaynak Yönetimi",
        "category": "resources",
        "default_mode": "auto",
    },
    "ddos": {
        "name_en": "DDoS Shield",
        "name_tr": "DDoS Kalkanı",
        "category": "security",
        "default_mode": "auto",
    },
    "anomalies": {
        "name_en": "Seasonal Anomaly Monitor",
        "name_tr": "Mevsimsel Anomali İzleme",
        "category": "anomalies",
        "default_mode": "auto",
    },
    "waf": {
        "name_en": "WAF & Auto-Ban",
        "name_tr": "WAF & Oto-Ban",
        "category": "security",
        "default_mode": "approve",
    },
    "malware": {
        "name_en": "Malware & Secret Scanner",
        "name_tr": "Malware & Gizli Anahtar Tarayıcı",
        "category": "security",
        "default_mode": "approve",
    },
    "db_optimizer": {
        "name_en": "DB EXPLAIN Optimizer",
        "name_tr": "DB EXPLAIN İndeks Danışmanı",
        "category": "resources",
        "default_mode": "approve",
    },
    "maintenance": {
        "name_en": "Maintenance, AIDE & CVE",
        "name_tr": "Bakım, AIDE & CVE",
        "category": "operations",
        "default_mode": "approve",
    },
}

DEFAULT_POLICY: Dict[str, Any] = {
    "schema_version": 1,
    "enabled": True,
    "updated_at": "",
    "modules": {
        k: {"mode": v["default_mode"]} for k, v in MODULE_META.items()
    },
    "safety": {
        "host_ram_budget_pct": 85,
        "circuit_breaker_max_restarts": 3,
        "circuit_breaker_window_sec": 1800,
        "waf_autoban_threshold": 15,
        "waf_autoban_window_sec": 300,
        "ddos_attack_lock_ttl_sec": 900,
        "anomaly_mad_threshold": 3.5,
        "notify_min_severity": "warning",
        "respect_manual_stops": True,
        "online_ddl_only": True,
        "maintenance_window_utc": "03:00-05:00",
    },
}


def get_state_dir() -> Path:
    base = os.environ.get("NEXVIA_AUTOPILOT_DIR", "/var/lib/hestia/autopilot")
    p = Path(base)
    p.mkdir(parents=True, exist_ok=True)
    return p


def get_hestia_dir() -> Path:
    return Path(os.environ.get("HESTIA", "/usr/local/hestia"))


@contextmanager
def file_lock(lock_name: str, blocking: bool = True) -> Iterator[bool]:
    """Process-safe advisory file lock under state_dir."""
    lock_path = get_state_dir() / f".{lock_name}.lock"
    lock_path.parent.mkdir(parents=True, exist_ok=True)
    fd = os.open(str(lock_path), os.O_CREAT | os.O_RDWR, 0o600)
    acquired = False
    try:
        flags = fcntl.LOCK_EX | (0 if blocking else fcntl.LOCK_NB)
        try:
            fcntl.flock(fd, flags)
            acquired = True
        except BlockingIOError:
            acquired = False
        yield acquired
    finally:
        if acquired:
            try:
                fcntl.flock(fd, fcntl.LOCK_UN)
            except OSError:
                pass
        os.close(fd)


def atomic_write_json(path: Path, data: Any, mode: int = 0o644) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=f".{path.name}.", dir=str(path.parent))
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            json.dump(data, fh, indent=2, ensure_ascii=False)
            fh.flush()
            os.fsync(fh.fileno())
        os.chmod(tmp_name, mode)
        os.replace(tmp_name, path)
    except Exception:
        try:
            os.unlink(tmp_name)
        except OSError:
            pass
        raise


def read_json(path: Path, default: Any) -> Any:
    try:
        if not path.exists():
            return copy.deepcopy(default)
        with path.open("r", encoding="utf-8") as fh:
            return json.load(fh)
    except Exception:
        return copy.deepcopy(default)


def _deep_merge(base: Dict[str, Any], override: Dict[str, Any]) -> Dict[str, Any]:
    out = copy.deepcopy(base)
    for k, v in (override or {}).items():
        if isinstance(v, dict) and isinstance(out.get(k), dict):
            out[k] = _deep_merge(out[k], v)
        else:
            out[k] = v
    return out


def load_policy() -> Dict[str, Any]:
    path = get_state_dir() / "policy.json"
    raw = read_json(path, {})
    merged = _deep_merge(DEFAULT_POLICY, raw if isinstance(raw, dict) else {})
    # Validate modes
    for mod, meta in MODULE_META.items():
        mcfg = merged["modules"].setdefault(mod, {"mode": meta["default_mode"]})
        if mcfg.get("mode") not in VALID_MODES:
            mcfg["mode"] = meta["default_mode"]
    return merged


def save_policy(policy: Dict[str, Any]) -> Dict[str, Any]:
    with file_lock("policy"):
        merged = _deep_merge(DEFAULT_POLICY, policy)
        for mod, meta in MODULE_META.items():
            mcfg = merged["modules"].setdefault(mod, {"mode": meta["default_mode"]})
            if mcfg.get("mode") not in VALID_MODES:
                raise ValueError(f"Invalid mode for {mod}: {mcfg.get('mode')}")
        # Clamp safety bounds
        s = merged["safety"]
        s["host_ram_budget_pct"] = max(50, min(95, int(s.get("host_ram_budget_pct", 85))))
        s["circuit_breaker_max_restarts"] = max(1, min(10, int(s.get("circuit_breaker_max_restarts", 3))))
        s["circuit_breaker_window_sec"] = max(300, min(86400, int(s.get("circuit_breaker_window_sec", 1800))))
        s["waf_autoban_threshold"] = max(3, min(500, int(s.get("waf_autoban_threshold", 15))))
        s["waf_autoban_window_sec"] = max(60, min(3600, int(s.get("waf_autoban_window_sec", 300))))
        s["anomaly_mad_threshold"] = max(2.0, min(10.0, float(s.get("anomaly_mad_threshold", 3.5))))
        merged["updated_at"] = datetime.now(timezone.utc).isoformat()
        atomic_write_json(get_state_dir() / "policy.json", merged)
        return merged


def get_module_mode(module: str, policy: Dict[str, Any] | None = None) -> str:
    pol = policy if policy is not None else load_policy()
    if not pol.get("enabled", True):
        return "off"
    return str(pol.get("modules", {}).get(module, {}).get("mode", "observe"))


def set_module_mode(module: str, mode: str) -> Dict[str, Any]:
    if module not in MODULE_META:
        raise ValueError(f"Unknown module: {module}")
    if mode not in VALID_MODES:
        raise ValueError(f"Invalid mode: {mode}. Expected one of {VALID_MODES}")
    pol = load_policy()
    pol["modules"][module]["mode"] = mode
    return save_policy(pol)


def set_global_enabled(enabled: bool) -> Dict[str, Any]:
    pol = load_policy()
    pol["enabled"] = bool(enabled)
    return save_policy(pol)
