<?php

declare(strict_types=1);

/**
 * Posts approved content to Chromolog's own Instagram account, on time, through Meta's official
 * API (Instagram API with Instagram Login). Used by social.php (web) and social-cron.php (timer).
 *
 * Everything is kept in files under chromolog-private/social/, never in the portal database:
 *   token.json            the access token as last refreshed, and when
 *   posts/<id>/post.json  caption, time and status; media files sit beside it until posted
 *
 * Statuses: scheduled → publishing → posted; or cancelled, failed, missed.
 */

const SOCIAL_MAX_FILE = 100 * 1024 * 1024;
const SOCIAL_CONTAINER_HOURS = 20;   // Instagram drops prepared posts after 24 hours
const SOCIAL_MISSED_AFTER = 3 * 3600; // too late to post without asking again
const SOCIAL_MAX_ATTEMPTS = 3;

/** An error whose message is safe to show (never contains the token). */
final class SocialError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly bool $unclear = false)
    {
        parent::__construct($message);
    }
}

function social_dir(string $sub = ''): string
{
    $dir = private_dir() . '/social' . ($sub === '' ? '' : "/{$sub}");
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new SocialError('The server cannot create its private social folder.', 500);
    }
    return $dir;
}

function social_write_json(string $path, array $data): void
{
    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (file_put_contents($tmp, $json) !== strlen($json) || !chmod($tmp, 0600) || !rename($tmp, $path)) {
        @unlink($tmp);
        throw new SocialError('The server could not save its records.', 500);
    }
}

function social_read_json(string $path): ?array
{
    return is_file($path) ? json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : null;
}

/** Run $fn while nothing else changes or publishes a post. */
function social_locked(callable $fn, int $waitSeconds = 10): mixed
{
    $h = fopen(social_dir() . '/lock', 'c');
    for ($i = 0; !flock($h, LOCK_EX | LOCK_NB); $i++) {
        if ($i >= $waitSeconds * 4) {
            fclose($h);
            throw new SocialError('A post is being published right now. Try again in a few minutes.', 409);
        }
        usleep(250000);
    }
    try {
        return $fn();
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

// ── Posts ────────────────────────────────────────────────────────────────────

function social_check_id(string $id): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}-[a-z0-9-]{1,80}$/D', $id)) {
        throw new SocialError('Unknown post name.');
    }
    return $id;
}

function social_post_dir(string $id): string
{
    return private_dir() . '/social/posts/' . social_check_id($id);
}

function social_load(string $id): ?array
{
    return social_read_json(social_post_dir($id) . '/post.json');
}

function social_save(array $post): array
{
    social_dir('posts/' . $post['id']);
    $post['updated_at'] = gmdate('c');
    social_write_json(social_post_dir($post['id']) . '/post.json', $post);
    return $post;
}

function social_delete_media(string $id): void
{
    foreach (glob(social_post_dir($id) . '/*.{jpg,mp4}', GLOB_BRACE) ?: [] as $f) {
        @unlink($f);
    }
}

/** What the approval tool may see. */
function social_public(array $post): array
{
    return array_intersect_key($post, array_flip(['id', 'code', 'kind', 'due_at', 'status', 'error', 'permalink', 'posted_at', 'media_id']))
        + ['ready' => !empty($post['container_ready'])];
}

// ── Instagram API ────────────────────────────────────────────────────────────

function social_token(): string
{
    $seed = trim((string) (config()['instagram_token'] ?? ''));
    if ($seed === '') {
        throw new SocialError("Instagram is not connected yet: config.php has no 'instagram_token'.", 503);
    }
    $path = social_dir() . '/token.json';
    $saved = social_read_json($path);
    // A new token pasted into config.php replaces the saved one.
    if (!$saved || !hash_equals($saved['seed'], hash('sha256', $seed))) {
        $saved = ['seed' => hash('sha256', $seed), 'token' => $seed, 'since' => time(), 'expires' => null];
        social_write_json($path, $saved);
    }
    return $saved['token'];
}

