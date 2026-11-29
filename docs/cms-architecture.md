# Annabel CMS Architecture

This page describes the current implementation. The
[architecture baseline](cms/architecture-baseline.md) records the approved
direction for future work.

- [Architecture audit, 28 November 2026](cms/architecture-audit-2026-11-28.md)
- [Security register](cms/security-register.md)
- [Technical debt register](cms/technical-debt-register.md)
- [Standards registry](cms/standards-registry.md)
- [Development roadmap](cms/development-roadmap.md)

## Module Lifecycle

Every directory under `applications/annabel-cms/app/Modules` must contain a
`module.php` manifest. The module manager performs the following deterministic
lifecycle:

1. Discover modules, load their PHP manifests, and validate the returned data.
2. Apply explicit exclusions and admit non-system modules with a verified
   enabled installation record.
3. Resolve and sort dependencies.
4. Register database paths and view namespaces.
5. Register service providers and routes.
6. Boot service providers.

See [S3 in the security register](cms/security-register.md#s3-module-discovery-and-registry-failure)
for discovery and registry failure behavior.

A minimal manifest:

```php
<?php

return [
    'name' => 'Example',
    'version' => '1.0.0',
    'dependencies' => ['Core'],
    'provider' => ExampleModuleServiceProvider::class,
    'routes' => 'routes/web.php',
    'views' => 'views',
    'assets' => [],
    'permissions' => [
        [
            'code' => 'example.manage',
            'name' => 'Manage examples',
            'category' => 'Examples',
            'sort_order' => 100,
            'delegation' => 'delegable',
        ],
    ],
];
```

Modules may depend on another module's public contracts. They should not depend
on its controllers, persistence models, or concrete services.

## Authentication and Authorization Boundary

The Auth module publishes `AuthenticatorInterface`, `UserSessionInterface`,
`AuthorizationInterface`, and the immutable `AuthenticatedUser` identity
object. Admin depends on those contracts. The Auth module remains responsible
for users, roles, permission assignments, password verification, and session
persistence.

Permission definitions belong to the module that owns the protected operation
and are declared in its manifest. Role assignments store the stable permission
code, so installing a module does not require editing or synchronizing a
central Auth catalog.

Use `AuthorizationInterface::allows($user, $ability, $subject)` for global and
object-level checks. A module that owns an object policy registers it through
`PolicyRegistrarInterface`. CMS Auth resolves the reserved system role and
applies target and grant rules inside transactions. Admin routes require
`admin.access` along with their operation permission.

See [CMS authorization and privilege delegation](cms/authorization.md) for the
approved S1 model, module permission declarations, recovery, and the upgrade path.

## Frontend Assets

Frontend source and Vite configuration belong to the module. Built assets are
published to the shared `public` directory and resolved through Vite's hashed
manifest. A missing build produces an explicit operational error instead of PHP
warnings or stale filenames.

## Horizontal Scaling

File sessions are suitable for one application node. `SESSION_DRIVER=redis`
shares authentication and CSRF session state across nodes. Setup also uses a
local installation marker, so a multi-node deployment must account for that
state separately. See the [deployment decision](cms/architecture-baseline.md#open-decisions).

The default file driver stores data in `storage/sessions`. The container
entrypoint creates this directory for the PHP-FPM user. Do not share a global
`/tmp` session directory between root CLI processes and PHP-FPM workers.

Moving a module to an independent service additionally requires a versioned
network API and service discovery. Filesystem modularity alone does not create a
distributed system.
