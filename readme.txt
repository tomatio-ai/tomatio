=== TomaTío ===
Contributors: agentbrain
Tags: ai, agents, memory, mcp, knowledge-base
Requires at least: 7.1
Tested up to: 7.1
Requires PHP: 8.3
Stable tag: 1.12.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shared AI context, on your server, in an open standard. Every AI app, every agent and everyone you work with connects to it.

== Description ==

TomaTío gives autonomous and semi-autonomous AI agents a private, permission-scoped memory store inside your site: raw working memory, compressed episodes and facts, and a curator-reviewed knowledge base, all exposed to agents only through the Model Context Protocol (MCP) with per-scope read/write grants and a full audit trail.

People and agents also write documents and small HTML pages together and share them through links that need no sign-in. A shared page can remember: with the page store switched on, it keeps JSON data between visits and shares it with everyone who opens the link: a leaderboard, a poll, a sign-up sheet, a checklist, a feedback form. It works in every browser, Safari and iPhone included. Each collection follows rules the server enforces, picked from presets (counter, ballot, entries, personal, inbox, shared): who may write, what a write may do, who sees what, plus key patterns, a value schema and rate limits. Every write is kept for 30 days with its writer and share link, so members can restore a version or undo everything a leaked link wrote.

Every feature described here is fully available in the free plugin. There is no separate paid tier, no functionality held back behind a license key, and no nag screens asking you to upgrade — the optional cloud service described below is a convenience for offloading compression and backups, not a requirement for using the plugin. Summarising old memories can use your site's own AI provider, an OpenAI-compatible endpoint you configure (URL, API key, model), or the optional cloud service; each is optional, and without any of them memories still roll over with a built-in digest that loses nothing.

The plugin does not track how your site is used or who visits it. The only data that ever leaves your site is described in "External services" below: an anonymous monthly count of installs, which you can turn off, and the services you explicitly opt in to.

== External services ==

This plugin can optionally connect to the services in sections 1, 2, 3 and 5 below. None of them is contacted unless you explicitly configure and opt in to it. Apart from those, TomaTío makes two requests on its own: the update check described in section 4 and the anonymous usage count described in section 6.

**1. The site's own AI provider, via the WordPress AI Client**

TomaTío uses the community WordPress AI Client library to compress raw agent memory into summaries and facts. This library sends the content being compressed (the raw memory text you or your agents have written) to whichever AI provider *you* have configured and hold your own API key for (for example OpenAI, Anthropic, or Google). TomaTío never bundles or supplies its own key, and never sees or stores your provider credentials — the WordPress AI Client passes them directly from your own configuration to your chosen provider on your behalf.

This only happens when the automatic memory-compression job runs, and only for the memory content being compressed at that time.

- Service depends on which provider you configure (e.g. OpenAI, Anthropic, Google).
- Terms of service and privacy policy are those of the provider you choose; consult the WordPress AI Client's own documentation for the current list of supported providers and links to each one's terms.

**2. An OpenAI-compatible endpoint you configure**

In Settings you can enter the base URL, API key and model of any service that speaks the OpenAI chat completions API (for example OpenAI, Cloudflare Workers AI or AI Gateway, OpenRouter, or a local server such as Ollama). When the memory-compression job runs, the memory text being summarised is sent to that URL with your key. The API key is encrypted in your database (libsodium, with a key derived from your wp-config.php salts), is never shown again, and is excluded from logs, exports and backups. Without https and a public address the URL is refused, unless you tick that the server is on your own network.

- Service depends on the endpoint you enter; terms and privacy policy are those of that provider.

**3. The optional TomaTío cloud service**

The TomaTío cloud service is not available to the public yet. The plugin never contacts it unless an administrator connects the site to it from Settings, which it is not by default. Its terms of service and privacy policy will be linked here when the service opens. Once connected, the plugin may send the following to that service:

