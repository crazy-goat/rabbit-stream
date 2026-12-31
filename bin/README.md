# bin/

Repository tooling scripts. None of these ship in the distributed package
(see `.gitattributes`).

## install-hooks.sh

Symlinks the versioned git hooks from `bin/hooks/` into `.git/hooks/`. Git
does not version `.git/hooks/`, so this keeps hooks alongside the code that
depends on them. Re-run after a fresh clone or when a hook is added/renamed.

```bash
bash bin/install-hooks.sh
```

If a hook already exists in `.git/hooks/` as a real (non-symlink) file, it is
left untouched with a warning — the user may have customized it. Bypass any
hook with `git <cmd> --no-verify`.

## hooks/pre-push

Runs `bin/lint.sh` before every push. On failure it prints the log and
exits non-zero, blocking the push. Bypass with `git push --no-verify` — CI
runs the same checks, so skipping locally just moves the failure later.

## gen-e2e-certs.sh

Creates the throwaway TLS test material for `tests/E2E/TlsConnectionE2ETest.php`. It makes a
CA, a server certificate for `127.0.0.1` and `localhost`, and a client certificate. It
encrypts the client private key with a passphrase. `run-e2e.sh` calls the script at run time.
Git ignores the output, so the repository keeps no certificate.

```bash
bin/gen-e2e-certs.sh <output-dir> <client-key-passphrase>
```

The script needs `openssl` on `PATH`. It writes `ca.pem`, `server.pem`, `server.key`,
`client.pem` and `client.key` to `<output-dir>`. It deletes the CA key after it signs the
certificates. It sets the file modes so that the broker container can read the files.

## free-port.sh

Prints one free TCP port on `127.0.0.1`. `bin/worktree.sh` calls it for each port variable in
the compose files and writes the result to `.env.worktree`. `run-e2e.sh` calls it for each port variable that is not set. The script needs
`python3` on `PATH`.

```bash
bash bin/free-port.sh
```

## lint.sh

Runs every lint step listed in the script; `bin/lint.sh --fix` applies the fixers first. `composer lint`,
the pre-push hook and the CI `lint` job all call it. Needs `shellcheck` on `PATH`.

PHP-CS-Fixer formats the code. The `php-cs-fixer` step checks the formatting with `.php-cs-fixer.dist.php`.
The `--fix` run applies `php-cs-fixer fix` and then `phpcbf`. The `phpcs` step checks the full PSR-12
standard with `phpcs.xml.dist`. `phpcbf` fixes some of these violations. Fix the others by hand.

## check-docs-links.php

Checks every relative link in the English documentation. The default scope is `docs/en`;
pass another docs root to widen or narrow it.

The script walks every `*.md` file below the docs root and skips the links GitHub resolves
itself: absolute URLs (`scheme://...`) and `mailto:` links. A relative target must exist on
disk. It resolves the target from the directory of the file that holds the link; a target
that starts with `/` resolves from the current working directory, which is the repository
root when `bin/lint.sh` runs it. A link with an empty target (`[text](#anchor)`) points at the
current file.

A `#anchor` on a `.md` target is checked too. The script rebuilds the GitHub heading slugs of
the target file — lowercase, spaces to hyphens, punctuation dropped, and `-1`, `-2` appended
to duplicate headings. It reads ATX (`# Heading`) and setext headings and ignores fenced
code. A renamed heading therefore fails the link that pointed at it, not just a deleted file.

```bash
php bin/check-docs-links.php                  # docs/en
php bin/check-docs-links.php path/to/docs     # another docs root
```

Exit codes: `0` all relative links resolve, `1` a missing file or anchor, `2` usage error.
The check runs inside `bin/lint.sh` as the `docs-links` step.

## check-docs-examples.php

Checks that a PHP fence copied from `examples/` still matches its file. The default scope is
`docs/en`; pass another docs root to change it.

A page marks such a fence with a comment on the line before it:

