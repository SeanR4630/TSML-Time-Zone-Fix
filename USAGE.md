# Usage instructions

Open **Meetings → Time Zone Fix** using an administrator account. If no usable geodata exists, only **Time Zone Geodata** is shown; reports and correction paths are inactive.

## 1. Manage geographic coverage

Download and extract [Geoapify's timezone archive](https://www.geoapify.com/data-share/timezones/). Select individual `.geojson` files and use **Upload Geodata Files**. The file list shows lookup order, original filename, source timezone identifiers, size, upload date, availability, and a **Delete** button for each file.

Every location is checked against the uploaded files in order. Bounding-box indexing avoids unnecessary geometry reads; the files are not combined. The first matching polygon supplies the timezone. Holes, MultiPolygon parts, and antimeridian crossings are supported.

Select every regional identifier needed for your service area. Several files may follow the same current clock rules while covering separate geographic territories. For example, full Kentucky coverage requires:

```text
America__New_York.geojson
America__Kentucky__Louisville.geojson
America__Kentucky__Monticello.geojson
America__Chicago.geojson
```

For nationwide coverage, see [the 29 files covering the 50 states and Washington, D.C.](US-GEODATA.md).

An unmatched location is left unchanged and listed for manual review. Exact boundary points are also left for review. Additional files can be uploaded later. Adding or deleting a file invalidates old reports. To move a file to the end of lookup order, delete and re-upload it.

Deleting the last usable file disables automatic save corrections and scheduled corrections, removes pending automation tasks, and hides the remaining controls. History is retained. Files marked unavailable can still be deleted from the list.

## 2. Generate a report

Click **Generate local meeting timezone report**. This does not alter location timezone values. Results and filtering counts appear below the button.

The report checks published, draft, pending, private, and scheduled TSML meetings/locations. Trash and auto-drafts are excluded. A locally maintained meeting has no nonempty raw `data_source` value; whitespace-only values are treated as empty. Imported-only locations are excluded. Locations also shared with imported meetings are not automatically corrected when a change is needed, because the same location metadata affects both sources.

Counts separate meeting instances from unique locations. A location used by multiple local meetings is listed and corrected once. Already-correct values are excluded from the correction list. Missing/malformed coordinates, missing coverage, and other lookup issues appear separately for manual review.

The dataset determines timezone geography, not intergroup source ownership. Each responsible intergroup should maintain its own meetings; locations without an intergroup are maintained by the organization responsible for the local listing. An organization-specific ownership filter can further restrict corrections; see [the technical guide](TECHNICAL.md).

## 3. Correct the listed locations

Review the report, then click **Correct Timezones**. It is disabled if the report has no correction candidates.

Only the server-side preview rows qualify. The snippet rechecks coordinates, timezone metadata, source associations, geodata revision, and ownership eligibility. Changed records are skipped. Reports expire after an hour and are consumed before corrections to prevent repeat submission.

Review the counts of updated, skipped, and failed locations, then generate the report again. Corrected locations should disappear from the candidates. Zero correction candidates is not proof that all locations were covered: also review manual-review issues and filtering exclusions.

The snippet changes TSML's location `timezone` metadata and refreshes TSML's cache. It does not change meeting times, addresses, coordinates, external-source fields, or global WordPress/TSML timezone settings.

The location timezone is stored exactly as the matched GeoJSON feature's `properties.tzid`. For example, a New York polygon match stores `America/New_York`, a Louisville match stores `America/Kentucky/Louisville`, and a Tell City match stores `America/Indiana/Tell_City`. No regional normalization or alias replacement is applied. An existing value is excluded from correction only when it exactly matches the source identifier, even if another identifier follows the same current clock rules. File selection determines geographic coverage; the stored identifier does not expand it.

## 4. Optional: correct during saves

The first option under **Automatic correction** enables checking when a local meeting location is created/updated. It is off by default and independent of the scheduled option.

After TSML completes all writes in the request, affected locations are checked once using their final coordinates and source associations. Missing, blank, deleted, and incorrect timezone values are corrected when eligible. Unrelated existing locations are not bulk-corrected. If another correction is running, the operation queues a WP-Cron retry.

The enabling administrator authorizes this policy for future saves by permitted meeting editors and background processes. Meeting editors do not gain access to this console. The enabling administrator must retain administrator rights and TSML access. Disabling the option stops pending work and removes retries.

## 5. Optional: scheduled correction

Enable the second automatic option and select **Daily**, **Weekly**, or **Monthly**. Without a task, the default is unchecked with weekly selected. The page reads actual events to show the current frequency and next due time. Frequency changes replace the prior task.

Enabling starts at the next interval. Monthly means a calendar month, retaining the chosen day when possible: January 31 → February 28 → March 31. Daily/weekly preserve local wall-clock time across daylight saving changes, using the WordPress site timezone.

WP-Cron depends on site traffic, so scheduled tasks and retries can run later than their due time. The most recent automatic summary appears on the page. Automatic policies can be enabled by different administrators and remain independent.

## 6. View correction history

Click **Show Time Zone Fix History** at the bottom. Records are fetched and displayed only after this authenticated request, newest first. Refreshing hides them again.

The log retains the latest **500 successful corrections** across manual, scheduled, and save-hook paths. It shows time, location, old/new timezone, correction method, originating hooks, and the user by **display name**, such as **Webmaster**. Background actions show **System / background** plus **Authorized by Webmaster** (or the administrator's actual name).

New records retain the names recorded at correction time, including if an account is later renamed/deleted. Older ID-only records resolve names from current WordPress accounts. A blank display name falls back to the username; an unrecoverable old account appears as a deleted-user record. IDs remain stored internally for audit purposes.

Reports, unchanged values, failed writes, and unrelated edits outside this snippet are not successful-correction records. History is preserved when automation is disabled or the optional plugin is deactivated.