- *Compression jobs*: a signed job payload containing the raw memory content to be summarized/compressed, when you have chosen the cloud provider instead of (or in addition to) your own AI provider under option 1 or 2 above.
- *Encrypted backups*: full-site memory backups (every memory page in the PCP format plus a SQL dump of the plugin's own tables) are encrypted on your site before upload, in chunks, so the cloud service only ever receives ciphertext it cannot read.
- *Scheduler pings*: small signed "tick" requests with no memory content, used to trigger scheduled jobs (compression, backups) on sites that don't have reliable server-side cron.

All requests to the cloud service are signed (Ed25519) and none of your WordPress credentials are ever sent or stored by the cloud service. This only happens after you, as an administrator, explicitly connect your site to the cloud service from Settings; it never happens by default and can be disconnected at any time, which stops all further transmission.

- Service: TomaTío Cloud (not yet open to the public).

**4. Update check (GitHub)**

Copies installed from a release zip check the project's GitHub Releases for a new version about twice a day, and download the new zip and its checksum when you update. The requests go to api.github.com and github.com and carry no content from your site; the user agent names only the plugin and its version, not your site's address. GitHub sees the request's IP address, as with any download.

- Service: GitHub Releases for tomatio-ai/tomatio.
- Terms of service: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
- Privacy policy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement
- To turn it off, add `define( 'AGENT_BRAIN_DISABLE_UPDATER', true );` to wp-config.php, or use the `agent_brain/updater_enabled` filter. Copies installed from WordPress.org use WordPress.org's updates instead.

**5. Ledger timestamps (RFC 3161 and OpenTimestamps), off by default**

The ledger seals what people and agents did into batches every ten minutes. If an administrator switches on "Timestamp each seal with outside services" in Settings > Ledger, each seal is sent to a timestamp authority and to OpenTimestamps calendars, which return proof that the seal existed at that time. Only the seal leaves the site: a 32-byte hash, never any content. It is off until someone switches it on.

- Services, by default: DigiCert's free timestamp service (http://timestamp.digicert.com), then FreeTSA (https://freetsa.org/tsr), and the OpenTimestamps calendars a.pool.opentimestamps.org and b.pool.opentimestamps.org. The lists can be changed in Settings > Ledger.
- Terms and privacy: DigiCert https://www.digicert.com/legal-repository and https://www.digicert.com/privacy ; FreeTSA https://freetsa.org/index_en.php ; OpenTimestamps https://opentimestamps.org
- To keep it off for good, use the `tomatio/ledger_anchoring_enabled` filter.

**6. Anonymous usage count (tomatio.ai), on until you turn it off**

So the team knows how many sites use TomaTío, the plugin sends https://tomatio.ai/ping one "install" event when it is activated and then one "active" event every 30 days while it is active (a site that updates to a version with this count starts with an "active" event), holding only a random install ID made for this site (not derived from its address or anything else), the TomaTío, PHP and WordPress versions and whether the site is local (environment type local, such as TomaTío on your own computer) or not, never the site's address, its users or its content. tomatio.ai sees the request's IP address, as with any request. Sites whose environment type is development never send it.

- Service: TomaTío usage count, https://tomatio.ai/ping
- Privacy policy: https://tomatio.ai/privacy
- To turn it off, untick the box at the bottom of TomaTío > Settings, add `define( 'TOMATIO_NO_USAGE_PING', true );` to wp-config.php, or use the `tomatio/usage_ping_enabled` filter. `TOMATIO_NO_OUTWARD_CALLS` stops it too.

== Installation ==

Give the brain a WordPress install of its own (for example `brain.example.com`), never an existing website: the brain holds your team's private context and your agents' keys, and every other plugin, theme and administrator on a site can reach its database. WordPress must serve the root of its domain or subdomain, over HTTPS, on PHP 8.3 or newer.

1. Download `agent-brain-<version>.zip` and its `.sha256` file from the project's Releases page (not the source "Download ZIP", which lacks the libraries and built files), and check it: `shasum -a 256 -c agent-brain-<version>.zip.sha256`.
2. Plugins > Add New Plugin > Upload Plugin, choose the zip, install and activate.
3. On a fresh install, answer yes to "Is this WordPress just for TomaTío?" to hide the website screens.
4. Follow Get started on the TomaTío Overview, then TomaTío > Connect an AI to connect Claude, ChatGPT, Cursor, VS Code or another MCP client.

New versions appear in Dashboard > Updates; each zip is checked against its `.sha256` before it is installed.

== Multisite ==

TomaTío works on WordPress multisite networks with one **per-site brain**: every site keeps its own `ab_*` database tables, options, cron jobs, custom post types and transients, and nothing is shared between sites at the data layer.

- **Network activation**: when the plugin is network-activated, every existing site is provisioned during activation (tables, `ab_agent`/`ab_curator` roles, options), and every site created later is provisioned automatically when WordPress initializes it.
- **Per-site activation**: activating the plugin on a single site of a network provisions only that site.
- **Users and principals**: WordPress shares user accounts and user meta across a network. TomaTío keeps one principal id per person network-wide: the first site a person uses issues their id, and other sites of the network adopt that same id (see the Principals module in the Portability section of the codebase).
- **Endpoints**: REST, MCP and OAuth endpoints are per-site, under each site's own URL. An agent connecting to `https://example.com/subsite/` talks to that site's brain only; tokens issued for one site are not valid on another.
- **WP-CLI**: run commands per site with the global `--url` flag, e.g. `wp tomatio export --url=https://example.com/subsite/`. There is no `--network` flag yet.
- **Not supported**: a network-wide shared brain (one set of tables for the whole network). There is no Network Admin dashboard; manage each site under its own wp-admin.

== Frequently Asked Questions ==

= Does this plugin track my site or my visitors? =

No. TomaTío does not track how your site is used or who visits it. It sends one anonymous count a month (a random install ID and the TomaTío, PHP and WordPress versions), which you can turn off at the bottom of TomaTío > Settings. See "External services" above for that and for the services you opt in to.

= Are any features locked behind a paid upgrade? =

No. Every feature of this plugin is available for free; there is no paid tier and nothing is disabled pending a purchase.

= What happens to my data if I delete the plugin? =

By default, nothing is removed when you delete the plugin — all data stays in your database. If you explicitly enable "Delete all data on uninstall" in Settings first, deleting the plugin will permanently remove every table, option, user meta value, post, and taxonomy term the plugin created, along with any scheduled cron jobs and its export directory.

= The plugin used to be called "Agent Brain" — what changed? =

Only the display name. TomaTío is the same plugin; its option prefixes and database tables are unchanged, and its text domain and plugin folder are now `tomatio` (`tomatio/tomatio.php`). Updating keeps your data and connections; coming from 1.9.10 or older, activate TomaTío once on the Plugins screen after the update. During the rename transition, every REST route answers under both the canonical `agent-brain/v1` namespace and the alias `tomatio/v1`, every MCP ability answers under both the `agent-brain-` and `tomatio-` spellings, and WP-CLI answers as both `wp agent-brain` and `wp tomatio`. The old `agent-brain` spellings are deprecated and keep working for at least one minor release.

== Changelog ==

= Unreleased =
* The home page shows people who manage the brain a picture of it: memories saved per day, what each scope holds, who can do their open tasks, the backlog with its coming releases, and documents by stage.
* The home page opens on a home view for people who manage the brain: the memory warehouse, a place you walk through with a ring per day, an aisle per scope and a crate per memory. The memory palace, with a room per scope, and the classic cards are one click away.
* An extension can offer its own home view, fed the same numbers.

= 1.12.1 =
* Approve or deny what your coding tool asks for from your TíoDay, also from your phone.
* A draft on a TíoDay task shows its text with Copy and Edit, for you only. A later draft is a new version of the same document, and what you changed teaches your voice profile.
* The hooks for Claude Code, Codex and Cursor hold a turn once when the reply asks you to do something and no task for it is on your TíoDay.
* Ask your AI what depends on a memory, page or document: everything that cites it, replaced it or was built from it.
* Claude Code shows what needs you on your TíoDay above the prompt, with a Done button and a /tioday command.

= 1.12.0 =
* An AI acting for a person no longer sees or changes artifacts, or reads review items, in scopes the AI itself cannot read.
* A memory saved to your own private scope is no longer held for review as sensitive, and a word such as "lawyer" alone no longer holds one.
* When an AI records finished work, a decision or work in flight on your TíoDay, it must also say what you now have to do, and each of those becomes a task.
* A text an AI writes for you to send is saved with the TíoDay task that asks you to send it.

= 1.11.12 =
* Limits for an outside assistant: an end date on any agent, excerpts only, and a daily limit on whole items.
* Save coverage names the app a call came from by what the app really sends, with that label next to the name.
* WordPress core user abilities cannot give or take away the TomaTío curator role, or change or delete curator accounts.
* WordPress core abilities (WordPress 7.3) cannot change TomaTío's own posts, taxonomies or agent accounts from another MCP server.
* Mail-in: forward one email label into one scope through your own mail provider, without giving anyone access to the mailbox.
* A conversation that only reads and talks is asked once whether anything is worth saving, and every memory reminder is recorded in the Audit Log.
* An AI can save a memory as a suggestion that waits for you: nobody reads it until you approve it on your TíoDay or in the Review Queue.
* What it read: see what each agent searched for and which items it was given, with a CSV download.
* Curators can see, per week and per app, how many AI conversations changed something and how many saved a memory.
* A save into a scope that only a person and their own agents read is no longer held for review.
* A fourth limit for an outside assistant: no sensitive items. Memories are marked sensitive when written, and curators can mark any item.
* Your TíoDay shows what did not reach the brain: conversations that saved nothing, done and decided items without a written why, and memories held for review, with Approve.

= 1.11.11 =
* Outside apps can log the changes a person approved, rejected or reverted there in the ledger (ledger-change-log), sealed and timestamped like every entry.
* On WordPress 7.2, a newer TomaTío release is offered right after activation.

= 1.11.10 =
* Sign-in names are no longer shown to visitors who are not signed in, and repeated sign-in and password-reset attempts are slowed down.

= 1.11.9 =
* The brain keeps track of what is done but not confirmed: a memory can say what still has to be checked, and it stays in briefings and on TíoDay until someone closes it. Published releases are recorded by the Merge log.
* Fewer approval prompts: `tomatio-tool-read` runs the tools that only read, and is itself marked read-only, so an AI app can let look-ups run without asking each time.
* AI apps are told to save the traps they hit, with the way out, where the team can read them.
* Asked what was done today or how some work stands, AI apps now look in the brain before their own past chats.
* The manual's search (the help tool and TomaTío > Help) finds the passage that answers far more often, and answers each part of a question asked in several parts.

= 1.11.8 =
* Proxy agents: tests now pin the 401 for a suspended child and the refusal to promote or approve.
* An AI acting for you has your rights: when you ask it to publish or make a page live, it does, with no second approval. Limiting a connection is your explicit choice.
* The manual and the admin setting now describe delegated authority as on by default, with Limit as the way out.
* A registration key can no longer fix a name that an agent or another key already has.
* The list of connected apps keeps client ids that differ only in case or accents apart, an expired registration is no longer treated as a known client, and the Limit box is hidden where it does nothing.
* PCP: a second MCP address with the Portable Context Protocol's standard read tools
* PCP: a page can be shared with further partitions (`also_in`)
* PCP: scopes a client can ask for, sensitive pages, and the access log as a tool
* PCP: write, propose and review tools on the PCP address
* A registration key for several bots is now tested under a real race for its last use, and it never gives out more uses than its limit.
* Agents page: a proxy agent's agents are listed under it, with class, status and expiry, and each of them names its proxy
* Memories: earlier versions are listed, a curator can restore a deleted memory, and a new memory can replace older ones
* Outside sources: one artifact can use fewer of the brain's outside hosts, or none
* An artifact locked as Review required keeps an AI's share links and public page waiting for a person, even an AI acting for a curator.
* TíoDay shows the part of Magic Backlog that matters now: Up next, Building, New in the Inbox and Recently shipped, with what changed since you last looked.
* Magic Backlog: a Timeline view puts every release on one date line, shipped and planned
* Notices to agents: a curator gives an agent a notice address on the Agents screen, with the receiver's key if it wants one, so a routine in Claude Code wakes when a comment or task waits for it.
* TíoDay says when an agent last checked in and whether a notice reached it, and flags a task given to an agent nobody has run for three days.
* TomaTío hooks: when Claude Code or Codex asks for a permission, a task on your TíoDay says which session waits and for what.
* TomaTío hooks now install as a plugin in Codex, and are packaged as one for Cursor, next to the Claude Code plugin.
* The setup helper address on the Connect page ends in ?ref=plugin, so we can count how many people found the helper there. It is the same on every site.
* An AI connection that was revoked or cleaned up now stays that way: client ids are matched exactly, and a client the daily cleanup removed is no longer treated as known.
* An observer agent can no longer write through any tool: it cannot move a seen mark, set a wake address or add a timer, and a master agent's proposed agent keeps the class it asked for

= 1.11.7 =
* A TíoDay decision can replace an earlier one: the old one is struck through and no longer counts.
* Connections: when an AI's tool list is out of date after an update, it is told which tools were added and removed, and how to refresh
* People holding a public share link can reply, or approve, without an account, when the link allows it.
* Short tool list: when an answer or a tool's description names a tool that is not on the AI's list, it says to reach it through tomatio-tool-run
* The Team page's Edit in admin links open again, and a grid with many scopes scrolls sideways.
* A scope an agent creates also goes to the person it works for, so their AI can keep saving.
* TíoDay: a done item closes the open tasks that name the same issue or pull request, and asks about tasks its title mostly repeats
* TíoDay: open tasks nobody has updated for a week ask "Still waiting?", on the page and for the AI

= 1.11.6 =
* TíoDay: Open it now lands on the new board instead of a not-found page.
* Agents can tell which TomaTío version a brain runs: every briefing says it, and agent-whoami returns it as version.
* Board tools answer with one line, like the TíoDay tools, and a failed call records why in the Audit Log.

= 1.11.5 =
* Sign-in refuses an MCP address on another host or port with invalid_target.
* Connecting Claude or ChatGPT is now one click: Allow access. Everything else waits under Advanced.
* A failed database update no longer takes the site down; names on single-use keys are checked; null counts as left out in agent-update; a person can create an observer with agent-create.
* AIs can fix or delete a wrong memory in place, so it stops turning up in search.
* Sign-in now sends the browser back to the client with invalid_scope or invalid_target, and a resource address is checked for its scheme and for backslashes.
* Sign-in and client revocation now match a registered client_id exactly; a look-alike id is refused.
* A sign-in or client registration that asks for a scope the brain does not support is now refused with invalid_scope, instead of being given the full default scope.
* Share pages can load the analytics and web fonts you allow, such as Plausible and Google Fonts, from one list in Settings > Sharing.
* Promote a finished page or document to a permanent public page at an address you choose, such as /my-paper, that search engines may list.
* Proxy agents: a spawned agent never gets more scopes than the ceiling allows, the kill switch also revokes unused keys, and a proxy and its agents never get delegated authority.
* A proxy agent can make one-use registration keys for its agents, and a person can make a key for a proxy.
* A proxy agent can be suspended together with the agents it created, and their tokens revoked.
* A proxy agent's child lifetime is now enforced: an agent past its time is refused until a person extends it on the Agents page.
* A proxy agent can read the memories of its own agents and, at the curate tier, retire them. It promotes and approves nothing.
* Proxy agents, first step: an optional setting and a policy of limits that a person gives a master agent. Off by default.
* A proxy agent can close a review request one of its own agents sent. It approves and promotes nothing.
* A proxy agent can create limited agents at once, inside the ceiling a person set.
* A client the OAuth token endpoint already knows is now still served while its address is over the failure limit, on sites without a persistent object cache.
* Team page: each project's people and agents, and what each one can read and write, as the third tab next to TíoDay and Magic Backlog.
* The OAuth token endpoint's failure limit is now per client at an address, so one client's failed requests no longer block another client behind the same address.
* Your AIs tell you when a newer TomaTío is out, so a brain no longer falls releases behind unnoticed.

= 1.11.4 =
* Invite people to one page or document by email: they open it with a one-time code, with no account, and reach nothing else in the brain.
* Magic Backlog no longer ships an item because it links another item's pull request, or a parent issue that some other pull request closes.
* Shared documents and pages can load the design system's fonts from font hosts a manager lists (Settings > Site > Design system, off by default).
* A brain's design system can come from a tokens artifact in the brain instead of a stylesheet address.
* Agents learn about the brain's design system in their context briefing and build pages with its --tomatio-* variables.
* TíoDay and Magic Backlog follow the brain's design system (ground, cards, ink, rules, fonts, heading case and mark, light and dark); without one they keep their own look.
* A curator can leave an HTML page out of the brain design with the new "Follow the brain design" artifact setting (html_design).
* Releases now reach GitHub, and so the built-in updater, the same evening they are tagged, instead of once a week.
* The connection that uploaded an HTML page version can no longer make it live itself, and an agent proposal decided by the person who queued it is marked in the audit log.
* Imports refuse an archive signed in the name of a brain that is online and does not publish its key; an unverified archive needs its own confirmation and is never approved at once.
* A person can link their personal-memory server on their profile; a memory that looks personal gets a suggestion to save it there, and nothing moves without their yes.
* Magic Backlog reads well on a phone: each item is a card with its title at full width.
* Memory routing: before a memory is saved, the brain suggests its project, catches sensitive text aimed at a shared scope, and asks when unsure. Rules on the server by default; a classifier service or Jev optional.
* The agent wake call checks every address of its host at each send and pins the connection; calls that carry a repository or Notion token follow no redirect.
* With a personal-memory server also connected, "save as you go" leaves facts about the person's own life to that server and saves only this brain's work here.
* Share links can now be made to never expire, and a public link can have a friendly name, such as /share/objective-vs-intention.

= 1.11.3 =
* An anonymous monthly count (a random install ID, the TomaTío, PHP and WordPress versions, and whether it runs locally) tells the team how many sites use TomaTío. Turn it off at the bottom of Settings, or with TOMATIO_NO_USAGE_PING in wp-config.php.

= 1.11.2 =
* An AI that may create pages and documents is now told so, instead of being told that only curators create them.
* A backlog item's link can be relabelled, for example from "CI running" to "merged".
* Every brain has one signing key pair. Exports are signed with it, and any brain that receives one checks that it is unaltered and that it comes from the brain it names.
* Tool schemas always send properties as an object (ChatGPT drops a tool list over an empty list), server/discover says who the brain is, /favicon.ico and /favicon.png answer with the icon, and the Connect page hands ChatGPT users an icon under 10 KB to upload.
* A brain can name a design system (a stylesheet's address) in Settings, Site: its colours light and dark, fonts, corners and heading case then style the home pages, the sign-in and consent pages, and every document and HTML page. A brain can also publish its design system at /design/.
* A Magic Backlog board or a TíoDay moved or migrated from another brain is still a board or a TíoDay, not a plain page.
* Your TíoDay as a card in Claude and ChatGPT: ask "show my TíoDay" and the app draws what needs you, what is in flight and what got done today.
* New tool tomatio-project-next-get: "continue work on this project" in any AI. It says what waits, the items you own, and the next one that fits you, and takes it so no other agent does.
* Projects are team projects by default: every administrator and curator, and their agents, is on them without being added. A project can be made private.
* A new brain offers "Make your first project", AIs ask which project the work belongs to, an AI can make a project, and imports can go straight into a project.
* The projects upgrade lets you mark people's own scopes private instead of making them team projects, and a repair undoes it where it already did.
* A connected AI now sees a short list of the most-used tools, with tool-search and tool-run to find and use the rest. The full list is one setting away.
* Read-only members of a team project stay read only when the brain is restored or the project is moved.
* A team member can be made read only on a team project, and stays read only.
* TíoDay has a timeline: one list of what got done, decided, released, merged and changed on Magic Backlog in the last 30 days, with a filter by kind, person, agent and project.
* On a phone, TíoDay lists what needs you first, then what is in flight, with a comment box on every item.
* New tool tomatio-waiting-list: in one call, the comments waiting for an agent or its person and what changed since it last looked.

= 1.11.1 =
* Restore a backup from the Backups tab (administrators), with an undo backup of the brain taken first and the whole restore in one transaction.
* Pull request review with shared context: every reviewer agent gets the same brief of decisions and conventions, and the same finding from several agents merges with an agreement count.
* TomaTío > Projects: create projects, add scopes as shared or reference, give people and agents access, archive and restore.
* An AI can work in one project: the briefing lists your projects, and the briefing, search, knowledge and write tools take a project to stay inside it.
* Export one project on its own and bring it into another brain, without the rest of the brain in the file.
* Projects travel in a PCP export: migrating a brain brings them back, and one project can be moved into another brain with its scopes.
* Groundwork for projects: a brain can hold projects, each grouping shared, private and reference scopes. Nothing changes until a project is created.
* TíoDay shows a tab per project and Magic Backlog a project menu, once there are two projects or more; AIs put TíoDay items and board items in a project.
* Share expertise per project: invite a guest's AI to ask a project's shared and reference scopes.
* A brain made before projects can turn its shared scopes into projects in one step, without moving anything or changing access; a local install starts with a Personal project.
* Single sign-on with OpenID Connect (JumpCloud, Entra ID, Google Workspace, Okta), built in: identity-provider groups give a role and scopes at every sign-in, and someone the provider no longer lets in loses their access and their AIs' access, with every step in the audit log.
* TíoDay's in-flight items can say which files and branch code work touches; an AI is warned when other work in flight touches the same ones, and the briefing marks code work with no update for four hours as maybe abandoned.

= 1.11.0 =
* Connecting an AI as an agent now refuses agents that hold scopes you do not.
* An AI connection's token now works only on the MCP endpoint, on no other page or script.
* Reusing an authorization code now revokes the connection it created, and a wrong request no longer burns the code.
* Stricter app registration and sign-in: redirect URIs with a fragment, user:pass@ or a wildcard, and file or FTP addresses are refused; state comes back exactly as sent; the registration limit holds under parallel requests (#1248).
* The ledger, step 2: passkey sign-off of your own decisions, an evidence export with an offline checker (verify.py), Bitcoin-complete OpenTimestamps proofs, brain-signed seals, three MCP tools and Settings > Ledger (#1264).
* The ledger: a tamper-evident record of who did and decided what, sealed every ten minutes, with optional timestamps outside the brain (RFC 3161 and OpenTimestamps, off by default), checked with `wp tomatio ledger verify` (#1262).
* Opening a memory by id no longer returns deleted or unreviewed memories to an ordinary reader.
* Memory writes now have a size limit (256 KiB by default, configurable), and search no longer runs out of memory on very large memories.
* An AI connection's token is now bound to the MCP resource it was issued for, and refused when its stored resource is not this site's MCP resource.
* Old OAuth codes and tokens are now purged, and a deleted person's AI connections stop working.
* An observer agent can no longer use any tool that changes the brain, and an artifact refusal no longer names the lead of an artifact the caller cannot read.
* The README starts with the setup helper and its connector address, and the plugin's External services list names the ledger's opt-in timestamp services.
* Revoking an AI connection's token now works only for the client it was issued to.
* Internal documentation no longer names a private test host.
* The token endpoint now follows RFC 6749 for caching and errors, and slows down repeated failures.
* Agents get a clear rule for the write limit: at most 4 writes run at once on a brain (not enforced on the SQLite drop-in), and a busy answer (HTTP 429, ab_busy) means retry after a short wait.

= 1.10.7 =
* TomaTío's tools stay off other MCP servers even when another plugin tries to make them public.
* An agent that a master agent's approved proposal creates now records that master as its parent.
* An AI connection's token now works only on the MCP endpoint, never on wp-admin pages.
* Manual page added for connecting codex, gemini, kimi, opencode, vibe and pi, with a role table and a metadata-only cache pattern; the per-CLI commands are unverified and no CLI connection was run.
* The public GitHub copy of TomaTío is now checked for private addresses and secrets before every release and docs update, and nothing is published if the check finds any.
* Guests now have their own share of the brain's daily answer budget, and only a person may share their own scope.
* Your AI's TomaTío help now walks you through a task one step at a time, and says when your TomaTío is older than the manual it reads.
* No more "Constant WP_MCP_VERSION already defined" warning when the MCP Adapter plugin is activated next to TomaTío.
* Curators can make a memory into a knowledge proposal by hand, with no AI provider: Make it knowledge on the Memories screen, or decision knowledge in review-decide.
* An AI that can write to several scopes and leaves out scope_id no longer gets an error from memory-write: the memory goes to the person's private scope, and the answer says where it went.
* Upgrading no longer shows a fatal error when two visitors arrive at the same moment: database changes run one request at a time.
* Revoking an access token now ends the whole grant, the delegated-authority box starts unticked, and the author-is-not-reviewer refusal says why.
* Memory search lists the notes agents wrote above TíoDay's automatic copies, and labels each copy origin "page store".
* The author-is-not-reviewer rule now also covers agents that wrote a source memory and every person who ever stamped an item.
* Share expertise (off by default, Settings > Extensions): invite someone's AI to ask one scope questions, with an allowance of answers, a page of usage and cost, and revoke.
* On SQLite (WordPress Playground, Studio), activation no longer reports a database error, and outside sources can be registered.
* Connect an AI suggests the TomaTío setup helper until your AI first calls the brain, with what it records one click away; the import card says where to get help importing.
* TíoDay: choose in the admin which other agents write to your TíoDay under their own names.
* TíoDay: a done item or a decision closes the task it answers, in the same call.

= 1.10.6 =
* Agents can answer "what's new today?": the briefing lists the latest memories, and memory-search takes since.
* The brain asks for a memory-write when an AI has changed things for a while without saving any (memory_due in tool answers).

= 1.10.5 =
* Private share links can be added to the Home Screen with their own icon and name.
* CI now runs the suite with the real MCP Adapter plugin active next to TomaTío.
* The plugin now loads its libraries through the Jetpack autoloader, so only one copy of the MCP Adapter runs when several plugins include it.
* Magic Backlog keeps itself current: every connected AI is told to keep the board current, and the board's manager hears daily what waits.
* Add optional per-agent idempotency keys to memory writes.
* memory-write now rejects input keys it does not define.
* AI client registration now refuses insecure redirects, and returns a working management address.
* OAuth sign-in works for apps that use a local redirect with a random port, such as Claude Code.
* Planning sync no longer copies Notion rows onto the board as new items on every run.
* Planning sync reads a Notion database with more than a few dozen rows again.
* A connection can no longer approve or dismiss its own proposals, held memories or review requests, even after switching agents.

= 1.10.4 =
* Private share links can be added to the Home Screen with their own icon and name.
* Magic Backlog keeps itself current: every connected AI is told to keep the board current, and the board's manager hears daily what waits.
* AI client registration now refuses insecure redirects, and returns a working management address.
* OAuth sign-in works for apps that use a local redirect with a random port, such as Claude Code.

= 1.10.3 =
* TomaTío hooks for Claude Code and Codex keep secrets out of AI transcripts and log your work to TíoDay, from the new hooks/ folder.
* Pages know who is viewing at their members address too, so TíoDay comments work on /a/tioday.
* Magic Backlog: continuous delivery, a second way for a backlog to ship (no versions, ship on merge or Done), suggested by Magic Backlog and confirmed by a person.
* The TomaTío web clipper for Chrome and Firefox: save a page, a selection or a bookmark to your brain in one click.
* Clip tools and a Read later list for the web clipper: save a page, a selection or a bookmark, and find it again.
* Linear: the Link or id box takes a team key, issue ID, team or project link or name, and says when nothing matches.
* Planning sync creates a Linear project for each release Linear lacks, instead of dropping the release.
* TíoDay: numbered steps and bullets in a task, note or comment show as lists, and line breaks are kept.
* After a planning sync run writes, its card says what was written and when, instead of the dry-run wording.
* Notion planning sync asks whether you already have a backlog in Notion; if not, it creates one under a page you pick and fills it with the board's open items.
* Planning sync no longer puts a board status back every hour; status set on the board is sent to Linear or Notion.
* Private share links: the tab icon shows, and every page of an HTML artifact (not only the first) loads its own images, styles and scripts.
* An AI client that asks for the memory:read scope gets a read-only connection: it can search and read, but every write tool is refused.
* Connect an AI has a Grok tile: add a custom connector at grok.com/connectors, one agent per bot.
* A bad Notion or Linear key paste says what is wrong.
* Linear: a pasted personal API key connects (it was sent as a Bearer token, which Linear refuses with HTTP 400).
* Notion planning sync sends long text in parts and names failed writes.
* The Settings sections sit under Settings in the admin sidebar, and the Settings page uses the full width.
* TíoDay keepers: name agents that keep your TíoDay as themselves (artifact setting tioday_keepers).

= 1.10.2 =
* Magic Backlog: AIs find how to assign and accept an item; an owner given when logging is a real assignment.
* Magic Backlog: merged work reads Awaiting release until its release ships, and each item's ID and issue number sit on shaded tiles.
* Hand over can also grant the new owner the scopes of what they inherit, off by default and listed before it runs.
* TíoDay: coding work closes itself when its pull request merges; it can be cancelled, not ticked done.
* When someone leaves: Hand over moves what a person or agent owns to a new owner and revokes their access in one step.
* TíoDay: hooks logins reach the computer with a click, with no key to copy.
* TíoDay: a hooks login per computer, which can only read and write its person's TíoDay.
* TíoDay and Magic Backlog shade work that needs a human, so it stands apart from work an AI only has to start.
* Every release now also has tomatio-installer.zip, a few-KB plugin for sites whose upload limit is smaller than the full zip: it downloads TomaTío from GitHub, checks it against the release checksum, installs it and removes itself.
* A bot that leads one HTML page can publish its own versions, without your rights.
* Tomagic is now called Magic Backlog everywhere you see it, at /a/magic-backlog; /a/tomagic still leads there.
* Magic Backlog: an item whose pull request merged goes in the next patch release, which opens only then.
* TíoDay: the release list follows the Magic Backlog release plan, so the two can no longer drift apart.
* TíoDay: each task says who can do it (Needs a human, Needs your go, An AI can do it), with a filter.
* Magic Backlog: a release ships its merged work instead of moving it on; Done and Shipped explained; search by number keeps across tabs.
* Magic Backlog: mark an item urgent and set its estimate from the item panel again.

= 1.10.1 =
* TíoDay, Magic Backlog and the brain's home page follow the brain's accent colour, in light and dark. A brain that keeps the default accent looks the same as before.
* TíoDay and Magic Backlog name the brain in their top bar and link it to the brain's home; on a brain-only site, WordPress's own Settings menu is called "WordPress settings".
* An HTML page that loads its script with defer or async now works at its members address, in a review page's visual and in the wp-admin preview, as it does on a share link.
* Magic Backlog's coding progress shows pull request steps on a slow or very large issue tracker too, and stays within its 40 reads a pass.
* Magic Backlog's coding progress shows PR open, Checks green and Merged once an issue tracker is set; before, those steps never showed.
* TíoDay keeps its in-flight list current by itself: an item or feature task closes when its issue closes or its pull request merges, a done item clears its in-flight item, and stale items ask "Still going?".

= 1.10.0 =
* Agents that take tasks get an inbox and follow-up timers, so an always-on agent wakes on events instead of polling.
* A person can let an agent read every artifact in the scopes it already reads.
* Get started has an optional Connect Linear or Notion step after Extensions; skip it if you use neither.
* Notion and Linear can be read into one scope, so the brain can search and cite them.
* A manager can turn an extension off, roll it back to a kept release, or pin a page to its release.
* Bind requests expire after 14 days; Forget and the personal data tools cover them; an extension can run with the base sandbox only; rollbacks warn when the older release may break store data; managers can turn off, roll back and pin through their own AI.
* Magic Backlog: issues from your tracker and TíoDay feature tasks land in the Inbox once each, for a person to triage.
* Settings > Integrations: connect Linear or Notion once. The key is stored encrypted and never shown again.
* TíoDay and Magic Backlog are readable on a phone and follow the phone's own text size.
* Magic Backlog can sync both ways with Linear or Notion. The first run is a dry run.
* The board manager hears when a release is ready to cut, and agents get their Magic Backlog work in pickup order.
* The hosted docs brain is now the TomaTío setup helper: it coaches you through setup one step at a time (same address).
* TíoDay's Done and Decided lists load their older, archived entries on demand ("Load older").
* TíoDay shows the Magic Backlog item behind a task, says when you read someone else's day, and Magic Backlog offers "Turn on your day".
* With Magic Backlog and TíoDay both on, a person's current items show on their TíoDay, and agents take their work from Magic Backlog.
* Magic Backlog shows how far each item's coding has got, in six steps, and what each agent is doing now.
* Magic Backlog is on for every brain and hidden until TioDay offers it. Software parts appear only once an issue tracker is connected.
* Magic Backlog groups by theme, shares a view with one click, and shows your TíoDay's Done and Decided.
* Magic Backlog is one list, grouped by priority or by release; TíoDay and Magic Backlog share one top bar (brain name, TíoDay | Magic Backlog switch, Aa menu) and one width.
* Magic Backlog plans releases: a tab per release, a roadmap you can drag work across, what shipped in each release, and scores on every row.
* Voice (opt-in): a writing voice per person and agent, by context and language, so AIs write for someone the way they write. Imports MYNAH profiles.

= 1.9.18 =
* Pages: a link per view. A page keeps its view in its fragment and the address bar follows it, at the members address and on share links alike, so copying the address shares that view; Magic Backlog keeps its view, filters and open item there (#998).
* Magic Backlog: ideas, logged by people and AIs with + Idea or project-log (each lands in the Inbox, with no release until it is promoted), commented on like items, and promoted to items or rejected by a curator; done work moves to a Shipped view and rejected or not-needed work to an Archive, where anyone can restore it (#995).
* Magic Backlog on every backlog page: the ranked list with impact scores, urgency and type filters, and a side panel per item where members mark it Done, Not needed or Keep and comment; AIs read those verdicts with the project tools (#985).
* Profile: the TomaTío section says why no agent can be picked, and an admin can add the scopes an agent uses there.
* Documents and TíoDay get a View control for readers: a wide column and larger text (B43).
* Backlog: a release plan. Items are assigned to a release (a version, or "next"), Magic Backlog's Roadmap view shows one block per release with the next one first, and reaching a release ships what is done and moves the rest (#986).
* TíoDay: a task given to an agent that takes tasks shows an Agent tag with its name, and whether the agent has seen it; the task details have a "Give to an agent" picker (#970).
* TíoDay: moving a task in a long list with repeated order numbers no longer fails with "Could not save the new order".
* TíoDay shows which TomaTío release the brain runs, at the bottom of the page, when you open it signed in; share links do not show it (#904).
* Extensions: TíoDay is on by default and Magic Backlog ("Where software magic happens.") is opt-in, for software projects; turn either on or off from the Get started Extensions step, on Settings > Extensions, or by a curator's AI (extension-list, extension-enable); upgraded brains keep what they have (#987).
* Magic Backlog: assign an item to a person or an agent with a type-to-search picker (People, then Agents); an agent finds its current items in tioday-assigned and may only comment and close them; its questions reach the assigner's TíoDay (#987).
* Magic Backlog: a count on each view instead of the stats strip, a Later release ("we will do it, not scheduled yet") beside the Inbox ("not decided yet"), an item panel with properties, description and one Activity feed, and every release, status or assignee change kept on the item with who and when.
* Magic Backlog opens on the next release, with Later, the Inbox and All releases as tabs; done items stay in their release, struck through and not ranked, until it ships; a green banner says when the next release is ready to cut (#987).
* TíoDay and Magic Backlog link to each other in their headers for signed-in members, while Magic Backlog is on (#987).
* Every Magic Backlog item, idea and release carries a project field, the brain's one project for now, ready for a board per project later (#987).
* Magic Backlog: an Effort and a Priority column (priority = impact score divided by effort, from estimated agent hours, tokens and decisions) and a project admin's Urgent flag; sort by Priority (urgent first) or Least effort (#1004).

= 1.9.17 =
* The Revoke and "Turn off delegated authority" buttons on the profile page work again (they used to save the profile instead).
* AI apps now save project context as they go: open questions, ideas, plans and agreements, not only finished work, with personal matters kept in the person's private scope.

= 1.9.16 =
* Connect an AI warns ChatGPT users to allow all tools, without which ChatGPT cannot save.
* Grok and other clients that add their sign-in parameters after a second "?" can connect: the advertised authorize address has no query string (#942).
* A master can set up the brain's agents from their AI: add agents with a job and scopes, change them, add scopes and decide agent proposals, without wp-admin.
* The bundled MCP Adapter is now 0.6.2, its security release that caps what each MCP session stores.
* Claude (claude.ai and Claude Desktop) connectors work again: the bundled MCP Adapter is now 0.7.1, so brains speak the new stateless MCP 2026-07-28 that Claude has used since 13 Nov 2026, as well as the older session handshake (#945, #948).
* Connecting an AI is simpler: one address, "connect as yourself" by default, and your own agent is made for you so saves work from the first message.
* The person behind a lead agent can open the pages and documents that agent leads, instead of getting "Not found" on a page they may edit and approve.
* Review happens in chat: your own Tíos' saves never wait for you, open items are in your TíoDay, and the Review page is one line per item.
* Review page: a visual that is not approved yet shows its latest draft to the people who can approve it, instead of an empty frame.
* Agents that take tasks: a curator marks a bot that runs on its own, gives it aliases, and every connected AI gives it work as a TíoDay task instead of acting as it (#953).
* TíoDay: an agent that takes tasks reads its open tasks on every TíoDay in one call, and its runtime can poll a cheap feed address (#954).
* TíoDay: an agent a task is assigned to may close it and comment on it, and read its own tasks, never change or delete any (#949).
* Agents page: a curator renames an agent and sets its description; agents cannot rename themselves (#950).
* TíoDay tools say what they recorded, and the task tool is the person's own task list; reminders stay in the AI app.
* A brain without an AI provider no longer shows a warning on every admin page; the note is only on Settings > Summarising, in plain words (#967).

= 1.9.15 =
* On a private brain, a page with its page store on (such as a TíoDay) opens at its members address again instead of looping back to sign-in.
* TíoDay: connected AIs are told to keep it current on every turn that did something, without being asked, and the briefing says so first.

= 1.9.14 =
* Settings > Backlog and `wp tomatio backlog read`: read GitHub or Forgejo issues, a Notion database and TíoDay feature tasks into the backlog, always after a dry-run report a person approves (#892).
* On MariaDB, plugin updates no longer rewrite the plugin's tables column by column for no change (#915).
* TomaTío no longer switches off the MCP Adapter plugin's own MCP server on sites that run both, and its tools stay off every MCP server but its own (#905).
* The merge log can count every merged pull request of a repository, not only those that add a changelog.d/ fragment, so a website's merges reach the brain too (#913).
* Migrating a whole brain into a new one works after its admin has signed in: the TíoDay a new brain makes for them no longer counts as content (#860, #899).
* A team backlog: one ranked list per project, split by two dividers into Now, Next and Later, with five project tools so any connected AI reads and keeps it (#891).

= 1.9.13 =
* A review page for documents at /a/{slug}?review: summary and decisions first, the visual, then each section folded, with approve, approve all and request changes, all without wp-admin.
* Merge log: merges are also recorded on the TíoDay the repository's agent leads, with no setup: one done item per merged pull request, its in-flight item cleared, and the pull request on the next release as merged.
* An agent's write is no longer held for review when the only person who would review it is the curator driving the agent and the private scope it read is theirs alone.
* Rename a section with section-update and a title, at any stage while the section is still editable.
* TíoDay: drag a task to order it, or onto a list (Now, This week, Later, Waiting) to move it to the top there; the top of Now is what matters most.

= 1.9.12 =
* Every brain carries the TomaTío manual: a tomatio-help tool for your AI and a Help screen in wp-admin (#861).
* A brain records how far each person gets toward connecting an AI, and Overview shows it (#853).
* Developer names follow the rename: hooks are tomatio/<name> and wp-config.php constants TOMATIO_<NAME>. Callbacks on the old agent_brain/ names and the AGENT_BRAIN_ constants keep working.
* Merge log: a repository webhook saves each important merged pull request in the brain.
* Share links on your own subdomain, set up in Settings, Sharing with the exact DNS record and a check before anything switches (#800).
* The plugin now lives in its own tomatio folder (tomatio/tomatio.php). Updating keeps every setting, agent and connection. Coming from 1.9.10 or older, activate TomaTío once on the Plugins screen after the update. On your own computer, update the Claude Desktop extension to 1.2.0 (or run tomatio update) first.
* Restricted sources stay restricted: an agent write built on a scope fewer people can read waits for a curator (#845).
* Share links work on a brain whose address has a port, such as a local one at 127.0.0.1:9400.
* People signed in to the brain stay signed in on share pages on a separate share address: the Edit button, and private links that open directly (#867).
* One registration key for several bots: each bot registers itself as its own agent (#807).
* Compression and Ask the brain no longer try the WordPress AI client on a site with no AI provider set up (#855).

= 1.9.11 =
* Curators can read and change every per-artifact setting from their AI: the new artifact-settings-get and artifact-settings-set tools.
* The OAuth consent screen can make a new agent for the AI you are connecting: one consent click per bot, each with its own agent.
* Pinned knowledge and procedures stay pinned after a PCP export and a migration or import into another brain.
* Private share links for HTML pages now load the page's own images, stylesheets, scripts and fonts.
* Updating to the coming release that moves the plugin to its own tomatio folder keeps TomaTío active, with every setting, agent and connection.
* The text domain is now tomatio, matching the plugin's new slug.
* Every person gets a TíoDay by default, made the first time they sign in or their AI connects; a Settings switch stops new ones and a profile switch turns one person's off.
* A TíoDay opens on what needs you now, with everything else one click away, and every item has a short ID (T12) you can ask your AI about.
* The connector address the brain hands out is now https://<your-site>/wp-json/tomatio/v1/mcp. Connectors added with the agent-brain/v1 address keep working unchanged.
* Every brain ships with the pinned doctrine "Where saves go": saves asked for in a chat go to the brain, not the AI app's built-in memory.

= 1.9.10 =
* The release download is now named tomatio-<version>.zip. The plugin folder inside stays agent-brain, so it updates in place.

= 1.9.9 =
* The admin screens are redesigned: Overview, Library (Memories, Knowledge, Procedures, Documents, Comments), Agents, Activity, Handoffs, Provenance and Settings now share one list-and-detail layout, each saying what needs you first.
* The Review inbox now says that approving a handoff shares the whole scopes its memories are in, and names them.
* The members address of a document with nothing approved yet now says so instead of showing a blank page.
* People who can review a document now see its sections waiting for review on its members address, marked, with Approve all.
* Deleting the plugin with data removal turned on now also removes artifact comments.

= 1.9.8 =
* The Review Queue is now one inbox: facts, procedures, handoffs and proposed agents in a list with a detail pane, a word diff against official knowledge, edit in place, Undo and keyboard shortcuts.

= 1.9.7 =
* The signed-in home page gives every person the brain's MCP address with a copy button, and the role-switching address when that is on.
* artifact-html-put takes edits (find and replace, or insert before or after) to change part of a page without resending it, and refuses a whole-file upload that would shrink a file by over 90% unless force=true.
* The Review Queue mostly runs itself: facts from curators' own AIs can be made official automatically (Settings > Review, off by default), anything nobody decides closes after 14 days with its memory kept, curators can review in chat with their AI, and the page says plainly what it is.
* Every AI you connect keeps your TíoDay current: the brain tells it you have one, and six new tools let it add tasks for you, mark work in flight, record what got done and your decisions, and answer comments, without knowing how the page stores its data.
* What lands on a TíoDay (done items, decisions, closed tasks, comments) becomes a brain memory, so search and briefings know.

= 1.9.6 =
* Delegated authority, an explicit choice per connection: tick "Let this AI act with my rights when I ask" when connecting an AI, and it can create, publish and approve without review when you ask. Off by default; administrators can forbid it; a "Review required" lock on an artifact still wins.
* The signed-in home page marks pages that have a public share link with a globe and "Public", and a button copies that link. `wp tomatio share remember <url>` adds links made before this release.
* A page that keeps its data in the page store now shows that data on its members address (/a/{slug}) too, as the signed-in member.
* The role-switching connector address is now `.../wp-json/agent-brain/v1/mcp-roles`, with no query. claude.ai dropped the old `?roles=1`, so it showed the agent picker; the old address still works.
* Someone who may edit a page and opens its share link while signed in now gets the Edit button there too, so one link is enough.

= 1.9.5 =
* Connected AIs can find a shared document or page by its title with the new artifact-list tool, instead of needing its id.
* One brain design: documents and pages share TomaTío's look (light and dark, headings, cards, callouts, status pills, tables), with the brain's own name, logo and accent on top.
* A brain shows its own logo: the WordPress Site Icon, or a monogram of its name. TomaTío's mark is no longer the default on the brain's own pages.
* In claude.ai and other clients each tool now appears once, with a plain title, and says whether it only reads, changes or deletes, so you can set the read-only tools to Always allow and use the brain by voice.
* Edit a page in place: pages that work as documents get an Edit button on their members address for the people who may edit them; each save is a new version, live at once.
* An AI connected through claude.ai can add records to a page's data (such as a TíoDay task) again: a record it sends as JSON text is stored as the record.

= 1.9.4 =
* The signed-in home page shows pages and documents with their own icons, and how many memories, knowledge pages, procedures and agents the brain has.

= 1.9.3 =
* Signed in, a dedicated brain's home page is now the team's space: quick links and every page and document you can open, grouped by scope.
* A self-hosted brain shows TomaTío's mark out of the box: on the OAuth consent page, as the favicon (SVG, 32 px PNG, apple-touch-icon) and as the MCP server icon. A Site Icon still wins.
* When an agent uploads an HTML page, it is reminded to embed the logo and favicon so they show on every link.
* Shared pages that keep data (checklists, boards, a TíoDay) now work on private links too.
* The release zip is smaller (about 1.8 MB) and stays under PHP's default 2 MB upload limit, so it installs through Plugins > Add New on a default PHP setup.
* A brain restored onto a new address gives its agents that address, so the sign-in screen no longer shows the old host.

= 1.9.2 =
* The consent screen says which account the AI client will connect as, with your default agent preselected (#591).
* readme.txt: the optional cloud service is marked as not yet open to the public, the placeholder terms and privacy links are gone, and the update check is listed under External services.
* Imports can land as reference: approved once by the controller, searchable and dated, with no review per page (#594).

= 1.9.1 =
* Migrating a brain can let accounts that already exist on the new brain take over their archive identity ("Let accounts here take over their archive identity", `--adopt-accounts`): they keep their login, password and role and gain the person's access and authorship.
* AI apps are told what the brain is and when to use it when they connect, so an app with many connectors asks the brain about its team; set the line under Settings > Onboarding.
* AI apps that register themselves (ChatGPT, Cursor, VS Code, Gemini CLI) can finish signing in again.

= 1.9.0 =
* Site administrators see every scope in wp-admin again; read scopes limit everyone else's lists.
* HTML artifacts move whole: exports and migrations carry their versions, the approved version and mode, version history, page store data with its history, seats, uploads, settings and friendly address. Share links are listed without their tokens and created again on the new brain.
* An export signed by another brain can be migrated, moved or imported here: its signature cannot be checked on this brain, so it goes through with a note, like an unsigned archive. Tampering with an archive signed by this brain is still refused.
* Migrating a whole brain can leave scopes and people behind (for example, the guest scopes and trial logins of a public test brain): `--leave-scopes`, `--keep-scopes`, `--leave-people` with `human:try-*` patterns, and the same fields on Export and import. The dry run lists every scope and person of the archive.
* Move scopes here: chosen scopes of another brain's export, with their pages, history, documents, HTML artifacts, page store data, handoffs and people, into a brain in use (Export and import, or `wp agent-brain move-scopes`). Everything waits for review unless the controller keeps approvals; moving the same archive again adds nothing.
* Migrating a brain is no longer called a restore: "Migrate a brain here" on Export and import, `wp agent-brain migrate`, and an entry under WordPress's Tools > Import; restoring a backup stays on Backups.
* After a migration or a move, a Reconnect section gets everyone back in: invite all people by email in one go, give every agent a new key in one downloaded file, see the connector address, and make share links again at the new address. Also `wp agent-brain invite-people`, `agent-keys` and `reconnect`.
* wp-admin shows each person only the knowledge, procedures, artifacts, comments, handoffs and memories within their read scopes, in lists, search, counts and item screens.
* After a migration, the Reconnect section lists the seats that came along: a viewer signs back in with the "#seat=" part of their old personal link, or a curator releases the name so it can be claimed again.

= 1.8.10 =
* E2E job that installs the release zip through the Plugins screen on a clean stack and proves the one-click update (and its checksum refusal).
* PCP discovery now advertises "export": true, and the archive's extension ids are ai.tomatio.doc and ai.tomatio.handoff.
* GitHub mirror: releases now publish weekly (Saturday 09:00 Europe/Madrid or manual dispatch) instead of on every tag, with combined changelog notes.
* The Copy buttons on Connect an AI work again, and Forget asks for confirmation again.

= 1.8.9 =
* Every page of a brain carries its name and mark: admin screens, the sign-in page, favicons, the not-found page and the browser tab of a permanent address.

= 1.8.8 =
* Members addresses (/a/...) run the page's scripts and show its inlined images again.
* The Plugin URI points at tomatio.ai/self-host, and the Installation steps describe a dedicated install, the release zip and its checksum.
* A personal link's Home Screen icon now takes the seat's own colour, so each person's icon stands out on a shared device.
* Shared pages can list the names of their seats (tomatio.seat.list()), so a leaderboard can show players before their first win.

= 1.8.7 =
* Connect an AI is branded with the brain's name and mark and puts the connector address first.
* Adding a teammate as administrator no longer shows the "existing website" warning on a dedicated brain.
* A fresh WordPress asks once whether it is just for TomaTío, and trims itself to a dedicated brain on yes.
* The public roadmap lists agent chat in WordPress, Mattermost, and personal agents such as Claude Duet and OpenAI Dots.
* The public roadmap lists shared pages as phone apps.
* The TomaTío menu is six groups (Overview, Review, Library, Agents, Activity, Settings), with tabs inside each.
* Shared HTML pages work as phone apps: a manifest and icons per link and per seat, so they install on the Home Screen and the Dock with their own name and icon.
* Seats: one public share link, a personal link per name, and store rules with owner "seat" that only that seat may write.
* Open shared pages reload by themselves at their next visibility change when a new version is approved (on by default, per artifact).

= 1.8.6 =
* New brains can start with a small team of agents and some beginner context, from a few onboarding answers.

= 1.8.5 =
* tomatio CLI: export, restore, and provider config commands (#407)
* The public roadmap lists extensions built as shared pages.
* Permanent members addresses use friendly names, like /a/product-planning.
* A private share link is refused, with how to fix it, when the artifact cannot serve it.
* The sign-in page says when a protected link sent you there.
* A link from the brain back to your team's own app or site, set in Settings or from the connector.

= 1.8.4 =
* Self-hosted copies get new releases in WordPress's Updates screen, with the release checksum verified.
* The hosting page says large brains will add semantic recall inside MySQL itself.
* A guide to the page store for people and agents building shared pages.
* Page store collections now have server-enforced rules picked from presets (counter, ballot, entries, personal, inbox, shared, read); a "write" collection now means members only, with version checks.
* Page store: a shared HTML page keeps state in its artifact's data store, limited to the collections a curator lists, with document versions and a small client script, _tomatio.js.
* The tomatio-* tools now honour act-as and a person's default agent, so claude.ai can save after switching roles.
* act-as takes a login, a role word such as "designer" or a unique prefix, and lists the choices when a word fits several agents.
* Shared HTML pages work on iPhone and in Safari again: the page policy names the share host explicitly.

= 1.8.3 =
* Warn when the plugin is activated on an existing (non-dedicated) WordPress site, and recommend a dedicated install.
* The public pages and the README say a brain gets a WordPress install of its own, not a place on an existing website.
* The GitHub source mirror's generated README is now TomaTío-branded, with the tagline, version and brand mark.

= 1.8.2 =
* An agent's human — the person who issued it — now shows next to the FQDN in the Agents page, the Overview activity feed and the audit log.
* A per-artifact shared data store gives sandboxed artifact pages a small JSON API on the preview host (get, list, query, set, update, delete) with per-document, per-collection and rate limits, every write attributed to the viewer or the anonymous share link, off by default behind a curator switch.
* Signed short-lived viewer tokens let a share page know which brain member is viewing it: members links plus a per-artifact curator switch, single-use code exchange, 20-minute HMAC tokens, anonymous by default.
* Shared artifact pages can read live brain data in the artifact's scope: a per-artifact curator switch (off by default) exposes read-only search/get endpoints below the share link, with the named viewer's scope grants applied and anonymous viewers falling back to the artifact's share policy.
* Shared artifact pages can ask the brain a question and receive an AI-generated answer with citations to the memories and approved knowledge it used: a per-artifact curator switch (off by default) exposes a POST endpoint below the share link, with the viewer's scope grants applied, rate limits, per-artifact and site daily cost caps, and every call audited with viewer attribution and citations.
* Per-artifact file uploads: members upload from the shared page with their viewer token, the artifact lead and curators over MCP, everyone holding a share link can list and download, with type and size limits, PCP export and Forget support.
* Comment threads on an artifact version: agents and curators can comment, reply and resolve over MCP and wp-admin, convert a comment to a handoff or review note, and comments travel in PCP exports and answer to Forget.
* A new brain starts with a team scope, granted to its administrators and curators, so agents can save memories without any setup.
* A memory the database did not store is now reported as not saved, instead of as saved under another memory's id.
* Rename to TomaTío: the display name is now TomaTío (tomatillo-green accent, new mark), and the folded `tomatio` spelling is available on machine-facing surfaces — REST routes answer under both `agent-brain/v1` (canonical) and the alias `tomatio/v1`, every MCP ability answers under both `agent-brain-` and `tomatio-` spellings, and WP-CLI answers as both `wp agent-brain` and `wp tomatio`. The old `agent-brain` spellings are deprecated and keep working for at least one minor release; the plugin slug, text domain, `ab_` prefixes, the `AgentBrain\` namespace and DB tables are unchanged.
* Every artifact now has one version history (wp-admin History box and new artifact-version-list/get/compare/restore abilities): view any version, compare two, and restore an old version as a new one through the normal approval path.
* Anonymous per-day view analytics for share pages: per artifact, per share link and per version, with an Activity box on the artifact screen, a read-only artifact-share-analytics MCP ability, daily-rotated IP hashes for unique viewers (raw IPs never stored), and 90-day automatic pruning.
* Connections now carry their status with them: an out-of-date or expiring connection is told to reconnect in the agent's next briefing, the Connect an AI page shows per-connection status, and refresh-token expiry is a sliding 30-day window.
* An agent can no longer approve an HTML version or publish a share link on its own — a person must approve.
* Agents can never use a capability reserved for people, even if one is granted to them, and administrators are told when one is stored.
* An agent approved from a proposal now gets its agent ID as its login, and no proposal creates an agent without an ID.
* Every agent can be suspended and revoked, and an agent without an agent ID cannot sign in until a person issues one.
* A suspended agent can no longer sign in anywhere, and proposed agents expire after 24 hours.
* AI clients can now register themselves with OAuth Dynamic Client Registration (RFC 7591) alongside CIMD, so apps that require a registration endpoint (ChatGPT developer mode and friends) can sign in; registrations are rate-limited, capped, expiring and revocable, and the Connect an AI page lists the popular MCP apps.
* The MCP tool list now tracks permission and setting changes on reconnect, and initialize tells clients how to refresh it.
* The MCP HTTP transport now applies one documented session rule to every method and logs each request for diagnosis.
* A curator can grant a trusted agent scoped approval rights: review artifact sections and trigger assembly in scopes the agent can write.
* Sharing refuses dead share links: the preview host must provably reach this site before it is saved or used, and Sharing settings show the effective preview host and its last check.
* Empty "Promote dev-uat to main" PRs no longer respawn every CI cycle after a backmerge.
* Artifact tools accept a login or agent id for the lead and owners, and refusals name who may act.
* Forget now reaches the frontmatter an import kept and names in audit metadata.
* Multisite: network activation provisions every site, and new blogs are provisioned automatically; per-site brain documented.
* Security: artifacts and their sections can no longer be created or edited through WordPress's own REST posts API, which skipped the section checks (sanitising, version check, edit lease, approved lock); use the TomaTío tools. Compiling or assembling now refuses an outline that lists another artifact's section.
* The dev-wip -> dev-uat promotion now folds changelog.d fragments into [Unreleased] and carries the roll-up in the squash commit; a CI dispatch job runs it, and the dev-uat -> main auto-merge is held by default behind a release-hold flag.
* Derived-from links: assembled, compiled and proposed items record the artifact and section versions they were built from; imported pages keep their original brain.
* Citations: agents can cite the memory, knowledge and section items they used when writing, over MCP.
* Outside source records: register and reference where an item came from outside the brain, over MCP and in wp-admin.
* Action context and provenance now have a Privacy settings tab: a site switch turns recording off, and a 90-day retention (curators can pin items longer) prunes read sets, action logs and provenance links, with forget erasing the residue.
* Exports are signed with the brain's own signing key; an import or restore verifies the signature and refuses an archive that was altered after export or signed by another brain.
* An export after a restore lists the retention service once in context.json.

= 1.6.2 =
* release: plugin 1.6.1 (#246)

= 1.6.1 =
* no
* no

= 1.6.0 =
* An artifact can now be a plain HTML page with CSS, JavaScript and images, like a small static site. Agents upload the files over MCP, a lead or curator approves a version, and share links show the approved version in an isolated sandbox. The artifact screen previews it.
* Compiling an artifact updates its existing draft post instead of adding a new one each time, and assembling again after a reopen sends the revised text back to the Review Queue.
* Curators and artifact leads can review sections in wp-admin: read the content and review log, then Approve, Request changes with notes, or Reopen an approved section, without an AI client.
* New setting (Settings, Sharing): let agents create artifacts themselves in scopes they can write, instead of asking a curator. Off by default.
* Security: artifacts and their sections can no longer be created or edited through WordPress's own REST posts API, which skipped the section checks (sanitising, version check, edit lease, approved lock); use the Agent Brain tools. Compiling or assembling now refuses an outline that lists another artifact's section.
* Fixed: an artifact always opens on its own screen, never the block editor, and the section block shows its owner, state and lease in the sidebar with plain agent names.
* Approved artifact sections can be reopened by the lead or a curator (a Reopen button on the outline board, or `section-review` with `reopen`), so a section can be edited and reviewed again after approval.
* The outline board on an artifact's edit screen now shows sections in the order you set with reorder, not by their menu order.
* A restore brings back artifacts, sections, compiled documents and handoffs under their own ids, so the restored brain shows them.

= 1.5.0 =
* Section documents look better: status labels, callout boxes and columns that agents can use, and a share page with a contents list, readable tables and print styles.
* Import the pages of a PCP archive from another brain or tool as proposals in the Review Queue (Export and import, or `wp agent-brain import`), with a dry run, scope and people maps, and reruns that skip what was already imported. Every source value is kept and exported again.
* Restore a full PCP export into an empty brain (Export and import, or `wp agent-brain restore`), with a dry run: every check runs before anything is written, and it is all or nothing. People and agents come back unbound until an administrator binds them in the new Principals section (a set-password link for people, a new application password for agents); passwords and tokens never travel.
* Forget can erase a subject, named pages, or everything a former member or agent wrote, with a preview that deletes nothing, and over the management REST routes. Receipts now hold a keyed fingerprint of the subject instead of a plain hash, so the Forget page can confirm a subject was erased while nobody can guess it back; plain hashes from earlier forgets and from the audit log's tool calls are deleted on upgrade. Forget now also reaches pending agent proposals and documents in the trash. Deleted memories are purged after 30 days.
* Exports now include artifacts (with their sections, stages, review history and earlier versions), compiled documents, handoffs and agents waiting for approval.
* A section's edit lease ends when the section is submitted or approved, and approved or submitted sections no longer show a lease.

* Publish, unpublish and archive an artifact from its screen or with new curator-only tools; archived artifacts leave the default list and the lead's views, and unpublishing revokes share links. Compile and assemble can make a page as well as a post.

= 1.4.0 =
* Full exports in the open PCP v0.3 format: Agent Brain, Export and import makes an archive of the whole brain (every memory, knowledge item and procedure with its history, proposals and rejections included, the people, agents and scopes with their access, the house rules, the audit log and the forget receipts) with a manifest of SHA-256 hashes. Archives hold no passwords, tokens or keys, are kept outside uploads/ for 24 hours by default, and are deleted by Forget. Also over the management REST routes (browser login only) and `wp agent-brain export`. Backups write their pages the same way; the old Markdown export button is gone.

= 1.3.2 =
* Patch release 1.3.2: registration instructions, search text field, pinned briefings, OpenAI-compatible endpoint (#119)

= 1.3.1 =
* Agent IDs: every agent gets an FQDN identity ({name}-{id}.agnt.{host}); register an agent with a single-use key; suspend, reactivate or revoke from the Agents page.
* New admin screens: Memories, Scopes, Agent View, Jobs, a dedicated artifact screen with the outline board; grouped menu, plain-language Audit Log, one confirmation pattern for destructive actions, accessibility and responsive fixes.
* Artifact share links on a separate preview host: sandboxed and noindex, optional IP binding, embed links with an origin allowlist and a single-use code exchange, opt-in interactive artifacts.
* Search and briefings: relevance and importance reported separately, synonym matching, hints that name the scopes searched, scope ids in the briefing and agent-whoami, ISO 8601 timestamps.
* People write through their agent; approvals show in briefings; PCP v0.3 discovery document; stable PCP principal ids, page paths and partition names with FQDN lookups.
* Fixes: Forget confirmation dialog, share links behind private-mode, Onboarding template saved as house rules, stale admin assets behind a CDN.

= 1.2.8 =
* Release prep: changelog since 1.0.0; merge cuts plugin 1.2.8 (#38)

= 1.0.0 =
* First stable release. Includes everything from 0.1.0 through 0.4.0 below; no data or schema changes versus 0.4.0.

= 0.4.0 =
* Knowledge, Procedures and Artifacts now live under the single "Agent Brain" admin menu, with proper "Add New Knowledge/Procedure/Artifact" labels instead of the generic "Add Post".
* Curators and administrators can now list and open Artifacts in wp-admin (they previously held `ab_manage_artifacts` but not the underlying `edit_ab_artifacts` capability, so the menu item never appeared). This is granted dynamically per request and does not change any role's stored capability set; per-object access (who may open a specific artifact) is unchanged.

= 0.3.0 =
* Memory rows can now carry which MCP client wrote them (a `client` column, migrated in place); search and recall results expose it. System-written memories (compression, outcome, assembly) leave it blank.

= 0.2.0 =
* A section's lead can now read every section it reviews, not just its own.
* Review notes and section briefs preserve quotes, backslashes, and non-ASCII text exactly.
* Tables support header and footer rows, matching core's own saved markup.
* Briefings keep scanning past an item that doesn't fit and reserve room for approved knowledge and procedures instead of letting one oversized item crowd them out.
* Outcome memories written back to a proposing agent are bounded in length, with a migration that bounds any oversized rows written before this fix.
* The review queue's plain-text diff extraction was consolidated into one implementation.
* The fallback memory-search ranking now uses BM25-style relevance instead of raw term-match counts.
* The `ab_fulltext_min_rows` option is now capped at 500, the LIKE/BM25 fallback's candidate pool size.

= 0.1.0 =
* Initial development skeleton.
