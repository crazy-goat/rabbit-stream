# AGENTS.md — RabbitStream Development Guide

The development process (issue, worktree, review, PR, merge) is in
[docs/workflow.md](docs/workflow.md), the release process in
[docs/release-workflow.md](docs/release-workflow.md). Everything is written in English
(code, comments, docs, commits, issues).

## Project Overview

`crazy-goat/rabbit-stream` is a PHP library implementing the RabbitMQ Streams Protocol client (port 5552), using PHP streams for TCP and TLS transport. Its Composer runtime dependencies are `psr/log ^1.0 || ^2.0 || ^3.0` and the `ext-mbstring` PHP extension; `ext-sockets` is a development dependency used by tests.

- Root namespace: `CrazyGoat\RabbitStream`
- PSR-4 autoloading: `src/` → `CrazyGoat\RabbitStream\`
- PHP 8.1+ required

---

## Build / Lint / Test Commands

```bash
# Install dependencies
composer install

# Run all tests
./vendor/bin/phpunit
# OR
composer test

# Run only unit tests
./vendor/bin/phpunit --testsuite unit
# OR
composer test:unit

# `composer test` and `composer test:unit` turn Xdebug off, because Xdebug 3.5.0 can crash
# in this suite. To debug a test, run ./vendor/bin/phpunit directly.

# Run E2E tests (requires RabbitMQ — use the script below)
./run-e2e.sh

# Run every lint step (see bin/lint.sh). Check-only; runs all steps, exits non-zero on any failure.
bin/lint.sh
# OR
composer lint

# Apply the fixers (Rector, PHP-CS-Fixer, kb-lint --fix), then check again
bin/lint.sh --fix
# OR
composer lint:fix

# Run a single test file
./vendor/bin/phpunit tests/Request/SaslHandshakeRequestV1Test.php

# Run a single test method
./vendor/bin/phpunit --filter testSerializesCorrectly

# Run with verbose output
./vendor/bin/phpunit --testdox
```

Tests live in `tests/` with PSR-4 autoloading under `CrazyGoat\RabbitStream\Tests\`:
- `tests/Buffer/` — ReadBuffer and WriteBuffer tests
- `tests/Client/` — public client API, message codecs, chunk parsing, and publishing-status tests
- `tests/Client/Routing/` — routing strategies and Murmur3 tests
- `tests/Contract/` — public contract documentation and implementation tests
- `tests/E2E/` — integration tests against real RabbitMQ (via Docker)
- `tests/Enum/` — protocol key and response-code enum tests
- `tests/Exception/` — exception hierarchy tests
- `tests/Request/` — request serialization and array-conversion tests
- `tests/Repro/` — focused regression reproductions
- `tests/Response/` — response deserialization and array-conversion tests
- `tests/Serializer/` — binary serializer tests
- `tests/Support/` — shared test fixtures and captured values
- `tests/Trait/` — shared command-trait tests and fixtures
- `tests/Trait/Fixtures/` — fixtures for trait tests
- `tests/Util/` — utility and repository-script tests
- `tests/VO/` — value-object tests
- Root-level tests include `PlatformTest.php`, `ResponseBuilderTest.php`, and `StreamConnectionTest.php`.

The `run-e2e.sh` script starts RabbitMQ via `docker compose`, waits for it to be healthy, runs the e2e suite, and shuts down the container. E2E tests respect `RABBITMQ_HOST` and `RABBITMQ_PORT` env vars and `RABBITMQ_MANAGEMENT_PORT`. Without `./run-e2e.sh`, the defaults are `127.0.0.1:5552` and `15672`. `./run-e2e.sh` picks a free port for each port variable that is not set, so do not export fixed ports before it.

---

## QA Commands

```bash
composer phpstan     # static analysis (PHPStan level 9)
composer cs          # check code style (PHP-CS-Fixer, then PHPCS for the full PSR-12 check)
composer cs-fix      # auto-fix code style (PHP-CS-Fixer, then PHPCBF)
composer rector      # preview refactoring suggestions (dry-run)
composer rector:fix  # apply Rector refactoring
composer kb-lint     # lint the docs/helpers/ knowledge base (runs inside `lint`)
composer kb-lint:fix # regenerate the docs/helpers/ tag index
composer test:suite-coverage # fail if a tests/**/*Test.php is outside every phpunit.xml suite
```

## Git Hooks

A pre-push hook runs `bin/lint.sh` before every push. The script lists every
lint step. Git does not version `.git/hooks/`, so install it after a fresh clone:

```bash
bash bin/install-hooks.sh   # symlinks bin/hooks/* into .git/hooks/
```

Bypass in an emergency with `git push --no-verify`; CI runs the same
`bin/lint.sh`, so skipping locally only moves the failure to CI. See `bin/README.md`.

## CI

`.github/workflows/ci.yml` ends in the `ci-ok` job, the only required check. The `lint` job
(`bin/lint.sh`) runs for every change; documentation-only changes skip the unit and E2E tests.
There is no coverage gate; do not add one. Workflows of fork pull requests need a maintainer's
approval (repository setting "Require approval for fork pull request workflows"). A maintainer
must read the changes to `.github/workflows/` (and anything CI executes, such as `composer.json`
scripts) before approving the run.

---

## Directory Structure

```
src/
├── Buffer/       # ReadBuffer, WriteBuffer, and stream/array conversion interfaces
├── Client/       # Public Connection, Producer, Consumer, and super-stream APIs; AMQP codecs and chunk parsing
│   └── Routing/  # Super-stream routing strategies and Murmur3
├── Contract/     # Public Connection/Producer/Consumer contracts and protocol correlation/key-version interfaces
├── Enum/         # KeyEnum (protocol command keys), ResponseCodeEnum
├── Exception/    # Library exception hierarchy
├── Internal/     # Internal implementation classes (final, @internal; outside the API freeze)
├── Request/      # Client-sent command classes (*RequestV1.php, *RequestV2.php)
├── Response/     # Server-sent response classes (*ResponseV1.php)
├── Serializer/   # Binary serializer interface and PHP implementation
├── Trait/        # Shared traits (CorrelationTrait, V1Trait, CommandTrait)
├── Util/         # Shared type-conversion utilities
├── VO/           # Protocol and client value objects
├── Platform.php  # Runtime platform capability checks
├── ResponseBuilder.php   # Static dispatcher: raw buffer → typed response object
└── StreamConnection.php  # Non-blocking PHP stream transport and protocol frame handling

