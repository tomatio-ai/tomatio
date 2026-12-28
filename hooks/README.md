# TomaTío hooks

One hooks layer for Claude Code, Codex and Cursor (backlog B129: B64, B66, B67, with the brain's hooks login, B65, and the click login, B211), packaged as a plugin for each of the three (B210, B70). It runs on your own computer, beside the AI tool, and is not part of the WordPress plugin zip. Python 3.10+ only, no other dependencies.

What it does, in every tool:

- **Keeps secrets out of transcripts (B67).** Before a shell command runs, it refuses the ones known to print a secret (`security … -w`, `git credential fill`, `gh auth token`, `env`, `cat .env`, `curl -v` with an Authorization header, …) and tells the AI the safe form: capture it in a variable. After a tool call, it hides known token shapes (GitHub, Anthropic, OpenAI, AWS, Slack, Fly, Stripe, Google keys, JWTs, bearer headers, `password=` lines, WordPress application passwords) and warns the AI not to repeat them. Codex cannot swap a shell result after the fact, so there the hook runs each shell command with its output piped through the same masker (`tomatio-hook mask`): the raw value never reaches Codex or its transcript.
- **Logs work to TíoDay (B66).** In the folders you list, it notes facts from what commands ran and printed: commits, pushes, pull requests, merges, tags, deploys. The first real fact opens an in-flight item on your TíoDay (tool, folder, branch, facts, PR links); session end clears it. When the AI stops after real work and wrote nothing to TíoDay, it is asked once to record it in plain words, with the facts attached.
- **Shows what a session waits for (B68).** When Claude Code or Codex asks you for a permission in one of your folders, a task appears on your TíoDay under Now: which tool, on which computer, in which folder and branch, and what it asks (the command's first line, the file, or the tool; never a file's content, and with secrets hidden). The tool still asks as usual, and nothing can be approved from TíoDay unless you turn that on (next point). One task per session, reused; it closes itself when the session moves on (the request was answered, you typed something, or the session ended). Switch it off with `"approvals": false` in `~/.config/tomatio-hooks/config.json`.
- **Lets you approve or deny it there (B69, off by default).** Turn it on with `tomatio-hooks setup --answers on` (`"answers": true`) for sessions nobody types in, such as scheduled tasks, or with `--answers all` for every session. The hook then waits while the task on your TíoDay shows the exact request with Approve once and Deny, also on a phone. It needs TomaTío 1.12.1 on the brain.
  - Only you can answer, signed in on your own TíoDay. The login on this computer can ask and read the answer, never give it, and no AI tool can. If someone changed your TíoDay's page, it offers Deny only.
  - You can approve only what you see whole: a shell command, a web address to fetch, a file to read. A command with a hidden secret, one over 4000 characters, a file edit or a connector call shows Deny only; approve those in the session.
  - No answer is never a yes. The hook waits `"answer_wait"` seconds (default 300, 30 to 900). Then a session nobody types in gets a no, and the AI is told to go on without it; in a session you type in, the tool's own prompt decides. Answering in the session ends the wait.
  - **Always allow exactly this** appears for sessions nobody types in, such as scheduled tasks. It keeps that one request: same text, tool, computer and folder. Your TíoDay lists these under Always allowed, with Remove, at most 20. A cron job that passes its prompt on the command line looks like a typed session: set `TOMATIO_HOOKS_UNATTENDED=1` for it.
  - A deny rule in the coding tool still wins. If you installed the hooks by hand, run `tomatio-hooks install` again: the permission hook needs a longer time limit.
- **Shows your TíoDay above the prompt (B62, Claude Code only, with the plugin).** One line says how much needs you now, what is in flight and how many new comments there are, with the first item and a **Done** button. `/tioday` opens the list; `/tioday off` hides the line and `/tioday on` brings it back. It shows only in the folders you list, when something waits, and reads your TíoDay at the start, after a turn and every three minutes. A permission request or a task that needs your go has a link to TíoDay instead: the panel never approves. What it shows is drawn for you and is not put in the AI's conversation. The code is `hooks/register.tsx`, which runs `tomatio-hooks panel`.
- **Asks for a memory save (B354, B356).** The TíoDay holds what was done; the brain's memory holds why. In the folders you list, when the AI stops, it is asked once (in the same answer as the TíoDay ask when both are due) to save a memory with `tomatio-memory-write`, or to say "Memory: nothing to record", when:
  - the turn closed a topic on TíoDay (`tomatio-tioday-done` or `-decided`) and saved no memory in that turn;
  - three or more messages the person typed have passed since the last save or the last "Memory: nothing to record";
  - the session did work (edits, commits, deploys, brain writes) and nobody typed in it: a scheduled task, an automatic run, or a session another session started. Such runs never get the "save this" a person would give.

  The ask says what to save (who said or asked what, decisions and who made them, the reasons, open questions and findings), in the scope it belongs to, to search first and update rather than duplicate, and to start with the date. A save is any `tomatio-memory-write`, `agent-brain-memory-write` or the matching `memory-update`, on any brain connector, or `tomatio-tool-run` running one of them. A typed message is a prompt the person wrote: one that starts with system reminders still counts; task notifications, scheduled-task prompts, messages from other sessions (side-session events, a task handed over by the session that started this one), local command output, hook feedback and the summary after compaction do not. The counts come from the prompt and tool events each tool sends, kept per session (and across a resume); only "Memory: nothing to record" is read from the AI's words. Each ask, save and "nothing to record" goes to `hooks.log`, with no content. Switch it off with `"memory": false` in `~/.config/tomatio-hooks/config.json`.
- **Turns action items into tasks (B373).** A reply that lists things for you to do leaves them in a chat. In the folders you list, when the AI's last words ask you for something ("What I need from you", "Action items for you", "Needs you:", in English or Spanish) and the turn put nothing for you on a TíoDay, the AI is held once, with the items named, to add a task for each. A task counts when it was added in that turn with `tomatio-tioday-task`, or in `needs_person` on `tomatio-tioday-done`, `-decided` or `-inflight` (TomaTío 1.12.0). An item that names its task (T12) or is ticked is left out. "You need to:" and similar, which a how-to answer says too, count only when the turn did work. Quotes and code are not read, and what is unclear passes. At most five items are named, with secrets hidden; the reply is read on this computer and goes nowhere. Switch it off with `"needs": false`.
- **Suggests memories around a compaction (B209).** When a long conversation is compacted, details the AI never saved are lost. The AI already in the session is asked to look back and suggest memories for what the brain does not hold yet (decisions with who decided and why, open questions, findings, traps): search first, at most five, one per topic, dated. Suggestions wait for a person: the AI uses `tomatio-memory-write` with `"suggest": true` where the brain's memory-write takes it, and otherwise lists them in its reply for the person to approve and saves only those. "Sweep: nothing to suggest" is a valid answer, logged locally. No model call from the hooks, no key, no copy of the transcript leaves the computer. When it asks:
  - near the compaction size: at a stop once the conversation holds `sweep_tokens` (default 150000) tokens, read from the last model call's usage in the transcript (Claude Code only);
  - after a compaction: Claude Code and Codex start the session again with source `compact`, and the hooks add the ask before the AI goes on. Before the compaction, Claude Code's summary is told to keep a "Not yet in the brain" section, which the ask then reads. Cursor only observes a compaction (`preCompact`), so it asks at the next stop.

  Never twice for the same stretch (a stretch ends at a sweep; a new one starts with a typed message or real work), never beside the memory ask (that one comes first), and not when the memory ask was just answered with a save. Session end cannot be used: no tool lets a hook make the AI act when a session ends, so the stop check is the last point. Sessions that end without being asked are left to a later pass over the transcript. Switch it off with `"sweep": false`, or change the size with `"sweep_tokens"`.
- **Never blocks work.** Brain calls run in a detached process after the hook has answered; failures go to `~/.local/state/tomatio-hooks/hooks.log` (no secrets in it). Any error in the hook ends in an empty answer.

## Set up

### Claude Code: the plugin (B210)

The TomaTío repository is a Claude Code marketplace (`tomatio`, in `.claude-plugin/marketplace.json` at its root) holding one plugin, `tomatio-hooks`, which is this folder. In Claude Code:

```text
/plugin marketplace add tomatio-ai/tomatio
/plugin install tomatio-hooks@tomatio
```

or from a shell:

```bash
claude plugin marketplace add tomatio-ai/tomatio
claude plugin install tomatio-hooks@tomatio
```

From a checkout of the repository, use its path in place of `tomatio-ai/tomatio`.

The plugin's hooks keep secrets out at once. To log to TíoDay, ask Claude to run `/tomatio-hooks:setup`: it asks for the brain and folders, opens your profile, and you click **Make a hooks login**. Until then, each session starts with a short note that logging is off. Do not also run `tomatio-hooks install claude-code`, or the hooks run twice (`tomatio-hooks check` warns).

### Codex: the plugin (B70)

The same repository is a Codex marketplace (`.agents/plugins/marketplace.json` at its root) and this folder is also a Codex plugin (`.codex-plugin/plugin.json`, hooks in `hooks/codex.json`). From a shell:

```bash
codex plugin marketplace add tomatio-ai/tomatio
codex plugin add tomatio-hooks@tomatio
```

From a checkout, use its path in place of `tomatio-ai/tomatio`. Then start a new Codex session and open `/hooks` once: Codex runs a plugin's hooks only after you have reviewed them, and asks again when an update changes them. Ask Codex to "set up the TomaTío hooks" to connect your TíoDay (the plugin's `setup` skill). Do not also run `tomatio-hooks install codex`, or the hooks run twice. The Codex IDE extension does not load plugins; there, install by hand.

