# Deploy and recover public themes

## Qualify the release

Prepare the existing qualified CMS profile, with HTTPS, MySQL/InnoDB,
PHP-FPM, separate worker/operator UIDs, private executable storage and
protected release and asset roots. A release uses one pinned ANN-003
generation. Keep the previous release and generation on independent
recoverable storage. Select System before removing an active optional
theme. Additive theme tables are retained for recovery.

Place a reviewed optional theme directory under the operator-owned
`theme-artifacts/candidates/HANDLE` of the prospective immutable release.
Ensure the directory has only reviewed, prebuilt files. On macOS exclude
filesystem metadata sidecars when transferring a directory. Independently
verify the expected tree digest. Approval of executable bytes takes place on the operator channel.

```sh
php bin/themes inspect HANDLE
php bin/themes admit HANDLE EXPECTED_SHA256
generation=$(php bin/assets publish "$CMS_ASSET_STORE")
php bin/assets check "$CMS_ASSET_STORE" "$generation"
php bin/assets activate "$CMS_ASSET_STORE" "$generation" "$CMS_ORIGIN"
```

Publication pins one exact version of each admitted ID. Artifacts and
admission history are separate from the CMS distribution. Keep their
verified archives along with the release and asset backup.

Under maintenance set the exact new generation, apply the additive
migrations and run `php bin/themes reconcile` with the corresponding
protected deployment configuration. Fresh Web/CLI Setup initializes
System after operator authorization. On a Stage 5 upgrade reconciliation
initializes System. On a later rollout the command keeps the matching
identity and preserves compatible snapshots. Resolve reported incompatible
settings under maintenance. Follow the existing ingress drain, installed
state, fresh private cache, OPcache restart, HTTPS verification and
readiness sequence. Keep earlier static URLs available for ANN-003
retention.

Use the [Stage 6 local performance limits](asset-management-standard.md#performance-qualification)
for a local qualification. Record readiness after FPM starts listening and
measure the first request after a full FPM restart separately. Qualify a
commercial host on its intended topology and ingress.

## Operate from Admin

Use **Appearance → Themes** to examine exact versions and availability.
Authorized users can save, reset or restore a prior settings revision.
Permanent superadministrators confirm their password before activating
a theme or returning to System. A same-generation change takes effect
after the database commit and leaves in-flight responses on their own
pinned tuple. Resolve stale revisions by reloading the screen. Preview
does not change the active selection.

## Enable the separate Preview origin

Leave `CMS_PREVIEW_ORIGIN` unset in the standard profile. To enable Preview,
configure a separate HTTPS hostname and verify it explicitly. A
separate schemeful site is preferred. A sibling hostname remains
same-site in browsers, so enforce Origin and CSRF independently of
SameSite. Keep Admin cookies host-only and deny the Admin and Setup paths
on Preview. Keep CORS closed on Admin. Route dedicated `/preview` paths
on the Preview hostname to `public/preview.php` and reject that entry point
on the CMS hostname. Route the verified public asset subsets, such as
`themes/`, `ui/` and `core/`, through the same immutable generation alias.
Omit Admin/Setup asset directories from this host. Verify HTTPS, TLS host
authority, content hashes and asset responses independently at Preview.

The Admin reservation returns a no-store handoff form. The Admin
transfer document uses origin-only referrer policy so a browser POST
carries the exact Origin. The token is in the body. The Preview host's
response uses no-referrer and redirects to a clean path. No automatic
same-origin preview is available. Close the preview tab or visit
`/preview/exit` to revoke the session explicitly. Logs and reverse
proxies must omit incoming bodies and cookie values.

## Recover

For a damaged optional theme, use the authorized **Return to System
Theme** operation if the prepared registry, System and generation remain
healthy. For a damaged release or generation, drain traffic. Restore the
matching release, approved artifact roots, ready asset generation and
configuration under maintenance. Keep private state and new database
writes; only use a pre-cutover backup to return to the same quiescent
point. Reopen the site only after the approved rollback/restore checks.
For a paired database restore, preserve the database name, installation
journal, private installed state and MySQL server identity expected by the
S2 binding. Verify that match before opening ingress.
Theme settings rollback appends a snapshot and needs no database restore.
Emergency withdrawal is an explicit ANN-003 operator action and can
invalidate already-issued URLs.

Correlate a user's failure reference with the private log for theme
identity, entry and observed resolution boundaries. Source positions refer
to admitted artifact-relative template paths. Use the reported precision
to distinguish a mapped line from the nearest boundary. Keep absolute
runtime paths and exception messages outside the automatic diagnostic record.
