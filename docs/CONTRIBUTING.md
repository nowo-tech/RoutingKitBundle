# Contributing

## Table of contents

- [Development setup](#development-setup)
- [Code style](#code-style)
- [Code of Conduct](#code-of-conduct)
- [Pull requests](#pull-requests)
- [Cursor Agent (REQ-IDE-006)](#cursor-agent-req-ide-006)
- [Git hooks (REQ-GIT-001)](#git-hooks-req-git-001)

## Development setup

1. Clone the repository.
2. Install git hooks once: `make setup-hooks` (REQ-MAKE-006 / REQ-GIT-001).
3. Start the dev container: `make up` then `make install`.
4. Run tests: `make test` (and `make test-with-db` for the Doctrine backend against MySQL), `make cs-check`, `make phpstan`, `make igor`.
5. Pre-release: `make release-check`.
6. Demo e2e (Playwright, Docker image) and screenshots: `make -C demo/symfony8 test-e2e`, `make -C demo/symfony8 demo-screenshots` (REQ-DEMO-013).
7. Panel templates: keep `tests/Integration/Contract/PageContractTest.php` green (UiKit `PageContractTestCase`) and update `docs/TEMPLATES.md` plus the UPGRADING "Template contract" section when pages, blocks or view-model fields change (REQ-UI-003).

## Code style

- PHP-CS-Fixer (PSR-12 + Symfony): `make cs-fix` / `make cs-check`.
- PHPDoc and Markdown docs in **English**.
- Strict types in all PHP files.
- PHPStan level 8 with `nowo-tech/phpstan-frankenphp` rulesets (`classic` + `worker`) in `require-dev` only (REQ-CS-005).

## Code of Conduct

This project follows the [Contributor Covenant](../CODE_OF_CONDUCT.md). Report issues to hectorfranco@nowo.tech.

## Pull requests

- Target the default branch.
- Ensure `make release-check` passes.
- Keep the changelog and docs updated when behaviour or config changes.

## Cursor Agent (REQ-IDE-006)

Contributors using Cursor Agent on this repository should:

1. **Submit with Ctrl+Enter** (macOS: **⌘+Enter**). **Enter** inserts a newline; **Ctrl+Enter** / **⌘+Enter** submits the prompt. UI: **Cursor Settings → Agents / Chat → Submit with Ctrl + Enter**.
2. **Queue follow-ups** while the agent is running. In user `settings.json` (not a repo file):

```json
{
  "cursor.composer.queueMessageDefaultBehavior": "queue"
}
```

Do **not** use `"steer"` as the org default: steer interrupts the running agent as soon as a follow-up is sent.

## Git hooks (REQ-GIT-001)

Do **not** add `Co-authored-by: Cursor` or `cursoragent@cursor.com` trailers, nor `Co-Authored-By: Claude …` / `noreply@anthropic.com` ones, to commit messages.

```bash
make setup-hooks
make check-no-cursor-coauthor
```

`make setup-hooks` sets `core.hooksPath` to `.githooks`. Run it once per clone before your first commit.

If CI fails because trailers are already on the remote, see [GITHUB_CI.md](GITHUB_CI.md) and run `make strip-cursor-coauthor-from-history` before `git push --force-with-lease`.
