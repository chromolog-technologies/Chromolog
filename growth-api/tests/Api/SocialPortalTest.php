<?php

declare(strict_types=1);

/** Social posts in the portal: only what an admin approved goes out, exactly as shown, and only once. */
final class SocialPortalTest extends ApiTestCase
{
    private const JPG = "\xFF\xD8\xFF\xE0 test picture ";
    private static string $admin = '';

    protected function setUp(): void
    {
        self::$admin = self::$admin ?: self::signIn(self::ADMIN_EMAIL, self::ADMIN_PASSWORD);
        $this->cron(); // the timer must have run recently for a page to count as ready
        @unlink(self::$socialDir . '/reject');
        @unlink(self::$socialDir . '/refuse-upload');
        file_put_contents(self::$socialDir . '/requests.log', '');
    }

    private function cron(): string
    {
        return (string) shell_exec('CHROMOLOG_CONFIG=' . escapeshellarg(self::$workDir . '/config.php') . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/social-cron.php') . ' 2>&1');
    }

    /** @return array{0: int, 1: array} */
    private function mac(string $do, array $params, string $body, string $method = 'POST'): array
    {
        $ch = curl_init(self::$baseUrl . '/social.php?' . http_build_query(['do' => $do] + $params));
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['X-Social-Key: ' . self::SOCIAL_KEY, 'Content-Type: application/octet-stream']]);
        $raw = curl_exec($ch);
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (array) json_decode((string) $raw, true)];
    }

    private function upload(string $package, string $page, string $content): void
    {
        [$status, $data] = $this->mac('upload', ['id' => "{$package}-{$page}", 'name' => '01.jpg'], $content, 'PUT');
        $this->assertSame(200, $status, json_encode($data));
    }

    private function submit(string $package, int $due, string $code = 'aaaaaaaa', array $pages = ['instagram', 'facebook', 'threads', 'linkedin'], bool $ai = true): void
    {
        foreach ($pages as $page) {
            $content = self::JPG . $code;
            $this->upload($package, $page, $content);
            [$status, $data] = $this->mac('submit', [], json_encode(['id' => "{$package}-{$page}", 'page' => $page, 'code' => $code, 'kind' => 'post', 'title' => 'Test post', 'ai' => $ai,
                'caption' => "Caption {$code}", 'due_at' => gmdate('c', $due), 'files' => [['name' => '01.jpg', 'sha256' => hash('sha256', $content)]]]));
            $this->assertSame(200, $status, json_encode($data));
            $this->assertSame('review', $data['status']);
        }
    }

    private function statuses(string $package): array
    {
        return array_column(self::call('GET', "social/posts/{$package}", null, self::$admin)[1]['post']['posts'], 'status', 'page');
    }

    private function sent(): string
    {
        return (string) file_get_contents(self::$socialDir . '/requests.log');
    }

    public function testNothingGoesOutWithoutApproval(): void
    {
        $this->submit('2026-01-01-waiting', time() - 60);
        $this->cron();
        $this->assertStringNotContainsString('POST ', $this->sent());
        $this->assertSame('review', $this->statuses('2026-01-01-waiting')['instagram']);
    }

    public function testApprovedPostsGoOutOnceAndUnconnectedPagesAreLeftToAPerson(): void
    {
        $p = '2026-01-02-approved';
        $this->submit($p, time() + 5 * 3600);
        [$status, $data] = self::call('POST', "social/posts/{$p}/approve", ['code' => 'aaaaaaaa'], self::$admin);
        $this->assertSame(200, $status, json_encode($data));
        $this->assertSame(['instagram' => 'scheduled', 'facebook' => 'scheduled', 'threads' => 'scheduled', 'linkedin' => 'manual'], $this->statuses($p));

        $this->cron(); // hands the files over, publishes nothing
        $this->assertStringContainsString('/10/media ', $this->sent());
        $this->assertStringNotContainsString('publish ', $this->sent());

        foreach (['instagram', 'facebook', 'threads'] as $page) { // its time comes
            $f = self::$workDir . "/social/posts/{$p}-{$page}/post.json";
            file_put_contents($f, json_encode(['due_at' => gmdate('c', time() - 5)] + json_decode(file_get_contents($f), true)));
        }
        $this->cron();
        $this->cron();
        $this->assertSame(['instagram' => 'posted', 'facebook' => 'posted', 'threads' => 'posted', 'linkedin' => 'manual'], $this->statuses($p));
        $this->assertSame(1, substr_count($this->sent(), '/10/media_publish '));
        $this->assertSame(1, substr_count($this->sent(), '/20/feed '));
        $this->assertSame(1, substr_count($this->sent(), '/30/threads_publish '));
        $this->assertSame(409, $this->mac('submit', [], json_encode(['id' => "{$p}-instagram", 'page' => 'instagram', 'code' => 'bbbbbbbb', 'kind' => 'post', 'caption' => 'x', 'due_at' => gmdate('c'), 'files' => [['name' => '01.jpg', 'sha256' => 'x']]]))[0], 'A posted post can never be replaced.');
    }

    public function testApprovalCoversOnlyTheVersionThatWasShown(): void
    {
        $p = '2026-01-03-changed';
        $this->submit($p, time() + 5 * 3600);
        $this->submit($p, time() + 5 * 3600, 'bbbbbbbb');
        $this->assertSame(409, self::call('POST', "social/posts/{$p}/approve", ['code' => 'aaaaaaaa'], self::$admin)[0], 'An older version was approved.');
        $this->upload($p, 'facebook', self::JPG . 'swapped');
        $this->assertSame(409, self::call('POST', "social/posts/{$p}/approve", ['code' => 'bbbbbbbb'], self::$admin)[0], 'A file was swapped after the post was shown.');
        $this->assertSame(['review'], array_values(array_unique($this->statuses($p))));
    }

    public function testChangesCancelAndLatePosts(): void
    {
        $p = '2026-01-04-late';
        $this->submit($p, time() - 600);
        $this->assertSame(422, self::call('POST', "social/posts/{$p}/changes", ['note' => ' '], self::$admin)[0]);
        $this->assertSame(200, self::call('POST', "social/posts/{$p}/changes", ['note' => 'Shorter headline'], self::$admin)[0]);
        $this->assertSame('Shorter headline', $this->mac('status', ['id' => "{$p}-instagram"], '', 'GET')[1]['note']);

        $this->submit($p, time() - 600, 'cccccccc');
        $this->assertSame(200, self::call('POST', "social/posts/{$p}/cancel", ['page' => 'threads'], self::$admin)[0]);
        [, $data] = self::call('POST', "social/posts/{$p}/approve", ['code' => 'cccccccc'], self::$admin);
        $this->assertStringContainsString('time has passed', $data['results']['Instagram']);
        $this->assertSame('review', $this->statuses($p)['instagram'], 'Late posts need an extra yes.');
        self::call('POST', "social/posts/{$p}/approve", ['code' => 'cccccccc', 'late' => true], self::$admin);
        $this->cron();
        $this->assertSame(['instagram' => 'posted', 'facebook' => 'posted', 'threads' => 'cancelled', 'linkedin' => 'manual'], $this->statuses($p));
    }

    public function testAFileTheNetworkRejectsIsReportedEarly(): void
    {
        $p = '2026-01-05-rejected';
        $this->submit($p, time() + 5 * 3600, 'dddddddd', ['instagram']);
        self::call('POST', "social/posts/{$p}/approve", ['code' => 'dddddddd'], self::$admin);
        touch(self::$socialDir . '/reject');
        $this->cron();
        $this->cron();
        $this->cron();
        $post = self::call('GET', "social/posts/{$p}", null, self::$admin)[1]['post']['posts'][0];
        $this->assertStringContainsString('could not use the file', $post['error']);
        $this->assertSame(1, substr_count((string) file_get_contents(self::$workDir . '/mail.log'), "has a problem: {$p}"));
    }

    private function submitFacebookReel(string $package): string
    {
        $video = "\0\0\0\x18ftypmp42 " . str_repeat('test video ', 50000);
        [$status, $data] = $this->mac('upload', ['id' => "{$package}-facebook", 'name' => 'reel.mp4'], $video, 'PUT');
        $this->assertSame(200, $status, json_encode($data));
        [$status, $data] = $this->mac('submit', [], json_encode(['id' => "{$package}-facebook", 'page' => 'facebook', 'code' => 'aaaaaaaa', 'kind' => 'reel', 'title' => 'Test reel',
            'caption' => 'Caption', 'due_at' => gmdate('c', time() + 5 * 3600), 'files' => [['name' => 'reel.mp4', 'sha256' => hash('sha256', $video)]]]));
        $this->assertSame(200, $status, json_encode($data));
        $this->assertSame(200, self::call('POST', "social/posts/{$package}/approve", ['code' => 'aaaaaaaa'], self::$admin)[0]);
        return $video;
    }

    private function facebookPost(string $package): array
    {
        return json_decode(file_get_contents(self::$workDir . "/social/posts/{$package}-facebook/post.json"), true);
    }

    public function testAFacebookReelIsSentAsAFile(): void
    {
        $p = '2026-01-08-facebook-reel';
        $video = $this->submitFacebookReel($p);
        $this->cron();
        $post = $this->facebookPost($p);
        $this->assertNull($post['error'] ?? null);
        $this->assertNotEmpty($post['prepared']['video']);
        $this->assertStringContainsString($video, $this->sent(), 'The whole file is sent.');
        $this->assertStringNotContainsString('"finish"', $this->sent(), 'Nothing is public before its time.');
        self::call('POST', "social/posts/{$p}/cancel", [], self::$admin);
    }

    public function testFacebooksReasonForRefusingAReelIsShown(): void
    {
        touch(self::$socialDir . '/refuse-upload');
        $p = '2026-01-09-refused-reel';
        $this->submitFacebookReel($p);
        $this->cron();
        $this->assertSame('Facebook answered 422: Request processing failed', $this->facebookPost($p)['error']);
        self::call('POST', "social/posts/{$p}/cancel", [], self::$admin);
    }

    public function testRealFootageIsNotLabelledAsAi(): void
    {
        foreach (['2026-01-06-ai' => true, '2026-01-07-real' => false] as $p => $ai) {
            file_put_contents(self::$socialDir . '/requests.log', '');
            $this->submit($p, time() + 5 * 3600, 'eeeeeeee', ['instagram', 'threads'], $ai);
            self::call('POST', "social/posts/{$p}/approve", ['code' => 'eeeeeeee'], self::$admin);
            $this->cron();
            $this->assertSame($ai ? 1 : 0, substr_count($this->sent(), '"is_ai_generated":true'));
            $this->assertSame($ai ? 1 : 0, substr_count($this->sent(), '"is_made_with_ai":true'));
        }
    }

    public function testInsightsAreShownAndKeptForAWhile(): void
    {
        [$status, $data] = self::call('GET', 'social/insights', null, self::$admin);
        $this->assertSame(200, $status, json_encode($data));
        $ig = $data['pages']['instagram'];
        $this->assertSame([38, 40, 2670, 85.9], [$ig['followers'], $ig['posts'][0]['reach'], $ig['posts'][0]['ig_reels_avg_watch_time'], $ig['posts'][0]['reels_skip_rate']]);
        $this->assertArrayNotHasKey('reels_skip_rate', $ig['posts'][1], 'Pictures have no skip rate.');
        $this->assertSame(['Test Facebook post', 3, 2, 1], [$data['pages']['facebook']['posts'][0]['text'], $data['pages']['facebook']['posts'][0]['reactions'], $data['pages']['facebook']['posts'][0]['comments'], $data['pages']['facebook']['posts'][0]['shares']]);

        file_put_contents(self::$socialDir . '/requests.log', '');
        self::call('GET', 'social/insights', null, self::$admin);
        $this->assertSame('', $this->sent(), 'The second look uses the saved numbers.');
        self::call('GET', 'social/insights?fresh=1', null, self::$admin);
        $this->assertStringContainsString('/501/insights', $this->sent());

        touch(self::$socialDir . '/no-comments'); // Meta refuses the comment counts: the rest still shows
        $fb = self::call('GET', 'social/insights?fresh=1', null, self::$admin)[1]['pages']['facebook'];
        $this->assertSame([null, 3, null], [$fb['problem'], $fb['posts'][0]['reactions'], $fb['posts'][0]['comments']]);
    }

    public function testOnlyAdminsSeeOrApprove(): void
    {
        $email = 'marketing@example.test';
        self::call('POST', 'users', ['name' => 'Marketing Tester', 'email' => $email, 'role' => 'marketing'], self::$admin);
        self::call('POST', 'auth/link', ['token' => self::linkTokenFor($email), 'password' => 'Copper-Lantern-73-Field']);
        $token = self::signIn($email, 'Copper-Lantern-73-Field');
        $p = '2026-01-01-waiting';
        foreach ([['GET', 'social/posts'], ['GET', 'social/insights'], ['GET', "social/posts/{$p}/media/instagram/01.jpg"], ['POST', "social/posts/{$p}/approve"], ['POST', "social/posts/{$p}/cancel"]] as [$method, $path]) {
            $this->assertSame(403, self::call($method, $path, $method === 'POST' ? ['code' => 'aaaaaaaa'] : null, $token)[0], $path);
            $this->assertSame(401, self::call($method, $path, $method === 'POST' ? ['code' => 'aaaaaaaa'] : null)[0], $path);
        }
        $this->assertStringStartsWith(self::JPG, self::call('GET', "social/posts/{$p}/media/instagram/01.jpg", null, self::$admin)[1]['raw']);
        $this->assertSame(404, self::call('GET', "social/posts/{$p}/media/instagram/post.json", null, self::$admin)[0]);
    }
}
