# Changelog

## 1.2.1

- Display history actors and authorizing administrators by WordPress display name.
- Retain names with new history records so account renaming/deletion does not erase the recorded identity.
- Resolve old ID-only entries through WordPress; fall back to username or a clear deleted-account label when needed.
- Add standalone installation, usage, U.S. geodata selection, and technical documentation.

## 1.2.0

- Add administrator-uploaded GeoJSON files, per-file listing/deletion, and sequential first-match lookup.
- Remove embedded regional boundaries and block reporting/correction until usable geodata exists.
- Support additional IANA timezones, holes, MultiPolygon geometry, and antimeridian crossings.
- Invalidate previews after geodata changes and disable automation after the last file is removed.

## 1.1.0

- Add opt-in end-of-request save hooks and a 500-record, on-demand correction history.
- Document dependencies and use organization-neutral names.

## 1.0.0

- Add local-location timezone reports, manual corrections, and optional calendar-based scheduling.
