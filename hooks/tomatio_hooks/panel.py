"""What the panel in Claude Code shows (B62): the person's own part of their
TíoDay, short and plain. hooks/register.tsx runs `tomatio-hooks panel` and
draws the answer; nothing here goes into the AI's conversation.

The panel closes tasks, as the hooks login may. It never approves: a task
that needs the person's yes carries a link to TíoDay, where they give it.
"""
from __future__ import annotations

import re
import unicodedata

from . import brain
from .config import Config

SHOWN = 20          # items of a kind; the counts say how many there are
TITLE_MAX = 120
ASKING = "hooks-ask-"  # the key of a task a permission request makes (hook.ask_slug)


def plain(text: object, limit: int = TITLE_MAX) -> str:
    """One line a terminal can draw: no control, invisible or direction characters."""
    line = "".join(" " if c in "\n\r\t" else c for c in str(text or "") if c in "\n\r\t" or unicodedata.category(c)[0] != "C")
    line = re.sub(r"\s+", " ", line).strip()
    return line if len(line) <= limit else line[: limit - 1].rstrip() + "…"


def _names(answer: dict) -> set[str]:
    """The person's names, as the TíoDay page reads them (meta/page)."""
    meta = answer.get("meta") if isinstance(answer.get("meta"), dict) else {}
    aliases = meta.get("owner_aliases")
    names = [answer.get("owner"), meta.get("owner"), meta.get("owner_full"), meta.get("owner_login")]
    names += aliases if isinstance(aliases, list) else []
    return {n.strip().lower() for n in names if isinstance(n, str) and n.strip()} | {"", "you"}


def _items(answer: dict, kind: str) -> list[dict]:
    found = answer.get(kind)
    return [i for i in found if isinstance(i, dict)] if isinstance(found, list) else []


def summary(answer: dict) -> dict:
    """The panel's part of a tioday-get answer."""
    mine = _names(answer)

    def own(who: object) -> bool:
        return str(who or "").strip().lower() in mine

    needs = []
    for task in _items(answer, "tasks"):
        key = str(task.get("key") or "")
        asks = key.startswith(ASKING)
        can = task.get("who_can")
        if not key or task.get("group") != "now" or not own(task.get("who")) or can not in ("human", "go"):
            continue
        needs.append({"key": key, "id": plain(task.get("id"), 12), "title": plain(task.get("title")), "asks": asks, "go": can == "go" and not asks})
    needs.sort(key=lambda t: not t["asks"])  # a session that waits comes first
    flight = [{"key": str(i.get("key") or ""), "id": plain(i.get("id"), 12), "title": plain(i.get("title")), "who": plain(i.get("who"), 40)} for i in _items(answer, "inflight")]
    said = [
        {"key": str(c.get("key") or ""), "at": plain(c.get("at"), 40), "by": plain(str(c.get("by") or "").split(".")[0], 40), "text": plain(c.get("text"))}
        for c in _items(answer, "comments")
        if not own(c.get("by"))
    ]
    said.reverse()  # the brain lists the oldest first
    url = str(answer.get("url") or "")
    return {
        "state": "ok",
        "url": url if re.match(r"https?://[^\s\x00-\x1f]+$", url) else "",
        "needs": needs[:SHOWN],
        "inflight": flight[:SHOWN],
        "comments": said[:SHOWN],
        "counts": {"needs": len(needs), "inflight": len(flight), "comments": len(said)},
    }


def read(cfg: Config, cwd: str = "") -> dict:
    """{"state": "ok", …}, or a state alone: off (nothing to show here) or failed (the brain did not answer)."""
    if not cfg.brain or not cfg.logging or (cwd and not cfg.in_roots(cwd)):
        return {"state": "off"}
    try:
        answer = brain.call(cfg, "tomatio-tioday-get", {})
    except brain.BrainError as e:
        brain.log(f"panel: {e}")
        return {"state": "off" if "no hooks login" in str(e) else "failed"}
    return summary(answer) if isinstance(answer, dict) else {"state": "failed"}


def done(cfg: Config, key: str) -> dict:
    """Close one task. A permission request is answered, never closed, from here."""
    if key.startswith(ASKING) or not re.match(r"[a-z0-9][a-z0-9-]{0,63}$", key):
        return {"state": "refused"}
    try:
        brain.call(cfg, "tomatio-tioday-task", {"slug": key, "status": "done"})
    except brain.BrainError as e:
        brain.log(f"panel: {e}")
        return {"state": "failed"}
    return {"state": "ok"}
