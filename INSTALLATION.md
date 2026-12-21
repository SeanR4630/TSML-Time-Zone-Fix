# Installation and updates

TSML Time Zone Fix can run either as a Code Snippets PHP snippet or as a normal WordPress plugin. Install one copy using one method.

## Requirements

- WordPress 5.7 or later; PHP 7.4 or later with JSON and binary `pack`/`unpack` support. Use higher versions when your TSML installation requires them.
- Active **12 Step Meeting List (TSML)**. Tested interfaces correspond to TSML 3.19.22; see the PHP header and [technical guide](TECHNICAL.md).
- A WordPress administrator account with `manage_options` and access to **Meetings**.
- A writable WordPress uploads directory and PHP HTTP file uploads enabled.
- One or more extracted timezone-boundary GeoJSON files. No data is embedded and no API key is needed.

## Method A: Code Snippets

1. In WordPress, open **Snippets → Add New**, or edit your existing Time Zone Fix PHP snippet when updating.
2. Name it **Time Zone Fix**.
3. Open [tsml-time-zone-fix.snippet.txt](tsml-time-zone-fix.snippet.txt) and copy the complete raw file contents into the PHP editor. The file intentionally omits the opening `<?php` tag.
4. Select **Run everywhere**. Admin-only execution will not cover background imports and scheduled jobs.
5. Save and activate.
6. Open **Meetings → Time Zone Fix**.
7. Upload geodata as described below. The rest of the controls remain hidden until a usable file is added.

When updating, replace the old code in the existing snippet. Do not activate another copy alongside it. Rename the saved snippet to **Time Zone Fix** if it still has an older title.

## Method B: WordPress plugin

1. Download the raw [tsml-time-zone-fix.zip](tsml-time-zone-fix.zip) file from this repository. On GitHub, use the file's download button. The repository's Code → Download ZIP archive is not the prepared installation ZIP.
2. In WordPress, open **Plugins → Add New → Upload Plugin**.
3. Select the prepared ZIP, install it, and activate **Time Zone Fix**.
4. Open **Meetings → Time Zone Fix** and upload geodata.

For an existing installation with the same plugin folder, WordPress can replace the plugin with the new ZIP. If switching from Code Snippets or a differently named plugin, first turn off its automatic options and deactivate that copy.

## Upload time zone geodata

1. Visit [Geoapify's time zone download folder](https://www.geoapify.com/data-share/timezones/).
2. Download **timezone-geojson.zip**.
3. Extract the ZIP on your computer.
4. Choose the individual `.geojson` files covering your locations. Do not upload the archive itself or `timezone-info.json`.
5. In **Time Zone Geodata**, select the extracted files and click **Upload Geodata Files**.
6. Check the file list for availability. Generate a report to verify coverage before enabling automatic correction.

Files are individual IANA regions, not whole states or broad clock labels. New York's file does not replace every other Eastern-time file. See [U.S. file selection](US-GEODATA.md) and the [usage guide](USAGE.md).

Supported input: GeoJSON Feature or FeatureCollection, Polygon/MultiPolygon geometry, and an IANA time zone in `properties.tzid`. Limits are 8 MiB per file, 32 MiB per batch, 20 files per request, and 512 registered files. Server upload/memory limits can be lower.

## After updating from older versions

- Existing history and setting identifiers are preserved for in-place updates.
- Version 1.2.0 and later require uploaded geodata; the old embedded regional boundaries are no longer used.
- Older ID-only history entries resolve names through WordPress. New entries retain names captured when corrections occur.
- Version 1.3.0 preserves the exact matched GeoJSON identifier. Existing 1.2.x geodata uploads remain usable without re-uploading. A fresh report can list identifiers previously treated as equivalent, such as Louisville versus New York, for correction to the exact source value.
- Generate a new report after updating code or changing geodata; pre-1.3.0 previews are invalidated.
- Recheck the two independent automatic settings after geodata is available.

## Disable or remove

Turn off both automatic options before deactivating a Code Snippets copy; inactive snippets cannot clean up their scheduled tasks. The plugin form cleans up its automation configuration and events on deactivation.

Geodata and correction history are retained on deactivation. To remove geodata through the console, use the per-file **Delete** buttons before deactivation. Deleting the last usable file disables both automatic policies and hides other controls. Existing meeting timezone corrections remain stored in TSML.

## If the menu or upload does not work

Confirm TSML is active, you are an administrator with Meetings access, and the minimum versions are satisfied. Upload extracted GeoJSON files containing boundaries rather than the ZIP or metadata-only JSON. Review the upload message for invalid geometry, duplicates, filesystem permissions, file-size limits, or the PHP memory budget.
