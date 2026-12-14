# Changelog

## Unreleased

* Guide device and account transfers in the profile. Export the private file tree locally and import supported password records directly from an encrypted Ledgerline export.

* Save gallery selections as ZIP archives only when every selected original was retrieved. Cap ZIP downloads at 128 MiB and 10,000 entries.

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
