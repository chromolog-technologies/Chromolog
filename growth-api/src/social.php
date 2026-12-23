<?php

declare(strict_types=1);

/**
 * Posts approved content to Chromolog's own pages, on time, through each network's official API:
 * Instagram, Facebook and Threads (Meta) and LinkedIn. Used by social.php (web) and
 * social-cron.php (timer).
 *
 * Everything is kept in files under chromolog-private/social/, never in the portal database:
 *   token-<page>.json     the access token as last refreshed, and when
 *   posts/<id>/post.json  caption, time and status; media files sit beside it until posted
 *                         (<id> is the post's folder name plus the network, one per network)
 *
 * Statuses: scheduled → publishing → posted; or cancelled, failed, missed.
 * Posts sent to the portal for approval start as review (or changes, when the admin asked for changes) and
 * become scheduled when approved, or manual when that page is not connected and a person posts it by hand.
 */

const SOCIAL_MAX_FILE = 100 * 1024 * 1024;
const SOCIAL_PREPARED_HOURS = 20;     // Meta drops prepared posts after 24 hours
const SOCIAL_MISSED_AFTER = 3 * 3600; // too late to post without asking again
const SOCIAL_MAX_ATTEMPTS = 3;

/** The only pages this ever posts to. "account" must match what the token belongs to. */
const SOCIAL_PAGES = [
    'instagram' => ['name' => 'Instagram', 'account' => 'chromologtechnologies', 'token' => 'instagram_token', 'max' => 2200],
    'facebook' => ['name' => 'Facebook', 'account' => 'Chromolog Technologies', 'token' => 'facebook_page_token', 'max' => 5000],
    'threads' => ['name' => 'Threads', 'account' => 'chromologtechnologies', 'token' => 'threads_token', 'max' => 500],
    'linkedin' => ['name' => 'LinkedIn', 'account' => 'Chromolog Technologies', 'token' => 'linkedin_token', 'max' => 3000],
];

/** An error whose message is safe to show (never contains a token). "unclear" = it may or may not have worked. */
class SocialError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly bool $unclear = false)
    {
        parent::__construct($message);
    }
}

/** The network rejected the file itself: it has to be prepared again. */
final class SocialFileError extends SocialError
{
}

/** Nobody can tell whether the post went out. Never retried automatically. */
final class SocialUnsure extends SocialError
{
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
    if (!preg_match('/^\d{4}-\d{2}-\d{2}-[a-z0-9-]{1,100}$/D', $id)) {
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
    foreach (glob(social_post_dir($id) . '/*.{jpg,mp4,pdf}', GLOB_BRACE) ?: [] as $f) {
        @unlink($f);
    }
}

/** What the approval tool may see. */
function social_public(array $post): array
{
    return array_intersect_key($post, array_flip(['id', 'page', 'code', 'kind', 'due_at', 'status', 'error', 'permalink', 'posted_at', 'note', 'approved_by']));
}

/** Characters as the networks count them: Threads counts an emoji as its UTF-8 bytes. */
function social_length(string $page, string $text): int
{
    return mb_strlen($text) + ($page === 'threads' ? 3 * preg_match_all('/[\x{10000}-\x{10FFFF}]/u', $text) : 0);
}

// ── Talking to the networks ──────────────────────────────────────────────────

function social_token(string $page): string
{
    $key = SOCIAL_PAGES[$page]['token'];
    $seed = trim((string) (config()[$key] ?? ''));
    if ($seed === '') {
        throw new SocialError("not connected yet (config.php has no '{$key}')", 503);
    }
    $path = social_dir() . "/token-{$page}.json";
    $saved = social_read_json($path);
    // A new token pasted into config.php replaces the saved one.
    if (!$saved || !hash_equals($saved['seed'], hash('sha256', $seed))) {
        $saved = ['seed' => hash('sha256', $seed), 'token' => $seed, 'since' => time(), 'expires' => null];
        social_write_json($path, $saved);
    }
    return $saved['token'];
}

/**
 * One request. $o: query, json, file [path, offset, length] with PUT, stream (path of a whole file, sent without
 * loading it into memory), headers, auth (Bearer|OAuth|none).
 * @return array{json: array, headers: array<string, string>}
 */
function social_http(string $page, string $method, string $url, array $o = []): array
{
    $name = SOCIAL_PAGES[$page]['name'];
    if ($base = config()['social_test_api'] ?? '') { // tests: one local server plays every network
        $url = str_starts_with($url, $base) ? $url : $base . '/' . substr($url, 8);
    } elseif (!preg_match('#^https://([a-z0-9-]+\.)*(instagram\.com|facebook\.com|threads\.com|linkedin\.com)/#', $url)) {
        throw new SocialError("{$name} gave an unexpected address."); // never send a token elsewhere
    }
    $headers = array_merge(['Accept: application/json'], $o['headers'] ?? []);
    if (($o['auth'] ?? 'Bearer') !== 'none') {
        $headers[] = 'Authorization: ' . ($o['auth'] ?? 'Bearer') . ' ' . social_token($page);
    }
    $ch = curl_init(empty($o['query']) ? $url : $url . '?' . http_build_query($o['query']));
    $got = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$got) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $got[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    if (isset($o['stream'])) {
        array_push($headers, 'Content-Type: application/octet-stream', 'Expect:');
        curl_setopt_array($ch, [CURLOPT_UPLOAD => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 280,
            CURLOPT_INFILE => fopen($o['stream'], 'rb'), CURLOPT_INFILESIZE => filesize($o['stream'])]);
    } elseif (isset($o['json'])) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($o['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    } elseif (isset($o['file'])) {
        [$path, $offset, $length] = $o['file'];
        $headers[] = 'Content-Type: application/octet-stream';
        curl_setopt($ch, CURLOPT_POSTFIELDS, (string) file_get_contents($path, false, null, $offset, $length));
    } elseif ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, '');
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false) {
        throw new SocialError("No answer from {$name}.", 502, true);
    }
    $json = json_decode((string) $body, true);
    if ($status >= 400 || isset($json['error'])) {
        // Meta's upload server explains itself in debug_info, not in error.
        $e = is_array($json['error'] ?? null) ? $json['error'] : (array) ($json['debug_info'] ?? []);
        $msg = $e['error_user_msg'] ?? $e['message'] ?? $json['message'] ?? 'no details';
        $code = $e['code'] ?? null;
        throw new SocialError("{$name} answered {$status}: {$msg}" . ($code !== null ? " (code {$code})" : ''), 502,
            $status >= 500 || $status === 408 || !empty($e['is_transient']) || in_array($code, [1, 2], true));
    }
    return ['json' => is_array($json) ? $json : [], 'headers' => $got];
}

