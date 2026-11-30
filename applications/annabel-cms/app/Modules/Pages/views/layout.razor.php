<?php
use Codemonster\Cms\Support\Assets\AssetRenderer;

$assetPlan = ($asset_collector ?? null)?->freeze();
$assetRenderer = new AssetRenderer();
?>
<!DOCTYPE html>
<html lang="{{ $site->locale ?? 'en' }}" data-cm-theme="system">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ ($meta_title ?? $title ?? '') . ' | ' . ($site->site_name ?? '') }}</title>
    @if (trim((string) ($meta_description ?? '')) !== '')
        <meta name="description" content="{{ $meta_description }}">
    @endif
    <?php if ($assetPlan === null): ?>
    <link rel="stylesheet" href="/vendor/codemonster-ui/css/tokens/tokens.css">
    <link rel="stylesheet" href="/vendor/codemonster-ui/css/css/styles.css">
    <link rel="stylesheet" href="/css/pages.css">
    <?php else: ?>
        <?= $assetRenderer->head($assetPlan) ?>
    <?php endif; ?>
</head>

<body>
@yield('content')
<?php if ($assetPlan !== null): ?>
    <?= $assetRenderer->body($assetPlan) ?>
<?php endif; ?>
</body>

</html>
