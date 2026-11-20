<?php
/**
 * Data Table block and [qonnect_table] output.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks\Renderers;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Blocks\Format\DisplayFormat;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Rest\DataController;
use Qonnect\Kobo\Store\DataQuery;
use Qonnect\Kobo\Store\StoredSubmission;
use Qonnect\Kobo\Store\SubmissionReader;
use Qonnect\Kobo\Store\Values;
use Qonnect\Kobo\Support\ResponseCache;

/**
 * Rows of a published form (FR-41, FR-15, FR-48): the first page rendered on
 * the server from the local tables (FR-47), the other pages, sorting and search
 * fetched by view.js from `/data?display=1`, which formats values the same
 * way. Columns are shared fields only (FR-13); one that stopped being shared
 * is left out, and an editor is told. Accessible markup: a caption, column
 * headers with `scope`, `aria-sort` on the sorted column, a polite status
 * line, and `data-label` on cells for the stacked layout on narrow screens.
 */
final class TableRenderer {

	public const PER_PAGE_DEFAULT = 10;

	/**
	 * Form storage.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Field sharing rules.
	 *
	 * @var FieldPolicies
	 */
	private FieldPolicies $policies;

	/**
	 * Stored submissions.
	 *
	 * @var SubmissionReader
	 */
	private SubmissionReader $reader;

	/**
	 * Response cache.
	 *
	 * @var ResponseCache
	 */
	private ResponseCache $cache;

	/**
	 * Constructor.
	 *
	 * @param FormRepository   $forms    Form storage.
	 * @param FieldPolicies    $policies Field sharing rules.
	 * @param SubmissionReader $reader   Stored submissions.
	 * @param ResponseCache    $cache    Response cache.
	 */
	public function __construct( FormRepository $forms, FieldPolicies $policies, SubmissionReader $reader, ResponseCache $cache ) {
		$this->forms    = $forms;
		$this->policies = $policies;
		$this->reader   = $reader;
		$this->cache    = $cache;
	}

