"""The shared hook: one event in, one answer out, for every tool.

A wrapper runs `tomatio-hook <tool>` with the tool's event JSON on stdin.
This module reads it into the common Event, decides (secrets, facts, the
stop check), and writes the answer in that tool's own form. It never
fails the tool: any error ends in an empty answer and exit 0.
"""
from __future__ import annotations

import json
import os
import re
import subprocess
import sys
import time
from dataclasses import dataclass
from typing import Any

from . import brain, events, facts, needs, permission, secrets, state
from .config import Config
from .config import key as stored_key
from .config import load as load_config

TOOLS = {"claude-code": "Claude Code", "codex": "Codex", "cursor": "Cursor"}
SIGNIFICANT = re.compile(r"^(?:commit|pushed|opened PR|merged|tag|deployed)\b")


@dataclass
class Answer:
    deny: str = ""          # refuse a tool call, with this reason for the AI
    mask: Any = None        # replace what a tool printed (same shape)
    context: str = ""       # a note for the AI after a tool call
    block_stop: str = ""    # do not stop yet: this is what to do first
    rewrite: Any = None     # run this tool input instead (Codex: the command with its output masked)
    decision: str = ""      # a permission request answered on TíoDay: "allow" or "deny" (B69)
    message: str = ""       # why it is a no, for the AI
    plain: str = ""         # plain text for the tool (Claude Code's PreCompact: instructions for the summary)

    def empty(self) -> bool:
        return not (self.deny or self.mask is not None or self.context or self.block_stop or self.rewrite is not None or self.plain or self.decision)


# Codex asks for these when a command wants more than its sandbox; such a
# command is left as the AI wrote it, so the hook never stands in for the
# person's approval.
_ESCALATION = ("sandbox_permissions", "with_escalated_permissions", "justification", "prefix_rule", "tty")


def masked_input(ev: events.Event) -> dict | None:
    """For Codex, which cannot replace what a shell command printed: the
    same tool input with the command's output piped through the masker, or
    None when it should run as it is."""
    ti = ev.tool_input
    if ev.tool != "codex" or not ev.is_shell or not isinstance(ti, dict) or not isinstance(ti.get("command"), str):
        return None
    if any(ti.get(k) not in (None, False, "", "use_default") for k in _ESCALATION):
        return None
    script = os.path.join(os.path.dirname(os.path.dirname(os.path.realpath(__file__))), "bin", "tomatio-hook")
    wrapped = secrets.wrap(ti["command"], secrets.mask_command(script, sys.executable or "python3"))
    if wrapped is None:
        return None
    return {**ti, "command": wrapped}


def replaces_output(ev: events.Event) -> bool:
    """Whether this tool can swap what a tool call printed for the masked form."""
    return ev.tool == "claude-code" or ev.tool_name.startswith("mcp__")


def mask_value(value: Any) -> tuple[Any, list[str]]:
    """value with every known secret hidden, in the same shape."""
    kinds: list[str] = []

    def walk(v: Any) -> Any:
        if isinstance(v, str):
            masked, found = secrets.mask(v)
            kinds.extend(k for k in found if k not in kinds)
            return masked
        if isinstance(v, list):
            return [walk(x) for x in v]
        if isinstance(v, dict):
            return {k: walk(x) for k, x in v.items()}
        return v

    return walk(value), kinds


QUIET = 3  # typed messages after which a memory save is due (B354)

TIODAY_ASK = (
    "this turn did work and nothing went on the TíoDay. Record it in plain words: "
    "tomatio-tioday-done for finished work (link the pull request), tomatio-tioday-inflight for work that goes on, "
    "tomatio-tioday-task for anything that now needs the person. If nothing belongs there, say "
    "\"TíoDay: nothing to record\"."
)


