---
type: other
priority: high
area: ci-toolchain
---

# PHP Pint toolchain isolation in a segregated PHP 8.3+ context

## Purpose & Context

On 2026-12-15, Luca decided to isolate `laravel/pint` (`>=1.32.2`, patched) into a segregated PHP 8.3+ tool context with native pinning, locking, and security auditing. The PHP SDK (`digitalygo/envai-teams-sdk-php`) supports `php: ^8.2` and is tested across PHP 8.2 through 8.5 and Laravel 11, 12, and 13, whereas patched `laravel/pint >=1.32.2` requires a PHP 8.3+ runtime. Keeping `laravel/pint` inside the PHP 8.2 SDK dependency graph would either force an unpatched version (failing security audit) or break PHP 8.2 dependency resolution.

This directive records that decision and defines the isolation boundary so full code-style enforcement, PHP 8.2 SDK dependency resolution, static analysis, runtime tests, Laravel compatibility, and security audits all remain active without bypassing or dropping any gate. Deduplication against existing repository documentation confirmed that `substrate/directives/DRC-job-waiter-stop-order.md` is unrelated and no prior `DRC-*` directive, legacy intent, or `EXP-*` expectation covers this toolchain isolation.

## Actors and Roles

- **Decision owner (Luca)**: Sets the toolchain isolation policy and requires full style, SDK compatibility, and security audit coverage with zero waived gates.
- **CI runner and local developer environment**: Executes `laravel/pint` (`>=1.32.2`) inside the segregated PHP 8.3+ tool context with its own locked dependency graph and audit, while running PHP 8.2+ SDK resolution, PHPStan, PHPUnit, SDK `composer audit`, and Laravel compatibility checks against the SDK graph.
- **PHP SDK consumers**: Install and run `digitalygo/envai-teams-sdk-php` on PHP `^8.2` (and PHP 8.3 to 8.5) with no public API, runtime, or dependency-resolution changes.

## Implementation Requirements

### Segregated PHP 8.3+ tool context

- Run patched `laravel/pint` (`>=1.32.2`) exclusively in an isolated PHP 8.3+ tool context outside the PHP 8.2 SDK dependency graph.
- Pin and lock the tool context natively with its own Composer manifest and lockfile (`composer.lock`) so tool resolution is reproducible and decoupled from `composer.json` in the repository root.
- Run `composer audit` against the segregated tool dependency graph as a required check.
- Preserve the full repository style scope (`pint --test` using `pint.json`); do not narrow rules, exclude files, or weaken style enforcement.

### Preserved SDK resolution, analysis, test, and audit gates

- Keep `php: ^8.2` in the root `composer.json` and preserve full PHP 8.2 SDK dependency resolution (`composer validate --strict` and `composer install`).
- Keep all existing SDK verification gates active: PHPUnit runtime tests across the supported PHP matrix (8.2 through 8.5), PHPStan static analysis (`phpstan analyse` and `phpstan.laravel.neon`), Laravel compatibility integration checks (Laravel 11, 12, and 13), and SDK `composer audit`.
- Treat the tool graph audit and the SDK graph audit as independent, non-interchangeable gates: auditing the segregated tool graph does not replace or satisfy `composer audit` on the SDK dependency graph.
- Do not bypass, silence (`continue-on-error`), or drop any existing check.

### Implementation flexibility

- This directive defines the isolation, pinning, auditing, and gate-preservation invariants without prescribing how CI jobs or steps are split or named, provided the PHP 8.3+ tool context remains segregated from the PHP 8.2 SDK graph.

### Constraints and non-goals

- No public PHP SDK API, runtime behavior, or product feature changes.
- No bypass, `continue-on-error` relaxation, or removal of any style, static analysis, runtime test, Laravel compatibility, or security audit gate.
- Do not overspecify CI job topology or how jobs are split beyond enforcing the segregated PHP 8.3+ tool context.
- Do not assume or claim that auditing the segregated tool graph replaces auditing the SDK dependency graph.

## Edge / Failure Cases

| Scenario | Condition | Expected result |
| --- | --- | --- |
| Unpatched or unlocked Pint | Tool context resolves `laravel/pint < 1.32.2` or lacks a native lockfile | Verification fails; do not fall back to an unpatched version or unpinned resolution |
| Tool graph vulnerability | `composer audit` reports an advisory in the segregated PHP 8.3+ tool graph | Tool audit gate fails without waiving or suppressing the advisory |
| SDK graph vulnerability | `composer audit` reports an advisory in the PHP 8.2 SDK dependency graph | SDK audit gate fails even if the segregated tool graph audit passes |
| PHP 8.2 resolution break | Root `composer.json` or lock/install fails under PHP 8.2 or raises minimum PHP above `^8.2` | SDK quality and test gates fail |
| Style scope reduction | Files are excluded from `pint --test` or `pint.json` rules are weakened to accommodate isolation | Non-compliant with this directive; full style scope must be restored |

## Acceptance Criteria

- [ ] Patched `laravel/pint` (`>=1.32.2`) executes in a segregated PHP 8.3+ tool context with its own native pinned/locked Composer manifest and lockfile.
- [ ] Full code-style scope (`pint --test` against `pint.json`) is enforced with no excluded paths or weakened rules.
- [ ] The segregated tool dependency graph passes `composer audit` independently, and the PHP 8.2 SDK dependency graph continues to pass `composer audit` independently without substitution.
- [ ] All PHP 8.2 SDK dependency resolution, PHPUnit runtime tests, PHPStan static analysis, and Laravel 11, 12, and 13 compatibility checks pass without bypassed or dropped gates.
- [ ] No public PHP SDK API, runtime behavior, or `php: ^8.2` support contract is modified.
