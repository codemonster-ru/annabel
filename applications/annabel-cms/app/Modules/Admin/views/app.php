<?php
use Codemonster\Cms\Support\Assets\AssetRenderer;

/**
 * @var array{screen?: string, pageTitle?: string|null, siteName?: string} $boot
 * @var array{head: string, body: string} $assets
 */

$pageTitle = $boot['pageTitle'] ?? null;
$locale = ($boot['interfaceLocale'] ?? null) === 'ru' ? 'ru' : 'en';
$siteName = is_string($boot['siteName'] ?? null) && $boot['siteName'] !== ''
    ? $boot['siteName']
    : 'Annabel';
$title = is_string($pageTitle) && $pageTitle !== ''
    ? "{$pageTitle} | {$siteName}"
    : match ($boot['screen'] ?? null) {
        'login' => "Sign in | {$siteName}",
        'forgot-password' => "Reset password | {$siteName}",
        'reset-password' => "Choose new password | {$siteName}",
        'change-password' => "Change password | {$siteName}",
        'invitation' => "Accept invitation | {$siteName}",
        'verify-email' => "Confirm email address | {$siteName}",
        default => $siteName,
    };
?>
<!DOCTYPE html>
<html lang="<?= $locale ?>" data-cm-theme="system">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title>
    <?= $assets['head'] ?>
</head>

<body>
    <div id="admin-app" v-cloak></div>
    <script type="application/json" id="admin-boot"><?= AssetRenderer::bootJson($boot ?? []) ?></script>
    <?= $assets['body'] ?>
</body>

</html>
