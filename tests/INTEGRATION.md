# Integration test checklist

Use a dedicated test client. Do not copy tokens into terminal arguments or log output.

1. PHP lint of all `.php` and `.install` files; run `php tests/token_store_test.php` as the PHP runtime user.
2. Install on Drupal 11 and rebuild the container. Verify the BC Convert menu, dashboard and restricted permission. A user without the permission must receive HTTP 403 for administration routes.
3. Create and rename a test client. Verify its timestamps are initially unset, it has no active token and duplicate/invalid IDs are rejected.
4. Issue a token. Confirm it is revealed only in the POST response and the response has `Cache-Control: no-store`; no raw token is in the DB or verifier. Verify directory mode 0700 and file mode 0600 without displaying file contents.
5. Test `GET /api/bc-convert/v1/status` using a secure HTTP client: no token → 401, invalid token → 401, valid token → 200, no-store response, correct client ID and `conversion_available: false`. Logged-in admin without the Bearer token must also receive 401. Confirm last API call updates, conversion timestamps do not.
6. Authenticate as a second test client; its status must never return the first client's metadata. Rotate the first client's token and verify old token → 401, new token → 200. Revoke and verify → 401.
7. Verify the client module's connection test, TLS validation, and rejected token behaviour. Verify no token is sent on redirects.
8. Back up the DB and run the module schema update. Verify that existing clients retain their tokens and get the default `strip` metadata policy. Confirm that a rename/policy edit does not rotate a token.
9. Install the root-owned worker and units. Test socket owner/mode, absence of a TCP listener, positive and negative protocol cases as `bcconvert`, and inability of `www-data` to connect. Verify actual LibreOffice/QPDF operation with both policies using the same sample Word file; compare PDF text and metadata including XMP. Check worker timeouts and cleanup after invalid/truncated uploads or disconnection.
10. Enable only the private worker in Drupal. Test the administrator upload/download form with a synthetic document, invalid input and metadata policy selection. Verify HTTP 403 for anonymous and unprivileged users and that test uploads do not change client statistics.
11. Keep conversion API disabled until request size, timeouts and traffic limits are configured and the worker passes target tests. Verify unauthenticated calls return 401 and an authenticated conversion request returns 503 while disabled. After explicit enabling, verify valid upload → PDF 200; invalid token → 401; unsupported extension → 415; oversized valid upload → 413 or ingress rejection; invalid document → 400; busy worker → 503; worker failure → non-200. Use two test clients with different policies and verify isolation, no per-request overrides, and last attempt/success/error/duration updates. Ensure no filename, document content or token is persisted in logs or statistics.

The smoke scripts are not a substitute for Drupal integration and security testing. Enable production conversion only after worker implementation and end-to-end testing.
