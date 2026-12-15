# HTTP preview API

The API service listens on `http://127.0.0.1:8080` with the default Compose configuration. It currently provides liveness and preview endpoints; apply and reject download are not implemented yet. The endpoints are intended for local use and do not provide authentication.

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