### Cursor: the plugin (B70)

This folder is also a Cursor plugin (`.cursor-plugin/plugin.json`, hooks in `hooks/cursor.json`), and the repository is a Cursor marketplace (`.cursor-plugin/marketplace.json`). Cursor has no command that installs a plugin from a repository of your choice, so until the plugin is in Cursor's own marketplace there are two ways:

- **On your own computer:** copy this folder to `~/.cursor/plugins/local/tomatio-hooks` (a copy, not a link: Cursor ignores a link that points outside that folder) and reload the window.
- **For a team (Cursor Teams or Enterprise):** in the dashboard, Plugins & MCPs > Team marketplaces > New marketplace > Import from a repository, with the TomaTío repository.

Then ask Cursor to "set up the TomaTío hooks". Do not also run `tomatio-hooks install cursor`. If Cursor imports Claude Code's settings (Settings > Agents > Third-Party Imports, on by default) and `~/.claude/settings.json` holds a copy from `tomatio-hooks install claude-code`, the hooks run twice in Cursor: remove that copy or use the Claude Code plugin, whose hooks Cursor does not import.

### Your brain as a connector

A plugin cannot carry the connector, because every brain has its own address. Once the hooks know your brain, `tomatio-hooks connector` prints the step for each tool (`claude mcp add …`, `codex mcp add …`, or the lines for `~/.cursor/mcp.json`); you sign in to the brain in the tool itself. The setup skill offers it.

