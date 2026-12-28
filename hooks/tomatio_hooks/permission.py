"""A permission request answered on TíoDay (B69).

Off by default. "answers": true in config.json turns it on for sessions
nobody types in, "all" for every session. The hook puts
the request on the person's TíoDay and waits; the person approves or denies
it there, signed in. Then the hook tells the tool. The rules:

- Only the person's own click is a yes. The hooks login this computer holds
  can ask and read the answer, never give it.
- What can be approved is what the person sees: `describe` says whether the
  text it made is the whole request. A command with a hidden secret, a file
  edit or a connector call is not, so it can only be denied there.
- The answer is for this request, held in this process. Nothing the brain
  sends back is run.
- No answer in time is never a yes: a session nobody types in gets a no, any
  other falls back to the tool's own prompt.
- The tool's own deny rules still win over a yes.
"""
from __future__ import annotations

import json
import os
import shlex
import time

from . import brain, events, secrets, state
from .config import Config

ASK = "tomatio-tioday-permission-create"
GET = "tomatio-tioday-permission-get"

# The brain's limits (TioDayPermission::WAIT_MIN, WAIT_MAX and WHAT_MAX).
WAIT_MIN, WAIT_MAX = 30, 900
WHAT_MAX = 4000

# What a shell call may carry that does not change what runs.
_NOTES = {"command", "cmd", "description", "timeout", "timeout_ms", "justification"}


def describe(ev: events.Event) -> tuple[str, bool]:
    """The request in words, and whether that is all of it."""
    ti = ev.tool_input if isinstance(ev.tool_input, dict) else {}
    if ev.is_shell:
        raw = ti.get("command") if "command" in ti else ti.get("cmd")
        if isinstance(raw, list) and all(isinstance(c, str) for c in raw):
            what = shlex.join(raw)
        elif isinstance(raw, str):
            what = raw
        else:
            return "", False
        return _checked(what, {k: v for k, v in ti.items() if k not in _NOTES and v not in (None, False)})
    if ev.tool_name == "WebFetch" and isinstance(ti.get("url"), str):
        return _checked("Fetch " + ti["url"], {k: v for k, v in ti.items() if k != "url"})
    if ev.tool_name == "Read" and isinstance(ti.get("file_path"), str):
        return _checked("Read " + ti["file_path"], {k: v for k, v in ti.items() if k != "file_path"})
    return "", False


def _checked(what: str, more: dict) -> tuple[str, bool]:
    what = what.strip()
    whole = "\nWith {" not in what  # a request must not look like another one with more on it
    if more:
        what += "\n\nWith " + json.dumps(more, ensure_ascii=False, sort_keys=True)
    masked, kinds = secrets.mask(what)
    return masked, whole and bool(what) and not kinds and masked == what and len(what.encode("utf-8", "replace")) <= WHAT_MAX


def unattended(st: dict) -> bool:
    """Nobody typed in this session: a scheduled task, an automatic run. A
    cron job that passes its prompt on the command line says so itself."""
    return not st["typed"] or os.environ.get("TOMATIO_HOOKS_UNATTENDED") == "1"


def limit(cfg: Config) -> int:
    return max(WAIT_MIN, min(WAIT_MAX, cfg.answer_wait))


def wait(ev: events.Event, cfg: Config, *, task: str, tool: str, summary: str, alone: bool, now=time.monotonic, sleep=time.sleep) -> tuple[str, str]:
    """Ask and wait: ("allow" | "deny" | "", why). "" leaves it to the tool's own prompt."""
    what, exact = describe(ev)
    seconds = limit(cfg)
    until = now() + seconds
    try:
        line = brain.Line(cfg)
        asked = line.call(ASK, {
            "task": task,
            "tool": tool,
            "machine": cfg.machine[:100],
            "folder": ev.cwd[:1000],
            "what": what or summary,
            "exact": exact and len(ev.cwd) <= 1000 and len(cfg.machine) <= 100,
            "unattended": alone,
            "wait": seconds,
        })
    except brain.BrainError as e:
        # An older brain has no such tool: as before, the request only shows on TíoDay.
        brain.log(f"permission: could not ask: {e}")
        return "", ""
    asked = asked if isinstance(asked, dict) else {}
    status, ref = str(asked.get("status") or ""), str(asked.get("id") or "")
    if status == "allow":
        brain.log("permission: allowed, always allowed by the person")
        return "allow", ""

    start = now()
    while status == "waiting" and ref and now() < until:
        sleep(min(3 if now() - start < 60 else 10, max(0.0, until - now())))
        if not alone and _moved_on(ev, task):
            brain.log("permission: answered in the session")
            return "", ""
        try:
            got = line.call(GET, {"id": ref})
        except brain.BrainError as e:
            brain.log(f"permission: no answer read: {e}")
            continue
        status = str(got.get("status") or "") if isinstance(got, dict) else ""

    brain.log(f"permission: {status or 'no answer'}")
    if status == "allow":
        return "allow", ""
    if status == "deny":
        return "deny", "The person denied this on their TíoDay. Do not try it another way; go on without it, or say what you need."
    if alone:
        return "deny", (
            f"Nobody answered on TíoDay within {max(1, round(seconds / 60))} min, so this is a no. "
            "Do not try it another way; go on without it, and say in your report that it is still to do."
        )
    return "", ""


def _moved_on(ev: events.Event, task: str) -> bool:
    """The request was answered in the session itself (hook._answered cleared it)."""
    with state.session(ev.session_id) as st:
        return st["asking"] != task