	/**
	 * HTML for these attributes.
	 *
	 * @param array<string, mixed> $attributes Block attributes (formId, fields, perPage, searchable, sortable, caption).
	 * @param string               $wrapper    Wrapper attributes, already escaped.
	 * @param bool                 $preview    Whether this is the block editor's preview.
	 * @param bool                 $editor     Whether the viewer can edit the page.
	 */
	public function render( array $attributes, string $wrapper, bool $preview, bool $editor = false ): string {
		$explain = $preview || $editor;
		$form    = $this->forms->find( is_numeric( $attributes['formId'] ?? null ) ? (int) $attributes['formId'] : 0 );
		if ( null === $form ) {
			return $preview ? Notice::html( __( 'Choose a published form to show its submissions.', 'qonnect-for-kobotoolbox' ), $wrapper ) : '';
		}
		if ( ! $form->published() ) {
			return $preview ? Notice::html( __( 'This form is not published, so visitors see nothing here. Publish it under Qonnect, Forms.', 'qonnect-for-kobotoolbox' ), $wrapper ) : '';
		}
		if ( $form->displaySettings()->aggregateOnly() ) {
			// FR-50: an aggregate-only form shares only summary counts.
			return $preview || $editor ? Notice::html( __( 'This form shares only summary counts (aggregate only), so tables show visitors nothing. Use a Count block instead.', 'qonnect-for-kobotoolbox' ), $wrapper, ! $preview ) : '';
		}
		$allowed = Allowlist::fromEffective( $form, $this->policies->effective( $form ) );
		$columns = Columns::resolve( $attributes['fields'] ?? [], $allowed, true );
		if ( [] === $columns->paths ) {
			return $explain ? Notice::html( __( 'Choose at least one shared field to show. Fields that are not shared are never shown.', 'qonnect-for-kobotoolbox' ), $wrapper, ! $preview ) : '';
		}

		$perPage  = is_numeric( $attributes['perPage'] ?? null ) ? max( 1, min( DataController::PER_PAGE_MAX, (int) $attributes['perPage'] ) ) : self::PER_PAGE_DEFAULT;
		$search   = ! empty( $attributes['searchable'] );
		$sortable = ! array_key_exists( 'sortable', $attributes ) || ! empty( $attributes['sortable'] );
		$caption  = is_string( $attributes['caption'] ?? null ) && '' !== trim( (string) $attributes['caption'] ) ? trim( (string) $attributes['caption'] ) : $form->name();
		$format   = new DisplayFormat( $form );

		$query          = new DataQuery();
		$query->perPage = $perPage;
		$body           = $this->firstPage( $form->id(), $allowed, $query, $columns->paths, $format );

		$heads = '';
		$specs = [];
		foreach ( $columns->paths as $path ) {
			$field   = DataQuery::SORT_TIME === $path ? null : $allowed->field( $path );
			$label   = $format->label( $field );
			$canSort = $sortable && DisplayFormat::sortable( $path, $field );
			$sorted  = DataQuery::SORT_TIME === $path;
			$specs[] = [
				'path'     => $path,
				'label'    => $label,
				'sortable' => $canSort,
			];
			$heads  .= sprintf(
				'<th scope="col"%s>%s</th>',
				$sorted ? ' aria-sort="descending"' : '',
				$canSort
					? '<button type="button" class="qonnect-table__sort" data-path="' . esc_attr( $path ) . '">' . esc_html( $label ) . '</button>'
					: esc_html( $label )
			);
		}

		$rows = '';
		foreach ( $body['rows'] as $row ) {
			$cells = '';
			foreach ( $specs as $spec ) {
				$cells .= '<td data-label="' . esc_attr( $spec['label'] ) . '">' . esc_html( (string) ( $row[ $spec['path'] ] ?? '' ) ) . '</td>';
			}
			$rows .= '<tr>' . $cells . '</tr>';
		}

		$total = (int) $body['total'];
		$pages = (int) max( 1, ceil( $total / $perPage ) );
		$id    = 'qonnect-table-' . $form->id() . '-' . substr( md5( (string) wp_json_encode( [ $columns->paths, $perPage, $caption ] ) ), 0, 6 );
		$rest  = rest_url( 'qonnect/v1/data/' . $form->id() );

		$config = [
			'rest'    => $rest,
			'fields'  => $columns->paths,
			'columns' => $specs,
			'perPage' => $perPage,
			'total'   => $total,
			'pages'   => $pages,
			'strings' => [
				/* translators: 1: page number, 2: number of pages. */
				'page'              => __( 'Page %1$d of %2$d', 'qonnect-for-kobotoolbox' ),
				'loading'           => __( 'Loading…', 'qonnect-for-kobotoolbox' ),
				'empty'             => __( 'No submissions match.', 'qonnect-for-kobotoolbox' ),
				'error'             => __( 'The submissions could not be loaded. Try again later.', 'qonnect-for-kobotoolbox' ),
				'searchUnavailable' => __( 'Search is unavailable until the next sync finishes.', 'qonnect-for-kobotoolbox' ),
				'tooMany'           => __( 'Too many requests. Try again in a minute.', 'qonnect-for-kobotoolbox' ),
				/* translators: %s: column label. */
				'sortBy'            => __( 'Sorted by %s', 'qonnect-for-kobotoolbox' ),
			],
		];

		$notice = $explain && $columns->dropped > 0
			? '<p class="qonnect-block-notice">' . esc_html(
				sprintf(
					/* translators: %d: number of fields. */
					_n( '%d chosen field is not shared and is not shown.', '%d chosen fields are not shared and are not shown.', $columns->dropped, 'qonnect-for-kobotoolbox' ),
					$columns->dropped
				)
			) . ( $preview ? '' : ' <span class="qonnect-block-notice__who">' . esc_html__( 'Only people who can edit this page see this notice.', 'qonnect-for-kobotoolbox' ) . '</span>' ) . '</p>'
			: '';

		$searchForm = $search
			? sprintf(
				'<form class="qonnect-table__search" role="search" hidden><label for="%1$s-search">%2$s</label> <input type="search" id="%1$s-search" name="search" maxlength="%3$d"> <button type="submit">%4$s</button></form>',
				esc_attr( $id ),
				esc_html__( 'Search submissions', 'qonnect-for-kobotoolbox' ),
				DataController::MAX_SEARCH,
				esc_html__( 'Search', 'qonnect-for-kobotoolbox' )
			)
			: '';

		// Narrow screens hide the column headers, so sorting moves to a
		// labelled "Sort by" control there (CSS shows it under 600 px).
		$sortOptions = '';
		foreach ( $specs as $spec ) {
			if ( $spec['sortable'] ) {
				$sortOptions .= sprintf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $spec['path'] ),
					DataQuery::SORT_TIME === $spec['path'] ? ' selected' : '',
					esc_html( $spec['label'] )
				);
			}
		}
		if ( '' !== $sortOptions && ! in_array( DataQuery::SORT_TIME, array_column( $specs, 'path' ), true ) ) {
			// The default order (newest first) is always available.
			$sortOptions = '<option value="' . esc_attr( DataQuery::SORT_TIME ) . '" selected>' . esc_html( $format->label( null ) ) . '</option>' . $sortOptions;
		}
		$sortBar = '' === $sortOptions ? '' : sprintf(
			'<div class="qonnect-table__sortbar" hidden><label for="%1$s-sort">%2$s</label> <select id="%1$s-sort" class="qonnect-table__sort-field">%3$s</select> <label for="%1$s-order">%4$s</label> <select id="%1$s-order" class="qonnect-table__sort-order"><option value="desc" selected>%5$s</option><option value="asc">%6$s</option></select></div>',
			esc_attr( $id ),
			esc_html__( 'Sort by', 'qonnect-for-kobotoolbox' ),
			$sortOptions,
			esc_html__( 'Order', 'qonnect-for-kobotoolbox' ),
			esc_html__( 'Descending', 'qonnect-for-kobotoolbox' ),
			esc_html__( 'Ascending', 'qonnect-for-kobotoolbox' )
		);

		return sprintf(
			'<div %1$s data-qonnect-table="%2$s">%3$s%4$s<div class="qonnect-table__scroll"><table class="qonnect-table__table" id="%5$s"><caption>%6$s</caption><thead><tr>%7$s</tr></thead><tbody>%8$s</tbody></table></div><p class="qonnect-table__empty"%9$s>%10$s</p><nav class="qonnect-table__pages" aria-label="%11$s" hidden><button type="button" class="qonnect-table__prev" disabled>%12$s</button> <span class="qonnect-table__page">%13$s</span> <button type="button" class="qonnect-table__next"%14$s>%15$s</button></nav><p class="qonnect-table__status" role="status" aria-live="polite"></p></div>',
			$wrapper,
			esc_attr( (string) wp_json_encode( $config ) ),
			$notice,
			$searchForm . $sortBar,
			esc_attr( $id ),
			esc_html( $caption ),
			$heads,
			$rows,
			0 === $total ? '' : ' hidden',
			esc_html__( 'No submissions yet.', 'qonnect-for-kobotoolbox' ),
			/* translators: %s: table caption. */
			esc_attr( sprintf( __( 'Pages of %s', 'qonnect-for-kobotoolbox' ), $caption ) ),
			esc_html__( 'Previous', 'qonnect-for-kobotoolbox' ),
			esc_html( sprintf( $config['strings']['page'], 1, $pages ) ),
			$pages > 1 ? '' : ' disabled',
			esc_html__( 'Next', 'qonnect-for-kobotoolbox' )
		);
	}

	/**
	 * The first page as text values, in the response cache under its own
	 * key (invalidated with the form's other cached responses).
	 *
	 * @param int           $formId  Form id.
	 * @param Allowlist     $allowed Shared fields now.
	 * @param DataQuery     $query   Page 1, newest first.
	 * @param string[]      $paths   Columns.
	 * @param DisplayFormat $format  Display formats.
	 * @return array{total: int, rows: array<int, array<string, string>>}
	 */
	private function firstPage( int $formId, Allowlist $allowed, DataQuery $query, array $paths, DisplayFormat $format ): array {
		$args   = [
			'paths'    => $paths,
			'per_page' => $query->perPage,
		];
		$cached = $this->cache->get( $formId, 'table', $args, $allowed );
		if ( null !== $cached && isset( $cached['total'], $cached['rows'] ) && is_array( $cached['rows'] ) ) {
			return [
				'total' => (int) $cached['total'],
				'rows'  => $cached['rows'],
			];
		}
		$found = $this->reader->search( $formId, $allowed, $query );
		$rows  = array_map(
			static function ( StoredSubmission $submission ) use ( $paths, $allowed, $format ): array {
				$row = [];
				foreach ( $paths as $path ) {
					$row[ $path ] = DataQuery::SORT_TIME === $path
						? $format->value( null, $submission->submittedAt() )
						: $format->value( $allowed->field( $path ), Values::at( $submission->data(), $path ) );
				}
				return $row;
			},
			$found['rows']
		);
		$body  = [
			'total' => $found['total'],
			'rows'  => $rows,
		];
		$this->cache->set( $formId, 'table', $args, $allowed, $body );
		return $body;
	}
}
