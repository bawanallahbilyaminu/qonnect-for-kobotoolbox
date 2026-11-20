<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Blocks;

use Qonnect\Kobo\Blocks\Renderers\TableRenderer as R;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\ResponseCache;
use Qonnect\Kobo\Tests\Support\ArraySubmissionReader;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;

/**
 * Data Table block output (FR-41, FR-13, FR-15, FR-16, FR-47, FR-48).
 */
final class TableRendererTest extends BlockTestCase {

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
	private function render( array $attributes, bool $preview = false, bool $editor = false ): string {
		return $this->renderer()->render( $attributes, self::WRAPPER, $preview, $editor );
	}

	private function grouped(): Form {
		return $this->publishedForm( F::GROUPED, [ 'household/size', 'household/members/member_age', 'services', 'monthly_income' ] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function config( string $html ): array {
		self::assertSame( 1, preg_match( '/data-qonnect-table="([^"]*)"/', $html, $m ) );
		return (array) json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
	}

	public function test_fr41_the_first_page_is_rendered_with_accessible_markup(): void {
		$form = $this->grouped();
		$html = $this->render(
			[
				'formId'  => $form->id(),
				'fields'  => [ '_submission_time', 'household/size', 'services', 'household/members/member_age', 'monthly_income' ],
				'perPage' => 2,
				'caption' => 'Households <b>surveyed</b>',
			]
		);

		self::assertStringContainsString( '<caption>Households &lt;b&gt;surveyed&lt;/b&gt;</caption>', $html );
		self::assertStringContainsString( '<th scope="col" aria-sort="descending"><button type="button" class="qonnect-table__sort" data-path="_submission_time">Submitted</button></th>', $html, 'Newest first' );
		self::assertStringContainsString( '<th scope="col"><button type="button" class="qonnect-table__sort" data-path="household/size">Household size</button></th>', $html );
		self::assertStringContainsString( '<th scope="col">Age</th>', $html, 'A question inside a repeat is not sortable' );
		self::assertSame( 2, substr_count( $html, '<tr><td' ), 'Two rows per page' );
		self::assertStringContainsString( '<td data-label="Submitted">4 February 2026 08:15</td>', $html, 'Site date and time formats' );
		self::assertStringContainsString( '<td data-label="Services used">School</td>', $html, 'Choice labels' );
		self::assertStringContainsString( '<td data-label="Age">67</td>', $html );
		self::assertStringContainsString( '<td data-label="Monthly income">80</td>', $html );
		self::assertStringContainsString( '<nav class="qonnect-table__pages" aria-label="Pages of Households &lt;b&gt;surveyed&lt;/b&gt;" hidden>', $html );
		self::assertStringContainsString( '<span class="qonnect-table__page">Page 1 of 2</span>', $html );
		self::assertStringContainsString( 'role="status" aria-live="polite"', $html );

		$config = self::config( $html );
		self::assertSame( 'https://site.test/wp-json/qonnect/v1/data/' . $form->id(), $config['rest'] );
		self::assertSame( 3, $config['total'] );
		self::assertSame( 2, $config['pages'] );
		self::assertSame( [ '_submission_time', 'household/size', 'services', 'household/members/member_age', 'monthly_income' ], $config['fields'] );
	}

	public function test_fr15_fr48_labels_and_numbers_follow_the_display_settings(): void {
		$form = $this->grouped();
		$this->forms->saveSettings(
			$form->id(),
			[
				'label_language' => 'Hausa (ha)',
				'number_format'  => 'dot_comma',
			]
		);
		$html = $this->render(
			[
				'formId' => $form->id(),
				'fields' => [ 'household/size', 'monthly_income', 'services' ],
			]
		);
		self::assertStringContainsString( '>Yawan iyali</button>', $html, 'Hausa label' );
		self::assertStringContainsString( '>Services used</button>', $html, 'No Hausa label: falls back' );
		self::assertStringContainsString( '<td data-label="Kudin shiga a wata">120,5</td>', $html );
		self::assertStringContainsString( 'Rijiya, Asibiti', $html, 'Hausa choice labels' );
	}

	public function test_narrow_screens_get_a_labelled_sort_by_control(): void {
		$form = $this->grouped();
		$html = $this->render(
			[
				'formId' => $form->id(),
				'fields' => [ 'household/size', 'household/members/member_age', 'monthly_income' ],
			]
		);
		self::assertSame( 1, preg_match( '#<div class="qonnect-table__sortbar" hidden><label for="([^"]+)-sort">Sort by</label> <select id="\1-sort" class="qonnect-table__sort-field">(.*?)</select> <label for="\1-order">Order</label> <select id="\1-order" class="qonnect-table__sort-order"><option value="desc" selected>Descending</option><option value="asc">Ascending</option></select></div>#', $html, $m ) );
		self::assertSame(
			'<option value="_submission_time" selected>Submitted</option><option value="household/size">Household size</option><option value="monthly_income">Monthly income</option>',
			$m[2],
			'The default order first, then sortable columns only (not the repeat question)'
		);
	}

	public function test_fr13_a_blocked_column_never_appears_and_editors_are_told(): void {
		$form = $this->grouped();
		$attr = [
			'formId' => $form->id(),
			'fields' => [ 'household/size', 'household/head_name', 'household/members/member_sex' ],
		];
		$html = $this->render( $attr );
		self::assertStringNotContainsString( 'Synthetic Head', $html );
		self::assertStringNotContainsString( 'Name of household head', $html );
		self::assertStringNotContainsString( 'female', $html );
		self::assertStringNotContainsString( 'head_name', $html, 'Not even in the config' );
		self::assertStringNotContainsString( 'qonnect-block-notice', $html, 'Visitors are not told' );

		$editor = $this->render( $attr, false, true );
		self::assertStringContainsString( '2 chosen fields are not shared and are not shown.', $editor );
		self::assertStringContainsString( 'Only people who can edit this page see this notice.', $editor );
	}

	public function test_a_field_that_stops_being_shared_drops_out(): void {
		$form = $this->grouped();
		$attr = [
			'formId' => $form->id(),
			'fields' => [ 'monthly_income' ],
		];
		self::assertStringContainsString( '120.5', $this->render( $attr ) );

		$this->share( $form, [ 'household/size' ] );
		( new CacheVersion( $this->wpdb ) )->invalidate( [ $form->id() ] );
		self::assertSame( '', $this->render( $attr ), 'No column left: nothing for visitors' );
		self::assertStringContainsString( 'Choose at least one shared field', $this->render( $attr, true ) );
	}

	public function test_fr16_an_unpublished_or_missing_form_renders_nothing_public(): void {
		$form = $this->publishedForm( F::GROUPED, [ 'household/size' ], false );
		self::assertSame(
			'',
			$this->render(
				[
					'formId' => $form->id(),
					'fields' => [ 'household/size' ],
				]
			)
		);
		self::assertSame(
			'',
			$this->render(
				[
					'formId' => 987654,
					'fields' => [ 'household/size' ],
				]
			)
		);
		self::assertStringContainsString(
			'not published',
			$this->render(
				[
					'formId' => $form->id(),
					'fields' => [ 'household/size' ],
				],
				true
			)
		);
		self::assertSame( [], $this->reader->calls );
	}

	public function test_bare_names_options_and_limits(): void {
		$form = $this->grouped();
		$html = $this->render(
			[
				'formId'     => $form->id(),
				'fields'     => 'size, monthly_income',
				'perPage'    => 500,
				'searchable' => true,
				'sortable'   => false,
			]
		);
		self::assertSame( [ 'household/size', 'monthly_income' ], self::config( $html )['fields'] );
		self::assertSame( 100, self::config( $html )['perPage'] );
		self::assertStringContainsString( '<form class="qonnect-table__search" role="search" hidden>', $html );
		self::assertStringContainsString( '<label for="', $html );
		self::assertStringNotContainsString( 'qonnect-table__sort', $html, 'Sorting off: no buttons and no Sort by control' );
		self::assertStringContainsString( '<caption>' . $form->name() . '</caption>', $html, 'Caption defaults to the form name' );
	}

	public function test_fr47_the_first_page_is_cached_and_never_asks_kobo(): void {
		$form   = $this->grouped();
		$before = count( $this->http->requests );
		$attr   = [
			'formId' => $form->id(),
			'fields' => [ 'household/size' ],
		];
		$this->render( $attr );
		$this->render( $attr );
		self::assertCount( 1, $this->reader->calls );
		self::assertCount( $before, $this->http->requests );
	}

	public function test_an_empty_form_says_so(): void {
		$form                                       = $this->publishedForm( F::GEO, [ 'site_name' ] );
		$this->wpdb->rows['wp_qonnect_submissions'] = [];
		( new CacheVersion( $this->wpdb ) )->invalidate( [ $form->id() ] );
		$html = $this->render(
			[
				'formId' => $form->id(),
				'fields' => [ 'site_name' ],
			]
		);
		self::assertStringContainsString( '<p class="qonnect-table__empty">No submissions yet.</p>', $html );
		self::assertStringContainsString( 'Page 1 of 1', $html );
	}
}