tests/
├── Buffer/       # ReadBuffer and WriteBuffer tests
├── Client/       # Public client API, codecs, chunk parsing, and publishing status tests
│   └── Routing/  # Routing strategy and Murmur3 tests
├── Contract/     # Public contract documentation and implementation tests
├── E2E/          # Integration tests against real RabbitMQ (via Docker)
├── Enum/         # Protocol key and response-code enum tests
├── Exception/    # Exception hierarchy tests
├── Request/      # Request serialization and array-conversion tests
├── Repro/        # Focused regression reproductions
├── Response/     # Response deserialization and array-conversion tests
├── Serializer/   # Binary serializer tests
├── Support/      # Shared test fixtures and captured values
├── Trait/        # Shared command-trait tests and fixtures
│   └── Fixtures/ # Fixtures for trait tests
├── Util/         # Utility and repository-script tests
├── VO/           # Value-object tests
└── *.php          # Root-level platform, response-builder, and stream-connection tests

examples/         # Working usage examples
```

---

## Naming Conventions

### Classes & Files
- Request classes: `{CommandName}RequestV1.php` (e.g. `SaslHandshakeRequestV1`)
- Response classes: `{CommandName}ResponseV1.php` (e.g. `OpenResponseV1`)
- Suffix `V1` indicates protocol version 1; future versions use `V2`, etc.
- Enums: `{Name}Enum` (e.g. `KeyEnum`, `ResponseCodeEnum`)
- Traits: `{Name}Trait` (e.g. `CorrelationTrait`, `V1Trait`)
- Interfaces: `{Name}Interface` (e.g. `CorrelationInterface`, `KeyVersionInterface`)

### Methods
- `public static function` ordering per PSR-12
- Static factory methods on response classes: `fromStreamBuffer(ReadBuffer $buffer): ?static`; request classes expose their documented factories as appropriate
- Fluent builder methods on `WriteBuffer`: all `add*()` return `self`

### Constants / Enum Cases
- `SCREAMING_SNAKE_CASE` for enum cases (e.g. `KeyEnum::DECLARE_PUBLISHER`)
- Hex literals for protocol key values (e.g. `0x0001`, `0x8011`)

---

## Code Style Guidelines

### PHP Features in Use
- PHP 8.1+ backed enums (`enum KeyEnum: int`)
- Constructor property promotion
- `match` expressions with a concrete `src/Exception/` class in the `default => throw new ...` arm (import the matching exception class)
- Named arguments where appropriate
- Nullsafe operator and null coalescing where applicable

### Imports
- Always use `use` statements; never use fully-qualified class names inline. `bin/lint.sh` enforces this
  in `src/`, `tests/`, `examples/` and `bin/`: PHP-CS-Fixer imports the names (`bin/lint.sh --fix`), and
  `bin/check-inline-class-names.php` reports the rest (on a name clash, use `use ... as Alias`).
  Functions, constants and docblocks are outside the rule
- Group imports: standard library first, then project namespaces alphabetically
- No unused imports

### Types
- Always declare parameter types and return types on public methods
- `?Type` for nullable; avoid `mixed` unless unavoidable
- `void` return type on methods that return nothing
- `int`, `string`, `bool` — always use lowercase scalar types

### Error Handling
- Throw a specific class from `src/Exception/` — never bare `\Exception` (see DEC-002 and `docs/en/guide/error-handling.md`)
- `catch (RabbitStreamExceptionInterface)` covers every library throwable; `catch (RabbitStreamException)` does **not** cover `InvalidArgumentException`/`LengthException`, which shadow native types
- Return `null` from `fromStreamBuffer()` when parsing fails gracefully
- `assertResponseCodeOk()` in `CommandTrait` throws `ProtocolException` on non-OK response codes

---

## Implementing a New Protocol Command

Every protocol command needs up to 4 things.

### 1. Request class (client → server)

```php
<?php