/** Meta's three APIs share one shape. @return array decoded JSON */
function meta(string $page, string $method, string $path, array $params = []): array
{
    $base = [
        // Instagram API with Unified login (the only setup Meta offers new apps): graph.facebook.com, not graph.instagram.com.
        'instagram' => 'https://graph.facebook.com/v27.0',
        'facebook' => 'https://graph.facebook.com/v27.0',
        'threads' => 'https://graph.threads.com/v1.0',
    ][$page];
    return social_http($page, $method, $base . $path, $method === 'GET' ? ['query' => $params] : ['json' => $params])['json'];
}

function linkedin(string $method, string $path, array $o = []): array
{
    $o['headers'] = ['X-Restli-Protocol-Version: 2.0.0', 'Linkedin-Version: ' . (config()['linkedin_version'] ?? '202611')];
    return social_http('linkedin', $method, 'https://api.linkedin.com/rest' . $path, $o);
}

/** The account a token belongs to. Refuses any account other than Chromolog's. @return array{id: string, name: string} */
function social_account(string $page): array
{
    static $seen = [];
    if (isset($seen[$page])) {
        return $seen[$page];
    }
    if ($page === 'linkedin') {
        $id = (string) (config()['linkedin_page_id'] ?? '');
        social_token($page);
        if (!ctype_digit($id)) {
            throw new SocialError("not connected yet (config.php has no 'linkedin_page_id')", 503);
        }
        $name = linkedin('GET', "/organizations/{$id}")['json']['localizedName'] ?? '';
    } elseif ($page === 'instagram') {
        // The token belongs to a system user of our business portfolio; /me is that user, not the account.
        $want = SOCIAL_PAGES[$page]['account'];
        $found = [];
        foreach (meta($page, 'GET', '/me/assigned_instagram_accounts', ['fields' => 'id,username'])['data'] ?? [] as $a) {
            if (strcasecmp(trim((string) ($a['username'] ?? '')), $want) === 0) {
                $found = $a;
            }
        }
        [$id, $name] = [(string) ($found['id'] ?? ''), (string) ($found['username'] ?? '')];
    } else {
        [$idField, $nameField] = ['facebook' => ['id', 'name'], 'threads' => ['id', 'username']][$page];
        $me = meta($page, 'GET', '/me', ['fields' => "{$idField},{$nameField}"]);
        $me = $me['data'][0] ?? $me;
        [$id, $name] = [(string) ($me[$idField] ?? ''), (string) ($me[$nameField] ?? '')];
    }
    $want = SOCIAL_PAGES[$page]['account'];
    if ($id === '' || strcasecmp(trim($name), $want) !== 0) {
        throw new SocialError("the token belongs to a different account, not \"{$want}\". Nothing will be posted.", 409);
    }
    return $seen[$page] = ['id' => $id, 'name' => $name];
}

function social_media_url(array $post, string $name): string
{
    $base = rtrim(config()['social_media_base'] ?? 'https://chromologtechnologies.com/api/ai', '/');
    return "{$base}/m/{$post['id']}/{$post['media_key']}/{$name}";
}

function social_file(array $post, string $name): string
{
    return social_post_dir($post['id']) . '/' . $name;
}

// ── Prepare: hand over the files. Nothing is visible on any page yet. ────────

