<?php

declare(strict_types=1);

/**
 * Posts approved content to Chromolog's social pages when its time comes. Run every 5 minutes from Hostinger cron
 * (hPanel → Advanced → Cron Jobs, schedule "every 5 minutes"):
 *   /usr/bin/php /home/u818464796/domains/chromologtechnologies.com/public_html/api/ai/social-cron.php
 * Command-line only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/mailer.php';
require __DIR__ . '/src/social.php';

try {
    foreach (social_run() as $what => $result) {
        echo "{$what}  {$result}", PHP_EOL;
    }
} catch (SocialError $e) {
    // Usually: the previous run is still working. The next one picks it up.
    echo $e->getMessage(), PHP_EOL;
}