namespace CrazyGoat\RabbitStream\Request;

use CrazyGoat\RabbitStream\Buffer\ToStreamBufferInterface;
use CrazyGoat\RabbitStream\Buffer\WriteBuffer;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Contract\CorrelationInterface;
use CrazyGoat\RabbitStream\Contract\KeyVersionInterface;
use CrazyGoat\RabbitStream\Trait\CommandTrait;
use CrazyGoat\RabbitStream\Trait\CorrelationTrait;
use CrazyGoat\RabbitStream\Trait\V1Trait;

class ExampleRequestV1 implements ToStreamBufferInterface, CorrelationInterface, KeyVersionInterface
{
    use CorrelationTrait;
    use V1Trait;
    use CommandTrait;

    public function __construct(private string $stream) {}

    public function toStreamBuffer(): WriteBuffer
    {
        return self::getKeyVersion($this->getCorrelationId())
            ->addString($this->stream);
    }

    public static function getKey(): int
    {
        return KeyEnum::EXAMPLE->value;
    }
}
```

### 2. Response class (server → client)

```php
<?php

namespace CrazyGoat\RabbitStream\Response;

use CrazyGoat\RabbitStream\Buffer\FromStreamBufferInterface;
use CrazyGoat\RabbitStream\Buffer\ReadBuffer;
use CrazyGoat\RabbitStream\Enum\KeyEnum;
use CrazyGoat\RabbitStream\Contract\CorrelationInterface;
use CrazyGoat\RabbitStream\Contract\KeyVersionInterface;
use CrazyGoat\RabbitStream\Trait\CommandTrait;
use CrazyGoat\RabbitStream\Trait\CorrelationTrait;
use CrazyGoat\RabbitStream\Trait\V1Trait;

class ExampleResponseV1 implements KeyVersionInterface, CorrelationInterface, FromStreamBufferInterface
{
    use CorrelationTrait;
    use CommandTrait;
    use V1Trait;

    public static function fromStreamBuffer(ReadBuffer $buffer): ?static
    {
        self::validateKeyVersion($buffer->getUint16(), $buffer->getUint16());
        $correlationId = $buffer->getUint32();
        self::assertResponseCodeOk($buffer->getUint16());
        $object = new self();
        $object->withCorrelationId($correlationId);
        return $object;
    }