/** @return array what publish needs: one container, or uploaded files */
function social_prepare_on(array $post): array
{
    $page = $post['page'];
    $id = social_account($page)['id'];
    $need = fn (array $r, string $key = 'id'): string => (string) ($r[$key] ?? throw new SocialError(SOCIAL_PAGES[$page]['name'] . ' did not return an id.', 502, true));
    $reel = $post['kind'] === 'reel';
    $urls = array_map(fn ($f) => social_media_url($post, $f), $post['files']);

    if ($page === 'facebook') {
        if ($reel) {
            $video = $need(meta($page, 'POST', "/{$id}/video_reels", ['upload_phase' => 'start']), 'video_id');
            // Send the file itself. Facebook refuses to fetch reels from a site whose robots.txt restricts anything, and ours does.
            $path = social_file($post, $post['files'][0]);
            social_http($page, 'POST', "https://rupload.facebook.com/video-upload/v27.0/{$video}", ['auth' => 'OAuth', 'stream' => $path, 'headers' => ['offset: 0', 'file_size: ' . filesize($path)]]);
            return ['video' => $video];
        }
        return ['photos' => array_map(fn ($u) => $need(meta($page, 'POST', "/{$id}/photos", ['url' => $u, 'published' => false])), $urls)];
    }

    if ($page === 'linkedin') {
        $owner = "urn:li:organization:{$id}";
        if ($reel) {
            $path = social_file($post, $post['files'][0]);
            $v = linkedin('POST', '/videos?action=initializeUpload', ['json' => ['initializeUploadRequest' => [
                'owner' => $owner, 'fileSizeBytes' => filesize($path), 'uploadCaptions' => false, 'uploadThumbnail' => false]]])['json']['value'] ?? [];
            $parts = [];
            foreach ($v['uploadInstructions'] ?? [] as $i) {
                $r = social_http($page, 'PUT', $i['uploadUrl'], ['file' => [$path, $i['firstByte'], $i['lastByte'] - $i['firstByte'] + 1]]);
                $parts[] = trim($need($r['headers'], 'etag'), '"');
            }
            linkedin('POST', '/videos?action=finalizeUpload', ['json' => ['finalizeUploadRequest' => [
                'video' => $need($v, 'video'), 'uploadToken' => $v['uploadToken'] ?? '', 'uploadedPartIds' => $parts]]]);
            return ['type' => 'videos', 'urns' => [$v['video']]];
        }
        [$type, $key] = $post['kind'] === 'document' ? ['documents', 'document'] : ['images', 'image'];
        $urns = [];
        foreach ($post['files'] as $f) {
            $v = linkedin('POST', "/{$type}?action=initializeUpload", ['json' => ['initializeUploadRequest' => ['owner' => $owner]]])['json']['value'] ?? [];
            $path = social_file($post, $f);
            social_http($page, 'PUT', $need($v, 'uploadUrl'), ['file' => [$path, 0, filesize($path)]]);
            $urns[] = $need($v, $key);
        }
        return ['type' => $type, 'urns' => $urns];
    }

    // Instagram and Threads: "containers", checked by the network and published later.
    $threads = $page === 'threads';
    $create = fn (array $p): string => $need(meta($page, 'POST', "/{$id}/" . ($threads ? 'threads' : 'media'), $p));
    $ai = $post['ai'] ?? true;
    $shared = $threads
        ? ['text' => $post['caption']] + ($ai ? ['is_made_with_ai' => true] : []) + (empty($post['topic']) ? [] : ['topic_tag' => $post['topic']])
        : ['caption' => $post['caption']] + ($ai ? ['is_ai_generated' => true] : []);
    if ($reel) {
        $extra = $threads ? ['media_type' => 'VIDEO'] : ['media_type' => 'REELS', 'share_to_feed' => true];
        if (!$threads && !empty($post['cover'])) {
            $extra['cover_url'] = social_media_url($post, $post['cover']);
        }
        return ['container' => $create($shared + $extra + ['video_url' => $urls[0]])];
    }
    $image = $threads ? ['media_type' => 'IMAGE'] : [];
    if (count($urls) === 1) {
        return ['container' => $create($shared + $image + ['image_url' => $urls[0]])];
    }
    $children = array_map(fn ($u) => $create($image + ['image_url' => $u, 'is_carousel_item' => true]), $urls);
    foreach ($children as $child) {
        social_wait($page, ['container' => $child], 60);
    }
    return ['container' => $create($shared + ['media_type' => 'CAROUSEL', 'children' => implode(',', $children)])];
}

function social_prepare(array $post): array
{
    return social_save(['prepared' => social_prepare_on($post), 'prepared_at' => time()] + $post);
}

function social_container_status(string $page, string $container): string
{
    $field = $page === 'threads' ? 'status' : 'status_code';
    return (string) (meta($page, 'GET', "/{$container}", ['fields' => $field])[$field] ?? '');
}

/** Has the network finished checking the files? Throws SocialFileError when it cannot use them. */
function social_ready(string $page, array $prepared): bool
{
    $states = [];
    if (isset($prepared['container'])) {
        $states = [social_container_status($page, $prepared['container'])];
    } elseif (isset($prepared['video'])) {
        $s = meta($page, 'GET', "/{$prepared['video']}", ['fields' => 'status'])['status'] ?? [];
        $uploaded = in_array($s['uploading_phase']['status'] ?? '', ['complete', 'completed'], true) || in_array($s['video_status'] ?? '', ['upload_complete', 'ready'], true);
        $states = [in_array($s['video_status'] ?? '', ['error', 'expired', 'upload_failed'], true) ? 'ERROR' : ($uploaded ? 'FINISHED' : '')];
    } elseif (isset($prepared['urns'])) {
        $states = array_map(fn ($urn) => linkedin('GET', "/{$prepared['type']}/" . rawurlencode($urn))['json']['status'] ?? '', $prepared['urns']);
    }
    if (array_intersect($states, ['ERROR', 'EXPIRED', 'PROCESSING_FAILED'])) {
        throw new SocialFileError(SOCIAL_PAGES[$page]['name'] . ' could not use the file.');
    }
    return !array_diff($states, ['FINISHED', 'PUBLISHED', 'AVAILABLE']);
}

function social_wait(string $page, array $prepared, int $seconds): bool
{
    $end = time() + $seconds;
    while (!social_ready($page, $prepared)) {
        if (time() >= $end) {
            return false;
        }
        // LinkedIn allows only 100 requests a day, so ask it less often.
        sleep((int) (config()['social_poll_seconds'] ?? ($page === 'linkedin' ? 20 : 5)));
    }
    return true;
}

// ── Publish ──────────────────────────────────────────────────────────────────

