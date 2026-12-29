<?php

declare(strict_types=1);

/**
 * @var string $title
 * @var string $csrfToken
 * @var string $content a sablon már kész HTML-kimenete
 * @var string $template a sablon neve; a hozzá tartozó modul az assets/js alatt ugyanezen a néven van
 * @var Closure(string): string $asset
 * @var App\Domain\User\CurrentUser|null $currentUser csak bejelentkezve
 * @var string|null $home csak a hibaoldalon
 */
$isMobile = str_starts_with($template, 'mobile/') || ($home ?? '') === '/m';
$surface = $isMobile ? 'mobile' : 'desktop';
$user = ($currentUser ?? null)?->user;
// Az ideiglenes jelszó cseréjéig más oldal nem érhető el, ezért hivatkozás sincs rá.
$isLimited = $user?->hasTemporaryPassword() ?? true;
$menu = $isLimited ? [] : array_filter(
    (require __DIR__ . '/menu.php')[$surface],
    static fn (array $item): bool => $currentUser->actor->canAny(...$item['permissions']),
);
?>
<!DOCTYPE html>
<html lang="hu">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e($csrfToken) ?>">
    <title><?= e($title) ?> – Raktári nyilvántartó</title>
    <link rel="icon" type="image/svg+xml" href="<?= e($asset('img/logo.svg')) ?>">
    <link rel="stylesheet" href="<?= e($asset('css/base.css')) ?>">
    <link rel="stylesheet" href="<?= e($asset("css/{$surface}.css")) ?>">
<?php if ($template !== 'error'): ?>
    <script type="module" src="<?= e($asset("js/{$template}.js")) ?>"></script>
<?php endif; ?>
</head>
<body data-surface="<?= e($surface) ?>"<?php if ($user !== null): ?> data-user-id="<?= e($user->id) ?>" data-username="<?= e($user->username) ?>"<?php endif; ?>>
<a class="skip-link" href="#content">Ugrás a tartalomra</a>
<header class="page-header">
<?php if ($isLimited): ?>
    <span class="brand">Raktári nyilvántartó</span>
<?php else: ?>
    <a class="brand" href="<?= $isMobile ? '/m' : '/' ?>">Raktári nyilvántartó</a>
<?php endif; ?>
<?php if ($user !== null && $isMobile): ?>
    <span class="account-name"><span class="visually-hidden">Bejelentkezve: </span><?= e($user->displayName) ?></span>
<?php elseif ($user !== null): ?>
<?php if ($menu !== []): ?>
    <nav class="main-nav" aria-label="Főmenü">
<?php foreach ($menu as $item): ?>
        <a href="<?= e($item['path']) ?>"<?= $template === ($item['template'] ?? 'desktop' . $item['path']) ? ' aria-current="page"' : '' ?>><?= e($item['label']) ?></a>
<?php endforeach; ?>
    </nav>
<?php endif; ?>
    <div class="account">
        <span class="account-name"><?= e($user->displayName) ?></span>
<?php if (!$isLimited): ?>
        <a href="/password">Jelszócsere</a>
<?php endif; ?>
        <button type="button" class="button-plain" data-logout data-needs-js disabled>Kilépés</button>
    </div>
<?php endif; ?>
</header>
<main id="content" tabindex="-1">
    <h1><?= e($title) ?></h1>
    <noscript><p class="message message-error">A felület használatához engedélyezni kell a JavaScriptet a böngészőben.</p></noscript>
    <div id="page-message" role="status"></div>
<?= $content ?>
</main>
</body>
</html>
