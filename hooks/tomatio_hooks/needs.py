"""What the AI's last words ask of the person (B373).

A reply that says "What I need from you:" and then lists things leaves them in
a chat. This module finds those things, so the stop check can ask for a task
for each. It reads for a lead ("What I need from you", "You need to:") with
items under or after it, in English and Spanish, and lets anything unclear
pass: a missed item costs one reminder, a wrong one interrupts the work.
"""
from __future__ import annotations

import re

from . import secrets

MOST = 5

# These ask the person whatever the turn did.
_STRONG = re.compile(
    r"\bwhat (?:i|we)(?:\s+still)? need from you\b|\b(?:i|we) (?:still )?need (?:\w+ things? )?from you\b"
    r"|\bneeds? you(?:r (?:go|ok|okay|approval|decision|answer|input|call|review|sign-?off))?\s*(?:now)?\s*(?::|$)"
    r"|\bwaiting (?:on|for) you(?:r \w+)?\s*(?::|$)|\b(?:left|still) for you(?: to do)?\b|\bfor you to do\b|\byour (?:to-?dos?|action items|turn)\b"
    r"|\baction items? for you\b|\bonly you can\b|\bon your (?:side|end|plate)\s*(?::|$)"
    r"|\b(?:lo )?que necesito de ti\b|\bnecesito de ti\b|\bte toca(?: a ti)?\s*(?::|$)|\bpendiente de ti\b|\bpara que hagas t[uú]\b|\bsolo t[uú] puedes\b",
    re.I,
)
# A how-to answer says these too, so they count only when the turn did work.
_WEAK = re.compile(
    r"\byou(?:'ll| will)? (?:still )?(?:need|have) to\s*(?::|$)|\b(?:your next steps?|next steps? for you)\s*(?::|$)|\baction items?\s*(?::|$)"
    r"|\bplease\s*:?\s*$|\btienes que\s*(?::|$)|\btus pr[oó]ximos pasos\s*(?::|$)",
    re.I,
)
_NONE = re.compile(r"^\W*(?:nothing|none|no action|n/?a|nada|ninguna?)\b", re.I)
_NOTHING = re.compile(r"\b(?:nothing|none|not|no|isn't|don't|doesn't|won't|nada|ninguna?)\b", re.I)
_ITEM = re.compile(r"^\s*(?:[-*+•]|\d{1,2}[.)])\s+(?:\[( |x|X)\]\s+)?(.+)$")
_FENCE = re.compile(r"^\s*(?:```|~~~)")
_HEADING = re.compile(r"^\s*#{1,6}\s")
_BOLD_LINE = re.compile(r"^\s*\*\*[^*]+\*\*:?\s*$")
# T12 on an item: it is on the TíoDay already.
_TASK_ID = re.compile(r"\bT\d{1,6}\b")


def _plain(line: str) -> str:
    """A line without its Markdown: emphasis, code marks, link addresses, heading marks."""
    line = re.sub(r"\[([^\]]*)\]\([^)]*\)", r"\1", line)
    return re.sub(r"^\s*#{1,6}\s+", "", re.sub(r"[*_`]{1,3}", "", line)).strip()


def _lead(line: str, worked: bool) -> "re.Match[str] | None":
    """The lead in a line that introduces what follows: a heading, a bold line or one with a colon after it."""
    text = _plain(line)
    m = _STRONG.search(text) or (_WEAK.search(text) if worked else None)
    if not m or _NOTHING.search(text[: m.end()]):
        return None
    if _HEADING.match(line) or _BOLD_LINE.match(line) or ":" in text[m.start() : m.end() + 40]:
        return m
    return None


def action_items(text: str, worked: bool = False) -> list[str]:
    """What the text asks the person to do, at most MOST, with secrets masked.
    Items that name their task (T12) are left out, and so are ticked ones."""
    lines, fenced = [], False
    for line in (text or "").splitlines():
        if _FENCE.match(line):
            fenced = not fenced
            continue
        if not fenced and not line.lstrip().startswith(">"):
            lines.append(line)

    found: list[str] = []
    i = 0
    while i < len(lines):
        line = lines[i]
        i += 1
        m = _lead(line, worked)
        if not m:
            continue
        # The lead's own line: "What I need from you: approve the brief."
        plain = _plain(line)
        after = plain[m.start():]
        rest = after.split(":", 1)[1].strip() if ":" in after else ""
        if _NONE.match(rest):
            continue
        listed: list[str] = []
        under = len(line) - len(line.lstrip())
        while i < len(lines):
            item = _ITEM.match(lines[i])
            if item:
                indent = len(lines[i]) - len(lines[i].lstrip())
                if _ITEM.match(line) and indent <= under:
                    break  # the lead is itself an item: its siblings are not under it
                if not listed or indent <= first:
                    first = indent if not listed else min(first, indent)
                    if (item.group(1) or " ") == " ":
                        listed.append(_plain(item.group(2)))
                i += 1
            elif not lines[i].strip() or (listed and lines[i].startswith((" ", "\t"))):
                i += 1  # a blank line, or an item going on
            else:
                break
        if listed:
            found.extend(x for x in listed if not _NONE.match(x))
        elif rest:
            found.append(rest)
    out: list[str] = []
    for item in found:
        if not item or _TASK_ID.search(item):
            continue
        item = secrets.mask(item)[0]
        item = item if len(item) <= 160 else item[:157].rstrip() + "..."
        if item not in out:
            out.append(item)
    return out[:MOST]