/** LinkedIn's text format: hashtags are written as templates and other special characters are escaped. */
function linkedin_text(string $text): string
{
    $out = '';
    foreach (preg_split('/((?<![\p{L}\p{N}_])#[\p{L}\p{M}\p{N}_]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
        $escaped = preg_replace('/[\\\\|{}@\[\]()<>#*_~]/', '\\\\$0', $i % 2 ? substr($part, 1) : $part);
        $out .= $i % 2 ? '{hashtag|\\#|' . $escaped . '}' : $escaped;
    }
    return $out;
}

/** Make it public. @return string the network's id for the post ('' when it did not say) */
function social_publish_on(array $post): string
{
    $page = $post['page'];
    $id = social_account($page)['id'];
    $p = $post['prepared'];
    switch ($page) {
        case 'instagram':
            return (string) (meta($page, 'POST', "/{$id}/media_publish", ['creation_id' => $p['container']])['id'] ?? '');
        case 'threads':
            return (string) (meta($page, 'POST', "/{$id}/threads_publish", ['creation_id' => $p['container']])['id'] ?? '');
        case 'facebook':
            if (isset($p['video'])) {
                meta($page, 'POST', "/{$id}/video_reels", ['upload_phase' => 'finish', 'video_id' => $p['video'], 'video_state' => 'PUBLISHED', 'description' => $post['caption']] + (($post['ai'] ?? true) ? ['is_ai_generated' => true] : []));
                return $p['video'];
            }
            return (string) (meta($page, 'POST', "/{$id}/feed", ['message' => $post['caption'], 'attached_media' => array_map(fn ($f) => ['media_fbid' => $f], $p['photos'])])['id'] ?? '');
        default:
            $title = $post['title'] ?? '';
            $content = count($p['urns']) > 1
                ? ['multiImage' => ['images' => array_map(fn ($u) => ['id' => $u, 'altText' => $title], $p['urns'])]]
                : ['media' => ['id' => $p['urns'][0]] + ($p['type'] === 'images' ? ['altText' => $title] : ['title' => $title . ($p['type'] === 'documents' ? '.pdf' : '')])];
            return linkedin('POST', '/posts', ['json' => [
                'author' => "urn:li:organization:{$id}", 'commentary' => linkedin_text($post['caption']), 'visibility' => 'PUBLIC',
                'distribution' => ['feedDistribution' => 'MAIN_FEED', 'targetEntities' => [], 'thirdPartyDistributionChannels' => []],
                'content' => $content, 'lifecycleState' => 'PUBLISHED', 'isReshareDisabledByAuthor' => false,
            ]])['headers']['x-restli-id'] ?? '';
    }
}

/**
 * After a try with no clear answer: did it go out?
 * @return string|null the post's id ('' if unknown) when it is out; null when it certainly is not
 */
function social_confirm(array $post): ?string
{
    $page = $post['page'];
    $p = $post['prepared'];
    $sameText = function (string $path, string $field) use ($page, $post): ?string {
        foreach (meta($page, 'GET', $path, ['fields' => "id,{$field}", 'limit' => 10])['data'] ?? [] as $m) {
            if (trim((string) ($m[$field] ?? '')) === trim($post['caption'])) {
                return (string) $m['id'];
            }
        }
        return null;
    };
    if (isset($p['container'])) {
        // A container can only be published once, so the network's own record decides.
        if (social_container_status($page, $p['container']) !== 'PUBLISHED') {
            return null;
        }
        $id = social_account($page)['id'];
        return $sameText($page === 'threads' ? "/{$id}/threads" : "/{$id}/media", $page === 'threads' ? 'text' : 'caption') ?? '';
    }
    if (isset($p['video'])) {
        $s = meta($page, 'GET', "/{$p['video']}", ['fields' => 'status'])['status']['publishing_phase'] ?? [];
        if (($s['publish_status'] ?? '') === 'published' || in_array($s['status'] ?? '', ['in_progress', 'complete', 'completed'], true)) {
            return $p['video'];
        }
    } elseif ($page === 'facebook' && ($found = $sameText('/' . social_account($page)['id'] . '/feed', 'message')) !== null) {
        return $found;
    }
    throw new SocialUnsure(SOCIAL_PAGES[$page]['name'] . ' did not confirm whether the post went out.');
}

function social_permalink(string $page, string $mediaId): ?string
{
    return match ($page) {
        'linkedin' => "https://www.linkedin.com/feed/update/{$mediaId}/",
        'facebook' => "https://www.facebook.com/{$mediaId}",
        default => meta($page, 'GET', "/{$mediaId}", ['fields' => 'permalink'])['permalink'] ?? null,
    };
}

function social_mark_posted(array $post, string $mediaId): array
{
    $post = social_save(['status' => 'posted', 'media_id' => $mediaId, 'posted_at' => gmdate('c'), 'error' => null] + $post);
    social_delete_media($post['id']);
    if ($mediaId !== '') {
        try {
            $post = social_save(['permalink' => social_permalink($post['page'], $mediaId)] + $post);
        } catch (SocialError) {
            // The link is a nicety; the post itself is out.
        }
    }
    return $post;
}

function social_needs_preparing(array $post): bool
{
    return empty($post['prepared']) || time() - $post['prepared_at'] > SOCIAL_PREPARED_HOURS * 3600;
}

/** Publish one due post, never twice. */
function social_publish(array $post): array
{
    if ($post['status'] === 'publishing') {
        // An earlier try was cut off.
        if (($id = social_confirm($post)) !== null) {
            return social_mark_posted($post, $id);
        }
    } elseif (social_needs_preparing($post)) {
        $post = social_prepare($post);
    }
    social_account($post['page']);
    if (!social_wait($post['page'], $post['prepared'], 120)) {
        throw new SocialError(SOCIAL_PAGES[$post['page']]['name'] . ' is still preparing the file.', 502, true);
    }
    $post = social_save(['status' => 'publishing'] + $post);
    try {
        return social_mark_posted($post, social_publish_on($post));
    } catch (SocialError $e) {
        if (!$e->unclear) {
            // A clear refusal. Where the network keeps a record, check it before anything is retried.
            if (isset($post['prepared']['container']) && ($id = social_confirm($post)) !== null) {
                return social_mark_posted($post, $id);
            }
            social_save(['status' => 'scheduled'] + $post);
        }
        throw $e;
    }
}

/**
 * A post approved in the portal has not been handed to the network yet. Do that once, well before its time,
 * and see whether the network accepts the files, so a problem shows up early.
 */
function social_check_early(array $post): void
{
    if ($post['status'] !== 'scheduled') {
        return;
    }
    if (empty($post['prepared'])) {
        if (empty($post['early'])) {
            social_prepare(social_save(['early' => true] + $post));
        }
    } elseif (empty($post['checked']) && social_ready($post['page'], $post['prepared'])) {
        social_save(['checked' => true, 'error' => null] + $post);
    }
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
        $posts = array_map('social_read_json', glob(social_dir('posts') . '/*/post.json') ?: []);
        usort($posts, fn ($a, $b) => strcmp($a['due_at'], $b['due_at']));
        foreach ($posts as $post) {
            $due = strtotime($post['due_at']);
            $what = SOCIAL_PAGES[$post['page']]['name'] . ' post';
            if (!in_array($post['status'], ['scheduled', 'publishing'], true)) {
                if (time() - strtotime($post['updated_at']) > 7 * 86400) {
                    social_delete_media($post['id']);
                }
                continue;
            }
            try {
                if ($due > time() + 1800) {
                    social_check_early($post);
                    continue;
                }
                if ($due > time()) {
                    // Coming up: have it prepared in good time, so it goes out on the minute.
                    if (social_needs_preparing($post)) {
                        social_prepare($post);
                    }
                    continue;
                }
                if ($post['status'] === 'scheduled' && time() - $due > SOCIAL_MISSED_AFTER) {
                    $post = social_save(['status' => 'missed', 'error' => 'The time passed while the server could not post.'] + $post);
                    social_alert("{$what} missed: {$post['id']}", 'The planned time passed by more than 3 hours, so it was not posted. Approve it again to post it now.');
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
                if ($e instanceof SocialFileError && $post['status'] === 'scheduled') {
                    $post['prepared'] = null;
                }
                if ($e instanceof SocialUnsure || $post['attempts'] >= SOCIAL_MAX_ATTEMPTS) {
                    $post['unsure'] = $post['status'] === 'publishing';
                    $post['status'] = 'failed';
                    social_alert("{$what} failed: {$post['id']}", $msg . "\n\n" . ($post['unsure']
                        ? 'It may or may not be on the page. Look at the page before posting it again.'
                        : 'It was not posted. Post it by hand, or fix the problem and approve it again.'));
                }
                if ($due > time() + 1800 && ($e instanceof SocialFileError || empty($post['prepared']))) {
                    social_alert("{$what} has a problem: {$post['id']}", $msg . "\n\nIt is approved but not posted yet. The website tries again 30 minutes before its time. If the file is the problem, cancel it in the portal and ask for a new version.");
                }
                social_save($post);
                $log[$post['id']] = "{$post['status']}: {$msg}";
            }
        }
        foreach (array_keys(SOCIAL_PAGES) as $page) {
            if ($r = social_refresh_token($page)) {
                $log["token {$page}"] = $r;
            }
        }
        return $log;
    }, 1);
}

