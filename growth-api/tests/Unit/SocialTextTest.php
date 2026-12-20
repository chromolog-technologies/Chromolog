<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Captions as the social networks expect them. */
final class SocialTextTest extends TestCase
{
    public function testLinkedInHashtagsAndSpecialCharacters(): void
    {
        $this->assertSame('Cost \(per year\): ₹10,000 \* 2', linkedin_text('Cost (per year): ₹10,000 * 2'));
        $this->assertSame("Hi\n\n{hashtag|\\#|SmallBusiness} {hashtag|\\#|കേരളം}", linkedin_text("Hi\n\n#SmallBusiness #കേരളം"));
        $this->assertSame('C\# and a\_b \\\\ \@x', linkedin_text('C# and a_b \\ @x'));
    }

    public function testThreadsCountsEmojiAsBytes(): void
    {
        $this->assertSame(5, social_length('threads', 'a😀'));
        $this->assertSame(2, social_length('instagram', 'a😀'));
        $this->assertSame(3, social_length('threads', '₹കേ'));
    }
}
