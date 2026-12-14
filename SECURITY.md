# Security and release checks

Send reports privately to the repository owner. Include the affected version,
scope and expected outcome. Omit keys, credentials and personal records.

## Production approval

Review Rector suggestions manually for sensitive paths. Execution errors block CI.

Record the exact Git commit, scope, independent cryptography reviewer, signed
report location, unresolved issues and accountable approver. Cover browser
delivery integrity, recovery, key wrapping, sharing and revocation. A missing
review leaves approval pending. Credential pages, public shares, all
authenticated modules, and all API responses prohibit JavaScript string
evaluation. Authenticated views load the fingerprinted bindings compiled from
the repository's Blade sources during the Vite build. The browser only runs
registered bindings. Server values are serialized as escaped JSON data.
Shared Blade component variants come from static repository call sites.
Sensitive profile pages prohibit embedded frames and plugin objects. Password confirmation
retains six attempts per minute in an account-specific bucket.
Global HTTP middleware applies the strict default to API and routing errors.
The shared vault panel reads error text and setup state from HTML-escaped
data attributes. Public share viewers permit WebAssembly compilation for
client cryptography and blob frames for PDF previews. The encryption profile
permits WebAssembly for recovery and rotation and retains the theme bootstrap
hash. Compare the deployed application and isolated download headers against
SecurityHeadersTest. Verify the approved inline script hash and the separate
restrictive download policy.

The `main` and `develop` branch rules require a pull request, verified
signatures, resolution of review threads and green GitHub Actions checks
(`test`, `audit`, `secrets` and `trivy`). They block branch deletion and
force pushes. The branch checks establish the CI result for the candidate.
The release approver records the production evidence separately.

Keep one private evidence record per candidate:

| Area | Evidence to record |
| --- | --- |
| Candidate | Full commit SHA, release or image digest, environment and deployment ID, CI run URLs, UTC timestamps |
| Independent cryptography review | Reviewer and independence, signed report location and verification result, reviewed commit, scope, unresolved issues and dispositions |
| Backup run | Synthetic dataset size, object count per source, scheduled start, verified completion, runtime, backup worker identity and both storage access checks |
| Recovery targets | Approved recovery time objective and recovery point objective, approving owner and date |
| Restore exercise | Verified generation ID and age, incident reference time, latest recovered committed write, time at which the restored service is available for writes, passphrase and recovery-code results on separate fresh clients |
| Decision | Approver, date, exact candidate and remaining production blockers |

Measure recovery time from the start of the exercise to readiness for writes.
Measure recovery point loss from the exercise's incident reference time to the
latest recovered committed write. Compare both against the approved targets.
Include the oldest promised generation and exercise the real worker and
storage classes. A green local restore and a successful Cloud service probe
are useful supporting evidence. Record any missing approval or full exercise
as pending, and keep the evidence free of secrets and personal data.
## Sensitive account actions

Confirm the account password before deleting an account, replacing personal
vault wraps, managing device API two-factor enrollment or mutating users through
the admin API. Send the credential in the request body only. The browser uses
a recent password confirmation for Fortify two-factor settings and admin user
management. Never send the vault passphrase or recovery code to verify the
account password. Active TOTP secrets cannot be fetched through the device API.

Changing shared vault membership must keep the agreed manifest version and all
remaining active and pending members' wraps consistent. On a conflict, refresh
the member list and the sealed state and prepare new wraps before retrying.

## Lost device

Revoke sessions and tokens, remove device trust, reset account credentials
and review active shares. Changing the vault passphrase or recovering access
wraps the same vault key again. If that key may have escaped, separately
replace affected secrets and shares, confirm each revocation, and move contents
to a fresh independently keyed vault. Prior copies remain readable to holders
of the original key.

Pending remote wipes restrict a token to the wipe notice and self-revocation.
No profile data or other authenticated operations remain available during that
window. Immediate revocation still ends all access.

Public link updates require a matching revision. Preview-only album links contain
encrypted previews and omit original references. Web and device API both validate
the published allowlist and ownership through the same ciphertext reader.
Visible previews can still be saved by their recipients.

On the same installation, both accounts confirm their credentials before
an existing link changes owner. The service copies only the immutable
ciphertext already authorized by that link. Publication switches ownership and
the storage bindings together after every copy succeeds. The existing token,
sealed manifest, expiration and download policy stay with the link. Pending
copies are inaccessible, expire separately and are omitted from backups.
The source browser still controls any fragment or local share-editing material
it generated. A deployment on a different origin cannot preserve the old URL.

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