/**
 * Threads tokens last 60 days and are renewed weekly, so there is time to notice a problem.
 * LinkedIn's last 60 days and cannot be renewed here, so ask for a new one in time.
 * Instagram system-user tokens (Unified login, expiry "Never") and Facebook Page tokens made from a
 * long-lived login do not expire.
 */
function social_refresh_token(string $page): ?string
{
    $name = SOCIAL_PAGES[$page]['name'];
    $key = SOCIAL_PAGES[$page]['token'];
    if ($page === 'facebook' || $page === 'instagram' || trim((string) (config()[$key] ?? '')) === '') {
        return null;
    }
    social_token($page);
    $path = social_dir() . "/token-{$page}.json";
    $t = social_read_json($path);
    $age = time() - $t['since'];
    $tried = time() - ($t['tried'] ?? 0);
    if ($page === 'linkedin') {
        if ($age < 50 * 86400 || $tried < 3 * 86400) {
            return null;
        }
        social_write_json($path, ['tried' => time()] + $t);
        social_alert('LinkedIn access is about to run out', "It lasts 60 days. Create a new token in LinkedIn's token generator and put it in config.php as '{$key}'.");
        return 'needs a new token soon';
    }
    // Only tokens older than a day can be renewed. Until the first renewal the real age is unknown, so try early.
    if ($age < ($t['expires'] === null ? 2 : 7) * 86400 || $tried < 43200) {
        return null;
    }
    try {
        $r = social_http($page, 'GET', 'https://graph.threads.com/refresh_access_token', ['auth' => 'none', 'query' => ['grant_type' => 'th_refresh_token', 'access_token' => $t['token']]])['json'];
        if (empty($r['access_token'])) {
            throw new SocialError("{$name} did not return a new token.", 502);
        }
        social_write_json($path, ['seed' => $t['seed'], 'token' => $r['access_token'], 'since' => time(), 'expires' => time() + (int) ($r['expires_in'] ?? 60 * 86400)]);
        return 'renewed';
    } catch (SocialError $e) {
        social_write_json($path, ['tried' => time()] + $t);
        if ($age > 14 * 86400 || $t['expires'] === null) {
            social_alert("{$name} access could not be renewed", $e->getMessage() . "\n\nIf this repeats, create a new token and put it in config.php as '{$key}'.");
        }
        return 'not renewed: ' . $e->getMessage();
    }
}

// ── Requests from the approval tool ──────────────────────────────────────────

function social_timer_ok(): bool
{
    return time() - (social_read_json(social_dir() . '/timer.json')['last_run'] ?? 0) < 900;
}