/** @return array decoded JSON */
function instagram(string $method, string $path, array $params = []): array
{
    $url = rtrim(config()['instagram_api'] ?? 'https://graph.instagram.com', '/');
    $url .= $path === '/refresh_access_token' ? $path : '/' . (config()['instagram_api_version'] ?? 'v27.0') . $path;
    $headers = ['Accept: application/json'];
    if ($path === '/refresh_access_token') {
        $params['access_token'] = social_token(); // this call takes it only as a parameter
    } else {
        $headers[] = 'Authorization: Bearer ' . social_token();
    }
    $ch = curl_init($method === 'GET' && $params ? $url . '?' . http_build_query($params) : $url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 90, CURLOPT_FOLLOWLOCATION => false]);
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false) {
        throw new SocialError('No answer from Instagram.', 502, true);
    }
    $json = json_decode((string) $body, true);
    if ($status >= 400 || !is_array($json) || isset($json['error'])) {
        $e = is_array($json) ? ($json['error'] ?? []) : [];
        $msg = $e['error_user_msg'] ?? $e['message'] ?? 'no details';
        throw new SocialError("Instagram answered {$status}: {$msg}" . (isset($e['code']) ? " (code {$e['code']})" : ''), 502, $status >= 500 || !empty($e['is_transient']));
    }
    return $json;
}

/** The connected account. Refuses any account other than Chromolog's. */
function instagram_account(): array
{
    $me = instagram('GET', '/me', ['fields' => 'user_id,username']);
    $me = $me['data'][0] ?? $me;
    $want = config()['instagram_username'] ?? 'chromologtechnologies';
    if (strcasecmp((string) ($me['username'] ?? ''), $want) !== 0 || empty($me['user_id'])) {
        throw new SocialError("The Instagram token belongs to a different account, not {$want}. Nothing will be posted.", 409);
    }
    return $me;
}

function social_media_url(array $post, string $name): string
{
    $base = rtrim(config()['social_media_base'] ?? 'https://chromologtechnologies.com/api/ai', '/');
    return "{$base}/m/{$post['id']}/{$post['media_key']}/{$name}";
}

/** Hand the media to Instagram, which checks and prepares it. Nothing is visible on the account yet. */
function social_prepare(array $post): array
{
    $me = instagram_account();
    $create = fn (array $p): string => (string) (instagram('POST', "/{$me['user_id']}/media", $p)['id'] ?? throw new SocialError('Instagram did not return an id.', 502, true));
    $shared = ['caption' => $post['caption'], 'is_ai_generated' => true];
    if ($post['kind'] === 'reel') {
        $params = $shared + ['media_type' => 'REELS', 'video_url' => social_media_url($post, $post['files'][0]), 'share_to_feed' => true];
        if (!empty($post['cover'])) {
            $params['cover_url'] = social_media_url($post, $post['cover']);
        }
    } elseif (count($post['files']) === 1) {
        $params = $shared + ['image_url' => social_media_url($post, $post['files'][0])];
    } else {
        $children = array_map(fn ($f) => $create(['image_url' => social_media_url($post, $f), 'is_carousel_item' => true]), $post['files']);
        foreach ($children as $child) {
            social_wait($child, 60);
        }
        $params = $shared + ['media_type' => 'CAROUSEL', 'children' => implode(',', $children)];
    }
    $post['container'] = $create($params);
    $post['container_at'] = time();
    $post['container_ready'] = false;
    return social_save($post);
}

function social_container_status(string $container): string
{
    return (string) (instagram('GET', "/{$container}", ['fields' => 'status_code'])['status_code'] ?? '');
}