````markdown
<!-- docs-lint: example examples/basic_consumer.php -->
```php
````

The path resolves from the current working directory, which is the repository root when
`bin/lint.sh` runs the script. The whole file must match the fence; only line endings and
trailing blank lines are ignored. A marker with no such file, or with no `php` fence on the next
line, also fails. A fence without a marker is not checked, so add the marker to a new page that
copies an example.

```bash
php bin/check-docs-examples.php               # docs/en
php bin/check-docs-examples.php --fix         # copy the files into the pages
php bin/check-docs-examples.php path/to/docs  # another docs root
```

Exit codes: `0` every marked fence matches, `1` a difference or a broken marker, `2` usage error.
The check runs inside `bin/lint.sh` as the `docs-examples` step; `bin/lint.sh --fix` updates the
fences after the code formatters.

## check-docs-symbols.php

Checks that the classes, constructor calls and method calls in the documentation still exist.
The default scope is `docs/en`; `docs/archive/` is excluded on purpose (#766) because its
notes describe past development states, not the current API. An explicit docs-root argument
is honoured as given. The second argument names the `composer.json` the script reads for the
namespaces: the `autoload` PSR-4 prefix of `src/` and every `autoload-dev` PSR-4 prefix.

The script walks every `*.md` file below the docs root and reports:

- a fully qualified project name that is no class or namespace in `src/`,
- a `new ClassName(...)` call with an unknown named argument, a missing required argument or a
  constructor that is not public,
- a method call on a project class that has no such public method,
- a `new` call whose class is neither imported, fully qualified, declared in the fence, nor on
  the short `$allowedUnqualifiedClasses` list at the top of the script. A listed name that is
  the short name of one project class is checked as that class.

A method call is checked only when the fence shows the type of the receiver: `new`, a declared
return type, a typed parameter or a `catch`. A variable that the fence only assumes is skipped.
The script header lists all the limits.

Only fenced blocks tagged `php` are parsed; other fences are ignored. A fence that shows
deliberately illustrative code can opt out by putting `<!-- docs-lint: ignore -->` on the
line immediately before the opening fence.

The ignore applies to that fence only. Class references outside fences are always checked;
only fence contents can be ignored.

```bash
php bin/check-docs-symbols.php                  # docs/en and the repository composer.json
php bin/check-docs-symbols.php path/to/docs     # another docs root
php bin/check-docs-symbols.php docs custom.json # another composer file
php bin/check-docs-symbols.php docs custom.json path/to/root # for the tests: src/ of another root; only classes that
                                                              # this repository autoloads get call checks
```

Exit codes: `0` no error found, `1` a documentation error, `2` usage, composer-config or
unreadable input file. The check runs inside `bin/lint.sh` as the `docs-symbols` step.

## check-api-reference.php

Checks that the pages in `docs/en/api-reference` and their classes agree, in both directions:
each public method of a mapped class is documented, and each documented method exists. A page
that is not mapped to a class and is not on the `$nonClassPages` list fails the check.

```bash
php bin/check-api-reference.php                  # docs/en/api-reference
php bin/check-api-reference.php path/to/pages    # another directory
```

Exit codes: `0` no error found, `1` drift, `2` usage or unreadable page.

## check-docs-frame-keys.php

Checks documented command-key literals against `KeyEnum` and validates logged protocol frames. An
inline HTML comment can exempt a key literal from this check:

- `<!-- docs-frame-keys: ignore -->` suppresses unknown-key detection for all key literals on
  that line.
- `<!-- docs-frame-keys: ignore 0x8002 -->` exempts only the specified key literal on that line.

The qualified form accepts one four-digit hexadecimal key. The marker does not suppress validation
of logged frame structure. The checker runs as part of `bin/lint.sh`.

## kb-lint.php

Lints the subagent knowledge base under `docs/helpers/`:

- every `###` entry must carry single-line HTML-comment front matter
  (`id`, `date`, `tags`, `trigger`, `hits`, `status`, optional `gate`),
- ids are unique across both files and match the file's prefix (`FAQ-NNN` /
  `DEC-NNN`),
- the generated tag index between `<!-- kb-index:start -->` and
  `<!-- kb-index:end -->` is in sync with the entries,