/** Why a page cannot be posted to, or null when it is ready. */
function social_problem(string $page): ?string
{
    try {
        social_account($page);
        return social_timer_ok() ? null : 'the posting timer (cron job) is not running on the website';
    } catch (SocialError $e) {
        return $e->getMessage();
    }
}

/** A post may be replaced unless it is waiting, going out, out, or possibly out. */
function social_guard_replace(string $id): void
{
    $old = social_load($id);
    if ($old && (in_array($old['status'], ['scheduled', 'publishing', 'posted'], true) || !empty($old['unsure']))) {
        throw new SocialError(!empty($old['unsure']) ? 'The earlier try was never confirmed. Check the page by hand; this post will not be sent again.' : "This post is already {$old['status']}.", 409);
    }
}

function social_receive(string $id, string $name): array
{
    if (!preg_match('/^[a-z0-9]{1,20}\.(jpg|mp4|pdf)$/D', $name)) {
        throw new SocialError('Only .jpg, .mp4 and .pdf files are accepted.');
    }
    return social_locked(function () use ($id, $name) {
        social_guard_replace($id);
        $path = social_dir('posts/' . social_check_id($id)) . "/{$name}";
        $in = fopen('php://input', 'rb');
        $out = fopen($path, 'wb');
        $size = stream_copy_to_stream($in, $out, SOCIAL_MAX_FILE + 1);
        fclose($out);
        $head = (string) file_get_contents($path, false, null, 0, 12);
        $valid = match (substr($name, -3)) {
            'jpg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'pdf' => str_starts_with($head, '%PDF-'),
            default => substr($head, 4, 4) === 'ftyp',
        };
        if (!$size || $size > SOCIAL_MAX_FILE || !$valid) {
            @unlink($path);
            throw new SocialError("{$name} did not arrive as a valid file.");
        }
        return ['name' => $name, 'sha256' => hash_file('sha256', $path)];
    });
}

/** Check what the Mac sent. $lateBy: how many seconds the planned time may already have passed. */
function social_validate(array $in, int $lateBy): array
{
    $id = social_check_id((string) ($in['id'] ?? ''));
    $page = (string) ($in['page'] ?? '');
    if (!isset(SOCIAL_PAGES[$page]) || !str_ends_with($id, "-{$page}")) {
        throw new SocialError('Unknown page.');
    }
    $caption = trim((string) ($in['caption'] ?? ''));
    $due = strtotime((string) ($in['due_at'] ?? ''));
    $kind = (string) ($in['kind'] ?? '');
    $files = is_array($in['files'] ?? null) ? $in['files'] : [];
    $cover = $in['cover'] ?? null;
    if ($caption === '' || social_length($page, $caption) > SOCIAL_PAGES[$page]['max'] || !preg_match('/^[0-9a-f]{8}$/D', (string) ($in['code'] ?? ''))) {
        throw new SocialError('The caption or approval code is missing or not valid.');
    }
    if (!$due || $due < time() - $lateBy || $due > time() + 7 * 86400) {
        throw new SocialError('The time must be within the next 7 days.');
    }
    $names = array_map('strval', array_column($files, 'name'));
    $ext = ['reel' => 'mp4', 'post' => 'jpg'] + ($page === 'linkedin' ? ['document' => 'pdf'] : []);
    if (!isset($ext[$kind]) || !$names || count($names) > ($kind === 'post' ? 10 : 1) || array_filter($names, fn ($n) => !str_ends_with($n, ".{$ext[$kind]}"))) {
        throw new SocialError('The files do not match the kind of post.');
    }
    $sums = [];
    foreach (array_merge($files, $cover ? [$cover] : []) as $f) {
        $sums[basename((string) $f['name'])] = (string) ($f['sha256'] ?? '');
    }
    return [
        'id' => $id, 'page' => $page, 'code' => $in['code'], 'kind' => $kind, 'title' => trim((string) ($in['title'] ?? '')),
        'caption' => $caption, 'topic' => trim((string) ($in['topic'] ?? '')), 'files' => $names, 'cover' => $cover['name'] ?? null,
        'ai' => ($in['ai'] ?? true) !== false, // off only for real footage: the networks then show no AI label
        'sha256' => $sums, 'due_at' => gmdate('c', $due), 'media_key' => bin2hex(random_bytes(16)), 'attempts' => 0, 'created_at' => gmdate('c'),
    ];
}

/** The stored files must be exactly the ones that were shown for approval. */
function social_check_files(array $post): void
{
    foreach ($post['sha256'] as $name => $sha256) {
        $path = social_file($post, $name);
        if (!is_file($path) || !hash_equals(hash_file('sha256', $path), $sha256)) {
            throw new SocialError("{$name} is missing or differs from the approved file.", 409);
        }
    }
}

function social_schedule(array $in): array
{
    $post = social_validate($in, 300);
    if ($problem = social_problem($post['page'])) {
        throw new SocialError($problem, 503);
    }
    return social_locked(function () use ($post) {
        social_guard_replace($post['id']);
        social_check_files($post);
        // Hand the files over now, so a problem shows up tonight and not at posting time.
        $post = social_prepare(social_save(['status' => 'cancelled'] + $post));
        return social_public(social_save(['status' => 'scheduled'] + $post));
    });
}

/** Put a post in the portal for approval. Nothing goes to any network. */
function social_submit(array $in): array
{
    $post = social_validate($in, 86400);
    return social_locked(function () use ($post) {
        social_guard_replace($post['id']);
        social_check_files($post);
        return social_public(social_save(['status' => 'review'] + $post));
    });
}

// ── The portal's Social media page ───────────────────────────────────────────

const SOCIAL_WAITING = ['review', 'changes'];

