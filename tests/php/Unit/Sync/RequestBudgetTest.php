<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Sync\RequestBudget;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * FR-37 request budget per sync run: the site setting, then the
 * qonnect_request_budget filter, clamped to 1..500.
 */
final class RequestBudgetTest extends TestCase {

	/**
	 * @var array<string, mixed>
	 */
	private array $settings = [];

	/**
	 * @var mixed
	 */
	private $filtered = null;

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->alias( fn( string $name ) => 'qonnect_settings' === $name ? $this->settings : false );
		Functions\when( 'apply_filters' )->alias( fn( string $hook, $value ) => 'qonnect_request_budget' === $hook && null !== $this->filtered ? $this->filtered : $value );
	}

	private static function requests( RequestBudget $budget ): int {
		$n = 0;
		while ( $budget->take() ) {
			++$n;
		}
		return $n;
	}

	public function test_fr37_the_default_is_60(): void {
		self::assertSame( 60, self::requests( RequestBudget::fromSettings() ) );
	}

	public function test_the_setting_and_then_the_filter_set_it(): void {
		$this->settings = [ 'request_budget' => 20 ];
		self::assertSame( 20, self::requests( RequestBudget::fromSettings() ) );

		$this->filtered = 120;
		self::assertSame( 120, self::requests( RequestBudget::fromSettings() ) );
	}

	public function test_filtered_values_are_clamped_and_checked(): void {
		$this->filtered = 10000;
		self::assertSame( RequestBudget::MAX, self::requests( RequestBudget::fromSettings() ) );
		$this->filtered = 0;
		self::assertSame( RequestBudget::MIN, self::requests( RequestBudget::fromSettings() ) );
		$this->filtered = 'lots';
		self::assertSame( 60, self::requests( RequestBudget::fromSettings() ), 'Not a number: the setting stays' );
	}
}