- near-duplicate entries are reported,
- the per-file line budget (300, index excluded) is watched,
- `stale` entries (0 hits in 20 cycles) are listed for the retro to remove.

Runs inside `bin/lint.sh` (fails the build when the index is out of sync or
front matter is malformed). Regenerate the index with `composer kb-lint:fix`
or `php bin/kb-lint.php --fix`.

```bash
php bin/kb-lint.php            # check
php bin/kb-lint.php --fix      # regenerate tag indexes
php bin/kb-lint.php --json     # machine-readable output
php bin/kb-lint.php --help
```

Exit codes: `0` clean, `1` lint failure (or `--fix` needed and not given),
`2` usage error. See `docs/helpers/README.md` for the entry format and decay
rules.

## check-test-suites.php

Guards against silent test exclusions (#476): `phpunit --testsuite unit` and
`--testsuite e2e` only discover the files listed under their `<testsuite>` in
`phpunit.xml`, so a `tests/**/*Test.php` file outside every allow-list is
never run by CI — the #459 failure mode (six files, 182 tests, invisible on
green CI).

The script parses `phpunit.xml` and diffs the union of all suites'
`<directory>`/`<file>` entries against the `*Test.php` files present on disk:

- fails if any test file is covered by **no** suite,
- fails the reverse direction too — an allow-list path that no longer exists —
  so a directory rename cannot leave a suite pointing at nothing.

Parsing the config instead of hard-coding paths keeps the gate in sync
automatically. Runs inside `bin/lint.sh` and as a step in the CI `lint` job.

Config resolution follows PHPUnit's precedence: `phpunit.xml` wins over
`phpunit.xml.dist`. An explicit argument may name a config file, or a directory
in which the `phpunit.xml` / `phpunit.xml.dist` pair is looked up. Relative
`<directory>`/`<file>` entries and the `tests/` discovery root resolve against
the config's own directory, so the invocation is independent of the current
working directory.

```bash
php bin/check-test-suites.php                  # repo root, phpunit.xml then .dist
php bin/check-test-suites.php path/to/phpunit.xml
php bin/check-test-suites.php path/to/config-dir
```

Exit codes: `0` clean, `1` uncovered test file(s) or stale allow-list
entry(ies), `2` usage/config error.

## check-e2e-readloop-timeouts.php

