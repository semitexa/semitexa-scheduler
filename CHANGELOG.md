# Changelog

Changes to `semitexa/scheduler` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

It begins after 2026.12.22.1750; what earlier releases changed is in their tags and pull requests.

## 2026.12.31.2212 — 2026-12-31

### Added
- `scheduler:work --until-idle` runs what is due and ends, instead of waiting for more. With `scheduler:plan` before it, a site can run its jobs from cron or a timer and keep no scheduler process in memory.
