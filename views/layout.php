<?php /** @var string $title @var string $csrfToken @var string $content a sablon már kész HTML-kimenete */ ?>
<!DOCTYPE html>
<html lang="hu">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrfToken) ?>">
    <title><?= e($title) ?></title>
</head>
<body>
<main>
    <h1><?= e($title) ?></h1>
<?= $content ?>
</main>
</body>
</html>