Guards against E2E hangs (#975). `StreamConnection::readLoop()` has no deadline when `$timeout`
is `null`. It returns only after `maxFrames` frames, after `stop()`, or when the connection
closes. The broker keeps the connection open with heartbeats, so a test whose expected frame
never arrives blocks until the CI job is cancelled.

The script tokenizes every `*.php` file under `tests/E2E/` and finds each `->readLoop(` method
call. It fails when the call has no named `timeout:` argument, or when it passes `timeout: null`.
Comments, strings and method declarations are ignored. Only files under `tests/E2E/` are scanned.

```bash
php bin/check-e2e-readloop-timeouts.php                  # repo root
php bin/check-e2e-readloop-timeouts.php path/to/root     # any repository root with tests/E2E/
```

Exit codes: `0` clean, `1` a `readLoop()` call without a bounded timeout, `2` usage error.
The check runs inside `bin/lint.sh`.

## check-inline-class-names.php

Enforces "never use fully-qualified class names inline" (#1033) in `src/`, `tests/`, `examples/`
and `bin/`. PHP-CS-Fixer imports most inline names (`fully_qualified_strict_types` and
`global_namespace_import`, so `bin/lint.sh --fix` repairs them). This script reports every class name
that is left, for example when the short name is taken in the file and needs `use ... as Alias`.
Functions, constants, strings and comments (docblocks too) are not checked. PHP-CS-Fixer still
shortens a global class in a docblock (`\Throwable` to `Throwable`).

```bash
php bin/check-inline-class-names.php                  # repo root
php bin/check-inline-class-names.php path/to/root     # any repository root with src/
```

Exit codes: `0` clean, `1` an inline name or a file that does not parse, `2` usage error.
The check runs inside `bin/lint.sh`.

## check-api-signature.php

This script compares the public API of `src/` with the newest release tag (#918). It shows each
API change in the pull request. A release that changes its public API must say so in the
release line.

The script reads the newest `vX.Y.Z` tag that `HEAD` reaches. It exports the `src/` tree of
that tag with `git archive`. It dumps the public members of both trees with reflection. It runs
each dump in a child process, because both trees use the same class names.

Types under `src/Internal/` (`CrazyGoat\RabbitStream\Internal\`) are outside the public API
freeze (#917). The script does not dump them, so their additions, changes and removals pass.

The script fails on these changes:

- A removed or changed public member: method, property, constant, enum case, type, or an
  interface that a class no longer implements.
- A changed protected member of a class that is not `final`. Subclasses use these members.
- A new abstract or interface method on a type that exists in the tag. Each implementer must
  change. A new type passes, because it has no implementers yet.
- A changed constructor parameter. An optional parameter added at the end passes. The
  constructor exception does not apply to other methods.

These changes pass: a new class, a new optional method, a new constant, property or enum case,
and a class that implements a new interface.

Known limits:

- The script treats an `@internal` type outside `src/Internal/` as API. It does not read the
  annotation.
- The script passes an added enum case. Code that matches every case can break, and the
  script does not detect it.
- The script checks signatures only. It does not detect a change in behaviour.
- Public signatures must not name `Internal` types (#1139). They are excluded from
  both dumps, so a public reference would be invisible to the freeze: the script
  fails when a dumped method, property, parent or interface mentions `CrazyGoat\RabbitStream\Internal\`.

List an intended break in `api-breaks.txt` in the repository root. Each line holds a key from
the `BREAK` output and a reason. See
[release-workflow.md](../docs/release-workflow.md#intended-api-breaks).

If no release tag is reachable, the script exits with code 2. It then asks for the full
history. The CI `lint` job uses `fetch-depth: 0`.

The local tags can also be stale: a clone whose tags stop at an old release would compare
`src/` with that release and report every later API change as a `BREAK` (#1093). So the
script first lists the `vX.Y.Z` tags on `origin` with `git ls-remote`. If `origin` has a
tag that the clone does not have and that is newer than the newest local `vX.Y.Z` tag, the
script exits with code 2, names the missing tags and asks for `git fetch --tags --force origin`.
A release tag that the clone has but `HEAD` does not reach is not stale: that only means the
branch was cut before the release. Without an `origin` remote the step is skipped. If
`origin` cannot be listed (offline), the script prints a note and compares with the local
tags. The `git ls-remote` call contacts the remote, so a slow or unreachable remote can delay
`bin/lint.sh` until git gives up. In CI (`CI` set) the check is skipped: the checkout has
the tags for the exact commit, and a tag pushed during the run must not fail lint. The script
prints a note and compares with the local tags. `bin/worktree-setup.sh` fetches the tags
from `origin`, so a worktree from `bin/worktree.sh` starts with the newest release tag of
`origin`. If `origin` is a fork without the upstream release tags, fetch the tags from
`upstream` (`git fetch --tags --force upstream`); the check only lists `origin`'s tags.

```bash
php bin/check-api-signature.php                  # repo root
php bin/check-api-signature.php path/to/root     # any repository root with src/
```

Exit codes: `0` no unallowed break, `1` an unallowed break, `2` usage, git or tag error.
The check runs inside `bin/lint.sh`.

## pick-issue.sh, worktree.sh, worktree-done.sh

Identical copies of the shared scripts from `crazy-goat/.github` (`standard/`). Do not edit them
here; change the source and copy it. See [docs/workflow.md](../docs/workflow.md).

## worktree-setup.sh, worktree-teardown.sh

Repo-specific hooks called by the shared scripts. Setup fetches the tags from `origin`
(`git fetch --tags --force`; a failure is reported, not fatal) and runs `composer install` in
the new worktree. Teardown runs `docker compose down -v` for the worktree's compose project (it
refuses to run without `COMPOSE_PROJECT_NAME` from `.env.worktree`).
