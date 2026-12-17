---
paths:
  - '**'
---

# General

## Test behaviour, not implementation
Match the testing effort to what changed in the exposed interface (public APIs, routes, actions, UI, CLI, config, and observable outputs).

- **New features or changed behaviour:** add or update tests that cover the new or changed behaviour.
- **Bug fixes:** add a regression test that fails without the fix, unless an existing test already covers the case.
- **Implementation-only changes** (refactors, renames, performance work, internal restructuring) where the exposed interface and behaviour stay the same: do not add new tests. The existing tests are the safety net and should pass unchanged. If one breaks, either behaviour changed by accident (fix the code) or the test was coupled to internals (rewrite it to assert on behaviour).
- Do not write tests that duplicate existing coverage or assert on private or internal details.

Always run the affected tests before finishing, even when no new tests were needed.

## Consider README and docs updates for new features
This is an open source project (AGPL-3.0). For new or changed user-facing features, consider whether `README.md` or any files within `docs/` need updating (for example `docs/02-building-workflows/03-actions.md` for a new node, `02-triggers.md` in the same folder for a new trigger, `01-editor.md` for editor changes). If unsure, stop and ask the user before proceeding.

## Always use the Oxford comma
Strictly enforce the Oxford (serial) comma in docs and in UI text strings: write "nodes, triggers, and credentials", never "nodes, triggers and credentials". Fix any list of three or more items that lacks it in text you touch.

## Limit mentions of "organizations" in the docs
Organizations exist primarily for the forthcoming SaaS hosted version and are not intended for use by self-hosters (at most would satisfy a curiosity of how wag.run is built). Minimise references to the organization construct in `README.md`, the self-hosting docs, and any other docs; describe features from a single self-hosted user's point of view instead. You can and should refer to "organizations" when referring to the settings applicable on those screens.

## Split PRs into multiple commits if you're doing a lot
Especially if it's multiple features coming together into a single PR.

## Delegate discrete work to sub-agents on smaller models
When a task splits into pieces that don't depend on each other, or includes slow work you don't need to wait on, hand those pieces to sub-agents or background agents instead of doing them one at a time yourself. Use the smallest model that can do each piece well, and keep the main thread on the larger model for design, judgement, and the final change.

- **Good to delegate:** searching or reading across many files, checking how a Laravel, Inertia or React API works in the docs, running the test suite, Pint, or PHPStan, and other read-only or self-contained checks. Start several at once when they're independent.
- **Run in the background:** anything slow whose result you don't need right away, such as `composer test`, `npm run build`, or a full test run, while you carry on with the next step.
- **Keep in the main thread:** small lookups you can do in a couple of tool calls, work that needs the whole conversation's context, and anything that decides the shape of the change.
- **Never let two agents edit the same files.** Agents that write code each get their own files, or their own worktree.
- **Brief each agent fully:** the goal, the files or area to look at, what you've already ruled out, and what a finished answer looks like. Check what an agent reports before relying on it or passing it on.
