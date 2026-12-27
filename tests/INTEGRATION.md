# Integration test checklist (not yet executed)

Use a dedicated test client. Do not copy tokens into terminal arguments or log output.

1. PHP lint of all `.php` and `.install` files; run `php tests/token_store_test.php` as the PHP runtime user.
2. Install on Drupal 11 and rebuild the container. Verify the BC Convert menu, dashboard and restricted permission. A user without the permission must receive HTTP 403 for administration routes.
3. Create and rename a test client. Verify its timestamps are initially unset, it has no active token and duplicate/invalid IDs are rejected.
4. Issue a token. Confirm it is revealed only in the POST response and the response has `Cache-Control: no-store`; no raw token is in the DB or verifier. Verify directory mode 0700 and file mode 0600 without displaying file contents.
5. Test `GET /api/bc-convert/v1/status` using a secure HTTP client: no token → 401, invalid token → 401, valid token → 200, no-store response, correct client ID and `conversion_available: false`. Logged-in admin without the Bearer token must also receive 401. Confirm last API call updates, conversion timestamps do not.
6. Authenticate as a second test client; its status must never return the first client's metadata. Rotate the first client's token and verify old token → 401, new token → 200. Revoke and verify → 401.
7. Verify the client module's connection test, TLS validation, and rejected token behaviour. Verify no token is sent on redirects.
8. Confirm no conversion endpoint or worker is exposed by this stage.

The smoke scripts are not a substitute for Drupal integration and security testing. Enable production conversion only after worker implementation and end-to-end testing.
