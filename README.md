# BC Convert

Drupal 11 management and authenticated API gateway for a native Linux document conversion service. No Docker is required. The worker is an independently restricted systemd service, activated for each private Unix socket connection.

## Installation (development)

Install this module in `web/modules/custom/bc_convert` (or via your normal Composer workflow). Create a separate directory outside the web root, owned by the Drupal PHP runtime user and with mode `0700`. Add to the site's private `settings.php`:

```php
$settings['bc_convert_token_directory'] = '/var/lib/bc_convert/tokens';
```

Run `drush en bc_convert -y`, `drush updb -y` when upgrading, and `drush cr` using your normal site URI and PHP runtime user. Assign the restricted `administer bc convert` permission only to trusted administrators.

### Native worker deployment

Requires Debian with Python 3, LibreOffice (Writer, Calc, Impress), QPDF and systemd. The unit files assume that the PHP runtime identity is `bcconvert`. Adapt the socket ownership and hidden application paths if deploying elsewhere. Do not copy worker code from an unverified module checkout.

Install `worker/bc-convert-worker.py` as root-owned `/usr/local/libexec/bc-convert-worker.py` (mode 0644), and the two files from `worker/systemd/` into `/etc/systemd/system/` (root-owned, mode 0644). Validate with `systemd-analyze verify` before `systemctl daemon-reload` and `systemctl enable --now bc-convert-worker.socket`. Never run the worker manually as the web user or root for production conversions.

The socket is `/run/bc-convert/worker.sock`, owned by `bcconvert:bcconvert`, mode 0600. A separate transient worker receives each document through the local socket, without access to Drupal's web root, tokens or database directory. It uses no public HTTP listener and no external network. The unit applies limits of one active connection, 1 GiB RAM, one CPU core, 110 seconds maximum lifetime and 128 MiB maximum per file. The request size is limited to 10 MiB and the PDF output to 25 MiB. Office ZIP files have additional entry-count, expanded-size and basic structure checks. This is a defence-in-depth design, not a general malware scanner or guarantee that arbitrary documents are safe. Keep all tools patched. Test the unit on the target server before any use with sensitive or production documents.

To enable the private worker in Drupal after successful socket testing:

```php
$settings['bc_convert_worker_enabled'] = TRUE;
```

Open `/admin/config/services/bc-convert/test` or click **Test conversion** in the dashboard. Upload one DOCX, XLSX, PPTX, ODT, ODS, ODP or UTF-8 TXT document. Choose whether to remove document metadata. The PDF is returned as an attachment in the same request. The test does not modify client statistics, store managed Drupal files or retain results. PHP's temporary upload and worker temporary files are cleaned up by their normal request/service lifecycles; do not treat this as guaranteed forensic erasure.

### Client management

Open `/admin/config/services/bc-convert`. Create a client with a unique, immutable machine ID and issue a token using the operations menu. The token is returned once after the confirmation form is submitted. Copy it directly into a private file on the client site. Never place tokens in Git, config exports, URLs, application logs, shell history or shared messages.

The server stores SHA-256 verifiers of randomly generated 256-bit secrets in owner-only files (`0600`), never raw tokens or token verifiers in the database. Rotation replaces the previous verifier atomically; revocation removes it. No previous token value can be retrieved. The directory is deliberately not created by Drupal. Back up or restore operational data and the private token directory together; protect the backup. Uninstalling the module does not automatically delete files outside Drupal. Recreating a client clears a stale verifier for that ID before registration.

Each client has an administrator-controlled metadata policy. Existing and new clients default to `strip`: QPDF removes the PDF document information fields (except any modification date it retains) and catalog XMP metadata. `preserve` retains the metadata exported by LibreOffice; it does not promise that every Word property is preserved. Neither option removes all possible personal information from page contents, annotations, attachments or other PDF structures. A separate redaction or content sanitization workflow is necessary for that purpose. This version does not accept existing PDFs as conversion input and does not remove a PDF signature.

### API (v1)

`GET /api/bc-convert/v1/status` and `POST /api/bc-convert/v1/convert` require an `Authorization: Bearer <token>` header. Cookie login alone does not grant API access. Send requests over HTTPS. Both endpoints return HTTP 401 for missing, invalid or revoked credentials. The status endpoint returns JSON, including `conversion_available` (the feature flag and socket are available; not a full worker health check). Successful authentication updates the last API call, including calls from monitoring.

Conversion is explicitly disabled by default, even when the administration test works. Before enabling it, configure the public HTTP request-size limit for the conversion endpoint (e.g. 11 MiB multipart request), timeouts, traffic limits, and validate the full authorization, token isolation, and conversion flow on the target server. Then explicitly enable:

```php
$settings['bc_convert_enable_conversion_api'] = TRUE;
```

Conversion accepts multipart field `file` and the supported formats above. No request option can override the client's administrator-controlled metadata policy. HTTP 200 returns an `application/pdf` attachment with metadata policy and worker duration headers; errors are JSON with safe fixed codes (400, 401, 413, 415, 422, 503, 504). The API updates last attempt, last success, last error, last duration and last error code; filenames and documents are not stored in operational statistics. PDF processing beyond Office-to-PDF, quotas, per-client thresholds, history/alerts, async queues, and external client conversion calls remain future work.

## Tests

- `php tests/token_store_test.php` and PHP lint all PHP and `.install` files.
- `python3 tests/worker_test.py` (protocol, validation and mocked tool execution).
- `systemd-analyze verify` the socket and service on the target and test using `tests/worker_socket_test.py` as `bcconvert` with a private test-file/output directory. Verify `pdfinfo`, `pdfinfo -meta`, `qpdf --check` and page text with both policies.
- See `tests/INTEGRATION.md` for the foundational Drupal and HTTP verification. Also check the schema update, test upload permissions, download, API feature flag, and per-client metadata policy and statistics. Test malformed, unsupported and oversized files, wrong credentials and a busy or unavailable worker. No production service should be enabled before these tests pass.
