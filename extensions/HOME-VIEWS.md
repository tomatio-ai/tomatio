# Home views

A home view is an extension whose page can be shown on the brain's home page, in place of the
classic overview cards. The home page lists every home view the brain has a page for, next to
"Classic", and remembers each person's choice in their browser. Without JavaScript the classic
cards are what shows.

Two come with the plugin, each one file with no libraries:

* `warehouse/`: the brain as a warehouse. A ring per day, an aisle per scope, a crate per memory.
  It is the view shown first.
* `palace/`: the brain as a house. A room per scope, a lantern per memory.

Their pages are made the first time someone who manages the brain, and has an agent, opens the
home page. A manager takes one off the home page by turning its extension off (Extensions); a
page that was deleted is not made again. Any other home view is installed from an archive like
any extension, and a manager makes its page.

## What makes an extension a home view

In `tomatio-extension.json`:

```json
"binding": { "per": "brain", "home": true },
"store": { "collections": { "prefs": "personal" } }
```

* `per: "brain"` and `home: true` together are the offer. A brain has one page per home view.
* The store needs at least one collection, or the page gets no `tomatio.store`. A personal
  `prefs` collection is enough, and is a good place for the person's own settings.
* Nothing else is needed: no hosts to connect to, no scripts from elsewhere.
* Copy `warehouse/` or `palace/` as a start, with your own `id` and without
  `"source": {"bundled": true}`, which is for the packages inside the plugin.

The install screen tells the manager that the extension offers a home view and what it reads.

## What a home view can read

`tomatio.store.list('overview')` answers with the numbers of whoever is looking, worked out for
them on each call. Nothing is stored. Today only people who manage the brain get them; anyone
else gets an empty list. Each document is `{ key, value }`, and a part with nothing in it is
left out, so read every one as optional.

| key | value |
| --- | --- |
| `brain` | `name`, `today` (YYYY-MM-DD, UTC), `days` (how many days the counts cover) |
| `memories` | `total`, `days`: a list of `{ date, count }`, oldest first |
| `scopes` | `list` of `{ name, memories, documents, days }`; `days` is a count per day in the same order as `memories.days`, and is missing for someone who sees brain-wide totals only |
| `tasks` | `open`, then who can do them: `human`, `go`, `ai`, `unsaid`; `url` of their TíoDay; `flight`: a list of `{ title, quiet }`, work in flight and the days since it last moved |
| `backlog` | `inbox`, `now`, `next`, `later`, `next_release`, `url`, `plan`: a list of `{ version, title, items }` |
| `documents` | a count per stage: `outline`, `drafting`, `revising`, `ready`, `assembled` |

Counts are limited to the scopes the person may read. Task titles are the person's own.

## What a home view should do

* Follow `prefers-color-scheme` and `prefers-reduced-motion`. The frame takes both from the
  person's system.
* Use the brain's accent: `--ab-accent-dark` on a dark ground, `--ab-accent-ink` on a light one.
* Fill the frame it is given, whatever its size. The home page shows it wide on a desk and
  full width on a phone; the same page also opens on its own at its address.
* Open links with `target="_blank"`: the page runs in a sandboxed frame.
* Say so in plain words when it has nothing to show, and point to the classic view.
