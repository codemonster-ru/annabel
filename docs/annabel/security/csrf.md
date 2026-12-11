---
title: "CSRF protection"
description: "Protecting state-changing web requests"
order: 3
---

# CSRF protection

CSRF protection verifies that state-changing web requests include a valid token.

## Form token

Include a token in every state-changing HTML form handled by CSRF-protected
routes.

```php
<?= csrf_field() ?>
```

## Configuration

Configure CSRF behavior in `config/security.php`.

Common options include enabling the middleware, adding it to the kernel,
verifying JSON requests, and choosing the input key.

```php
'csrf' => [
    'enabled' => true,
    'add_to_kernel' => true,
    'verify_json' => true,
    'input_key' => '_token',
    'except_methods' => ['GET', 'HEAD', 'OPTIONS'],
    'except' => ['api/*'],
],
```

`except_methods` are treated as safe methods and are not verified. Use `except`
for URI patterns that should bypass CSRF verification.

State-changing requests that expect JSON still need a token on protected routes.
Send it in `X-CSRF-TOKEN` for clients without a form field. Keep explicit path
exceptions limited to routes that do not authenticate with session cookies.

An existing `SECURITY_CSRF_VERIFY_JSON=false` setting keeps its previous
behavior. Set it to `true` for applications that accept session cookies on
protected routes.
