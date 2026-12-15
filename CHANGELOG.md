# Changelog

## Unreleased

## 3.0.0 (2026-12-15)

* Offer and accept the ownership of a shared space from the account transfer
  page. Keep existing collaborator grants, invitations and ciphertext in place.
* Stream encrypted account archives to a user-selected file when browser
  support is available. Continue accepting the existing archive format.
* Transfer up to 16 GiB of encrypted objects with a direct archive. Stage
  files and gallery objects in private multipart storage and extend active
  transfer reservations without exposing incomplete objects.
* Use compact snapshot references and batched publication for larger
  transfers with up to 20,000 archive objects.

* Exclude temporary account transfer leases from database backup artifacts.
* Reclaim expired transfer objects in bounded batches that can resume after
  an object storage failure.
* Use one ownership check and ciphertext reader for public links on the web
  and device API.
* Transfer an existing public link between accounts on the same installation.
  Keep the original URL and copy its published ciphertext after both accounts
  have confirmed the transfer.

* Prepare the 3.0.0 application and extension version. Device clients must
  follow OpenAPI for sensitive account operations and versioned shares.
* Serve public album and file shares with the CSP build of Alpine. Restrict
  permitted script execution to same-origin code and block inline script attributes.
* Add an isolated PostgreSQL and S3 Cloud restore drill with scheduled worker
  dispatch, measured recovery objectives and exact encrypted object verification.
* Apply the strict default policy to API and routing errors, including rate
  limit responses, while preserving the encrypted download sandbox.
* Move vault panel behavior to the JavaScript module and keep translated vault,
  navigation and prompt labels out of executable Alpine expressions.
* Use the CSP build on the encryption profile and verify passphrase recovery
  and rotation under its WebAssembly-only evaluation policy.
* Move supported private vault content to an independent account through an
  encrypted archive. Include retained snapshots, sealed media and archived
  mail. Publish only after verifying the destination copies and keep their
  encrypted attachments until the corresponding imported snapshots expire.
* Compile authenticated view bindings during the asset build and remove
  JavaScript string evaluation throughout the workspace. Carry translated labels
  and server values in escaped JSON attributes.
* Apply the strict script policy to account details, device pairing,
  account export, two-factor settings and session management. These
  routes also block frames and plugin objects.
* Give password confirmation its own rate limit so regular device polling
  does not exhaust credential confirmation attempts.

* Bound raw blob batches by bytes and time, and emit only complete frames.
* Aggregate backup history in the database and briefly cache storage gauges.
* Deliver calendar phone pushes on a retryable queue independently of the bell.
* Sweep expired multipart uploads under the configured S3 blob namespace.

* Use the database dump snapshot for every object inventory in a complete
  backup. Keep the prior generation when an expected object cannot be copied.
  Verify each source before recording its success.

* Read back and verify a single-source archive before deleting older backups.
* Document protected branches and record independent review, scheduled backup
  and recovery evidence against the exact release candidate.
* Require a matching revision when updating public links. Existing owners can
  retrieve a revision for links saved before revisions were stored locally.
* During a remote wipe, permit only wipe notification and self-revocation.
* Serve selected encrypted album previews through the API with no original
  download enabled, matching the web viewer.


* Require a fresh account password for personal vault passphrase changes, account
  erasure, device API two-factor management and administrative user mutations.
  Browser two-factor settings and administrative user management require recent
  password confirmation. The device API serves enrollment QR data only until
  confirmation.
* Preserve every remaining member's key wrap during shared vault rotation.
  Preserve pending invitations and reject invitations prepared for stale keys.
  Rewrap documents and their retained file versions when rotating shared folders.
* Offer an optional encrypted password transfer file limited to supported entries and show included and omitted counts before exporting.

* Preserve queued gallery scans when some photos could not be read or processed.

* Bound contact and bookmark rendering, group visible map markers, and expand the calendar grid once per visible range.
* Report added, updated and skipped calendar entries. Describe imported feeds as local calendar files.
* Load major feature bundles only on the pages that use them. Add accessible alternatives to gallery viewer images.

* Wait for confirmation before marking gallery originals as uploaded, then resume associated scans from the encrypted gallery after reconnecting.
* Browse older encrypted mail in bounded ranges without sharing search terms with the server.

* Guide device and account transfers in the profile. Export the private file tree locally and import supported password records directly from an encrypted Ledgerline export.

* Save gallery selections as ZIP archives only when every selected original was retrieved. Cap ZIP downloads at 128 MiB and 10,000 entries.
* Keep action menus in the dialog focus order and label bookmark, backup and
  public share fields. Clarify public sign-in and incomplete share links.
  Explain the next steps before a manually shared invitation is accepted.
* Use a script policy without dynamic evaluation on credential entry pages.
  Deny private outbound integration targets by default on Laravel Cloud.
* Stage release extension archives for signing without updating published
  assets. Verify the detached signature before loading an unpacked extension.
* Observe local browser test uploads without intercepting and replaying them.

* Use the current PHPUnit option to keep isolated restore runs out of test history.

* Wait for the calendar day grid to become visible before testing keyboard focus.

* Load the PHP 8.5 rules once in the Rector quality report. CI reports suggested changes and fails on execution errors.

* Guard gallery cleanup with the committed index version. Older clients must
  refresh before cleanup. Large or incomplete lists never trigger partial cleanup.
* Verify mirror inventories and retain complete archive generations. Monitor
  each enabled job separately. Missing backup age is reported as negative one.
* Count all object stores. Stage encrypted mail outside the database lock,
  reclaim interrupted uploads and distinguish partial reminder delivery.
* Isolate dashboard failures, improve keyboard navigation, reduce guest scripts,
  clarify account and vault recovery, and preserve pending edits on asset errors.
* Add local transfer tools for folders, calendars, bookmarks and health records.
  Folder ZIP exports are plaintext and limited to 128 MiB and 10,000 entries.
* Clarify external map queries, access rules, retention and release requirements.
  Ledgerline is distributed under the MIT license.
