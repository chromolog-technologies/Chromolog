<?php

declare(strict_types=1);

/**
 * Admin: review, approve and cancel social media posts. The posts arrive from the Mac (social.php, "submit")
 * and are published by social-cron.php; the rules live in src/social.php.
 *
 * @var Router $router
 */

$router->add('GET', 'social/posts', [ROLE_ADMIN], fn () => ['items' => social_packages()]);

// Asks each network, so it can take a few seconds.
$router->add('GET', 'social/pages', [ROLE_ADMIN], fn () => ['pages' => array_map(
    fn ($page) => ['page' => $page, 'name' => SOCIAL_PAGES[$page]['name'], 'connected' => social_has_token($page), 'problem' => social_problem($page)],
    array_keys(SOCIAL_PAGES)
)]);

$router->add('GET', 'social/insights', [ROLE_ADMIN], fn () => social_insights_saved(query('fresh') === '1'));

$router->add('GET', 'social/posts/{package}', [ROLE_ADMIN], fn ($p) => ['post' => social_package_view($p['package'])]);

$router->add('GET', 'social/posts/{package}/media/{page}/{file}', [ROLE_ADMIN], fn ($p) => social_preview($p['package'], $p['page'], $p['file']));

$router->add('POST', 'social/posts/{package}/approve', [ROLE_ADMIN], function ($p) {
    $user = current_user();
    $done = social_approve($p['package'], (string) (body()['code'] ?? ''), !empty(body()['late']), $user['name']);
    security_event('social_approved', (int) $user['id'], $p['package']);
    return $done + ['post' => social_package_view($p['package'])];
});

$router->add('POST', 'social/posts/{package}/changes', [ROLE_ADMIN], function ($p) {
    $user = current_user();
    social_request_changes($p['package'], (string) (body()['note'] ?? ''), $user['name']);
    return ['post' => social_package_view($p['package'])];
});

$router->add('POST', 'social/posts/{package}/cancel', [ROLE_ADMIN], function ($p) {
    $page = enum_in(body(), 'page', array_keys(SOCIAL_PAGES)) ?? throw new ApiError('Choose a page.', 422);
    social_cancel("{$p['package']}-{$page}");
    security_event('social_cancelled', (int) current_user()['id'], "{$p['package']}-{$page}");
    return ['post' => social_package_view($p['package'])];
});