def memory_ask(why: str, typed: int, today: str) -> str:
    """The memory part of the stop answer (B354, B356): plain words, the same for every person."""
    reason = {
        "closed": "this turn closed a topic on the TíoDay and saved no memory",
        "typed": f"{typed} messages from the person have passed since the last memory was saved",
        "unwatched": (
            "this session did work and nobody typed in it (a scheduled or automatic run, or one started by "
            "another session), so nobody will ask you to save what it did and found"
        ),
    }[why]
    return (
        f"{reason}. The TíoDay holds what was done; the brain's memory holds why. Save what someone would want to "
        "find later with tomatio-memory-write on the brain: who said or asked what, decisions and who made them, "
        "the reasons, open questions and findings. Write each in the scope it belongs to (anything personal or "
        "sensitive only in a private one). Search first (tomatio-memory-search) and update a memory that already "
        f"covers the topic (tomatio-memory-update) instead of writing a second one. Start the text with the date ({today}). "
        "If nothing since the last save is worth keeping, say \"Memory: nothing to record\"."
    )


def needs_ask(items: list[str]) -> str:
    """What the stop answer says when the reply asks the person for things and no task holds them (B373)."""
    listed = "; ".join(f"\"{item}\"" for item in items)
    return (
        f"your reply asks the person to do something, and no task was written in this turn: {listed}. A chat reply gets lost. "
        "Add each thing they must do to their TíoDay with tomatio-tioday-task, or in needs_person on tomatio-tioday-done, "
        "-decided or -inflight; for a text they must send, pass the full text as draft. When one is on their TíoDay already, "
        "name its ID (T12) instead of adding it again. If none of these is really for the person to do, say \"Nothing needs you\"."
    )


def stop_reason(facts_seen: list[str], tioday: bool = True, memory: str = "", typed: int = 0, today: str = "", sweep: str = "", items: list[str] | None = None) -> str:
    """Why the AI may not stop yet: the TíoDay ask, the action items, the memory ask or the sweep, in one answer."""
    lines = "\n".join(f"- {f}" for f in facts_seen[-10:])
    seen = f"\nWhat the hooks saw this turn:\n{lines}" if lines and tioday else ""
    parts = []
    if tioday:
        parts.append("TíoDay: " + TIODAY_ASK)
    if items:
        parts.append("Needs the person: " + needs_ask(items))
    if memory:
        parts.append("Memory: " + memory_ask(memory, typed, today or time.strftime("%Y-%m-%d")))
    if sweep:
        parts.append("Sweep: " + sweep_ask(sweep, today))
    if len(parts) == 1:
        body = parts[0].split(": ", 1)[1]
        return "TomaTío hooks: " + body[0].lower() + body[1:] + " Then end." + seen
    return f"TomaTío hooks: {'two' if len(parts) == 2 else 'three'} things before you end.\n" + "\n".join(f"{i}. {p}" for i, p in enumerate(parts, 1)) + "\nThen end." + seen


def memory_due(st: dict) -> str:
    """Why a memory save is due at this stop ('' when it is not): the turn closed a
    topic, enough typed messages passed, or a session nobody typed in did work."""
    if st["saved"]:
        return ""
    if st["closed_topic"]:
        return "closed"
    if st["since_save"] >= QUIET:
        return "typed"
    if st["typed"] == 0 and st["work_since_save"]:
        return "unwatched"
    return ""


def _memory_saved(ev: events.Event, st: dict, how: str) -> None:
    if st["asked"]:
        # The stop check's memory ask was answered: that stretch needs no sweep on top (B209).
        st["since_sweep"] = False
    st["since_save"], st["work_since_save"], st["closed_topic"], st["saved"] = 0, False, False, True
    brain.log(f"memory: {how} ({ev.tool} {_short(ev.session_id)})")


# The session sweep (B209): the AI already in the session is asked to suggest memories
# for what the brain does not hold yet, around a compaction, where details are lost.
SUMMARY_KEEP = (
    "TomaTío hooks: in the summary, keep a section headed \"Not yet in the brain\" that lists each decision "
    "(who decided, and why), open question, finding and trap from this conversation that no memory was saved for, "
    "one line each with who said it. Write \"none\" when everything is saved."
)