/** Has this page been given its access token? (Says nothing about whether the token works.) */
function social_has_token(string $page): bool
{
    return trim((string) (config()[SOCIAL_PAGES[$page]['token']] ?? '')) !== ''
        && ($page !== 'linkedin' || ctype_digit((string) (config()['linkedin_page_id'] ?? '')));
}

/** One day's post: the same content on up to four pages. @return array<string, array> page => post */
function social_package(string $package): array
{
    $posts = [];
    foreach (array_keys(SOCIAL_PAGES) as $page) {
        if ($post = social_load("{$package}-{$page}")) {
            $posts[$page] = $post;
        }
    }
    return $posts ?: throw new SocialError('No such post on the website.', 404);
}

/** What the portal shows for one day's post. */
function social_package_view(string $package): array
{
    $posts = social_package($package);
    $out = [];
    foreach ($posts as $page => $post) {
        $has = fn (?string $f): bool => $f !== null && is_file(social_file($post, $f));
        $out[] = social_public($post) + [
            'name' => SOCIAL_PAGES[$page]['name'], 'ai' => $post['ai'] ?? true, 'caption' => $post['caption'], 'topic' => $post['topic'] ?? '',
            'files' => array_values(array_filter($post['files'], $has)), 'cover' => $has($post['cover'] ?? null) ? $post['cover'] : null,
            'past' => strtotime($post['due_at']) < time(), 'connected' => social_has_token($page), 'unsure' => !empty($post['unsure']),
        ];
    }
    $waiting = array_filter($posts, fn ($p) => in_array($p['status'], SOCIAL_WAITING, true));
    $codes = array_unique(array_column($waiting, 'code'));
    return [
        'package' => $package, 'date' => substr($package, 0, 10), 'title' => reset($posts)['title'] ?? '', 'posts' => $out,
        'waiting' => count($waiting),
        // Several codes: the Mac is halfway through sending a new version.
        'code' => count($codes) === 1 ? reset($codes) : null,
    ];
}

/** Every post on the website, newest first. */
function social_packages(): array
{
    $names = [];
    foreach (glob(social_dir('posts') . '/*/post.json') ?: [] as $f) {
        $names[preg_replace('/-(' . implode('|', array_keys(SOCIAL_PAGES)) . ')$/D', '', basename(dirname($f)))] = true;
    }
    krsort($names);
    return array_map('social_package_view', array_map('strval', array_slice(array_keys($names), 0, 100)));
}

/**
 * Approve exactly the version with this code. Connected pages are scheduled; pages without a token become
 * "post by hand". A page whose time has passed is left waiting unless $late (then it goes out within minutes).
 * @return array{results: array<string, string>} page name => what happened
 */
function social_approve(string $package, string $code, bool $late, string $by): array
{
    $problems = [];
    foreach (social_package($package) as $page => $post) {
        if (in_array($post['status'], SOCIAL_WAITING, true) && social_has_token($page)) {
            $problems[$page] = social_problem($page);
        }
    }
    return social_locked(function () use ($package, $code, $late, $by, $problems) {
        $waiting = array_filter(social_package($package), fn ($p) => in_array($p['status'], SOCIAL_WAITING, true));
        if (!$waiting) {
            throw new SocialError('Nothing here is waiting for approval.', 409);
        }
        foreach ($waiting as $post) {
            if (!hash_equals($post['code'], $code)) {
                throw new SocialError('This post changed after you opened it. Reload the page and look at the new version.', 409);
            }
            social_check_files($post);
        }
        $results = [];
        foreach ($waiting as $page => $post) {
            $name = SOCIAL_PAGES[$page]['name'];
            $approved = ['approved_by' => $by, 'approved_at' => gmdate('c'), 'note' => null, 'error' => null];
            $past = strtotime($post['due_at']) < time();
            if (!social_has_token($page)) {
                social_save(['status' => 'manual'] + $approved + $post);
                $results[$name] = 'not connected, post it by hand';
            } elseif ($problem = $problems[$page] ?? null) {
                $results[$name] = "not scheduled: {$problem}";
            } elseif ($past && !$late) {
                $results[$name] = 'not scheduled: its time has passed';
            } else {
                social_save(['status' => 'scheduled', 'due_at' => $past ? gmdate('c') : $post['due_at'], 'attempts' => 0] + $approved + $post);
                $results[$name] = $past ? 'goes out in the next few minutes' : 'scheduled';
            }
        }
        return ['results' => $results];
    });
}

/** Ask for a new version. The note is read back by the Mac tool ("status"). */
function social_request_changes(string $package, string $note, string $by): void
{
    $note = trim($note);
    if ($note === '' || mb_strlen($note) > 2000) {
        throw new SocialError('Write what should change (up to 2,000 characters).');
    }
    social_locked(function () use ($package, $note, $by) {
        $waiting = array_filter(social_package($package), fn ($p) => in_array($p['status'], SOCIAL_WAITING, true));
        if (!$waiting) {
            throw new SocialError('Nothing here is waiting for approval. Cancel the scheduled posts first.', 409);
        }
        foreach ($waiting as $post) {
            social_save(['status' => 'changes', 'note' => $note, 'note_by' => $by] + $post);
        }
    });
}

/** Show one file to a signed-in admin. */
function social_preview(string $package, string $page, string $name): never
{
    $post = social_package($package)[$page] ?? throw new SocialError('No such post on the website.', 404);
    if (!in_array($name, array_merge($post['files'], [$post['cover']]), true) || !is_file(social_file($post, $name))) {
        throw new SocialError('This file is no longer on the website.', 404);
    }
    social_send_file(social_file($post, $name));
}