/** Wait until Instagram has finished checking a file. False when it needs more time. */
function social_wait(string $container, int $seconds): bool
{
    $end = time() + $seconds;
    while (true) {
        $s = social_container_status($container);
        if ($s === 'FINISHED' || $s === 'PUBLISHED') {
            return true;
        }
        if ($s === 'ERROR' || $s === 'EXPIRED') {
            throw new SocialError("Instagram could not use the file ({$s}).", 424);
        }
        if (time() >= $end) {
            return false;
        }
        sleep((int) (config()['social_poll_seconds'] ?? 5));
    }
}

function social_mark_posted(array $post, ?string $mediaId): array
{
    if ($mediaId === null) {
        // Posted, but the answer got lost: find it by its caption.
        foreach (instagram('GET', '/' . instagram_account()['user_id'] . '/media', ['fields' => 'id,caption', 'limit' => 10])['data'] ?? [] as $m) {
            if (trim((string) ($m['caption'] ?? '')) === trim($post['caption'])) {
                $mediaId = (string) $m['id'];
                break;
            }
        }
    }
    $post = social_save(['status' => 'posted', 'media_id' => $mediaId, 'posted_at' => gmdate('c'), 'error' => null] + $post);
    social_delete_media($post['id']);
    if ($mediaId !== null) {
        try {
            $post = social_save(['permalink' => instagram('GET', "/{$mediaId}", ['fields' => 'permalink'])['permalink'] ?? null] + $post);
        } catch (SocialError) {
            // The link is a nicety; the post itself is out.
        }
    }
    return $post;
}

/** Publish one due post. Never publishes the same post twice: Instagram's own record decides. */
function social_publish(array $post): array
{
    if ($post['status'] === 'publishing') {
        // An earlier try was cut off. A prepared post can only be published once, so ask Instagram.
        if (social_container_status($post['container']) === 'PUBLISHED') {
            return social_mark_posted($post, null);
        }
    } elseif (empty($post['container']) || time() - $post['container_at'] > SOCIAL_CONTAINER_HOURS * 3600) {
        $post = social_prepare($post);
    }
    $me = instagram_account();
    if (!social_wait($post['container'], 240)) {
        throw new SocialError('Instagram is still preparing the file.', 502, true);
    }
    $post = social_save(['status' => 'publishing'] + $post);
    try {
        $id = instagram('POST', "/{$me['user_id']}/media_publish", ['creation_id' => $post['container']])['id'] ?? null;
    } catch (SocialError $e) {
        if (!$e->unclear) {
            // A clear refusal. Confirm before anything is retried.
            if (social_container_status($post['container']) === 'PUBLISHED') {
                return social_mark_posted($post, null);
            }
            social_save(['status' => 'scheduled'] + $post);
        }
        throw $e;
    }
    return social_mark_posted($post, $id === null ? null : (string) $id);
}

function social_alert(string $subject, string $body): void
{
    if (!send_team_email($subject, $body)) {
        error_log("Chromolog social: {$subject}");
    }
}