def sweep_ask(why: str, today: str = "") -> str:
    """What the sweep asks: suggestions a person approves, never live writes."""
    reason = {
        "near": "this conversation is close to the size where it gets compacted, and details are lost then. Look back over it",
        "compact": "this conversation was just compacted. Look at the summary, its \"Not yet in the brain\" section first",
    }[why]
    return (
        f"session sweep: {reason} for what someone would want to find later and the brain does not hold yet: "
        "decisions with who decided and why, open questions, findings, traps. Search the brain first "
        "(tomatio-memory-search) and leave out what is there. Suggest at most five, one per topic, each starting "
        f"with the date ({today or time.strftime('%Y-%m-%d')}) and meant for the scope it belongs to. Suggestions wait for a person: "
        "use tomatio-memory-write with \"suggest\": true if this brain's memory-write takes it; if it does not, list "
        "them in your reply for the person to approve, and save only the ones they approve. If there is nothing "
        "to add, say \"Sweep: nothing to suggest\"."
    )


def context_tokens(path: str, limit: int = 1048576) -> int:
    """How big the conversation is, from the last model call's usage in a Claude Code
    transcript (input plus cached tokens); 0 when it cannot tell."""
    try:
        with open(path, "rb") as fh:
            fh.seek(0, os.SEEK_END)
            fh.seek(max(0, fh.tell() - limit))
            lines = fh.read().decode("utf-8", "replace").splitlines()
    except (OSError, ValueError):
        return 0
    for line in reversed(lines):
        if '"usage"' not in line:
            continue
        try:
            e = json.loads(line)
        except ValueError:
            continue
        msg = e.get("message") if isinstance(e, dict) else None
        usage = msg.get("usage") if isinstance(msg, dict) else None
        if e.get("type") != "assistant" or e.get("isSidechain") or not isinstance(usage, dict):
            continue
        total = sum(v for k, v in usage.items() if k in ("input_tokens", "cache_creation_input_tokens", "cache_read_input_tokens") and isinstance(v, int))
        if total:
            return total
    return 0


def sweep_due(ev: events.Event, cfg: Config, st: dict) -> str:
    """At a stop: why a sweep is due ('' when it is not). Never twice for one stretch,
    never beside the memory ask, never in a turn that just answered it."""
    if not cfg.sweep or not st["since_sweep"] or st["saved"]:
        return ""
    if st["compacted"]:
        return "compact"
    if not st["near_swept"] and ev.transcript_path and cfg.sweep_tokens > 0 and context_tokens(ev.transcript_path) >= cfg.sweep_tokens:
        return "near"
    return ""


def _swept(ev: events.Event, st: dict, why: str) -> None:
    st["since_sweep"], st["compacted"] = False, False
    if why == "near":
        st["near_swept"] = True
    brain.log(f"sweep: asked, {why} ({ev.tool} {_short(ev.session_id)})")


def _short(session_id: str) -> str:
    return re.sub(r"[^A-Za-z0-9]", "", session_id)[:8] or "session"


def last_words(path: str, limit: int = 262144) -> str:
    """The AI's last text in a transcript file, for a tool whose stop event does
    not carry it. Reads only the file's end; '' when it cannot tell."""
    try:
        with open(path, "rb") as fh:
            fh.seek(0, os.SEEK_END)
            fh.seek(max(0, fh.tell() - limit))
            lines = fh.read().decode("utf-8", "replace").splitlines()
    except (OSError, ValueError):
        return ""
    for line in reversed(lines):
        try:
            e = json.loads(line)
        except ValueError:
            continue
        if not isinstance(e, dict):
            continue
        msg = e.get("message") if isinstance(e.get("message"), dict) else e
        role = e.get("role") or msg.get("role") or e.get("type")
        if role != "assistant":
            continue
        content = msg.get("content", e.get("content"))
        if isinstance(content, str):
            text = content
        elif isinstance(content, list):
            text = "\n".join(b.get("text", "") for b in content if isinstance(b, dict) and b.get("type") in ("text", "output_text") and isinstance(b.get("text"), str))
        else:
            text = ""
        if text.strip():
            return text
    return ""


def branch(cwd: str) -> str:
    try:
        out = subprocess.run(["git", "-C", cwd, "rev-parse", "--abbrev-ref", "HEAD"], capture_output=True, text=True, timeout=1)
    except (OSError, subprocess.TimeoutExpired):
        return ""
    return out.stdout.strip() if out.returncode == 0 else ""


