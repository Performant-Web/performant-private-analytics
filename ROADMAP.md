# Roadmap

**v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` and the lab (§12). Then the components of §9 in their listed order, each with the tests for the features it serves (§8): the logic before the screen that shows it. The admin screen, REST and WP-CLI follow the components they call. Copy diagnostics, the privacy tools, uninstall and the multisite suite come last. Anything in §6 Must never is tested in the same PR as the component it constrains.

**v0.2** (SPEC §8 F11 and F12, marked **v0.2** throughout). v0.2 issues do not wait for a v0.1 release.

**v0.2 build order:** after the v0.1 milestones: `Collect\Kind` and `Store\NotFound` (with the table in `Store\Tables` and its upgrade migration), then the changes to `Beacon\Printer`, `HitRoute`, `Validator` and `Flusher`, then `Retention\Cleaner`, `Report\Query`, `Status`, the screen list and the setting, then CSV. F12 is separate and can go in parallel: `Network\Roll`, then `Network\Screen`, with the multisite tests.

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
