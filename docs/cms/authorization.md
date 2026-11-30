# CMS authorization and privilege delegation

The owner-approved S1 model applies to the CMS using MySQL/InnoDB on a single
application server. Framework supplies the router, session, validation,
logging, and database primitives. CMS Auth owns the effective identity,
authorization policies, transactions, credential revocation, and access audit.
Admin defines the panel boundary. AdminUsers supplies the HTTP API and UI.
Core supplies the enabled module inventory.

## Roles and permissions

The reserved role code `admin` identifies the system role. The role row is
immutable through Admin. A superadministrator needs an active account, a
permanent password and membership, and an active system role. The account,
membership, and role must have no activity windows. The existing role ID is
retained. The seeded `user` role and other roles are ordinary RBAC roles with
independent activity windows. The same UTC instant is used for the account,
role, and membership decision.

Effective permissions are registered codes from active role memberships.
Superadministrators hold registered abilities, including `modules.manage`,
and still go through object policies and Auth invariants. Unknown abilities
and an unregistered subject policy fail closed. An ordinary role cannot
provide `modules.manage`, including a legacy stored assignment.

Protected Admin HTML and API routes require `admin.access` in conjunction with
the operation permission. A comma-separated operation list retains OR
semantics. Public login and recovery have their own checks. Logout remains
available after panel access is revoked. A temporary-password session can
complete its password change and sign out. Ordinary panel operations are
unavailable until that password is replaced.

| Permission | Authority |
| --- | --- |
| `users.create` | Create a pending ordinary account without memberships or usable credentials. |
| `users.update` | Change permitted account state. A change that activates or revokes memberships also requires grant authority. |
| `users.delete` | Delete another eligible user. Attached memberships require separate revocation authority. |
| `users.roles.manage` | Assign, revoke, or schedule eligible role memberships for another user. |
| `roles.create`, `roles.update`, `roles.delete` | Create an empty role, change role metadata, or delete an unassigned role. |
| `roles.permissions.manage` | Change eligible permission codes or the activity of a role. Deleting a role with codes requires the same authority. |

Actor, target, and grant checks apply to every changed field. For delegated
operations, both removal and addition are checked. The actor must hold every
affected code and the code must be delegable. The complete potential authority
of each affected role and account is considered, including dormant and future
memberships. A delegated grant persists when the issuer loses their grant
authority. Its own revocation or expiry ends it.

A protected account carries system membership or a restricted code other than
`admin.access`. A stored code without a verified definition protects the
account from delegated changes. A delegated operator cannot edit credentials,
login identifiers, or recovery destinations. Only a superadministrator can
change a protected account or control a target's panel admission. Account
administration denies a mutation of the actor's own account. A delegated
operator also cannot change the permissions or activity of a role they hold.
A superadministrator can edit ordinary roles they hold. System membership is
changed through a separate operation for a different account.

## Transactions and sessions

CMS Auth locks the canonical `roles` row with `SELECT ... FOR UPDATE` on the
same primary connection that performs the writes. The serialized operation
reloads the actor and target, checks the requested delta and expected revision,
writes the change, and checks that at least one permanent superadministrator
remains. The audit is written in the same transaction. It records the actor,
target, action, UTC time, and relevant status, membership, or permission
changes. It omits credentials and bearer tokens. Denials are logged separately
after rollback. File sessions and process-local state do not serialize database
operations.

Each protected request reloads the current authority from MySQL. Ordinary
permission changes and scheduled expiry apply on the next protected request.
A sensitive credential, account status, or privileged membership change
increments `users.auth_version` and clears remember and recovery tokens.
Sessions containing the previous version or lacking a version require
authentication again. A successful credential change creates no fresh
privileged session by itself. Access writes recheck authorization inside
the transaction even if the preceding middleware already allowed the request.

Recent password verification is associated with the session and its
authentication version. The default interval is 900 seconds. Override it with
`CMS_ACCESS_CONFIRMATION_SECONDS`. The account menu has **Confirm password**
and **Change password** actions.

## Provisioning and recovery

SMTP is optional. Create the ordinary account before assigning authority.
A superadministrator can set a temporary password from the user's edit screen
after confirming their own password. This clears all earlier means of access.
Deliver the temporary password through a trusted channel. The user signs in,
chooses a different password, and signs in again before using the Admin panel.
A pending account cannot receive new permissions through direct role assignment.
The temporary password is stored only as a password hash on the server. The
form clears its secret fields after submission or dismissal.