The offline Cloud drill verifies the oldest of two synthetic archive batches
using real PostgreSQL, a database-backed worker and readback from private
object storage. It reports synthetic recovery timings and both native Vault
unlock paths. Keep the accompanying client smoke results, infrastructure
access review and business recovery targets as separate evidence. Use the
exact run ID to clean up if the drill is stopped externally.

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

Gallery ZIP exports decrypt on the unlocked device and contain plaintext originals.
The browser keeps the archive within its size limits and discards it if an original is unavailable.

Profile transfer guidance distinguishes signing in to the same vault from moving
private records into a separately initialized vault. Account archives use
Argon2id and an authenticated manifest. The browser verifies the encrypted
objects, rewraps their keys and prepares the destination roots. An authenticated,
password-confirmed transfer stages unowned ciphertext. An owner-scoped receipt
confirms publication of those roots, ownership records and archived mail in one
transaction in an empty destination. Unpublished ciphertext is inaccessible
through normal object routes. Only one physical staging allocation per account
is permitted. The expiry command reclaims abandoned objects before another
run can start. Each cleanup batch checks that its objects are still unowned
and commits separately, so a failed batch keeps its reservations for retry.
Finished receipts expire separately from their owned objects.
Secret fields in the transfer forms stay out of native browser submissions.
After account deletion, the general orphan sweeps reclaim any remaining
unowned staging bytes after their configured grace period. Source data stays
in the source account. Retained snapshots with unavailable objects block the
export. For imported snapshots the server records the association between the
opaque snapshot and its encrypted object IDs. Automatic and individual blob
deletion keep those objects until the last corresponding snapshot is pruned.
Full account removal still removes owned objects.
Transfers lock and recheck the account before reserving, writing or publishing
ciphertext, so no publication can run once account erasure has started.

Database backup artifacts keep the transfer table schemas and omit
staged transfer objects, active runs, pending shared space or public link
offers, and cached receipts. Published roots, owned blobs, current ownership
and retained versions remain part of the backup. Start a new import
from the encrypted archive after recovering an interrupted transfer.

Shared spaces can change ownership in place on the same instance. The
destination first accepts a manager invitation with its own hybrid identity
wrap. Both parties confirm their current account password and verify the
space with their unlocked vaults. The server requires the active manager role,
the registered recipient fingerprint and the same store version and wrapped key
at acceptance. The sender can cancel an offer until acceptance. Offers expire
after 30 minutes. The transfer preserves the
space, ciphertext, other member grants and pending invitations, and charges
shared folder bytes to the new owner. The prior owner loses membership. It is
possible for prior authorized readers to retain earlier material and knowledge
of its key. Grants from third-party owners remain controlled by those issuers.

An account archive excludes Ledgerline sign-in credentials and device or
integration authorizations. Shared-space ownership uses a separate account
handoff. The browser download supports 256 MiB. Streaming archives can hold
up to 16 GiB, with up to 2 GiB per file or gallery object when private
S3-compatible multipart storage is available. Direct staging has a 128 MiB
object ceiling and respects each module's upload limit. The current workflow
also bounds direct browser archives to 20,000 objects, including a separate
25,000-object staging ceiling for rebuilt shards, 2,000 archived messages
and a 16 MiB server root index. The original buffered archive supports
5,000 objects. Compact snapshot references select only authenticated staging
IDs from the same atomic publication. Up to 500,000 snapshot references are
accepted. Private multipart uploads reserve quota before
creating an upload. Active writes renew the run lease. Incomplete uploads
stay unowned.
Download the archive to a trusted device and use a separate strong passphrase.
The optional direct-to-disk export writes ciphertext incrementally to a
browser-selected destination and seals its manifest at the end. Failed
verification aborts the writable file. Both archive formats verify each
ciphertext hash and authentication tag before staging data for import.

Gallery scan intents are stored inside the encrypted photo index. The unlocked
browser resumes these jobs and decrypts images locally. The mail ledger exposes
pagination of owner-scoped ciphertext. Private search remains in the browser.

The optional transfer-only password export excludes passkeys, records with
attached passkeys, and unsupported item types. It identifies omitted records
by count and uses the same compatibility check as import. The existing full
encrypted export remains available. Verify the destination before retiring the
source vault.