def inflight_slug(tool: str, session_id: str) -> str:
    sid = re.sub(r"[^a-z0-9]", "", session_id.lower())[:8] or "session"
    return f"hooks-{tool}-{sid}"[:64]


def pr_links(found: list[str]) -> list[dict]:
    links = []
    for f in found:
        m = re.search(r"(https://\S+/(?:pulls?|merge_requests)/(\d+))", f)
        if m:
            links.append({"label": f"PR #{m.group(2)}", "url": m.group(1)})
    return links


def ask_slug(tool: str, session_id: str) -> str:
    sid = re.sub(r"[^a-z0-9]", "", session_id.lower())[:8] or "session"
    return f"hooks-ask-{tool}-{sid}"[:64]


def asked_for(ev: events.Event) -> str:
    """What a permission request asks for, in one line: the command, the
    file, or the tool. Never a file's content, and with secrets hidden."""
    ti = ev.tool_input if isinstance(ev.tool_input, dict) else {}
    if ev.command:
        first = ev.command.strip().splitlines()[0] if ev.command.strip() else ""
        what = "run: " + first + (" …" if "\n" in ev.command.strip() else "")
    elif isinstance(ti.get("file_path"), str) and ti["file_path"]:
        path = ti["file_path"]
        if ev.cwd and path.startswith(ev.cwd.rstrip("/") + "/"):
            path = path[len(ev.cwd.rstrip("/")) + 1:]
        verb = {"Read": "read", "Write": "write", "Edit": "edit", "MultiEdit": "edit", "NotebookEdit": "edit"}.get(ev.tool_name, "use " + ev.tool_name + " on")
        what = f"{verb} {path}"
    elif isinstance(ti.get("url"), str) and ti["url"]:
        what = f"fetch {ti['url']}"
    elif ev.tool_name.startswith("mcp__"):
        parts = ev.tool_name.split("__")
        what = f"use {parts[-1]} ({parts[1]})" if len(parts) >= 3 else f"use {ev.tool_name}"
    else:
        what = f"use {ev.tool_name}" if ev.tool_name else "do something that needs your permission"
    masked, _ = secrets.mask(what)
    return masked if len(masked) <= 240 else masked[:239] + "…"


def _ask(ev: events.Event, cfg: Config, st: dict, waits: bool) -> None:
    """B68: a permission request shows on TíoDay as a task that needs the
    person. One task per session, reused: a new request replaces the last."""
    label = TOOLS.get(ev.tool, ev.tool)
    folder = os.path.basename((ev.cwd or "").rstrip("/")) or ev.cwd
    br = branch(ev.cwd)
    st["asking"] = ask_slug(ev.tool, ev.session_id)
    brain.later("tomatio-tioday-task", {
        "slug": st["asking"],
        "title": f"{label} in {folder} waits for your permission",
        "why": f"It asks to {asked_for(ev)}",
        "how": (
            f"Answer in the session: {label} on {cfg.machine}, folder {ev.cwd}" + (f", branch {br}" if br else "")
            + (". Or approve or deny it here, while it waits" if waits else ". It cannot be approved from here")
            + ". This task closes itself when the session moves on."
        ),
        "group": "now",
        "status": "open",
        "who_can": "human",
    })


def _permission(ev: events.Event, cfg: Config, answer: Answer) -> None:
    """B68: the request shows on TíoDay. B69: with "answers" on, wait for the
    person to approve or deny it there. The session's state is not locked
    while it waits: other tool calls go on."""
    with state.session(ev.session_id) as st:
        st["tool"] = ev.tool
        st["cwd"] = ev.cwd or st["cwd"]
        alone = permission.unattended(st)
        waits = cfg.answers == "all" or (cfg.answers == "on" and alone)
        _ask(ev, cfg, st, waits)
        task = st["asking"]
        if waits and alone:
            st["wait_until"] = int(time.time()) + permission.limit(cfg)
    if not waits:
        return
    try:
        answer.decision, answer.message = permission.wait(
            ev, cfg, task=task, tool=TOOLS.get(ev.tool, ev.tool), summary="It asks to " + asked_for(ev), alone=alone
        )
    finally:
        if alone:
            with state.session(ev.session_id) as st:
                st["wait_until"] = 0


