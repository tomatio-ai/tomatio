# Security policy

## Reporting a vulnerability

Please report security problems privately. Do not open a public issue or pull request for them.

1. **Preferred:** use GitHub's private reporting. On this repository, open the **Security** tab and choose **Report a vulnerability**.
2. **Or by email:** write to **security@tomatio.ai**.

Include what you can of:

- the TomaTío version, and your WordPress and PHP versions;
- what an attacker can do and what they need first (for example a signed-in agent, a curator account, or nothing at all);
- steps or a proof of concept that shows the problem.

We confirm we have your report, keep you informed while we work on it, and credit you in the release notes when the fix ships, unless you prefer not to be named. Please give us a reasonable time to release a fix before you publish details.

## Supported versions

Security fixes go into the latest release. TomaTío updates itself from the Releases page (or from WordPress.org once it is listed there), so keep automatic updates on or update when a new version appears.

## Hardening: WordPress core abilities

WordPress 7.3 adds write abilities to core (`core/content-*`, `core/term-*`, `core/media-*`, `core/user-*`, and later `core/comment-*`). Any MCP server on the site that serves them, such as the MCP Adapter's default server, could otherwise change brain data without TomaTío's scope checks, review queue and audit log. TomaTío keeps them away from its own data:

- No TomaTío post type or taxonomy (`ab_*`) is exposed to abilities (`show_in_abilities` stays off whatever another plugin sets), so content, term and media abilities cannot read or change memories, knowledge, artifacts, sections, comments, handoffs, scopes or grants, nor list uploads attached to them.
- `core/user-update` and `core/user-delete` refuse agent and curator accounts (no change to their name, email, password or roles, so the curator role cannot be taken away either, and no delete); `core/user-create` and `core/user-update` refuse to give the agent or curator role; `core/user-delete` refuses to hand a person's content to an agent or a curator. Agents and curators are added and changed in TomaTío.
- Administrators are left as WordPress core has them. TomaTío adds the curator capabilities to the administrator role, but an administrator does not get the curator role, so the core user abilities treat administrators as WordPress does.
- TomaTío's own abilities are served only by TomaTío's MCP server (`meta.mcp.public` is false).

Normal posts, pages, media and people work with the core abilities as WordPress intends.
