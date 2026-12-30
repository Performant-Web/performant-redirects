# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` and the lab (§12). Then the components of §9 in their listed order, each with the tests for the features it serves (§8): the logic before the screen that shows it. The admin screen, REST and WP-CLI follow the components they call. Copy diagnostics, the privacy tools, uninstall and the multisite suite come last. Anything in §6 Must never is tested in the same PR as the component it constrains.

**Then: v0.2** (the "v0.2 scope" in SPEC §7: hit counts F10, query string matching F11, redirect when an address changes F12). v0.2 issues do not wait for a v0.1 release (Mike, 2026-12-25).

**v0.2 build order:** (1) the versioned migration that adds `hits`, `last_hit` and `origin` to the rules table, with its upgrade test from the v0.1 schema; (2) `QueryKey` and the `Matcher` and `Normalizer` calls, then the `Guard` loop check for query rules (F11), then CSV and CLI for them; (3) `HitCounter`, its setting, the two list columns and the reset (F10); (4) `AddressWatcher` and its setting (F12), with the §10 hook-registration test in the same PR; (5) the multisite and uninstall tests extended to cover the new columns. Each step carries the tests listed for it in SPEC §12.

**Next:** feedback from the first users, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships). Regular expressions are a Pro candidate, not in the free plugin (decided, issue #140). Redirecting an address that is a live page (Design B) is decided not now (Mike, 2026-12-30, issue #141); revisit if users ask.