def _answered(ev: events.Event, cfg: Config, st: dict) -> None:
    """The session moved on: whatever it asked was answered there."""
    if not st["asking"]:
        return
    if time.time() < st["wait_until"]:
        return  # nobody is in this session: what moved on is another tool call beside the one that waits
    label = TOOLS.get(ev.tool, ev.tool)
    brain.later("tomatio-tioday-task", {"slug": st["asking"], "close": True, "done_by": f"{label} · hooks on {cfg.machine}"})
    if cfg.answers:
        brain.later(permission.ASK, {"task": st["asking"], "close": True})
    st["asking"] = ""


def not_connected(cfg: Config) -> str:
    """At session start: a note for the AI when this computer is not set up yet ('' when it is)."""
    if cfg.brain and stored_key(cfg):
        return ""
    how = (
        "run /tomatio-hooks:setup"
        if os.environ.get("CLAUDE_PLUGIN_ROOT")
        else "run tomatio-hooks setup <brain> and tomatio-hooks login in a terminal"
    )
    return (
        "TomaTío hooks: secrets are kept out of this session, but TíoDay logging is off because this "
        f"computer is not connected to a brain yet. If the person asks about it, {how}."
    )


def handle(ev: events.Event, cfg: Config) -> Answer:
    answer = Answer()

    if ev.name == events.SESSION_START:
        notes = [not_connected(cfg)]
        state.prune()  # sessions not seen for two weeks, including those kept for the memory count
        if ev.source == "compact" and cfg.sweep and cfg.logging and ev.session_id and cfg.in_roots(ev.cwd):
            # Claude Code and Codex start the session again after a compaction: ask for the sweep now.
            with state.session(ev.session_id) as st:
                if st["since_sweep"]:
                    _swept(ev, st, "compact")
                    notes.append("TomaTío hooks: " + sweep_ask("compact") + " Do this before you go on.")
                st["near_swept"] = False
        answer.context = "\n\n".join(n for n in notes if n)
        return answer

    if cfg.secrets:
        if ev.name == events.PRE_TOOL and ev.command:
            refusal = secrets.check_command(ev.command)
            if refusal:
                answer.deny = refusal.reason
                return answer
            answer.rewrite = masked_input(ev)
        if ev.name in (events.POST_TOOL, events.TOOL_FAILED) and ev.tool_response is not None:
            masked, kinds = mask_value(ev.tool_response)
            if kinds:
                answer.mask = masked
                where = "now hidden" if replaces_output(ev) else f"which {TOOLS.get(ev.tool, ev.tool)} keeps in its transcript"
                answer.context = (
                    f"TomaTío hooks: that output held a secret ({', '.join(kinds)}), {where}. "
                    "Do not repeat, print, store or send it; if you need it, read it into a variable."
                )

    if not cfg.logging or not ev.session_id or not cfg.in_roots(ev.cwd):
        return answer

    if ev.name == events.PERMISSION:
        if cfg.approvals:
            _permission(ev, cfg, answer)
        return answer

    keep = False
    with state.session(ev.session_id) as st:
        st["tool"] = ev.tool
        st["cwd"] = ev.cwd or st["cwd"]

        if ev.name in (events.PRE_TOOL, events.POST_TOOL, events.TOOL_FAILED, events.PROMPT, events.STOP, events.SESSION_END):
            _answered(ev, cfg, st)

        if ev.name == events.PROMPT:
            st["words"] = ""
            if facts.typed(ev.prompt):
                st["typed"] += 1
                st["since_save"] += 1
                st["since_sweep"] = True

        elif ev.name == events.RESPONSE:
            if cfg.needs and ev.last_message:
                st["words"] = ev.last_message[-20000:]
            if cfg.memory and facts.says_nothing_to_record(ev.last_message) and not st["saved"]:
                _memory_saved(ev, st, "nothing to record")
            if facts.says_nothing_to_suggest(ev.last_message):
                brain.log(f"sweep: nothing to suggest ({ev.tool} {_short(ev.session_id)})")

        elif ev.name == events.PRE_COMPACT:
            if cfg.sweep and st["since_sweep"]:
                if ev.tool == "claude-code":
                    # It cannot make the AI take a turn, but its output steers the summary,
                    # which the sweep at the next session start reads.
                    answer.plain = SUMMARY_KEEP
                else:
                    # Cursor only observes a compaction and starts no session after it: ask at the next stop.
                    st["compacted"] = True
            st["near_swept"] = False

        elif ev.name == events.POST_TOOL:
            if facts.touches_tioday(ev):
                st["logged"] = True
            if facts.asks_person(ev):
                st["tasked"] = True
            if facts.did_work(ev):
                st["did_work"] = True
                st["since_sweep"] = True
            if facts.did_work(ev) or facts.writes_brain(ev):
                st["work_since_save"] = True
            if facts.closes_topic(ev):
                st["closed_topic"] = True
            if facts.saves_memory(ev):
                _memory_saved(ev, st, "saved")
            new = [f for f in facts.from_event(ev) if f not in st["all_facts"]]
            if new:
                st["facts"].extend(new)
                st["all_facts"].extend(new)
                for link in pr_links(new):
                    if link not in st["links"]:
                        st["links"].append(link)
                if any(SIGNIFICANT.match(f) for f in new):
                    _upsert_inflight(ev, cfg, st)

        elif ev.name == events.STOP:
            need_tioday = st["did_work"] and not st["logged"]
            why = ""
            if cfg.memory:
                # The AI may have said it in this turn's last words: the stop event carries them
                # (Claude Code, Codex); otherwise, and only when a save is due, read the transcript's end.
                said = ev.last_message
                if not said and memory_due(st) and ev.transcript_path:
                    said = last_words(ev.transcript_path)
                if facts.says_nothing_to_record(said) and not st["saved"]:
                    _memory_saved(ev, st, "nothing to record")
                why = memory_due(st)
            if facts.says_nothing_to_suggest(ev.last_message):
                brain.log(f"sweep: nothing to suggest ({ev.tool} {_short(ev.session_id)})")
            if not ev.stop_hook_active and not st["asked"]:
                # The memory ask comes first; the sweep waits for a later stop.
                items: list[str] = []
                if cfg.needs and not st["tasked"]:
                    words = ev.last_message or st["words"]
                    items = needs.action_items(words, worked=st["did_work"] or st["logged"])
                sweep = "" if why else sweep_due(ev, cfg, st)
                if need_tioday or why or sweep or items:
                    st["asked"] = True
                    if why:
                        brain.log(f"memory: asked, {why}" + (f" ({st['since_save']} typed)" if why == "typed" else "") + f" ({ev.tool} {_short(ev.session_id)})")
                    if items:
                        brain.log(f"needs: asked, {len(items)} without a task ({ev.tool} {_short(ev.session_id)})")
                    if sweep:
                        _swept(ev, st, sweep)
                    answer.block_stop = stop_reason(st["facts"], tioday=need_tioday, memory=why, typed=st["since_save"], sweep=sweep, items=items)
                    return answer
            # The turn may end: start the next one clean.
            st["facts"], st["did_work"], st["logged"], st["asked"] = [], False, False, False
            st["closed_topic"], st["saved"], st["tasked"], st["words"] = False, False, False, ""

        elif ev.name == events.SESSION_END:
            if st["inflight"]:
                brain.later("tomatio-tioday-inflight", {"slug": st["inflight"], "clear": True})
            st["inflight"] = ""
            # A resumed session goes on counting toward the memory check; the rest starts clean.
            kept = {k: st[k] for k in state.MEMORY_KEYS}
            st.clear()
            st.update(json.loads(json.dumps(state.EMPTY)), **kept)
            keep = bool(cfg.memory and (kept["since_save"] or kept["work_since_save"]))

    if ev.name == events.SESSION_END and not keep:
        state.forget(ev.session_id)
    return answer