    public static function getKey(): int
    {
        return KeyEnum::EXAMPLE_RESPONSE->value;
    }
}
```

### 3. Register in `KeyEnum`

Add both request and response keys:
```php
case EXAMPLE = 0x00xx;
case EXAMPLE_RESPONSE = 0x80xx;
```

### 4. Register in `ResponseBuilder`

Add to the `match` in `getV1()`:
```php
KeyEnum::EXAMPLE_RESPONSE => ExampleResponseV1::fromStreamBuffer($responseBuffer),
```

---

## Process and Repo-Specific Rules

The generic flow is in [docs/workflow.md](docs/workflow.md). On top of it:

- Branches are `<type>/issue-<N>-<slug>`, created by `bin/worktree.sh <N>`.
  Never work directly on `main`; it is protected and needs a green `ci-ok`.
- Release lines (maintainer decisions, 2026-10-29 and 2026-12-27):
  - `main` prepares the next 2.x release. It takes breaking changes and new features.
  - `1.x` is the maintenance branch for 1.x releases. It takes only changes that do not
    break the public API: bug fixes, security fixes and backports of approved features.
  - The maintainer names the target branch in an issue comment. If the issue names no
    branch, target `main`. If it names both, merge into `main` first. Then backport the
    change with `git cherry-pick -x` in a separate PR into `1.x`.
  - For `1.x` work, start the worktree from `origin/1.x`, not from `main`, and open the PR
    with `gh pr create --base 1.x`. `bin/worktree.sh` and tyci start from the default branch only.
  - The ruleset `maintenance-1x` protects `1.x` with the same rules as `main`: a PR, squash
    merge only, and a green `ci-ok` on an up-to-date branch.
  - `2.0` is the patch branch for 2.0.x releases, created from the tag `v2.0.0`, because `main`
    already holds breaking changes for the next release. It takes only backports that do not
    break the public API, with the same process as `1.x`. The ruleset `maintenance-2.0`
    protects it with the same rules.
- A PR that implements a protocol command also changes `README.md`: `❌` → `✅` in the
  Protocol Implementation Status table.
- Run `bin/lint.sh && composer test:unit` before the review. Run `./run-e2e.sh` only for
  wire-level changes (it needs Docker).
- An extra-careful review (re-check against the protocol spec) is required when the
  diff touches `src/StreamConnection.php` (the `stream_select` loops, server-push dispatch,
  heartbeat echo, `ConsumerUpdate` reply), wire-format code (`*RequestV1`, `*ResponseV1`,
  `Buffer/`), `ResponseBuilder` dispatch or `KeyEnum` values, security-relevant socket and
  parsing code, a public API (`Connection`, `Producer`, `Consumer`), or more than 200 changed lines.
- After about four review rounds stop iterating and decide: narrow the issue, re-plan, or ask.
- Never lower a gate (a linter rule, the PHPStan level) to make a round look clean.
- Follow-up findings that cannot be automated may go to the knowledge base in
  `docs/helpers/` (see below).

### Worktrees and E2E ports

`docker-compose.yml` publishes the broker on `${RABBITMQ_PORT:-5552}` (stream),
`${RABBITMQ_AMQP_PORT:-5672}` and `${RABBITMQ_MANAGEMENT_PORT:-15672}`.
`docker-compose.tls.yml` adds the TLS stream listener on `${RABBITMQ_TLS_PORT:-5551}`.
Its broker config is `docker/rabbitmq-tls.conf`.
`bin/worktree.sh` writes free ports for every port variable in the compose files, and a
unique `COMPOSE_PROJECT_NAME`, to `.env.worktree`. `./run-e2e.sh` loads that file when it exists.

`./run-e2e.sh` starts the TLS broker too. It sets `COMPOSE_FILE` to both compose files. It
generates the test certificates at run time with `bin/gen-e2e-certs.sh`, and it deletes them
at exit. The certificates go to a gitignored `.e2e-tls.*` directory.

E2E tests read `RABBITMQ_HOST`, `RABBITMQ_PORT` and `RABBITMQ_MANAGEMENT_PORT`. The TLS test,
`tests/E2E/TlsConnectionE2ETest.php`, reads `RABBITMQ_TLS_PORT`, `RABBITMQ_TLS_CERT_DIR` and
`RABBITMQ_TLS_PASSPHRASE`. It skips when these are not set.
`bin/worktree-setup.sh` fetches the tags from `origin` and runs `composer install`;
`bin/worktree-teardown.sh` runs `docker compose down -v`.

### Knowledge base (`docs/helpers/`)

A single-writer knowledge base of pitfalls (`faq.md`, `FAQ-NNN`) and decisions
(`decisions.md`, `DEC-NNN`). Read the generated tag index at the top of each file, pick the tags
that match your diff, and read only those entries. Coders and reviewers only propose
entries in their report; the person who runs the follow-up step (step 7 of the workflow)
writes them. Prefer a test or lint rule over an entry. `composer kb-lint` validates the files
and `composer kb-lint:fix` regenerates the index. Format: [docs/helpers/README.md](docs/helpers/README.md).

---

## Server-Push Frames (Async)

Some frames are sent **Server → Client** outside the normal request/response exchange. Most are uncorrelated server-push frames; `CreditResponse` is an error-only response without a correlation ID, while server-initiated `Close` carries one and must be acknowledged. These frames are handled by the dispatcher in `StreamConnection`, not returned as ordinary responses from `readMessage()`.

| Key    | Command         | Routed by        | Notes |
|--------|-----------------|------------------|-------|
| `0x0003` | PublishConfirm  | `publisherId`    | Async confirm after Publish |
| `0x0004` | PublishError    | `publisherId`    | Async error after Publish |
| `0x0008` | Deliver         | `subscriptionId` | Message delivery to consumer |
| `0x8009` | CreditResponse  | `subscriptionId` | Error-only response without correlation ID |
| `0x0010` | MetadataUpdate  | stream name      | Stream topology changed |
| `0x0016` | Close           | correlation ID   | Server-initiated close; client acknowledges then closes |
| `0x0017` | Heartbeat       | —                | Must echo back immediately |
| `0x001a` | ConsumerUpdate  | `subscriptionId` | Server asks client for offset; client must reply |

**Rule:** `PublishConfirm` and `PublishError` use the **request key** (`0x0003`/`0x0004`), NOT the response key (`0x8003`/`0x8004`). Same for `Deliver` (`0x0008`), `MetadataUpdate` (`0x0010`), `Heartbeat` (`0x0017`), and `ConsumerUpdate` (`0x001a`). `CreditResponse` uses its response key (`0x8009`) but has no correlation ID; server-initiated `Close` uses `0x0016` and does carry a correlation ID.

The `readLoop()` implementation is done — see `src/StreamConnection.php`.

### How readMessage() handles server-push frames

`readMessage()` delegates to `readResponse()`, which repeatedly calls `readFrame()`. `readFrame()` waits for readability with `stream_select()` (using non-blocking PHP streams; a socket it cannot wait on, at or above `FD_SETSIZE`, is polled by `Internal\PollingSocket`), then the response loop dispatches server-push frames transparently:

```
readMessage()/request():
    readResponse():
        while (true):
            frame = readFrame()  # waits with stream_select(), reads one frame
            if frame.key is server-push:
                dispatch(frame) → callbacks, heartbeat echo, ConsumerUpdate reply, etc.
                continue        → keep reading
            else:
                return matching response
