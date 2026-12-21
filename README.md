# TSML Time Zone Fix

**Version 1.3.0** · WordPress PHP snippet and optional plugin for [12 Step Meeting List (TSML)](https://wordpress.org/plugins/12-step-meeting-list/).

Adds **Meetings → Time Zone Fix** so administrators can find and correct missing or incorrect location timezones using each location's coordinates and administrator-uploaded GeoJSON boundaries.

THIS UTILITY PROVIDES NO VALUE UNLESS YOUR ORGANIZATION SUPPORTS TSML MEETING LOCATIONS ACROSS MULTIPLE TIME ZONES. PROPER USE OF THE TSML TIME ZONE SETTING IS SUFFICIENT WHEN ONLY ONE TIME ZONE IS INVOLVED.

## Start here

- [Installation and updates](INSTALLATION.md)
- [Usage instructions](USAGE.md)
- [U.S. GeoJSON file selection](US-GEODATA.md)
- [Technical details and integration hooks](TECHNICAL.md)
- [Validation and test coverage](VALIDATION.md)
- [Version history](CHANGELOG.md)

## Downloads

- **Code Snippets:** [ready-to-paste PHP code](tsml-time-zone-fix.snippet.txt), without an opening PHP tag. Select **Run everywhere**.
- **WordPress plugin:** [installable ZIP](tsml-time-zone-fix.zip). Download the raw ZIP file rather than GitHub's repository source archive.
- **Source:** [commented PHP implementation](tsml-time-zone-fix.php).

Use one installation method at a time. Replace an older snippet instead of activating a second copy.

## Features

- Administrator-only console with validated multiple-file geodata upload and per-file deletion.
- No embedded boundaries, automatic lookup fallback, or runtime HTTP service. Corrections and reports are inactive until usable geodata is uploaded.
- Exact matched GeoJSON `properties.tzid` stored without regional normalization or alias replacement. Existing 1.2.x uploads remain usable.
- Separate GeoJSON files checked in upload order. Coverage can be regional, nationwide, or international, depending on the files supplied.
- Local-meeting timezone reports with counts and manual corrections; imported/shared-source locations remain protected.
- Optional corrections after meeting/location saves, plus independent daily, weekly, or calendar-month scheduling.
- A maximum of **500** successful corrections retained in an on-demand history, showing users by name, old/new timezones, and correction method.
- Preview revalidation, serialized corrections, cache refresh, and optional source-ownership filtering.

## Requirements

WordPress **5.7+**, PHP **7.4+** with JSON/binary packing support, active TSML exposing the documented location/meeting interfaces, and a writable WordPress uploads directory. Compatibility was checked against TSML **3.19.22**. Apply any higher requirements of your installed TSML version.

The console requires an administrator role, `manage_options`, and access to the TSML Meetings menu. Uploaded boundaries are mandatory and are supplied separately by the administrator.

## Tests

```sh
php tests.php
```

Rebuild the snippet text and plugin ZIP after source/doc changes with `python3 tools/build.py`.

The tests use in-memory WordPress API doubles and temporary fictional GeoJSON files, cleaned up on exit. They do not bootstrap WordPress or require a database. They do not replace a staging-site integration check.

## Licensing and data sources

PHP code: [GPL-2.0-or-later](LICENSE).

Boundary files are not bundled. Suggested source: [Geoapify time zone downloads](https://www.geoapify.com/data-share/timezones/), derived from OpenStreetMap and Timezone Boundary Builder. See [boundary data attribution](BOUNDARY-LICENSE.txt). Uploaded data retains its source's licensing terms.
