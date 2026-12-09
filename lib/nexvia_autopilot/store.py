"""Unified state store for approvals, action journal, rollbacks, incidents, circuit breakers, and attack locks."""

from __future__ import annotations

import hashlib
import time
import uuid
from datetime import datetime, timezone
from typing import Any, Dict, List, Optional

from .policy import atomic_write_json, file_lock, get_state_dir, read_json

MAX_JOURNAL_ITEMS = 300
MAX_APPROVAL_ITEMS = 200
MAX_INCIDENT_ITEMS = 200


def _now_iso() -> str:
    return datetime.now(timezone.utc).isoformat()


def _dedup_fingerprint(module: str, action_type: str, target: str) -> str:
    raw = f"{module}|{action_type}|{target}".encode("utf-8")
    return hashlib.sha256(raw).hexdigest()[:16]


# ---------------------------------------------------------------------------
# Approval Queue
# ---------------------------------------------------------------------------

def list_approvals(status: Optional[str] = None) -> List[Dict[str, Any]]:
    items: List[Dict[str, Any]] = read_json(get_state_dir() / "approvals.json", [])
    if status:
        return [i for i in items if i.get("status") == status]
    return items


def enqueue_approval(
    module: str,
    action_type: str,
    target: str,
    title: str,
    summary: str,
    severity: str = "warning",
    payload: Optional[Dict[str, Any]] = None,
    rollback_spec: Optional[Dict[str, Any]] = None,
    reason: str = "",
) -> Dict[str, Any]:
    """Add an action to the approval queue, deduplicating active pending identical proposals."""
    fp = _dedup_fingerprint(module, action_type, target)
    path = get_state_dir() / "approvals.json"
    with file_lock("approvals"):
        items: List[Dict[str, Any]] = read_json(path, [])
        for existing in items:
            if existing.get("status") == "pending" and existing.get("fingerprint") == fp:
                existing["updated_at"] = _now_iso()
                existing["occurrences"] = int(existing.get("occurrences", 1)) + 1
                existing["summary"] = summary
                if payload is not None:
                    existing["payload"] = payload
                atomic_write_json(path, items[:MAX_APPROVAL_ITEMS])
                return existing

        entry = {
            "id": f"apr_{uuid.uuid4().hex[:10]}",
            "fingerprint": fp,
            "module": module,
            "action_type": action_type,
            "target": target,
            "title": title,
            "summary": summary,
            "reason": reason,
            "severity": severity,
            "status": "pending",
            "payload": payload or {},
            "rollback_spec": rollback_spec,
            "occurrences": 1,
            "created_at": _now_iso(),
            "updated_at": _now_iso(),
            "decided_at": None,
            "decided_by": None,
            "result": None,
        }
        items.insert(0, entry)
        atomic_write_json(path, items[:MAX_APPROVAL_ITEMS])
        return entry


def update_approval(
    approval_id: str,
    status: str,
    actor: str = "admin",
    result: Optional[Dict[str, Any]] = None,
) -> Optional[Dict[str, Any]]:
    path = get_state_dir() / "approvals.json"
    with file_lock("approvals"):
        items: List[Dict[str, Any]] = read_json(path, [])
        found = None
        for item in items:
            if item.get("id") == approval_id:
                item["status"] = status
                item["decided_at"] = _now_iso()
                item["decided_by"] = actor
                item["updated_at"] = _now_iso()
                if result is not None:
                    item["result"] = result
                found = item
                break
        if found is not None:
            atomic_write_json(path, items[:MAX_APPROVAL_ITEMS])
        return found


def get_approval(approval_id: str) -> Optional[Dict[str, Any]]:
    for item in list_approvals():
        if item.get("id") == approval_id:
            return item
    return None


# ---------------------------------------------------------------------------
# Action & Rollback Journal
# ---------------------------------------------------------------------------

def list_actions(limit: int = 100) -> List[Dict[str, Any]]:
    items: List[Dict[str, Any]] = read_json(get_state_dir() / "actions.json", [])
    return items[:limit]