```

`request()` additionally matches correlated responses by correlation ID and parks responses belonging to another in-flight request. Callers of `readMessage()` and `request()` do not receive server-push frames; they are handled transparently in the response loop.

**Consequence:** existing tests do NOT need to change. `readMessage()` still returns the expected response type; it just silently handles any server-push frames that arrive before it.

### readLoop() for pure async use

For publishing/consuming where the caller wants to drive the loop themselves:

```php
$connection->registerPublisher(1, onConfirm: fn($ids) => ..., onError: fn($errs) => ...);
$connection->sendMessage(new PublishRequestV1(...));
$connection->readLoop(maxFrames: 1); // blocks until 1 server-push frame dispatched
```

`readLoop()` waits for readability with `stream_select()` (or the same polling), dispatches server-push frames to callbacks, and discards unexpected non-server-push frames. It can stop after a frame limit or timeout; if both are omitted, it runs until stopped or disconnected.

---

## Known Issues / Technical Debt

These exist in the current codebase — do not replicate them in new code:

- ~~**No custom exceptions** — use `\Exception` until an exception hierarchy is introduced.~~ ✅ Fixed in #242

---

## Protocol Reference

Full protocol spec: https://github.com/rabbitmq/rabbitmq-server/blob/main/deps/rabbitmq_stream/docs/PROTOCOL.adoc

Frame structure:
```
Frame => Size (uint32) + Payload
Payload => Key (uint16) + Version (uint16) + [CorrelationId (uint32)] + Content
Response key = Request key | 0x8000
```

All integers are big-endian. Strings are int16-length-prefixed UTF-8. Bytes are int32-length-prefixed (-1 = null).
