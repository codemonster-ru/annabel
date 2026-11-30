<?php
use Codemonster\Cms\Support\Assets\AssetRenderer;

/**
 * @var array<string, mixed> $boot
 * @var array{head: string, body: string} $assets
 */

$locale = ($boot['interfaceLocale'] ?? null) === 'ru' ? 'ru' : 'en';
$title = $locale === 'ru' ? 'Установка Annabel' : 'Install Annabel';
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
    <div id="setup-app" v-cloak></div>
    <script type="application/json" id="setup-boot"><?= AssetRenderer::bootJson($boot ?? []) ?></script>
    <?= $assets['body'] ?>
</body>

</html>