def _upsert_inflight(ev: events.Event, cfg: Config, st: dict) -> None:
    label = TOOLS.get(ev.tool, ev.tool)
    folder = os.path.basename((ev.cwd or "").rstrip("/")) or ev.cwd
    br = branch(ev.cwd)
    args: dict[str, Any] = {
        "slug": st["inflight"] or inflight_slug(ev.tool, ev.session_id),
        "title": f"{label} in {folder}" + (f" ({br})" if br else ""),
        "detail": "; ".join(st["all_facts"][-8:]),
        "who": f"{label} · hooks on {cfg.machine}",
    }
    if st["links"]:
        args["links"] = st["links"][-10:]
    st["inflight"] = args["slug"]
    brain.later("tomatio-tioday-inflight", args)


def render(tool: str, ev: events.Event, answer: Answer) -> tuple[str, int]:
    """The answer in the tool's own form: (stdout, exit code)."""
    if answer.empty():
        return "", 0
    if answer.plain:
        return answer.plain, 0
    if tool == "cursor":
        if answer.deny:
            return json.dumps({"permission": "deny", "user_message": answer.deny, "agent_message": answer.deny}), 0
        if answer.block_stop:
            return json.dumps({"followup_message": answer.block_stop}), 0
        # After a tool call Cursor takes a note for the AI, and a new result for an MCP tool only: what a
        # shell command printed cannot be replaced there, so it gets the warning alone (from its docs; not tested).
        out: dict[str, Any] = {}
        if answer.context:
            out["additional_context"] = answer.context
        if answer.mask is not None and ev.tool_name.startswith(("MCP:", "mcp__", "mcp_")):
            out["updated_mcp_tool_output"] = answer.mask
        return (json.dumps(out), 0) if out else ("", 0)

    # Claude Code and Codex share the same answer shapes.
    if answer.decision:
        decision = {"behavior": "allow"} if answer.decision == "allow" else {"behavior": "deny", "message": answer.message}
        return json.dumps({"hookSpecificOutput": {"hookEventName": "PermissionRequest", "decision": decision}}), 0
    if answer.deny:
        return json.dumps({
            "hookSpecificOutput": {
                "hookEventName": ev.raw_name or "PreToolUse",
                "permissionDecision": "deny",
                "permissionDecisionReason": answer.deny,
            }
        }), 0
    if answer.block_stop:
        return json.dumps({"decision": "block", "reason": answer.block_stop}), 0
    if answer.rewrite is not None:
        # Codex takes updatedInput only with "allow". Tested on 0.169.1: the
        # sandbox still applies (a write outside it fails the same way), and
        # commands that ask for more than the sandbox are never rewritten.
        return json.dumps({
            "hookSpecificOutput": {
                "hookEventName": ev.raw_name or "PreToolUse",
                "permissionDecision": "allow",
                "updatedInput": answer.rewrite,
            }
        }), 0
    out: dict[str, Any] = {"hookEventName": ev.raw_name or "PostToolUse"}
    # Claude Code replaces any tool's output (and the transcript keeps the
    # masked one); Codex 0.169 only knows updatedMCPToolOutput, so a shell
    # result there gets the warning alone.
    if answer.mask is not None:
        if tool == "claude-code":
            out["updatedToolOutput"] = answer.mask
        if ev.tool_name.startswith("mcp__"):
            out["updatedMCPToolOutput"] = answer.mask
    if answer.context:
        out["additionalContext"] = answer.context
    return json.dumps({"hookSpecificOutput": out}), 0


def main(argv: list[str] | None = None) -> int:
    argv = sys.argv[1:] if argv is None else argv
    tool = argv[0] if argv else "claude-code"
    if tool == "mask":
        # The other end of a wrapped command: what it prints, secrets hidden.
        try:
            secrets.mask_stream(sys.stdin.buffer, sys.stdout.buffer)
        except BrokenPipeError:
            pass
        return 0
    try:
        raw = sys.stdin.read()
        data = json.loads(raw) if raw.strip() else {}
        if not isinstance(data, dict):
            return 0
        ev = events.parse(tool, data)
        answer = handle(ev, load_config())
        out, code = render(tool, ev, answer)
        if out:
            sys.stdout.write(out)
        return code
    except Exception as e:  # never break the tool
        brain.log(f"hook error ({tool}): {type(e).__name__}: {str(e)[:200]}")
        return 0


if __name__ == "__main__":
    sys.exit(main())
