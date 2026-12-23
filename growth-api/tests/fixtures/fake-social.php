<?php

/** Plays Instagram, Facebook and Threads for the tests: accepts everything and logs each request. */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
$dir = getenv('FAKE_SOCIAL_DIR');
file_put_contents("{$dir}/requests.log", "{$method} {$path} " . file_get_contents('php://input') . "\n", FILE_APPEND);
header('Content-Type: application/json');
if (str_contains($path, 'rupload.facebook.com')) { // like the real one: the whole file with its size, never an address to fetch
    $size = strlen(file_get_contents('php://input'));
    if (is_file("{$dir}/refuse-upload") || isset($_SERVER['HTTP_FILE_URL']) || ($_SERVER['HTTP_OFFSET'] ?? '') !== '0' || (int) ($_SERVER['HTTP_FILE_SIZE'] ?? 0) !== $size) {
        http_response_code(422);
        exit(json_encode(['debug_info' => ['retriable' => false, 'type' => 'ProcessingFailedError', 'message' => 'Request processing failed']]));
    }
    exit('{"success":true}');
}
$answer = match (true) {
    str_ends_with($path, '/me/assigned_instagram_accounts') => ['data' => [['id' => '10', 'username' => 'chromologtechnologies']]],
    str_contains($path, 'graph.threads.com') && str_ends_with($path, '/me') => ['id' => '30', 'username' => 'chromologtechnologies'],
    str_ends_with($path, '/me') => ['id' => '20', 'name' => 'Chromolog Technologies'],
    str_ends_with($path, '/insights') => ['data' => array_map(fn ($m) => ['name' => $m, 'values' => [['value' => ['ig_reels_avg_watch_time' => 2670, 'reels_skip_rate' => 85.9][$m] ?? 40]]], explode(',', $_GET['metric']))],
    $method === 'GET' && preg_match('#/(10/media|30/threads)$#', $path) === 1 => ['data' => [
        ['id' => '501', 'caption' => "Test reel\nmore", 'text' => "Test reel\nmore", 'media_type' => 'VIDEO', 'permalink' => 'https://example.test/reel', 'timestamp' => '2026-12-19T14:00:04+0000', 'like_count' => 6, 'comments_count' => 1],
        ['id' => '502', 'media_type' => 'IMAGE', 'permalink' => 'https://example.test/picture', 'timestamp' => '2026-12-21T14:00:04+0000', 'like_count' => 9, 'comments_count' => 0]]],
    str_ends_with($path, '/published_posts') && is_file("{$dir}/no-comments") && str_contains($_GET['fields'], 'comments') => ['error' => ['message' => "This endpoint requires the 'pages_read_user_content' permission", 'code' => 10]],
    str_ends_with($path, '/published_posts') && is_file("{$dir}/no-comments") => ['data' => [['message' => 'Test Facebook post', 'reactions' => ['summary' => ['total_count' => 3]]]]],
    str_ends_with($path, '/published_posts') => ['data' => [['message' => 'Test Facebook post', 'created_time' => '2026-12-19T14:00:04+0000', 'permalink_url' => 'https://example.test/fb',
        'reactions' => ['summary' => ['total_count' => 3]], 'comments' => ['summary' => ['total_count' => 2]], 'shares' => ['count' => 1]]]],
    ($_GET['fields'] ?? '') === 'followers_count' => ['followers_count' => 38],
    $method === 'POST' => ['id' => (string) random_int(1000, 9999), 'video_id' => (string) random_int(1000, 9999)],
    str_contains($path, 'graph.facebook.com') && ($_GET['fields'] ?? '') === 'status' => ['status' => ['video_status' => 'ready']],
    default => ['status_code' => is_file("{$dir}/reject") ? 'ERROR' : 'FINISHED', 'status' => is_file("{$dir}/reject") ? 'ERROR' : 'FINISHED', 'permalink' => 'https://example.test/post'],
};
echo json_encode($answer);
