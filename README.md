# BC Convert

Drupal 11 management and authenticated API gateway for a native Linux document conversion service. No Docker is required. The conversion worker is not connected in this stage.

## Installation (development)

Install this module in `web/modules/custom/bc_convert` (or via your normal Composer workflow). Create a separate directory outside the web root, owned by the Drupal PHP runtime user and with mode `0700`. Add to the site's private `settings.php`:

```php
$settings['bc_convert_token_directory'] = '/var/lib/bc_convert/tokens';
```

Run `drush en bc_convert -y` and `drush cr` using your normal site URI and PHP runtime user. Assign the restricted `administer bc convert` permission only to trusted administrators.

### Client management

Open `/admin/config/services/bc-convert`. Create a client with a unique, immutable machine ID and issue a token using the operations menu. The token is returned once after the confirmation form is submitted. Copy it directly into a private file on the client site. Never place tokens in Git, config exports, URLs, application logs, shell history or shared messages.

The server stores SHA-256 verifiers of randomly generated 256-bit secrets in owner-only files (`0600`), never raw tokens or token verifiers in the database. Rotation replaces the previous verifier atomically; revocation removes it. No previous token value can be retrieved. The directory is deliberately not created by Drupal. Back up or restore operational data and the private token directory together; protect the backup. Uninstalling the module does not automatically delete files outside Drupal. Recreating a client clears a stale verifier for that ID before registration.

### Status API (v1)

`GET /api/bc-convert/v1/status` requires an `Authorization: Bearer <token>` header. Cookie login alone does not grant API access. Send requests over HTTPS. The response is JSON:

```json
{
  "api_version": "1",
  "status": "ok",
  "client_id": "example_client",
  "conversion_available": false
}
```

Missing, invalid or revoked credentials return HTTP 401. Operational storage failures return HTTP 503. Successful calls update the client's last authenticated API call, including calls from monitoring. Responses are not cacheable. Conversion timestamps are shown separately in the dashboard and are unset until the conversion worker is integrated. A status check is not a document-conversion success check.

### Planned architecture

* Drupal is the only public API and manages client identities and tokens; external applications never call a converter directly.
* A native, separately restricted systemd worker will process approved operations using installed LibreOffice, QPDF, Ghostscript and Poppler tools. Worker transport, queue, upload validation, worker timeouts, limits, retention and per-client authorization will be implemented and tested before any conversion endpoint is enabled.
* Client operational metadata and timestamps are stored in the database; documents are not stored in this stage. Per-client thresholds, history, alerts and metrics will be implemented as later work.
* API tokens are not user login credentials. Do not assign Drupal administrator permissions to API callers.

## Tests

From the module directory, run `php tests/token_store_test.php` and lint PHP files. See `tests/INTEGRATION.md` for Drupal and HTTP verification. Do not use the development version for production documents before integration and security tests have passed.
