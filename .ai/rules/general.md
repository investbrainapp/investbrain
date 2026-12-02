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