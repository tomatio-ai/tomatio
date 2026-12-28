"""Facts noted while the AI works (B66): commits, pushes, pull requests, merges, tags.

Facts come from what a shell command ran and printed, never from what the AI
says it did. Each fact is a short line, with secrets masked.
"""
from __future__ import annotations

import json
import re

from . import secrets
from .events import Event

TIODAY_TOOL = re.compile(r"tioday-(?:task|done|decided|inflight|reply|release)$", re.I)
TIODAY_STORE = re.compile(r"artifact-store-(?:set|delete)$", re.I)

# The memory check (B354, B356). Any brain connector: the tools are named the same on every brain.
MEMORY_SAVE = re.compile(r"(?:^|-)(?:tomatio|agent-brain)-memory-(?:write|update)$", re.I)
TOPIC_CLOSED = re.compile(r"tioday-(?:done|decided)$", re.I)
# What puts something the person must do on their TíoDay (B373).
TASK_TOOL = re.compile(r"tioday-task$", re.I)
NEEDS_TOOL = re.compile(r"tioday-(?:done|decided|inflight)$", re.I)
TOOL_RUN = re.compile(r"(?:^|-)(?:tomatio|agent-brain)-tool-run$", re.I)
BRAIN_TOOL = re.compile(r"^(?:tomatio|agent-brain)-[a-z0-9-]+$", re.I)
BRAIN_READ = re.compile(r"-(?:get|search|read|list|briefing|help|whoami|act-as|waiting-list|tool-read|tool-search)$", re.I)
NOTHING_TO_RECORD = re.compile(r"Memory:\s*nothing to record", re.I)
NOTHING_TO_SUGGEST = re.compile(r"Sweep:\s*nothing to suggest", re.I)

# A prompt is the person's own unless it is one of these, which the tool or another
# session sends as if typed. System reminders before it do not count either way.
_REMINDER = re.compile(r"\s*<system-reminder>.*?</system-reminder>", re.S)
_NOT_TYPED = re.compile(
    r"\s*(?:<(?:task-notification|scheduled-task|side-sessions-event|local-command-[a-z]+|bash-stdout|bash-stderr"
    r"|command-name|command-message|user-prompt-submit-hook|tool-use-error)\b"
    r"|Stop hook feedback:|Another Claude session\b|This session is being continued from a previous conversation"
    r"|(?:Background|Task) \(from the session that started this one\):"
    r"|Base directory for this skill:|\[(?:Request interrupted|Usage limit reached|Earlier usage-limit))",
    re.I,
)

_COMMIT_OUT = re.compile(r"^\[([^\]\s]+)(?: \(root-commit\))? ([0-9a-f]{7,40})\] (.+)$", re.M)
_PUSH_REF = re.compile(r"^\s*(?:\*\s*\[new branch\]|[0-9a-f]+\.\.[0-9a-f]+|\+?\s*[0-9a-f]+\.\.\.[0-9a-f]+)\s+(\S+)\s+->\s+(\S+)", re.M)
_TAG_CMD = re.compile(r"\bgit\s+tag\s+(?:-[asfm]\s+)*(?:-m\s+(?:'[^']*'|\"[^\"]*\"|\S+)\s+)*([\w./-]+)")
_PR_URL = re.compile(r"https?://[^\s\"']+/(?:pulls?|merge_requests)/(\d+)")
_MERGE_CMD = re.compile(r"/pulls/(\d+)/merge\b|\bgh\s+pr\s+merge\s+(\d+)|\bgit\s+merge\s+([\w./-]+)")
_PR_CREATE = re.compile(r"\bgh\s+pr\s+create\b|curl\b[^|;&]*-X\s*POST[^|;&]*/pulls\b(?!/)|/pulls[\"']?\s*$", re.M)
_DEPLOY = re.compile(r"\b(?:fly|flyctl)\s+deploy\b|\bwrangler\s+(?:pages\s+)?deploy\b|\bvercel\s+--prod\b")


