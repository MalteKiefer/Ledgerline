# Changelog

## Unreleased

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
