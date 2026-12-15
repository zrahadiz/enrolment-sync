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

The summary includes status, base revision, timestamps, total rows and action counts. The rows endpoint supports `page` from 1 to 1,000,000, `limit` from 1 to 100, and an optional `action` of `create`, `update`, `unchanged`, `skip` or `conflict`. It returns the filtered total, normalised fields, validation errors and change details. Raw fields are retained in staging but are not exposed by this endpoint.

Preview rows can contain personal data. The default Compose port is bound to the local host; do not expose this unauthenticated API publicly.

## Apply a preview

Applying writes to the configured application database. Replace `1` with the preview ID you intend to apply:

```powershell
Invoke-RestMethod -Method Post -ContentType 'application/json' -Body '{}' -Uri http://127.0.0.1:8080/api/imports/1/apply
```

The endpoint requires the `application/json` content type; a request body is not required. A successful response includes `status`, `revision`, `domain_changed` and `already_applied`. Repeating the request for an applied preview returns success with `already_applied: true` and no new domain changes. An outdated preview returns HTTP 409 and must be recreated. An unknown ID returns 404, a job without an applicable preview returns 409, and a missing or incorrect content type returns 415.

## Download rejects

```powershell
curl.exe -fsS -o rejects.csv http://127.0.0.1:8080/api/imports/1/rejects.csv
```

The UTF-8 CSV includes every `skip` and `conflict` row. Metadata columns are `line`, `action`, `reason`, `validation_errors`, `explanation`, `is_blank`, `encoded_fields` and `escaped_fields`, followed by the input columns. Normal input column names are prefixed with `input:`; an input header containing invalid UTF-8 or NUL is represented by `input_bytes:` followed by its base64 bytes.

`encoded_fields` is a JSON array of **1-based input-column positions** whose values are base64 because their original bytes contained invalid UTF-8 or NUL. `escaped_fields` lists input positions whose exported values have one leading apostrophe added to protect spreadsheet users from formula-like content. To recover an original value, remove that apostrophe only when its position is listed in `escaped_fields`, then base64-decode it if its position is listed in `encoded_fields`. Blank input records have `is_blank` set to `true` and do not receive fabricated field values. For a header-only import, no staged row retains the input header, so its empty rejects file contains metadata headers only.