def from_event(event: Event) -> list[str]:
    """The facts one finished tool call shows."""
    if event.name != "post_tool":
        return []
    cmd = event.command
    if not cmd:
        return []
    out = event.response_text()
    found: list[str] = []
    if re.search(r"\bgit\s+commit\b", cmd):
        for branch, sha, subject in _COMMIT_OUT.findall(out):
            found.append(f"commit {sha[:8]} on {branch}: {subject.strip()}")
    if re.search(r"\bgit\s+push\b", cmd):
        refs = _PUSH_REF.findall(out)
        for _src, dst in refs:
            found.append(f"pushed {dst}")
    m = _TAG_CMD.search(cmd)
    if m and not re.search(r"\bgit\s+tag\s+(?:-l|--list|-d)\b", cmd):
        found.append(f"tag {m.group(1)}")
    if _PR_CREATE.search(cmd):
        url = _PR_URL.search(out)
        if url:
            found.append(f"opened PR {url.group(0)}")
    mm = _MERGE_CMD.search(cmd)
    if mm and not re.search(r"\b(?:--abort|--continue)\b", cmd):
        if mm.group(1) or mm.group(2):
            if re.search(r"\"merged\"\s*:\s*true|Merged|^\s*$", out, re.M) or out.strip() == "":
                found.append(f"merged PR {mm.group(1) or mm.group(2)}")
        elif mm.group(3) and not re.search(r"(?i)conflict|fatal|error", out):
            found.append(f"merged {mm.group(3)}")
    if _DEPLOY.search(cmd) and not re.search(r"(?i)\berror\b", out[-400:]):
        found.append("deployed: " + _DEPLOY.search(cmd).group(0))
    return [secrets.mask(f)[0] for f in found]


def brain_tool(event: Event) -> str:
    """The brain tool a call runs: its own name without the connector's prefix
    (mcp__<server>__ in Claude Code and Codex, MCP: in Cursor), or the tool that
    tomatio-tool-run runs for it."""
    name = re.split(r"__|:", event.tool_name)[-1].strip()
    if TOOL_RUN.search(name) and isinstance(event.tool_input, dict) and isinstance(event.tool_input.get("tool"), str):
        return event.tool_input["tool"].strip()
    return name


def touches_tioday(event: Event) -> bool:
    """True when the AI wrote to TíoDay itself."""
    if event.name not in ("pre_tool", "post_tool"):
        return False
    name = brain_tool(event)
    if TIODAY_TOOL.search(name):
        return True
    if TIODAY_STORE.search(name) and re.search(r"\b390\b|tioday", secrets.mask(str(event.tool_input))[0], re.I):
        return True
    return False


def did_work(event: Event) -> bool:
    """True for a tool call that changed something (an edit, a commit, a write call)."""
    if event.name != "post_tool":
        return False
    if event.tool_name in ("Edit", "Write", "MultiEdit", "NotebookEdit", "apply_patch"):
        return True
    cmd = event.command
    if cmd and re.search(
        r"\bgit\s+(?:commit|push|tag|merge)\b|curl\b[^|;&]*-X\s*(?:POST|PATCH|PUT|DELETE)|\b(?:fly|flyctl)\s+deploy\b|\bgh\s+(?:pr|release|issue)\s+(?:create|merge|edit|close)",
        cmd,
    ):
        return True
    return False


def typed(prompt: str) -> bool:
    """True when a prompt is a message the person typed (B354). A prompt that
    starts with system reminders is still theirs; task notifications, scheduled
    tasks, messages from other sessions, local command output, hook feedback and
    a session's summary after compaction are not."""
    rest = prompt or ""
    while True:
        m = _REMINDER.match(rest)
        if not m:
            break
        rest = rest[m.end():]
    if not rest.strip():
        return False
    return not _NOT_TYPED.match(rest)


def saves_memory(event: Event) -> bool:
    """True for a finished memory-write or memory-update on a brain."""
    return event.name == "post_tool" and bool(MEMORY_SAVE.search(brain_tool(event)))


def asks_person(event: Event) -> bool:
    """True for a finished call that put what the person must do on their TíoDay (B373):
    a task added or changed (not closed), or needs_person with an entry."""
    if event.name != "post_tool" or not isinstance(event.tool_input, dict):
        return False
    given = event.tool_input
    if TOOL_RUN.search(re.split(r"__|:", event.tool_name)[-1].strip()):
        given = given.get("arguments")
        if isinstance(given, str):
            try:
                given = json.loads(given)
            except ValueError:
                return False
        if not isinstance(given, dict):
            return False
    name = brain_tool(event)
    if TASK_TOOL.search(name):
        return not given.get("close") and given.get("status") != "done"
    if not NEEDS_TOOL.search(name):
        return False
    needs = given.get("needs_person")
    if isinstance(needs, str):
        return needs.strip() not in ("", "[]", "null")
    return bool(needs)


def closes_topic(event: Event) -> bool:
    """True for a finished tioday-done or tioday-decided: a topic closed."""
    return event.name == "post_tool" and bool(TOPIC_CLOSED.search(brain_tool(event)))


def writes_brain(event: Event) -> bool:
    """True for a finished brain call that changes something (not a read)."""
    if event.name != "post_tool":
        return False
    name = brain_tool(event)
    return bool(BRAIN_TOOL.match(name)) and not BRAIN_READ.search(name)


def says_nothing_to_record(text: str) -> bool:
    return bool(NOTHING_TO_RECORD.search(text or ""))


def says_nothing_to_suggest(text: str) -> bool:
    return bool(NOTHING_TO_SUGGEST.search(text or ""))
