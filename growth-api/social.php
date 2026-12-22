<?php

declare(strict_types=1);

/**
 * Receives approved posts from the Mac (social-media/kit/publish.mjs) and serves their media to
 * the social networks. Every request needs the X-Social-Key header, except the media files themselves,
 * whose addresses are random. The timer (social-cron.php) does the posting.
 */

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/mailer.php';
require __DIR__ . '/src/social.php';

header('X-Content-Type-Options: nosniff');

if (isset($_GET['media'])) {
    social_serve((string) $_GET['media'], (string) ($_GET['key'] ?? ''), (string) ($_GET['name'] ?? ''));
}

header('Cache-Control: no-store');
$hash = strtolower(trim((string) (config()['social_key_hash'] ?? '')));
if (!preg_match('/^[0-9a-f]{64}$/D', $hash)) {
    json_response(['error' => "The website is not set up for posting yet: config.php has no 'social_key_hash'."], 503);
}
if (!hash_equals($hash, hash('sha256', (string) ($_SERVER['HTTP_X_SOCIAL_KEY'] ?? '')))) {
    json_response(['error' => 'The posting key does not match the one on the website.'], 401);
}

try {
    $write = in_array($_SERVER['REQUEST_METHOD'] ?? '', ['POST', 'PUT'], true);
    $id = (string) ($_GET['id'] ?? '');
    json_response(match ([$write, (string) ($_GET['do'] ?? '')]) {
        [false, 'check'] => ['pages' => array_map('social_problem', array_combine(array_keys(SOCIAL_PAGES), array_keys(SOCIAL_PAGES)))],
        [false, 'status'] => social_show($id),
        [false, 'insights'] => social_insights(),
        [true, 'upload'] => social_receive($id, (string) ($_GET['name'] ?? '')),
        [true, 'schedule'] => social_schedule((array) json_decode((string) file_get_contents('php://input'), true)),
        [true, 'submit'] => social_submit((array) json_decode((string) file_get_contents('php://input'), true)),
        [true, 'cancel'] => social_cancel($id),
        default => throw new SocialError('Unknown request.', 404),
    });
} catch (SocialError $e) {
    json_response(['error' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log('Chromolog social: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    json_response(['error' => 'Something went wrong on the website.'], 500);
}
