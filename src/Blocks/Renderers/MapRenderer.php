<?php
/**
 * Map block and [qonnect_map] output.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks\Renderers;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\FieldName;
use Qonnect\Kobo\Blocks\Format\DisplayFormat;
use Qonnect\Kobo\Blocks\MapTiles;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Privacy\CoordinateSource;
use Qonnect\Kobo\Rest\DataController;
use Qonnect\Kobo\Store\SubmissionReader;
use Qonnect\Kobo\Sync\SyncStateRepository;

/**
 * Points of a published form's shared geopoint (FR-42). The server renders
 * the container, a text alternative (how many locations, and that the map
 * shows at most 2,000) and an optional link to a table; view.js draws the
 * Leaflet map with points from `/geo?display=1` and popups of the shared
 * fields the editor picked. No Kobo request on a page view (FR-47); tiles
 * come from MapTiles.
 */
final class MapRenderer {

	public const HEIGHT_DEFAULT = 450;
	public const HEIGHT_MIN     = 200;
	public const HEIGHT_MAX     = 1200;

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
	 * Sync state (which fields the stored rows were written with).
	 *
	 * @var SyncStateRepository
	 */
	private SyncStateRepository $states;

	/**
	 * Constructor.
	 *
	 * @param FormRepository      $forms    Form storage.
	 * @param FieldPolicies       $policies Field sharing rules.
	 * @param SubmissionReader    $reader   Stored submissions.
	 * @param SyncStateRepository $states   Sync state.
	 */
	public function __construct( FormRepository $forms, FieldPolicies $policies, SubmissionReader $reader, SyncStateRepository $states ) {
		$this->forms    = $forms;
		$this->policies = $policies;
		$this->reader   = $reader;
		$this->states   = $states;
	}

