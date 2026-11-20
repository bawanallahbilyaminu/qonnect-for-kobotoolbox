<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Blocks;

use Qonnect\Kobo\Blocks\Renderers\Notice;
use Qonnect\Kobo\Tests\Unit\TestCase;

final class NoticeTest extends TestCase {

	public function test_the_exact_groups_notice_names_the_screen_where_the_minimum_group_size_is_set(): void {
		$text = Notice::exactGroupsText();

		self::assertStringContainsString( 'Qonnect, Forms, Choose fields, Display settings', $text );
		self::assertStringNotContainsString( 'Qonnect, Privacy', $text );
	}
}
