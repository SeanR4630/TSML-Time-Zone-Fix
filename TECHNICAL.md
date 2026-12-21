# Time Zone Fix — version 1.3.0

Adds **Meetings → Time Zone Fix** with administrator-uploaded time zone geodata, reports, manual corrections, optional save-time and scheduled corrections, and an on-demand history of the latest **500** successful changes.

## Install or update

For Code Snippets, edit the existing PHP snippet, rename it **Time Zone Fix**, replace its code with the entire `tsml-time-zone-fix.snippet.txt` file, select **Run everywhere**, and save/activate. The text file omits the opening PHP tag. Global execution is required for save hooks, imports, and WP-Cron.

Replace the old copy; do not leave both active. Existing schedule/storage identifiers are retained for in-place snippet upgrades. The automatic-on-save setting defaults to **off**. No correction or report can run until usable geodata is uploaded. Previous schedules cannot perform corrections while there is no uploaded data.

Alternatively, upload `tsml-time-zone-fix.zip` through Plugins → Add New → Upload Plugin. When switching from a snippet or an older differently named plugin, first turn off its automatic options and deactivate that copy. Use one copy only.

## Dependencies

- **WordPress 5.7+**, or higher if the installed TSML plugin requires it. Uses `wp_after_insert_post` (introduced in 5.6), post metadata actions, `shutdown`, Options/Transients APIs, `wp_date()`/`wp_timezone()`, authenticated admin POSTs/nonces, and WP-Cron APIs with error-return support.
- **PHP 7.4+** with JSON and binary `pack`/`unpack`, or higher if TSML requires it. The WordPress uploads directory must be writable; PHP must permit HTTP file uploads.
- **Active 12 Step Meeting List (TSML)**, tested with **3.19.22**. Requires `tsml_meeting` / `tsml_location` post types, meeting `post_parent` location associations, `latitude`, `longitude`, `timezone`, `formatted_address`, and `data_source` metadata, plus `tsml_cache_rebuild()` / `tsml_cache_writable`.
- **Administrator role**, `manage_options`, and TSML Meetings access for the console and all actions. Delegated capabilities alone do not give an editor access.
- **Uploaded GeoJSON files are required.** No HTTP lookup service or API key is used at runtime. The snippet uses `wp_upload_dir()`, `wp_mkdir_p()`, PHP upload/file APIs, and per-file compact lookup caches.

These dependencies are also documented in the PHP header.

## Time Zone Geodata — set up first

This is the first section on the admin page, above Automatic correction. Until at least one usable file has been uploaded, all other options (reports, correction buttons, automation settings, and history display) are hidden. Direct action endpoints and background corrections enforce the same gate. There is no embedded dataset or fallback.

