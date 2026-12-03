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
This is an open source project. For new or changed user-facing features, consider whether `README.md` or any files within `docs/` needs updating. If unsure, stop and ask the user before proceeding.

## Split PRs into multiple commits if you're doing a lot
Especially if it's multiple features coming together into a single PR.

## Delegate discrete work to sub-agents on smaller models
When a task splits into pieces that don't depend on each other, or includes slow work you don't need to wait on, hand those pieces to sub-agents or background agents instead of doing them one at a time yourself. Use the smallest model that can do each piece well, and keep the main thread on the larger model for design, judgement, and the final change.

- **Good to delegate:** searching or reading across many files, checking how a Laravel or package API works in the docs, running the test suite or Pint, and other read-only or self-contained checks. Start several at once when they're independent.
- **Run in the background:** anything slow whose result you don't need right away, such as `php artisan test`, `npm run build`, or a full test run, while you carry on with the next step.
- **Keep in the main thread:** small lookups you can do in a couple of tool calls, work that needs the whole conversation's context, and anything that decides the shape of the change.
- **Never let two agents edit the same files.** Agents that write code each get their own files, or their own worktree.
- **Brief each agent fully:** the goal, the files or area to look at, what you've already ruled out, and what a finished answer looks like. Check what an agent reports before relying on it or passing it on.
