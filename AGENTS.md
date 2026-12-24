# AGENTS.md

TYPO3 extension that indexes TYPO3 content into Algolia. `README.md` holds the features and the release steps. `Documentation/` is the manual on docs.typo3.org. `SECURITY.md` says how to report a vulnerability.

## Version lines

The table "Versions" in `README.md` maps each major version to its TYPO3 version and branch. The major version of the extension follows the TYPO3 major version, so a breaking change alone does not raise it.

- New features go to `main` only. The older lines get bug fixes.
- Before a port, run `git fetch` and look at the changed files on the target line (`git show origin/<branch>:<path>`), because the line may already have the change. A search by issue number can miss it, since commits on the older lines also carry other ticket keys.
- Read the TYPO3 core of the target line before a port that depends on core behaviour. In a checkout of that line, `composer update` puts that core into `.build/vendor/typo3`.
- Check every changelog and manual sentence against the code of the line it is written for.

## Checks

Run `composer update` and `npm install` first. The repository has no `composer.lock`, and one left over from another line makes `composer install` fail.

| Task | Command |
|------|---------|
| Linter, static analysis and tests | `composer ci:test` |
| Mutation testing, needs a coverage driver such as PCOV | `composer ci:test:php:mutation` |
| Fix style, Rector, Fractor | `composer ci:cgl`, `composer ci:rector`, `composer ci:fractor` |

- Fix a red check in the code. The configuration in `Build/` is not loosened to pass it.
- Some PDF tests need a PHP whose `iconv` accepts `//TRANSLIT//IGNORE`. `php -r 'var_dump(iconv("CP1252", "UTF-8//TRANSLIT//IGNORE", "a"));'` prints `bool(false)` where it does not.

## Text

- One paragraph or list item per line in `.rst` and `.md`, without hard wraps.
- A sentence with "all", "always", "when" or "if" is checked against every case in the code before it is written.

## Pull requests and releases

- One issue, one branch name `GH-<number>`, one pull request per version line. The subject starts with `GH-<number>: `. A release commit is called `[RELEASE] vX.Y.Z`.
- A vulnerability in the code of this extension or in one of its workflows that is not public yet gets no public issue, branch or pull request before its fix is released, or merged in the case of a workflow. Prepare the fix in the private security advisory that `SECURITY.md` names. No CI runs there, so run `composer ci:test` and the mutation testing locally before the merge, which makes the fix public.
- `Closes #<number>` works only in a pull request to `main`, so use it when no other line follows. Otherwise close the issue by hand after the last merge.
- Before a release, test the change in the backend of a running TYPO3 and compare the older lines for changes that are missing.