For eligible ordinary panel users with verified email, email reset is
optional and disabled by default. See [email recovery](security-hardening.md#optional-email-recovery)
for the canonical HTTPS origin, SMTP transport and maintenance task. Tokens are issued for the current credential version and
removed atomically during redemption. Protected accounts cannot use public email
reset. With account email enabled, a recently confirmed superadministrator
can invite an eligible active pending account with no potential permissions.
Acceptance sets a permanent password and verifies the current email in the
existing Auth transaction. It revokes earlier credentials and requires
ordinary sign-in. Role assignment remains a distinct operation.

An ordinary active Admin user with a permanent password can request verification
from the account menu after confirming their password. Accepting that link
verifies the current address without a credential or role change. Existing
addresses with no trusted verification record remain unverified. Changing the
account identity clears the verification mark and invalidates outstanding links.

Use operator recovery for a confirmed protected account. Run the command on
the CMS host under an authorized operator account with access to the application
configuration, in a maintenance window. Supply the replacement password over
standard input from a trusted secret prompt or secret provider.

```sh
php bin/recover-administrator USER_ID
```

The command can restore an existing system member with inactive or expired
settings. When there is no eligible superadministrator, `--restore-system`
permits the operator to restore system authority to a confirmed existing
account. A canonical `admin` row and valid installation marker are required.
An ambiguous system role whose normalization could activate additional
memberships requires operator review before recovery. Confirm the selected
account and review the audit before reopening Admin. A missing installation
marker or incomplete post-installation configuration is an S2 recovery case.

## Module permissions

Declare powers in the internal `module.json` descriptor. Optional permission
namespaces derive from the stable module ID, as in `example--demo.read`. Each code
is unique and fits the existing 120-character storage limit. The optional
metadata `"delegation": "delegable"` enables delegated grants. Omission means
`restricted`. Reserved core namespaces stay with their existing owners.
An optional module must have a verified enabled record for the version loaded
and digest selected by the module load plan. Its stored codes confer no
authority while disabled, unavailable, or mismatched.

Enable or disable through the superadministrator action with recent password
confirmation. Enabling requires explicit consent when retained grants will
resume. Uninstall removes that module's role grants. Install and update can
execute MySQL DDL and require the operator to close public Admin access and
set `CMS_MODULE_SCHEMA_MAINTENANCE=true` for the maintenance window. The
permission grants in that module's namespace are retired and audited before
DDL. They stay retired if DDL fails. Review and reassign the appropriate
codes once the module and its schema are ready. See D1 and S3 for full
extension lifecycle and bootstrap qualification.

## HTTP and extension contracts

`AuthorizationInterface::allows()` and `denies()` keep their signatures.
`PolicyRegistrarInterface::registerPolicy()` is the extension point for trusted
providers. Use the Auth-provided identity from the current request. Applications
should call the Auth administration and credential services for changes to
accounts, roles, and assignments.

Existing Admin read URLs and form POST URLs remain. The form POST adapter
performs a single guarded transaction. Updates and deletes require
`access_revision` from the read response. Omit `roles` or `permissions`
to leave the corresponding list untouched. An explicit empty array requests
complete removal of the permitted list. A prohibited field blocks the entire
change. An outdated revision produces HTTP 409.

- `POST /admin/users/data/{id}/temporary-password` accepts the current revision,
  password and confirmation. It requires a recently verified superadministrator
  and an ordinary target.
- `POST /admin/users/data/{id}/superadministrator` accepts the current revision
  and a boolean grant choice. It requires a recently verified superadministrator.
- `POST /admin/confirm-password` confirms the refreshed identity.
- `GET /admin/password` and `POST /admin/password` provide password change,
  including for the limited temporary-password session.
- `POST /admin/users/data/{id}/invite` queues an invitation and requires
  `access_revision`, superadministrator authority, and recent confirmation.
- `POST /admin/account/verify-email` queues verification for the current
  recently confirmed ordinary user.
- `GET /admin/invitation` and `GET /admin/verify-email` display the link
  screens. The corresponding POST operations consume purpose-specific links.

## Upgrade from CMS v1.1.0

1. Stop the old application and Admin writers on the installation. Back up the
   database and configuration and verify restoration. Confirm the intended
   superadministrator account and review all existing Admin access.
2. Run `php vendor/bin/annabel migrate` from the updated CMS. Retain the
   existing migration journal. The new migration adds `users.is_active` when
   missing on the v1.1.0 schema, `users.auth_version`, `users.access_revision`,
   `users.temporary_password`, `roles.access_revision`,
   `password_reset_tokens.auth_version`, and `access_audit`. Existing IDs,
   records, roles and membership relationships persist. The migration clears
   remember and recovery tokens.
3. Run `php vendor/bin/annabel seed` during the maintenance window. This
   required upgrade step initializes core data for the current schema. CMS
   v1.1.0 predates the site settings required by Admin. The seeders supply
   missing defaults and preserve existing settings, the home page, and
   canonical roles. The command can be repeated safely on this upgrade path.
4. Verify the canonical role and at least one eligible administrator, then
   verify a real sign-in. Use operator recovery if no eligible administrator
   exists. Review old powers and rotate credentials when their provenance is
   uncertain. Existing codes do not acquire new delegation permissions or
   automatic `admin.access`. Old sessions must authenticate again.
5. Reopen access after validating the new PHP code and its matching Admin and
   Setup assets. The S1 migration can resume when its own DDL exists
   without a journal record. An interruption inside older migrations needs
   the existing schema recovery or backup path. For rollback, restore code,
   configuration, and database together under maintenance.

Run the MySQL tests with `ANNABEL_S1_MYSQL_TEST=1` against a disposable server.
The suite creates and drops its own randomly named databases. Set
`ANNABEL_S1_MYSQL_HOST`, `ANNABEL_S1_MYSQL_PORT`, `ANNABEL_S1_MYSQL_USER`,
and `ANNABEL_S1_MYSQL_PASSWORD` for its connection. MySQL concurrency tests use
separate PHP processes and connections. The [security register](security-register.md#s1-delegated-user-and-role-administration)
tracks release acceptance.

## S1 acceptance record

S1 closed on 2026-11-29 for a single CMS server with MySQL 8.4.9/InnoDB and
synthetic users. The local candidate archive has SHA-256
`7f3d27e1d0cf8bdc23b7d6075953be379a7a8d3979a35980166200f7b0d1c39c`.

| Check | Evidence |
| --- | --- |
| Build and install | A second clean npm build produced byte-identical Admin and Setup assets. The extracted archive installed 46 published production Composer packages from the lockfile, with no path or development packages. A clean MySQL install and Admin sign-in passed. |
| Upgrade from `cms/v1.1.0` | The upgrade was repeated on a fresh legacy schema. `migrate` completed and recorded the S1 migration before `seed`. Admin required the site settings row supplied by the core seeder. The login page returned `200` after `seed`. A second run preserved existing settings, the legacy home page, users, and role memberships. A browser sign-in worked with the upgraded administrator. |
| Built Admin | User and role edits, delegation, permission changes, system membership, password confirmation, session and `admin.access` revocation, stale revisions, and `401`, `403`, `409`, `422` handling passed. Role assignments survived profile edits, including scheduled seconds. Read-only states, keyboard focus, light and dark themes, and layouts at 390 and 768 px were checked. |
| Credential lifecycle | In the browser, a superadministrator set a temporary password. The next sign-in opened the mandatory change form. The replacement returned to sign-in and the new password restored Dashboard and Pages. The original password returned `401`. In the MySQL HTTP test, the superseded temporary password returned `401`, the prior session and reset token were invalidated, and `auth_version` advanced `1 → 2 → 3`. |
| Runtime and audit consistency | The browser test account retained its two role assignments. MySQL recorded `temporary_password = 0`, `auth_version = 3`, a cleared remember token, and zero reset tokens. The audit recorded one `user.temporary_password` by the administrator and one `user.password_change` by the target account, both without credential data. |
| Security regressions | CMS PHPUnit passed 79 tests with 284 assertions, including real MySQL cases for direct API denial, delegation, audit rollback, module permission transitions, operator recovery, and concurrent protection of the last superadministrator. Static analysis, formatting, architecture, API contract and snapshot, and release packaging checks passed. |

The [S2–S6 production gates](security-register.md#s2-authority-and-recovery-during-initial-setup)
remain open for the release deployment.
