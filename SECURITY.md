# Security and release checks

Send reports privately to the repository owner. Include the affected version,
scope and expected outcome. Omit keys, credentials and personal records.

## Production approval

Review Rector suggestions manually for sensitive paths. Execution errors block CI.

Record the exact Git commit, scope, independent cryptography reviewer, signed
report location, unresolved issues and accountable approver. Cover browser
delivery integrity, recovery, key wrapping, sharing and revocation. A missing
review leaves approval pending. The application security owner must recheck
the Alpine unsafe-eval exception at each release. Compare the deployed
application and isolated download headers against SecurityHeadersTest. Verify
the approved inline script hash and the separate restrictive download policy.

## Lost device

Revoke sessions and tokens, remove device trust, reset account credentials
and review active shares. Changing the vault passphrase or recovering access
wraps the same vault key again. If that key may have escaped, separately
replace affected secrets and shares, confirm each revocation, and move contents
to a fresh independently keyed vault. Prior copies remain readable to holders
of the original key.

## Recovery

A complete backup uses the same database snapshot for the dump and its
expected object inventory. PostgreSQL exports the snapshot to pg_dump.
SQLite uses a transactionally consistent temporary image. A blob deleted
before the worker can copy it fails the generation if no valid mirrored
copy is available. The worker leaves the prior generation in place.
Single-source archives are also read back and verified before retention.

Backup workers need pdo_sqlite and writable temporary space for disposable
object metadata. Record approved recovery time and maximum tolerable loss
before the exercise. In isolation, time a scheduled encrypted archive of all
sources against a synthetic dataset at target scale. Record start, completion,
bytes, worker identity and verification per source. Check least privilege and
private access on both storage targets. Require completion within one hour
on Cloud. Recreate the oldest promised coherent set, compare object keys and
bytes with the original inventory, unlock separate copies by passphrase and
recovery code and compare the last recovered write and elapsed downtime with
the approved limits. A mirror only represents current state. Refresh older
mirrors before relying on inventory verification. Record missing evidence as
pending.

## Operational data and retention

| Flow | Recipient and fields | Retention and verification |
| --- | --- | --- |
| Login and application traffic | Platform operator sees IP, path, timing and size | Inventory proxy, access, worker, application, audit and backup logs. Record readers and expiry per provider. Check exports for absence of synthetic body markers. |
| Gallery and Explore street maps | OpenStreetMap receives IP, origin and tile area | External policy. Confirm tiles load with synthetic positions. |
| Explicit place search | Photon receives query, IP and origin | External policy. Confirm no request until explicit submission. |
| Calendar reminders | Server receives user and due time | The in-app reminder is committed first. A worker retries generic phone pushes. Scheduled dispatch prunes delivered rows after seven days. |
| Archived mail | Server retains encrypted originals | Hiding preserves the original for the archive lifetime. Check visibility and objects before and after account removal and sweep. |
| Active account | Operator controls active storage, logs and backups | Verify deletion, sweep and backup expiry separately. Users control device copies and recipients control exports. |
| Sealed history | Operator stores encrypted roots by version | Count limit of 20 by default. No elapsed time guarantee. Check oldest timestamps per module under daily and sporadic edits against policy. |

Document each provider, approved expiry and observed deletion separately.
Do not use production coordinates, user records or secrets for these checks.