function social_show(string $id): array
{
    $post = social_load($id) ?? throw new SocialError('No such post on the website.', 404);
    $out = social_public($post) + ['ready' => false];
    if ($post['status'] === 'scheduled' && !empty($post['prepared'])) {
        try {
            $out['ready'] = social_ready($post['page'], $post['prepared']);
        } catch (SocialFileError $e) {
            $out['error'] = $e->getMessage();
        }
    }
    return $out;
}

function social_cancel(string $id): array
{
    return social_locked(function () use ($id) {
        $post = social_load($id) ?? throw new SocialError('No such post on the website.', 404);
        if (!in_array($post['status'], ['scheduled', ...SOCIAL_WAITING], true)) {
            throw new SocialError("It cannot be cancelled: it is {$post['status']}.", 409);
        }
        social_delete_media($id);
        return social_public(social_save(['status' => 'cancelled', 'prepared' => null] + $post));
    });
}

/** The same numbers, kept for 15 minutes: asking the networks takes a while. */
function social_insights_saved(bool $fresh): array
{
    $path = social_dir() . '/insights.json';
    $saved = social_read_json($path);
    if (!$fresh && $saved && time() - $saved['at'] < 900) {
        return $saved;
    }
    $saved = ['at' => time(), 'pages' => social_insights()];
    social_write_json($path, $saved); // also with a problem on one page: "Refresh" asks again
    return $saved;
}

/** Facebook: what the Page token may read about each post (Meta gives no views or reach this way). */
function social_facebook_insights(): array
{
    $id = social_account('facebook')['id'];
    // Counting comments, and perhaps reactions, needs the extra permission pages_read_user_content. Without it, show the rest.
    $fields = ['message,created_time,permalink_url,shares', 'reactions.limit(0).summary(total_count)', 'comments.limit(0).summary(total_count)'];
    while (true) {
        try {
            $r = meta('facebook', 'GET', "/{$id}/published_posts", ['limit' => 12, 'fields' => implode(',', $fields)]);
            break;
        } catch (SocialError $e) {
            if (!str_contains($e->getMessage(), 'pages_read_user_content')) {
                throw $e;
            }
            array_pop($fields);
            if (!$fields) {
                throw new SocialError('Facebook needs one more permission for this: pages_read_user_content.', 502);
            }
        }
    }
    return ['problem' => null, 'posts' => array_map(fn ($p) => [
        'text' => mb_strimwidth(strtok((string) ($p['message'] ?? ''), "\n") ?: '', 0, 90, '…'),
        'timestamp' => $p['created_time'] ?? null, 'permalink' => $p['permalink_url'] ?? null,
        'reactions' => $p['reactions']['summary']['total_count'] ?? null, 'comments' => $p['comments']['summary']['total_count'] ?? null,
        'shares' => $p['shares']['count'] ?? 0,
    ], $r['data'] ?? [])];
}

/** Numbers for the latest posts on Instagram, Threads and Facebook, however they were posted. */
function social_insights(): array
{
    $setup = [
        'instagram' => ['media', 'caption', 'id,caption,media_type,permalink,timestamp,like_count,comments_count', 'views,reach,saved,shares', 'ig_reels_avg_watch_time,reels_skip_rate'],
        'threads' => ['threads', 'text', 'id,text,media_type,permalink,timestamp', 'views,likes,replies,reposts,quotes', null],
    ];
    $out = [];
    foreach ($setup as $page => [$edge, $textField, $fields, $metrics, $videoMetrics]) {
        $problem = null;
        try {
            $id = social_account($page)['id'];
            $posts = meta($page, 'GET', "/{$id}/{$edge}", ['fields' => $fields, 'limit' => 12])['data'] ?? [];
            foreach ($posts as &$p) {
                $p[$textField] = mb_strimwidth(strtok((string) ($p[$textField] ?? ''), "\n") ?: '', 0, 90, '…');
                foreach (array_filter([$metrics, ($p['media_type'] ?? '') === 'VIDEO' ? $videoMetrics : null]) as $m) {
                    try {
                        foreach (meta($page, 'GET', "/{$p['id']}/insights", ['metric' => $m])['data'] ?? [] as $v) {
                            $p[$v['name']] = $v['total_value']['value'] ?? $v['values'][0]['value'] ?? null;
                        }
                    } catch (SocialError $e) {
                        $problem = $e->getMessage();
                    }
                }
                unset($p['id']);
            }
            unset($p);
            $out[$page] = ['posts' => $posts, 'problem' => $problem];
            if ($page === 'instagram') {
                $out[$page]['followers'] = meta($page, 'GET', "/{$id}", ['fields' => 'followers_count'])['followers_count'] ?? null;
            }
        } catch (SocialError $e) {
            $out[$page] = ['posts' => [], 'problem' => $e->getMessage()];
        }
    }
    try {
        $out['facebook'] = social_facebook_insights();
    } catch (SocialError $e) {
        $out['facebook'] = ['posts' => [], 'problem' => $e->getMessage()];
    }
    return $out;
}

/** Serve one media file to the social network. The address contains a random key and works only while the post waits. */
function social_serve(string $id, string $key, string $name): never
{
    $post = preg_match('/^\d{4}-\d{2}-\d{2}-[a-z0-9-]{1,100}$/D', $id) ? social_load($id) : null;
    $path = $post ? social_post_dir($id) . '/' . $name : '';
    if (!$post || !hash_equals($post['media_key'], $key) || !in_array($name, array_merge($post['files'], [$post['cover']]), true) || !is_file($path)) {
        http_response_code(404);
        exit;
    }
    social_send_file($path);
}

/** Send a media file, in parts when asked (video players need that). */
function social_send_file(string $path): never
{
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
    header('Content-Type: ' . (['mp4' => 'video/mp4', 'pdf' => 'application/pdf'][substr($path, -3)] ?? 'image/jpeg'));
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