/** Called by the timer every five minutes. */
function social_run(): array
{
    return social_locked(function () {
        $log = [];
        social_write_json(social_dir() . '/timer.json', ['last_run' => time()]);
        foreach (glob(social_dir('posts') . '/*/post.json') ?: [] as $file) {
            $post = social_read_json($file);
            $due = strtotime($post['due_at']);
            if (!in_array($post['status'], ['scheduled', 'publishing'], true)) {
                if (time() - strtotime($post['updated_at']) > 7 * 86400) {
                    social_delete_media($post['id']);
                }
                continue;
            }
            if ($due > time() + 1800) {
                continue;
            }
            try {
                if ($due > time()) {
                    // Coming up: have it prepared in good time, so it goes out on the minute.
                    if (empty($post['container']) || time() - $post['container_at'] > SOCIAL_CONTAINER_HOURS * 3600) {
                        $post = social_prepare($post);
                    }
                    continue;
                }
                if ($post['status'] === 'scheduled' && time() - $due > SOCIAL_MISSED_AFTER) {
                    $post = social_save(['status' => 'missed', 'error' => 'The time passed while the server could not post.'] + $post);
                    social_alert("Instagram post missed: {$post['id']}", "The planned time passed by more than 3 hours, so it was not posted. Approve it again to post it now.");
                } else {
                    $post = social_publish($post);
                }
                $log[$post['id']] = $post['status'];
            } catch (Throwable $e) {
                $post = social_load($post['id']);
                $msg = $e instanceof SocialError ? $e->getMessage() : 'Unexpected server error.';
                if (!$e instanceof SocialError) {
                    error_log('Chromolog social: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                }
                $post = ['error' => $msg, 'attempts' => ($post['attempts'] ?? 0) + ($due <= time() ? 1 : 0)] + $post;
                // A rejected file has to be prepared again. Otherwise keep the prepared post: it can
                // only be published once, so retrying with it can never post twice.
                if ($post['status'] === 'scheduled' && $e instanceof SocialError && $e->status === 424) {
                    $post['container'] = null;
                }
                if ( $post['attempts'] >= SOCIAL_MAX_ATTEMPTS) {
                    $unsure = $post['status'] === 'publishing';
                    $post['status'] = 'failed';
                    $post['unsure'] = $unsure;
                    social_alert("Instagram post failed: {$post['id']}", $msg . "\n\n" . ($unsure
                        ? 'Instagram did not confirm it. Look at the Instagram page before posting it again.'
                        : 'It was not posted. Post it by hand, or fix the problem and approve it again.'));
                }
                social_save($post);
                $log[$post['id']] = "{$post['status']}: {$msg}";
            }
        }
        if ($r = social_refresh_token()) {
            $log['token'] = $r;
        }
        return $log;
    }, 1);
}

/** The token lasts 60 days. Renew it weekly, so there is time to notice a problem. */
function social_refresh_token(): ?string
{
    if (trim((string) (config()['instagram_token'] ?? '')) === '') {
        return null;
    }
    social_token();
    $path = social_dir() . '/token.json';
    $t = social_read_json($path);
    $age = time() - $t['since'];
    // Instagram renews only tokens older than a day. Until the first renewal its age is unknown, so try early.
    if ($age < ($t['expires'] === null ? 2 : 7) * 86400 || time() - ($t['tried'] ?? 0) < 43200) {
        return null;
    }
    try {
        $r = instagram('GET', '/refresh_access_token', ['grant_type' => 'ig_refresh_token']);
        if (empty($r['access_token'])) {
            throw new SocialError('Instagram did not return a new token.', 502);
        }
        social_write_json($path, ['seed' => $t['seed'], 'token' => $r['access_token'], 'since' => time(), 'expires' => time() + (int) ($r['expires_in'] ?? 60 * 86400)]);
        return 'renewed';
    } catch (SocialError $e) {
        social_write_json($path, ['tried' => time()] + $t);
        if ($age > 14 * 86400 || $t['expires'] === null) {
            social_alert('Instagram access could not be renewed', $e->getMessage() . "\n\nIf this repeats, create a new token in the Meta app and put it in config.php.");
        }
        return 'not renewed: ' . $e->getMessage();
    }
}

// ── Requests from the approval tool ──────────────────────────────────────────

function social_status_summary(): array
{
    $timer = social_read_json(social_dir() . '/timer.json')['last_run'] ?? 0;
    $out = ['timer_ok' => time() - $timer < 900, 'timer_last_run' => $timer ? gmdate('c', $timer) : null];
    try {
        $out += ['connected' => true, 'account' => instagram_account()['username']];
        $exp = social_read_json(social_dir() . '/token.json')['expires'] ?? null;
        $out['token_expires'] = $exp ? gmdate('c', $exp) : null;
    } catch (SocialError $e) {
        $out += ['connected' => false, 'problem' => $e->getMessage()];
    }
    return $out;
}

/** A post may be replaced unless it is waiting, going out, out, or possibly out. */
function social_guard_replace(string $id): void
{
    $old = social_load($id);
    if ($old && (in_array($old['status'], ['scheduled', 'publishing', 'posted'], true) || !empty($old['unsure']))) {
        throw new SocialError(!empty($old['unsure']) ? 'Instagram never confirmed the earlier try. Check the page by hand; this post will not be sent again.' : "This post is already {$old['status']}.", 409);
    }
}

function social_receive(string $id, string $name): array
{
    if (!preg_match('/^[a-z0-9]{1,20}\.(jpg|mp4)$/D', $name)) {
        throw new SocialError('Only .jpg and .mp4 files are accepted.');
    }
    return social_locked(function () use ($id, $name) {
        social_guard_replace($id);
        $path = social_dir('posts/' . social_check_id($id)) . "/{$name}";
        $in = fopen('php://input', 'rb');
        $out = fopen($path, 'wb');
        $size = stream_copy_to_stream($in, $out, SOCIAL_MAX_FILE + 1);
        fclose($out);
        $head = (string) file_get_contents($path, false, null, 0, 12);
        $valid = str_ends_with($name, '.jpg') ? str_starts_with($head, "\xFF\xD8\xFF") : substr($head, 4, 4) === 'ftyp';
        if (!$size || $size > SOCIAL_MAX_FILE || !$valid) {
            @unlink($path);
            throw new SocialError("{$name} did not arrive as a valid picture or video.");
        }
        return ['name' => $name, 'sha256' => hash_file('sha256', $path)];
    });
}

function social_schedule(array $in): array
{
    $id = social_check_id((string) ($in['id'] ?? ''));
    $caption = trim((string) ($in['caption'] ?? ''));
    $due = strtotime((string) ($in['due_at'] ?? ''));
    $kind = $in['kind'] ?? '';
    $files = $in['files'] ?? [];
    $cover = $in['cover'] ?? null;
    if ($caption === '' || mb_strlen($caption) > 2200 || !preg_match('/^[0-9a-f]{8}$/D', (string) ($in['code'] ?? ''))) {
        throw new SocialError('The caption or approval code is missing or not valid.');
    }
    if (!$due || $due < time() - 300 || $due > time() + 7 * 86400) {
        throw new SocialError('The time must be within the next 7 days.');
    }
    $names = is_array($files) ? array_column($files, 'name') : [];
    $ext = $kind === 'reel' ? 'mp4' : 'jpg';
    if (!in_array($kind, ['reel', 'post'], true) || !$names || count($names) > ($kind === 'reel' ? 1 : 10) || array_filter($names, fn ($n) => !str_ends_with((string) $n, ".{$ext}"))) {
        throw new SocialError('The files do not match the kind of post.');
    }
    $out = social_status_summary();
    if (!$out['connected']) {
        throw new SocialError($out['problem'], 503);
    }
    if (!$out['timer_ok']) {
        throw new SocialError('The posting timer (cron job) is not running on the website, so the post would not go out.', 503);
    }
    return social_locked(function () use ($id, $caption, $due, $kind, $files, $names, $cover, $in) {
        social_guard_replace($id);
        foreach (array_merge($files, $cover ? [$cover] : []) as $f) {
            $path = social_post_dir($id) . '/' . basename((string) $f['name']);
            if (!is_file($path) || !hash_equals(hash_file('sha256', $path), (string) $f['sha256'])) {
                throw new SocialError("{$f['name']} is missing or differs from the approved file.");
            }
        }
        $post = social_save([
            'id' => $id, 'code' => $in['code'], 'kind' => $kind, 'caption' => $caption, 'files' => $names, 'cover' => $cover['name'] ?? null,
            'due_at' => gmdate('c', $due), 'status' => 'cancelled', 'media_key' => bin2hex(random_bytes(16)), 'attempts' => 0, 'created_at' => gmdate('c'),
        ]);
        // Let Instagram check the files now, so a problem shows up tonight and not at posting time.
        $post = social_prepare($post);
        return social_public(social_save(['status' => 'scheduled'] + $post));
    });
}

function social_show(string $id): array
{
    $post = social_load($id) ?? throw new SocialError('No such post on the website.', 404);
    if ($post['status'] === 'scheduled' && empty($post['container_ready']) && !empty($post['container'])) {
        $s = social_container_status($post['container']);
        if ($s === 'ERROR') {
            return ['error' => 'Instagram could not use the file.'] + social_public($post);
        }
        return ['ready' => $s === 'FINISHED'] + social_public($post);
    }
    return social_public($post);
}

function social_cancel(string $id): array
{
    return social_locked(function () use ($id) {
        $post = social_load($id) ?? throw new SocialError('No such post on the website.', 404);
        if ($post['status'] !== 'scheduled') {
            throw new SocialError("It cannot be cancelled: it is {$post['status']}.", 409);
        }
        social_delete_media($id);
        return social_public(social_save(['status' => 'cancelled', 'container' => null] + $post));
    });
}

/** Numbers for the account's latest posts, however they were posted. */
function social_insights(): array
{
    $me = instagram_account();
    $posts = instagram('GET', "/{$me['user_id']}/media", ['fields' => 'id,caption,media_type,permalink,timestamp,like_count,comments_count', 'limit' => 12])['data'] ?? [];
    $problem = null;
    foreach ($posts as &$p) {
        $p['caption'] = mb_strimwidth(strtok((string) ($p['caption'] ?? ''), "\n") ?: '', 0, 90, '…');
        $groups = ['views,reach,saved,shares'];
        if ($p['media_type'] === 'VIDEO') {
            $groups[] = 'ig_reels_avg_watch_time,reels_skip_rate';
        }
        foreach ($groups as $g) {
            try {
                foreach (instagram('GET', "/{$p['id']}/insights", ['metric' => $g])['data'] ?? [] as $m) {
                    $p[$m['name']] = $m['total_value']['value'] ?? $m['values'][0]['value'] ?? null;
                }
            } catch (SocialError $e) {
                $problem = $e->getMessage();
            }
        }
        unset($p['id']);
    }
    unset($p);
    $profile = instagram('GET', '/me', ['fields' => 'followers_count,media_count']);
    return ['followers' => ($profile['data'][0] ?? $profile)['followers_count'] ?? null, 'posts' => $posts, 'problem' => $problem];
}

/** Serve one media file to Instagram. The address contains a random key and works only while the post waits. */
function social_serve(string $id, string $key, string $name): never
{
    $post = preg_match('/^\d{4}-\d{2}-\d{2}-[a-z0-9-]{1,80}$/D', $id) ? social_load($id) : null;
    $path = $post ? social_post_dir($id) . '/' . $name : '';
    if (!$post || !hash_equals($post['media_key'], $key) || !in_array($name, array_merge($post['files'], [$post['cover']]), true) || !is_file($path)) {
        http_response_code(404);
        exit;
    }
    $size = filesize($path);
    [$from, $to] = [0, $size - 1];
    if (preg_match('/^bytes=(\d*)-(\d*)$/D', $_SERVER['HTTP_RANGE'] ?? '', $m) && ($m[1] !== '' || $m[2] !== '')) {
        $from = $m[1] === '' ? max(0, $size - (int) $m[2]) : (int) $m[1];
        $to = $m[1] === '' || $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($from > $to) {
            http_response_code(416);
            header("Content-Range: bytes */{$size}");
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes {$from}-{$to}/{$size}");
    }
    header('Content-Type: ' . (str_ends_with($name, '.mp4') ? 'video/mp4' : 'image/jpeg'));
    header('Content-Length: ' . ($to - $from + 1));
    header('Accept-Ranges: bytes');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
        while (ob_get_level()) {
            ob_end_clean();
        }
        $h = fopen($path, 'rb');
        fseek($h, $from);
        stream_copy_to_stream($h, fopen('php://output', 'wb'), $to - $from + 1);
    }
    exit;
}