### Any tool: by hand

From a checkout of the repository:

```bash
hooks/bin/tomatio-hooks setup https://your-brain.example.com/ --root ~/code
hooks/bin/tomatio-hooks login
hooks/bin/tomatio-hooks install claude-code   # or use the plugin instead
hooks/bin/tomatio-hooks install codex         # or use the plugin instead
hooks/bin/tomatio-hooks install cursor        # or use the plugin instead
hooks/bin/tomatio-hooks check
```

`login` (B211) waits on `127.0.0.1` and opens your profile on the brain (TíoDay > Hooks logins). Click **Make a hooks login**: the brain's page posts the new key straight back to `login`, which takes it only when its one-time state, the brain and the page's origin match, and keeps it in the keychain (elsewhere, in `~/.config/tomatio-hooks/key`, readable only by you). Nothing to copy or paste; the key never goes through an AI chat, a command line or a log. Without a browser on that computer, `login --paste` shows the key on the page for you to paste at the keychain's own prompt. A hooks login can only read and write your own TíoDay (see the plugin's manual, tioday.md, "Hooks logins"). The hooks login and the click login need the TomaTío plugin 1.10.2 or later on the brain; older brains have no hooks login.

`install` adds the hooks to `~/.claude/settings.json`, `~/.codex/hooks.json` or `~/.cursor/hooks.json` (`--project DIR` for one project, `--print` to see the block). Installing twice changes nothing. Codex asks you to approve new hooks once, in its `/hooks` screen. If you had a hand-made TíoDay or memory Stop hook in Claude Code's settings, remove it when you install: these hooks replace it, and with both the AI is asked twice.

To undo: `claude plugin uninstall tomatio-hooks@tomatio`; `codex plugin remove tomatio-hooks@tomatio`; delete `~/.cursor/plugins/local/tomatio-hooks`; remove the TomaTío entries from `~/.codex/hooks.json` and `~/.cursor/hooks.json` if you installed by hand; on macOS, `security delete-generic-password -s tomatio-hooks -a <your brain's host>`; revoke the hooks login on your profile (it is an application password).

## How it is built

