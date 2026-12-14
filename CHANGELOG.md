# Changelog

## Unreleased

* Bound raw blob batches by bytes and time, and emit only complete frames.
* Aggregate backup history in the database and briefly cache storage gauges.
* Deliver calendar phone pushes on a retryable queue independently of the bell.
* Sweep expired multipart uploads under the configured S3 blob namespace.

* Use the database dump snapshot for every object inventory in a complete
  backup. Keep the prior generation when an expected object cannot be copied.
  Verify each source before recording its success.

* Read back and verify a single-source archive before deleting older backups.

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