	/**
	 * HTML for these attributes.
	 *
	 * @param array<string, mixed> $attributes Block attributes (formId, popupFields, height, tableUrl, geoField).
	 * @param string               $wrapper    Wrapper attributes, already escaped.
	 * @param bool                 $preview    Whether this is the block editor's preview.
	 * @param bool                 $editor     Whether the viewer can edit the page.
	 */
	public function render( array $attributes, string $wrapper, bool $preview, bool $editor = false ): string {
		$explain = $preview || $editor;
		$onPage  = ! $preview;
		$form    = $this->forms->find( is_numeric( $attributes['formId'] ?? null ) ? (int) $attributes['formId'] : 0 );
		if ( null === $form ) {
			return $preview ? Notice::html( __( 'Choose a published form with a shared location field.', 'qonnect-for-kobotoolbox' ), $wrapper ) : '';
		}
		if ( ! $form->published() ) {
			return $preview ? Notice::html( __( 'This form is not published, so visitors see nothing here. Publish it under Qonnect, Forms.', 'qonnect-for-kobotoolbox' ), $wrapper ) : '';
		}
		if ( $form->displaySettings()->aggregateOnly() ) {
			// FR-50: an aggregate-only form shares only summary counts.
			return $preview || $editor ? Notice::html( __( 'This form shares only summary counts (aggregate only), so maps show visitors nothing. Use a Count block instead.', 'qonnect-for-kobotoolbox' ), $wrapper, ! $preview ) : '';
		}
		$allowed = Allowlist::fromEffective( $form, $this->policies->effective( $form ) );
		$geo     = $allowed->geopointPath();
		if ( null === $geo ) {
			return $explain ? Notice::html( __( 'This form shares no location field, so there is nothing to map. Share a location question to show the map.', 'qonnect-for-kobotoolbox' ), $wrapper, $onPage ) : '';
		}
		$wanted = is_string( $attributes['geoField'] ?? null ) ? trim( (string) $attributes['geoField'] ) : '';
		if ( '' !== $wanted && FieldName::resolve( $wanted, [ $geo ] ) !== $geo ) {
			return $explain ? Notice::html( __( 'The chosen location field is not the form’s shared location field, so visitors see nothing here.', 'qonnect-for-kobotoolbox' ), $wrapper, $onPage ) : '';
		}
		$state = $this->states->state( $form->id() );
		if ( ! CoordinateSource::current( $form, $allowed, null === $state ? null : $state->syncedFields() ) ) {
			return $explain ? Notice::html( __( 'The shared location field changed. The map appears after the next sync.', 'qonnect-for-kobotoolbox' ), $wrapper, $onPage ) : '';
		}

		$popup  = Columns::resolve( $attributes['popupFields'] ?? [], $allowed, false );
		$format = new DisplayFormat( $form );
		$labels = [];
		foreach ( $popup->paths as $path ) {
			$labels[] = [
				'path'  => $path,
				'label' => $format->label( $allowed->field( $path ) ),
			];
		}
		$height = is_numeric( $attributes['height'] ?? null ) ? max( self::HEIGHT_MIN, min( self::HEIGHT_MAX, (int) $attributes['height'] ) ) : self::HEIGHT_DEFAULT;
		$total  = $this->reader->points( $form->id(), $allowed, null, 1 )['total'];
		$tiles  = MapTiles::current();
		$table  = self::tableLink( $attributes['tableUrl'] ?? null );

		$config = [
			'rest'        => rest_url( 'qonnect/v1/geo/' . $form->id() ),
			'fields'      => $popup->paths,
			'labels'      => $labels,
			'tiles'       => $tiles['url'],
			'attribution' => $tiles['attribution'],
			'strings'     => [
				'error'     => __( 'The map could not be loaded. Try again later.', 'qonnect-for-kobotoolbox' ),
				'pending'   => __( 'The map appears after the next sync.', 'qonnect-for-kobotoolbox' ),
				'tooMany'   => __( 'Too many requests. Try again in a minute.', 'qonnect-for-kobotoolbox' ),
				/* translators: 1: points shown, 2: all points. */
				'truncated' => __( 'The map shows the first %1$s of %2$s locations.', 'qonnect-for-kobotoolbox' ),
			],
		];

		if ( 0 === $total ) {
			$summary = __( 'No submissions with a location yet.', 'qonnect-for-kobotoolbox' );
		} elseif ( $total > DataController::MAX_POINTS ) {
			$summary = sprintf( $config['strings']['truncated'], number_format_i18n( DataController::MAX_POINTS ), number_format_i18n( $total ) );
		} else {
			/* translators: 1: number of locations, 2: form name. */
			$summary = sprintf( _n( 'This map shows %1$s location from %2$s.', 'This map shows %1$s locations from %2$s.', $total, 'qonnect-for-kobotoolbox' ), number_format_i18n( $total ), $form->name() );
		}

		$notice = $explain && $popup->dropped > 0
			? '<p class="qonnect-block-notice">' . esc_html(
				sprintf(
					/* translators: %d: number of fields. */
					_n( '%d chosen popup field is not shared and is not shown.', '%d chosen popup fields are not shared and are not shown.', $popup->dropped, 'qonnect-for-kobotoolbox' ),
					$popup->dropped
				)
			) . ( $onPage ? ' <span class="qonnect-block-notice__who">' . esc_html__( 'Only people who can edit this page see this notice.', 'qonnect-for-kobotoolbox' ) . '</span>' : '' ) . '</p>'
			: '';

		return sprintf(
			'<div %1$s>%2$s<div class="qonnect-map__canvas" style="height:%3$dpx" role="region" aria-label="%4$s" data-qonnect-map="%5$s"></div><p class="qonnect-map__summary">%6$s</p>%7$s</div>',
			$wrapper,
			$notice,
			$height,
			/* translators: %s: form name. */
			esc_attr( sprintf( __( 'Map of %s', 'qonnect-for-kobotoolbox' ), $form->name() ) ),
			esc_attr( (string) wp_json_encode( $config ) ),
			esc_html( $summary ),
			'' === $table ? '' : '<p class="qonnect-map__table-link"><a href="' . esc_url( $table, [ 'http', 'https' ] ) . '">' . esc_html__( 'View these submissions as a table', 'qonnect-for-kobotoolbox' ) . '</a></p>'
		);
	}

	/**
	 * The link to a table: an anchor on the page ("#submissions") or an
	 * http(s) address; anything else is dropped.
	 *
	 * @param mixed $value Attribute.
	 */
	public static function tableLink( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value ) {
			return '';
		}
		if ( 0 === strpos( $value, '#' ) ) {
			$anchor = sanitize_html_class( substr( $value, 1 ) );
			return '' === $anchor ? '' : '#' . $anchor;
		}
		$scheme = wp_parse_url( $value, PHP_URL_SCHEME );
		return is_string( $scheme ) && in_array( strtolower( $scheme ), [ 'http', 'https' ], true ) ? $value : '';
	}
}
