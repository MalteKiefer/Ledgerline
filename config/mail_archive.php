<?php

declare(strict_types=1);

return [
    /*
     * Grace before an unreferenced sealed mail blob on disk (mail/{blob}) is
     * reclaimed by mail:sweep-orphans — long enough that a blob whose MailBlob
     * ledger row commits in the same transaction as its MailMessage a moment
     * later is never mistaken for an orphan. Mirrors the sibling blob modules
     * (CONTACTS_/EXPLORE_/FILES_BLOB_ORPHAN_GRACE_HOURS).
     */
    'blob_orphan_grace_hours' => (int) env('MAIL_ARCHIVE_BLOB_ORPHAN_GRACE_HOURS', 24),

    // Diagnostic per-account sync/ingest log retention (days). Metadata only.
    'log_retention_days' => (int) env('MAIL_ARCHIVE_LOG_RETENTION_DAYS', 30),
];