- `tomatio_hooks/events.py`: each tool's event read into one shape (Claude Code and Codex share the core fields; Cursor's names are mapped from its docs).
- `tomatio_hooks/secrets.py`: one list of command rules and token shapes for all tools, and the wrapper that masks a Codex command's output as it streams.
- `tomatio_hooks/permission.py`: what a permission request shows, and the wait for its answer.
- `tomatio_hooks/facts.py`: facts from commands and their output.
- `tomatio_hooks/hook.py`: the decisions, and each tool's answer form.
- `tomatio_hooks/brain.py`: MCP calls with the hooks login, detached.
- `tomatio_hooks/loopback.py`: the click login's local waiter.
- `bin/tomatio-hook <tool>`: what each tool runs. `bin/tomatio-hooks`: setup.
- `.claude-plugin/plugin.json`, `hooks/hooks.json`, `skills/setup/`: the Claude Code plugin. Its marketplace file is `.claude-plugin/marketplace.json` at the repository root.
- `.codex-plugin/plugin.json`, `hooks/codex.json`: the Codex plugin; marketplace file `.agents/plugins/marketplace.json`. `.cursor-plugin/plugin.json`, `hooks/cursor.json`: the Cursor plugin; marketplace file `.cursor-plugin/marketplace.json`. Each manifest names its own hook file, because each tool would otherwise pick up `hooks/hooks.json`, which is Claude Code's. One version in all three manifests (`tests/test_plugins.py` checks). Cursor listens on `preToolUse` and `postToolUse` only: they cover the shell too, so adding its shell events would run the hook twice per command.

What each tool can do with an answer:

| | Claude Code | Codex 0.169 | Cursor |
| --- | --- | --- | --- |
| Refuse a command | yes (`permissionDecision: deny`) | yes, same field | `permission: deny` (from docs) |
| Hide a secret in place | every tool (`updatedToolOutput`); the local transcript keeps the hidden form | shell: the command runs piped through the masker (`updatedInput` with `allow`); MCP tools: `updatedMCPToolOutput` | MCP tools: `updated_mcp_tool_output`; shell: a warning to the AI only (`additional_context`), the output is not replaced (from docs) |
| Ask once before stopping | `decision: block` | same field | `followup_message` (from docs) |
| Memory check: typed messages and saves | `UserPromptSubmit` and `PostToolUse` | the same events | `beforeSubmitPrompt` and `postToolUse` (from docs) |
| Memory check: "Memory: nothing to record" | `last_assistant_message` in `Stop` | same field | `afterAgentResponse`'s `text`, else the end of the transcript (from docs) |
| Action items in the last words | `last_assistant_message` in `Stop` | same field | `afterAgentResponse`'s `text` (from docs) |
| Session sweep near the compaction size | at a stop, size from the transcript's usage | no (its transcript is not a stable interface) | no |
| Session sweep before a compaction | `PreCompact`: the summary keeps "Not yet in the brain" (it cannot make the AI take a turn) | `PreCompact` can only stop the run: not used | `preCompact` only observes: noted for the next stop |
| Session sweep after a compaction | `SessionStart` with source `compact` | same | at the next `stop` (`followup_message`) |
| Permission request on TíoDay | `PermissionRequest` | `PermissionRequest` (in the binary; not seen in a test run) | not possible: Cursor has no such event |
| Approve or deny it on TíoDay | `decision.behavior` allow or deny | same field (from docs) | no |

## Tested

`make test-hooks` at the repository root, or `python3 -m unittest discover -s tests` in this folder (stdlib only): 111 tests. CI runs them on every pull request. The panel has 8 more, in `tests/panel.test.tsx`, which need Claude Code and so do not run in CI: `claude plugin validate .` and `claude plugin test .` in this folder.

End to end, 21 Nov 2026, Claude Code headless in a scratch project with a made-up token: `gh auth token` was refused with the safe form; `cat notes.txt` showed `[hidden github-token]` to the AI and in the saved transcript (the raw value appears 0 times); the stop check asked once with the commit listed. Plugin, Claude Code 2.1.330: `claude plugin validate` passes; a headless run with `--plugin-dir` saw the not-connected note, had `tomatio-hooks` on its PATH, listed `/tomatio-hooks:setup`, and had `gh auth token` refused; marketplace add and plugin install worked in a throwaway config folder. Click login: a form posted from a public https page to the local waiter reached it in a Chromium browser, and the waiter took the key.