1. Open the [Geoapify time zone download folder](https://www.geoapify.com/data-share/timezones/).
2. Download **timezone-geojson.zip** and extract it on your computer.
3. Select the individual **.geojson** files needed for your locations. Do not upload the ZIP archive or the metadata-only **timezone-info.json**.
4. In Time Zone Geodata, select one or multiple extracted files and click **Upload Geodata Files**.
5. Review the list below the upload control. Each file shows lookup order, original filename, time zone identifiers, byte count, upload date, availability, and its own **Delete** button.
6. Once a file is available, the rest of the page appears. Generate a report to confirm geographic coverage before correcting or enabling automation.

Files remain separate. For every coordinate lookup, the snippet checks them in upload order, skipping files whose indexed bounds cannot contain the point. The **first matching file supplies the time zone**. Polygon holes, MultiPolygon parts, and antimeridian crossings are supported. No match leaves the location unchanged and produces a manual-review issue.

Upload every relevant regional identifier. Broad labels such as Eastern do not always correspond to one file: the archive includes both `America__New_York.geojson` and `America__Kentucky__Louisville.geojson`, for example. States may need several files. A report with missing coverage indicates where additional files are needed. Overlapping data follows the displayed upload order; delete and re-upload to move a file to the end.

Accepted files are GeoJSON **Feature** or **FeatureCollection** documents with **Polygon/MultiPolygon** geometry and valid IANA identifiers in **properties.tzid**. Input checks cover JSON structure, numeric coordinate ranges, closed non-degenerate rings, and resource limits. Original files and individual compiled caches are stored under the site's WordPress uploads directory in `tsml-time-zone-fix-geodata`. They are not media attachments, and no global WordPress MIME policy is changed.

Limits: **8 MiB per original file**, **32 MiB per batch**, **20 files per request**, **512 registered files**. PHP/web-server upload limits may be lower. Large uploads are refused when the estimated decoding memory exceeds PHP's available memory budget. Upload smaller batches or adjust the server configuration if needed. Identical file contents are rejected as duplicates.

Uploads/deletions require an administrator, authenticated POST, and nonce. Deletion uses registered generated IDs, never browser-supplied filesystem paths. Adding/deleting a file invalidates old correction reports. **Deleting the last available file also disables both automatic correction policies and removes their pending tasks/retries.** History is retained but its controls remain hidden until data is uploaded again. Missing original/cache files are shown as unavailable and can still be deleted.

## First automatic option: correction on save

After geodata is added, the first checkbox under **Automatic correction** enables checking when local meeting locations are created/updated. Its description appears immediately below it. It is independent of scheduled correction and is off by default.

When enabled, listeners watch `wp_after_insert_post` for TSML meetings/locations, and `added_post_meta`, `updated_post_meta`, and `deleted_post_meta` for location coordinates, timezone, address, and meeting `data_source` changes. They queue affected location IDs and check their final state at the end of the same request. This matters because TSML can save coordinates, timezone, and external-source metadata after an earlier post-save event.

Each affected eligible location is checked once. Missing/blank/deleted or incorrect timezone values are repaired from final coordinates and the uploaded boundaries. Imported-only locations and locations shared with imported meetings are not changed. New orphan locations without eligible local meetings are left alone. Other existing locations are not bulk-corrected by saving one meeting.

The enabling administrator authorizes this policy for future saves by permitted meeting editors and background processes. Editors gain no access to this snippet's console. The enabling administrator must retain administrator rights and TSML access. Disabling stops pending work and cancels retries.

The same lock serializes manual, scheduled, and save-time corrections. Busy save-time work queues a WP-Cron retry. Own corrections cannot trigger a loop. Requests ending with a fatal error are left for a later report. Successful hook corrections are recorded in history.

## Manual report

1. Click **Generate local meeting timezone report**. Results and counts appear below it; no meeting/location values are changed.
2. Review corrections and manual-review issues.
3. Click **Correct Timezones**. Only server-side preview rows qualify. Revalidation skips changed coordinates, timezone metadata, source associations, or ownership eligibility. Reports expire after one hour and are consumed before applying changes.
4. Review the summary and run the report again. With no corrections available, the correction button is disabled.

TSML's cache is rebuilt after corrections. Only location `timezone` metadata is changed. Global settings, meeting times, addresses, coordinates, and source fields are not changed.

## Filtering and ownership

Scans published, draft, pending, private, and scheduled meetings/locations; excludes trash and auto-drafts. A local meeting has missing, empty, or whitespace-only raw `data_source` metadata. Any other value is external, including an unrecognized source or the string `0`.

Counts distinguish meeting instances from unique locations and include exclusions, already-correct locations, unresolved locations, candidates, and affected meetings. Multiple local meetings at one location result in one location correction.

The uploaded polygons describe **time zones, not intergroup ownership**. The responsible intergroup should maintain meetings inside its boundary; where no intergroup exists, the organization maintaining the local listing is responsible. Source errors should be resolved upstream. The generic snippet does not guess intergroup ownership from an organization name or timezone.

Sites with their own boundary/ownership lookup can further restrict every correction path using:

```php
add_filter('tsmltzf_location_is_locally_managed', function ($allowed, $location_id, $associations) {
    // Integrate the site's boundary/ownership policy here.
    // Return false to exclude this location from every correction path.
    return $allowed;
}, 10, 3);
```

The association array contains `local` and `external` meeting-ID arrays. This filter cannot make imported records eligible. The action `tsmltzf_timezone_corrected` receives each successfully logged entry for optional integrations.

## History: displayed only on request

Click **Show Time Zone Fix History** at the bottom. Only then is the history option fetched and displayed. The authenticated, nonce-protected request is administrator-specific and consumed on the next page load; refreshing hides the records again.

The latest **500 records** are retained, displayed newest first. Entries contain timestamp, location name/ID/address, old and new timezone, manual/scheduled/save-hook method, originating hooks, executing user display name (or system/background), and authorizing administrator display name. IDs remain stored internally for audit purposes. New records retain the names recorded at the time of correction; older ID-only records resolve their names from WordPress when displayed. A username is used when a display name is blank; a clear deleted-user fallback is used if no name can be recovered. Missing and blank previous values are distinguished.

Only successful, verified corrections made by the snippet are logged. Reports, unchanged values, failed writes, and unrelated edits outside the snippet do not create successful-change records. A history storage failure produces a warning in the correction summary. History does not autoload and survives deactivation.

## Scheduled correction

The second automatic option enables daily, weekly, or calendar-month corrections. The checkbox/frequency reflect actual events. Without an event, the default is unchecked/weekly. Changing frequency replaces the task. Enabling starts with the next interval rather than an immediate run.

Calendar months retain the enabling day when possible: January 31 → February 28 → March 31. Daily/weekly retain local wall-clock time across daylight saving changes. Dates use the WordPress site timezone. WP-Cron depends on traffic, so scheduled runs and busy-save retries may run late.

Scheduled corrections use the same filtering, verification, logging, and cache refresh. Their most recent summary appears on the page. Save-time and scheduled policies are independent and may have different authorizing administrators.

**Turn both automatic options off before disabling a Code Snippets copy.** The optional plugin cleans up events/configuration on deactivation. History is retained.

## Coverage, stored values, and data attribution

Coverage is determined entirely by uploaded files. There is no built-in Kentucky, U.S., or worldwide coverage. No meeting coordinates are sent to Geoapify or any other service.

The lookup accepts valid IANA time zones recognized by PHP, including international identifiers and aliases, and stores the exact matched GeoJSON `properties.tzid`. Validation does not rewrite or normalize the identifier. New York, Louisville, Tell City, and other distinct IANA regions retain their own identifiers. Existing values are excluded only when they match that identifier exactly; sharing current clock rules does not make two identifiers identical.

Uploads compiled by versions 1.2.0/1.2.1 already retain the original identifier in `source_zone`. Version 1.3.0 reads this original value instead of the older normalized cache field, so those uploads do not need to be added again. A changed identifier-storage policy invalidates older previews; generate a fresh report after upgrading. Existing location values are changed only by a correction operation, and old history records are retained unchanged.

Geoapify packages boundaries derived from [Timezone Boundary Builder](https://github.com/evansiroky/timezone-boundary-builder) and OpenStreetMap contributors under [ODbL 1.0](https://opendatacommons.org/licenses/odbl/1-0/). Retain source attribution and replace files when boundaries change. The dataset is provided by the administrator and is not bundled in the snippet/plugin. `BOUNDARY-LICENSE.txt` records data-source/license guidance. City/state text is display-only and never determines a timezone.

## Validation

Run `php tests.php` with PHP. It creates temporary fictional GeoJSON fixtures and removes them on exit. It uses in-memory WordPress API doubles and no database. See `VALIDATION.md` for results. Production browser integration is not claimed: this version has not been installed on the live site.
