# HTTP preview API

The API service listens on `http://127.0.0.1:8080` with the default Compose configuration. The endpoints are intended for local use and do not provide authentication.

`GET /api/health` returns `{"status":"ok"}` when the HTTP process responds. It does not check database readiness.

## Create a preview

Send a multipart upload with the field name `file`:

```powershell
curl.exe -sS -X POST -F "file=@sample/enrolments_sample.csv" http://127.0.0.1:8080/api/imports/preview
```

A successful request returns HTTP 201 with an `id` and `status` of `previewed`. This creates a persistent import job and staged rows; it does not apply domain changes. The upload is limited to 100 MiB and copied to a private temporary file that is removed after processing. The browser-supplied filename is used only as display metadata, never as a filesystem path.

The endpoint returns 400 for a missing or failed upload, 413 for an oversized upload, 422 for an invalid CSV file and 500 for a database or processing failure. Error responses use a JSON `error` field.

## Read a preview

Use the returned ID in these requests:

```powershell
Invoke-RestMethod http://127.0.0.1:8080/api/imports/1
Invoke-RestMethod "http://127.0.0.1:8080/api/imports/1/rows?page=1&limit=10"
Invoke-RestMethod "http://127.0.0.1:8080/api/imports/1/rows?action=skip&page=1&limit=10"
```

The summary includes status, base revision, timestamps, total rows and action counts. The rows endpoint supports `page` from 1 to 1,000,000, `limit` from 1 to 100, an optional `action` of `create`, `update`, `unchanged`, `skip` or `conflict`, and an optional `group` of `accepted` (create, update and unchanged) or `rejected` (skip and conflict). When both filters are supplied they are combined. It returns the filtered total, normalised fields, validation errors and change details. For rejected rows, `raw_fields` also includes the original email, names, course code and role so the user can see invalid input. Invalid UTF-8 or NUL-containing field values are shown as `base64:` followed by their bytes in base64.

Preview rows can contain personal data. The default Compose port is bound to the local host; do not expose this unauthenticated API publicly.

`GET /api/imports/{id}/removals?page=1&limit=10` lists existing enrolments with no matching validated record, captured when the preview was created. An invalid input row might correspond to an unmatched enrolment. Pages contain at most 10 rows. The status is `allowed`, `withheld`, `empty`, or `unavailable` for an older preview. The summary includes `snapshot_preview` with the status and total, or null for older previews. Apply removes the saved candidates only when removals are allowed or an empty snapshot is explicitly confirmed.

## Apply a preview

All rows in a role-conflict group remain conflicts and are excluded from apply. Previews containing selections made by the former conflict-resolution workflow are marked outdated and must be recreated.

Applying writes to the configured application database. Replace `1` with the preview ID you intend to apply:

```powershell
Invoke-RestMethod -Method Post -ContentType 'application/json' -Body '{}' -Uri http://127.0.0.1:8080/api/imports/1/apply
```

The endpoint requires the `application/json` content type; a request body is not required for a nonempty snapshot. To apply a header-only snapshot, send `{"confirm_empty_snapshot":true}`; without it the endpoint returns 409. A successful response includes `status`, `revision`, `domain_changed`, `already_applied` and the number `removed` by this request. Repeating the request for an applied preview returns success with `already_applied: true` and no new domain changes. An outdated preview returns HTTP 409 and must be recreated. An unknown ID returns 404, a job without an applicable preview returns 409, and a missing or incorrect content type returns 415.

## Download rejects

```powershell
curl.exe -fsS -o rejects.csv http://127.0.0.1:8080/api/imports/1/rejects.csv
```

The UTF-8 CSV includes every `skip` and `conflict` row. It contains the original input columns in order, followed by one `reason` column with the record number, reason code and readable field errors or explanation. If the input already has a `reason` column, the added column uses `reject_reason`, or a numbered suffix if necessary, to avoid a duplicate header.

To keep the CSV valid UTF-8 and safe for spreadsheets, fields or headers containing invalid UTF-8 or NUL are base64-encoded; formula-like cells receive a leading apostrophe. When needed, the reason lists their **1-based input-column positions**, separately for encoded and escaped input values and headers. To recover the original bytes, remove the apostrophe only at positions listed as spreadsheet-escaped, then base64-decode positions listed as base64. A blank input record is marked in its reason; empty placeholders align the reason with the final column. A header-only import has no staged rows from which to recover its headers, so its empty reject file contains only the `reason` header. If an export has no rejected rows, there is no reason cell in which to record exceptional header-encoding positions.
