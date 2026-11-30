<!doctype html>
<html lang="en">
<head>
    <title>{{ $value }}</title>
    <?= $tags['head'] ?? '' ?>
</head>
<body>
    <h1 class="s3-demo" data-s3-demo>{{ $value }}</h1>
    <div data-annabel-form-enhancement>
        <label for="demo-confirm">Confirm</label>
        <cm-checkbox id="demo-confirm" name="confirmed"></cm-checkbox>
    </div>
    <?= $tags['body'] ?? '' ?>
</body>
</html>
