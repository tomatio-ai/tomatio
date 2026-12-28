"""Per-session state: the facts seen, whether the AI logged, whether it was asked."""
from __future__ import annotations

import fcntl
import json
import re
import time
from contextlib import contextmanager
from pathlib import Path
from typing import Iterator

from .config import state_dir

EMPTY = {
    "facts": [],        # facts since the last time the AI could stop cleanly
    "all_facts": [],    # every fact of the session (for the in-flight item)
    "links": [],        # pull request links seen
    "did_work": False,
    "logged": False,
    "asked": False,
    "tasked": False,    # this turn put something the person must do on the TíoDay (B373)
    "words": "",        # Cursor: the AI's last words, which its stop event does not carry
    # The memory check (B354, B356).
    "typed": 0,             # messages the person typed in this session
    "since_save": 0,        # typed messages since the last memory save or "Memory: nothing to record"
    "work_since_save": False,  # work (edits, commits, brain writes) since then
    "closed_topic": False,  # this turn closed a topic on TíoDay (tioday-done or -decided)
    "saved": False,         # this turn saved a memory or said "Memory: nothing to record"
    # The session sweep (B209).
    "since_sweep": False,   # typed messages or work since the last sweep
    "near_swept": False,    # asked near the compaction size since the last compaction
    "compacted": False,     # a compaction happened and nobody was asked yet (Cursor: ask at the next stop)
    "inflight": "",     # slug of this session's in-flight item, once made
    "asking": "",       # slug of the open "needs your go" task, while a permission request waits
    "wait_until": 0,    # a hook waits for the answer on TíoDay until then, in a session nobody types in (B69)
    "tool": "",
    "cwd": "",
    "started": 0,
}


# Kept when a session ends, so a resumed session goes on counting (old files are pruned).
MEMORY_KEYS = ("typed", "since_save", "work_since_save", "since_sweep", "near_swept")


def _path(session_id: str) -> Path:
    safe = re.sub(r"[^A-Za-z0-9_.-]", "_", session_id or "none")[:80]
    return state_dir() / "sessions" / f"{safe}.json"


@contextmanager
def session(session_id: str) -> Iterator[dict]:
    """Read, lock and write back one session's state."""
    path = _path(session_id)
    path.parent.mkdir(parents=True, exist_ok=True)
    with open(path, "a+", encoding="utf-8") as fh:
        fcntl.flock(fh, fcntl.LOCK_EX)
        fh.seek(0)
        try:
            data = json.loads(fh.read() or "{}")
        except ValueError:
            data = {}
        st = {**json.loads(json.dumps(EMPTY)), **data}
        if not st["started"]:
            st["started"] = int(time.time())
        yield st
        fh.seek(0)
        fh.truncate()
        fh.write(json.dumps(st, ensure_ascii=False))


def forget(session_id: str) -> None:
    try:
        _path(session_id).unlink()
    except OSError:
        pass


def prune(days: int = 14) -> None:
    folder = state_dir() / "sessions"
    cutoff = time.time() - days * 86400
    for p in folder.glob("*.json") if folder.exists() else []:
        try:
            if p.stat().st_mtime < cutoff:
                p.unlink()
        except OSError:
            pass