def record_action(
    module: str,
    action_type: str,
    target: str,
    summary: str,
    status: str = "applied",
    severity: str = "info",
    actor: str = "autopilot",
    payload: Optional[Dict[str, Any]] = None,
    rollback_spec: Optional[Dict[str, Any]] = None,
    output: str = "",
) -> Dict[str, Any]:
    path = get_state_dir() / "actions.json"
    with file_lock("actions"):
        items: List[Dict[str, Any]] = read_json(path, [])
        entry = {
            "id": f"act_{uuid.uuid4().hex[:10]}",
            "module": module,
            "action_type": action_type,
            "target": target,
            "summary": summary,
            "status": status,
            "severity": severity,
            "actor": actor,
            "payload": payload or {},
            "rollback_spec": rollback_spec,
            "rollback_available": bool(rollback_spec and status == "applied"),
            "rolled_back_at": None,
            "output": output[:1500],
            "created_at": _now_iso(),
        }
        items.insert(0, entry)
        atomic_write_json(path, items[:MAX_JOURNAL_ITEMS])
        return entry


def get_action(action_id: str) -> Optional[Dict[str, Any]]:
    for item in list_actions(limit=MAX_JOURNAL_ITEMS):
        if item.get("id") == action_id:
            return item
    return None


def mark_action_rolled_back(action_id: str, actor: str = "admin", output: str = "") -> Optional[Dict[str, Any]]:
    path = get_state_dir() / "actions.json"
    with file_lock("actions"):
        items: List[Dict[str, Any]] = read_json(path, [])
        found = None
        for item in items:
            if item.get("id") == action_id:
                item["status"] = "rolled_back"
                item["rollback_available"] = False
                item["rolled_back_at"] = _now_iso()
                item["rolled_back_by"] = actor
                item["rollback_output"] = output[:1500]
                found = item
                break
        if found is not None:
            atomic_write_json(path, items[:MAX_JOURNAL_ITEMS])
        return found


# ---------------------------------------------------------------------------
# Correlated Incidents
# ---------------------------------------------------------------------------

def list_incidents(active_only: bool = False) -> List[Dict[str, Any]]:
    items: List[Dict[str, Any]] = read_json(get_state_dir() / "incidents.json", [])
    if active_only:
        return [i for i in items if i.get("status") == "active"]
    return items


def upsert_incident(
    correlation_key: str,
    title: str,
    summary: str,
    severity: str,
    modules: List[str],
    target: str = "system",
    evidence: Optional[Dict[str, Any]] = None,
    recommendation: str = "",
) -> Dict[str, Any]:
    path = get_state_dir() / "incidents.json"
    with file_lock("incidents"):
        items: List[Dict[str, Any]] = read_json(path, [])
        for item in items:
            if item.get("correlation_key") == correlation_key and item.get("status") == "active":
                item["updated_at"] = _now_iso()
                item["occurrences"] = int(item.get("occurrences", 1)) + 1
                item["summary"] = summary
                item["severity"] = severity
                item["modules"] = sorted(set(item.get("modules", []) + modules))
                if evidence is not None:
                    item["evidence"] = evidence
                if recommendation:
                    item["recommendation"] = recommendation
                atomic_write_json(path, items[:MAX_INCIDENT_ITEMS])
                return item

        entry = {
            "id": f"inc_{uuid.uuid4().hex[:10]}",
            "correlation_key": correlation_key,
            "title": title,
            "summary": summary,
            "severity": severity,
            "modules": sorted(set(modules)),
            "target": target,
            "evidence": evidence or {},
            "recommendation": recommendation,
            "status": "active",
            "occurrences": 1,
            "created_at": _now_iso(),
            "updated_at": _now_iso(),
            "resolved_at": None,
        }
        items.insert(0, entry)
        atomic_write_json(path, items[:MAX_INCIDENT_ITEMS])
        return entry


def resolve_incident(incident_id: str, actor: str = "admin") -> Optional[Dict[str, Any]]:
    path = get_state_dir() / "incidents.json"
    with file_lock("incidents"):
        items: List[Dict[str, Any]] = read_json(path, [])
        found = None
        for item in items:
            if item.get("id") == incident_id:
                item["status"] = "resolved"
                item["resolved_at"] = _now_iso()
                item["resolved_by"] = actor
                item["updated_at"] = _now_iso()
                found = item
                break
        if found is not None:
            atomic_write_json(path, items[:MAX_INCIDENT_ITEMS])
        return found


# ---------------------------------------------------------------------------
# Circuit Breaker (Prevents infinite restart / action loops)
# ---------------------------------------------------------------------------

