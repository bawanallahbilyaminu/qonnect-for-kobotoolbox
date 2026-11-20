<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Blocks;

use Qonnect\Kobo\Blocks\Renderers\CountRenderer as R;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\ResponseCache;
use Qonnect\Kobo\Tests\Support\ArraySubmissionReader;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;

/**
 * Submission Count block output (FR-40, FR-15, FR-16, FR-13, FR-47).
 */
final class CountRendererTest extends BlockTestCase {

	private ArraySubmissionReader $reader;

	protected function setUp(): void {
		parent::setUp();
		$this->reader = new ArraySubmissionReader( $this->submissions, $this->wpdb );
	}

	private function renderer(): R {
		$versions = new CacheVersion( $this->wpdb );
		return new R( $this->forms, new FieldPolicies( $this->policyRows, new Transaction( $this->wpdb ), $versions ), $this->reader, new ResponseCache( $versions ) );
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	private function render( array $attributes, bool $preview = false ): string {
		return $this->renderer()->render( $attributes, self::WRAPPER, $preview );
	}

	private function geo( bool $published = true ): Form {
		return $this->publishedForm( F::GEO, [ 'site_name', 'status' ], $published );
	}

	public function test_fr40_the_number_of_stored_submissions_with_text_around_it(): void {
		$form = $this->geo();
		self::assertSame(
			'<div ' . self::WRAPPER . '><p class="qonnect-count__value"><span class="qonnect-count__prefix">About</span> <span class="qonnect-count__number">3</span> <span class="qonnect-count__suffix">sites</span></p><p class="qonnect-count__label">visited so far</p></div>',
			$this->render(
				[
					'formId' => $form->id(),
					'prefix' => 'About',
					'suffix' => 'sites',
					'label'  => 'visited so far',
				]
			)
		);
		self::assertSame( '<div ' . self::WRAPPER . '><p class="qonnect-count__value"><span class="qonnect-count__number">3</span></p></div>', $this->render( [ 'formId' => $form->id() ] ) );
	}

	public function test_fr40_filters_on_shared_choice_fields(): void {
		$form = $this->geo();
		self::assertStringContainsString(
			'>1</span>',
			$this->render(
				[
					'formId'  => $form->id(),
					'filters' => [ 'status' => 'dry' ],
				]
			)
		);
		self::assertStringContainsString(
			'>3</span>',
			$this->render(
				[
					'formId'  => $form->id(),
					'filters' => [ 'status' => '' ],
				]
			),
			'Empty means any'
		);
	}

	public function test_fr13_a_filter_on_a_field_that_is_not_shared_renders_nothing(): void {
		$form = $this->geo();
		foreach ( [ [ 'caretaker_phone' => '+000 000 0001' ], [ 'site_name' => 'Synthetic Site 1' ], [ 'status' => [ 'dry' ] ], 'status=dry' ] as $filters ) {
			self::assertSame(
				'',
				$this->render(
					[
						'formId'  => $form->id(),
						'filters' => $filters,
					]
				)
			);
		}
		self::assertStringContainsString(
			'not shared',
			$this->render(
				[
					'formId'  => $form->id(),
					'filters' => [ 'caretaker_phone' => 'x' ],
				],
				true
			)
		);
		self::assertSame( [], $this->reader->calls, 'Nothing was counted' );
	}

	public function test_bare_names_resolve_to_one_shared_indexed_field(): void {
		self::assertSame( 'respondent/lga', \Qonnect\Kobo\Forms\FieldName::resolve( 'lga', [ 'respondent/lga', 'status' ] ) );
		self::assertSame( 'status', \Qonnect\Kobo\Forms\FieldName::resolve( 'status', [ 'respondent/lga', 'status' ] ) );
		self::assertNull( \Qonnect\Kobo\Forms\FieldName::resolve( 'lga', [ 'respondent/lga', 'facility/lga' ] ), 'Ambiguous: refused' );
		self::assertNull( \Qonnect\Kobo\Forms\FieldName::resolve( 'ga', [ 'respondent/lga' ] ), 'Whole segments only' );
		self::assertNull( \Qonnect\Kobo\Forms\FieldName::resolve( 'x/lga', [ 'respondent/lga' ] ) );
		self::assertNull( \Qonnect\Kobo\Forms\FieldName::resolve( '', [ 'respondent/lga' ] ) );
	}

	public function test_an_invalid_filter_shows_editors_a_notice_on_the_page(): void {
		$form = $this->geo();
		$html = $this->renderer()->render(
			[
				'formId'  => $form->id(),
				'filters' => [ 'caretaker_phone' => 'x' ],
			],
			self::WRAPPER,
			false,
			true
		);
		self::assertStringContainsString( 'Only people who can edit this page see this notice.', $html );
		self::assertSame(
			'',
			$this->renderer()->render(
				[
					'formId'  => $form->id(),
					'filters' => [ 'caretaker_phone' => 'x' ],
				],
				self::WRAPPER,
				false,
				false
			)
		);
	}

	public function test_fr16_an_unpublished_or_missing_form_renders_nothing_public(): void {
		$form = $this->geo( false );
		self::assertSame( '', $this->render( [ 'formId' => $form->id() ] ) );
		self::assertSame( '', $this->render( [ 'formId' => 987654 ] ) );
		self::assertStringContainsString( 'not published', $this->render( [ 'formId' => $form->id() ], true ) );
		self::assertStringNotContainsString( 'qonnect-count__number', $this->render( [ 'formId' => $form->id() ], true ), 'Not even the number in the editor' );
		self::assertSame( [], $this->reader->calls );
	}

	public function test_fr47_the_count_is_cached_and_never_asks_kobo(): void {
		$form   = $this->geo();
		$before = count( $this->http->requests );
		$this->render( [ 'formId' => $form->id() ] );
		$this->render( [ 'formId' => $form->id() ] );
		self::assertCount( 1, $this->reader->calls, 'The second render came from the cache' );
		self::assertCount( $before, $this->http->requests );

		( new CacheVersion( $this->wpdb ) )->invalidate( [ $form->id() ] );
		$this->render( [ 'formId' => $form->id() ] );
		self::assertCount( 2, $this->reader->calls );
	}

	public function test_fr15_number_formats(): void {
		self::assertSame( '1234567', R::number( 1234567, 'plain' ) );
		self::assertSame( '1,234,567', R::number( 1234567, 'comma_dot' ) );
		self::assertSame( '1.234.567', R::number( 1234567, 'dot_comma' ) );
		self::assertSame( "1\u{00A0}234\u{00A0}567", R::number( 1234567, 'space_comma' ) );
		self::assertSame( '1,234,567', R::number( 1234567, 'site' ) );

		$form = $this->geo();
		$this->forms->saveSettings( $form->id(), [ 'number_format' => 'dot_comma' ] );
		self::assertStringContainsString( 'qonnect-count__number">3<', $this->render( [ 'formId' => $form->id() ] ) );
	}

	public function test_text_is_escaped(): void {
		$form = $this->geo();
		$html = $this->render(
			[
				'formId' => $form->id(),
				'label'  => '<script>x</script>',
				'prefix' => '"><img>',
			]
		);
		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<img>', $html );
		self::assertStringContainsString( '&lt;script&gt;x&lt;/script&gt;', $html );
	}
}