Codex, 22 Nov 2026, codex-cli 0.169.1 headless (`codex exec --dangerously-bypass-hook-trust -s workspace-write`) with a throwaway `CODEX_HOME` and a made-up token: `gh auth token` was refused with the safe form; `cat notes.txt` ran piped through the masker and Codex saw `[hidden github-token]`; the raw value appears 0 times in the exec JSON, the session files and stderr; the stop check asked once. Before the masking wrapper, the same run left the raw value in Codex's transcript 3 times, which is why it exists. With the hook's `allow`, Codex's sandbox still applied: a write outside it failed exactly as without the hook (read-only and workspace-write). Commands that ask for more than the sandbox, use a TTY, or leave a process running (`&`, `nohup`) are left as written and get the warning only. Not checked: whether `allow` skips an interactive approval prompt in the Codex TUI (headless runs have none), which is why escalated commands are never rewritten.

Permission requests (B68), 8 Dec 2026, Claude Code 2.1.330 headless with `--plugin-dir` in a scratch project and no hooks login: a shell command outside the allowed list fired `PermissionRequest`, the hook queued the TíoDay task, Claude Code still refused the command as usual, and the end of the turn queued the close. Both calls stopped at "no hooks login" in `hooks.log`, as expected; a task landing on a real TíoDay is not yet tested. Codex and Cursor: not tested.

The TíoDay panel (B62), 26 Dec 2026, Claude Code 2.1.358 in a terminal, with a made-up brain on this computer: the line drew within a second and `/tioday` opened the list. Not checked: the desktop app, and a real brain.

Approve or deny on TíoDay (B69), 26 Dec 2026, Claude Code 2.1.358 headless with `--plugin-dir`, a scratch project and a made-up brain on this computer: a yes ran the command, a no stopped it and the AI said so, and a command a deny rule refuses never reached the hook. In a session someone types in (`--answers all`), Claude Code shows its own prompt while the hook waits, so the person can answer in either place. Codex: not run.

Codex plugin (B70), 9 Dec 2026, codex-cli 0.167.0-alpha.4 with a throwaway `CODEX_HOME`: `codex plugin marketplace add <checkout>` read `.agents/plugins/marketplace.json`, `codex plugin add tomatio-hooks@tomatio` installed 0.4.0, and a headless `codex exec --dangerously-bypass-hook-trust` run with a made-up token had `gh auth token` refused by the plugin's `PreToolUse` hook and `cat notes.txt` shown as `[hidden github-token]`; the raw value appears 0 times in the exec JSON. Not checked: the `/hooks` review screen, and the `setup` skill inside Codex. Cursor plugin: written from Cursor's docs and checked by unit tests only; Cursor is not installed here, so it has not run in Cursor.

Memory check (B354, B356), 21 Dec 2026: unit tests for each rule (typed messages and what is not one, each kind of save, "nothing to record" from the stop event, from Cursor's response event and from a transcript's end, closed topics, unwatched sessions, the switch, a resumed session, each tool's answer form). The real `bin/tomatio-hook` was then run process by process, as each tool runs it, with Claude Code, Codex and Cursor shaped events: three typed messages and a commit gave one Claude Code stop answer with both asks and the commit; the retry that said "Memory: nothing to record" ended and was logged; a Codex session with a brain write and no typed message was asked; Cursor got its `followup_message`. Reading the AI's last words from the end of a transcript was checked on a real Claude Code transcript. Not run inside the tools themselves: Claude Code's sign-in on this computer had expired, so the headless `--plugin-dir` run could not start; Codex and Cursor were not run either. Whether Cursor sends `afterAgentResponse` and a transcript as its docs say is not checked.

Session sweep (B209), 21 Dec 2026: what each tool allows was taken from its hooks documentation (Claude Code's hooks reference, Codex's and Cursor's hooks pages), not tried in the tools. Unit tests cover the size read from a transcript, the ask near the size once per stretch, the memory ask first, a stretch an answered memory ask covers, Claude Code's summary instructions and the ask after a compaction, Codex's ask at session start, Cursor's ask at the next stop, the switches and the installs. The real `bin/tomatio-hook` was run process by process: on a copy of a real 300,000-token Claude Code transcript a stop asked for the sweep once, "Sweep: nothing to suggest" was logged, `PreCompact` printed the summary instructions as plain text, and `SessionStart` with source `compact` added the ask. Not run inside any of the three tools, and no real compaction was triggered: whether Claude Code acts on the ask before the next prompt, and whether Cursor's `preCompact` fires as documented, are not checked.

Live brain, 22 Nov 2026, on a brain running plugin 1.10.2: `check` and a hook's detached TíoDay call reached the MCP endpoint and were refused (HTTP 401) with a made-up key, logged in `hooks.log`, and the hook still answered in under a second. A call with a real hooks login is not yet tested. Cursor: not tested.