def check_circuit_breaker(key: str, max_count: int = 3, window_sec: int = 1800) -> Dict[str, Any]:
    """Return current breaker state for `key` without mutating it."""
    path = get_state_dir() / "circuit_breaker.json"
    now = time.time()
    data: Dict[str, Any] = read_json(path, {})
    entry = data.get(key, {})
    timestamps = [t for t in entry.get("timestamps", []) if now - float(t) <= window_sec]
    is_open = len(timestamps) >= max_count
    return {
        "key": key,
        "open": is_open,
        "count": len(timestamps),
        "max_count": max_count,
        "window_sec": window_sec,
        "last_trip": timestamps[-1] if timestamps else None,
    }


def record_breaker_event(key: str, max_count: int = 3, window_sec: int = 1800) -> Dict[str, Any]:
    """Record an action/restart attempt and return updated circuit-breaker state."""
    path = get_state_dir() / "circuit_breaker.json"
    now = time.time()
    with file_lock("circuit_breaker"):
        data: Dict[str, Any] = read_json(path, {})
        entry = data.get(key, {})
        timestamps = [float(t) for t in entry.get("timestamps", []) if now - float(t) <= window_sec]
        timestamps.append(now)
        is_open = len(timestamps) >= max_count
        data[key] = {
            "timestamps": timestamps[-20:],
            "open": is_open,
            "updated_at": _now_iso(),
        }
        atomic_write_json(path, data)
    return {
        "key": key,
        "open": is_open,
        "count": len(timestamps),
        "max_count": max_count,
        "window_sec": window_sec,
    }


def reset_circuit_breaker(key: Optional[str] = None) -> Dict[str, Any]:
    path = get_state_dir() / "circuit_breaker.json"
    with file_lock("circuit_breaker"):
        data: Dict[str, Any] = read_json(path, {})
        if key:
            data.pop(key, None)
        else:
            data = {}
        atomic_write_json(path, data)
    return data


def list_circuit_breakers(window_sec: int = 1800, max_count: int = 3) -> List[Dict[str, Any]]:
    path = get_state_dir() / "circuit_breaker.json"
    now = time.time()
    data: Dict[str, Any] = read_json(path, {})
    out: List[Dict[str, Any]] = []
    for key, entry in data.items():
        ts = [float(t) for t in entry.get("timestamps", []) if now - float(t) <= window_sec]
        if not ts:
            continue
        out.append({
            "key": key,
            "open": len(ts) >= max_count,
            "count": len(ts),
            "max_count": max_count,
            "window_sec": window_sec,
            "updated_at": entry.get("updated_at"),
        })
    return out


# ---------------------------------------------------------------------------
# Cross-Module Attack Lock (Prevents Demand Engine from boosting DDoS targets)
# ---------------------------------------------------------------------------

def set_attack_lock(target: str, score: float, reason: str, ttl_sec: int = 900) -> Dict[str, Any]:
    path = get_state_dir() / "attack_locks.json"
    now = time.time()
    with file_lock("attack_locks"):
        locks: Dict[str, Any] = read_json(path, {})
        # Prune expired
        locks = {k: v for k, v in locks.items() if float(v.get("expires_at", 0)) > now}
        locks[target] = {
            "target": target,
            "score": round(float(score), 1),
            "reason": reason,
            "set_at": _now_iso(),
            "expires_at": now + max(60, int(ttl_sec)),
        }
        atomic_write_json(path, locks)
    return locks[target]


def clear_attack_lock(target: Optional[str] = None) -> None:
    path = get_state_dir() / "attack_locks.json"
    with file_lock("attack_locks"):
        locks: Dict[str, Any] = read_json(path, {})
        if target:
            locks.pop(target, None)
        else:
            locks = {}
        atomic_write_json(path, locks)


def get_active_attack_locks() -> Dict[str, Any]:
    path = get_state_dir() / "attack_locks.json"
    now = time.time()
    locks: Dict[str, Any] = read_json(path, {})
    return {k: v for k, v in locks.items() if float(v.get("expires_at", 0)) > now}


def is_under_attack(domain: Optional[str] = None) -> bool:
    locks = get_active_attack_locks()
    if "*" in locks or "global" in locks:
        return True
    if domain and domain in locks:
        return True
    return False
