<?php
/**
 * Submission Count block and [qonnect_count] output.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks\Renderers;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\FieldName;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Privacy\PrivacyRules;
use Qonnect\Kobo\Privacy\SmallCounts;
use Qonnect\Kobo\Privacy\StrictRules;
use Qonnect\Kobo\Store\DataQuery;
use Qonnect\Kobo\Store\SubmissionReader;
use Qonnect\Kobo\Support\ResponseCache;

/**
 * The number of stored submissions of a form (FR-40), optionally filtered by
 * equality on shared choice, number and date fields, rendered on the server
 * from the local tables and the response cache (FR-47): no Kobo request and
 * no front-end script. The cache entry is the one `/count` uses for the
 * same filters, so both stay in step.
 *
 * A missing or unpublished form, or a filter on a field that is no longer
 * shared, renders nothing for visitors (FR-16, FR-13); the editor preview
 * says why. The number uses the form's number format (FR-15).
 */
final class CountRenderer {

	public const MAX_FILTERS = 10;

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
	public function __construct( FormRepository $forms, FieldPolicies $policies, SubmissionReader $reader, ResponseCache $cache, ?PrivacyRules $rules = null ) {
		$this->rules    = $rules ?? new StrictRules();
		$this->forms    = $forms;
		$this->policies = $policies;
		$this->reader   = $reader;
		$this->cache    = $cache;
	}

	/**
	 * HTML for these attributes.
	 *
	 * @param array<string, mixed> $attributes Block attributes (formId, filters, label, prefix, suffix).
	 * @param string               $wrapper    Wrapper attributes, already escaped.
	 * @param bool                 $preview    Whether this is the block editor's preview.
	 * @param bool                 $editor     Whether the viewer can edit the page (sees why a block is empty).
	 */
	public function render( array $attributes, string $wrapper, bool $preview, bool $editor = false ): string {
		$form = $this->forms->find( is_numeric( $attributes['formId'] ?? null ) ? (int) $attributes['formId'] : 0 );
		if ( null === $form ) {
			return $preview ? Notice::html( __( 'Choose a published form to count its submissions.', 'qonnect-for-kobotoolbox' ), $wrapper ) : '';
		}
		if ( ! $form->published() ) {
			return $preview ? Notice::html( __( 'This form is not published, so visitors see nothing here. Publish it under Qonnect, Forms.', 'qonnect-for-kobotoolbox' ), $wrapper ) : '';
		}
		$allowed = Allowlist::fromEffective( $form, $this->policies->effective( $form ) );
		$filters = self::filters( $attributes['filters'] ?? [], $allowed );
		if ( null === $filters ) {
			return $preview || $editor ? Notice::html( __( 'A filter is not valid or uses a field that is not shared, so visitors see nothing here. Change the filters.', 'qonnect-for-kobotoolbox' ), $wrapper, ! $preview ) : '';
		}

		$format  = $form->displaySettings()->toArray()['number_format'] ?? 'site';
		$format  = is_string( $format ) ? $format : 'site';
		$warning = '';
		if ( $form->displaySettings()->aggregateOnly() ) {
			// The minimum group size governs filtered counts only here.
			if ( ( $preview || $editor ) && [] !== $filters && 1 === $this->rules->minGroupSize( $form ) ) {
				$warning = Notice::exactGroups( ! $preview );
			}
			$shown = $this->aggregateOnlyNumber( $form, $filters, $allowed, $format );
			if ( null === $shown ) {
				return $preview || $editor ? Notice::html( $this->hiddenReason( $filters ), $wrapper, ! $preview ) : '';
			}
		} else {
			$args = [
				'filters' => $filters,
				'from'    => null,
				'to'      => null,
			];
			$body = $this->cache->get( $form->id(), 'count', $args, $allowed );
			if ( null === $body || ! isset( $body['count'] ) ) {
				$query          = new DataQuery();
				$query->filters = $filters;
				$body           = [
					'form_id' => $form->id(),
					'count'   => $this->reader->countMatching( $form->id(), $query ),
				];
				$this->cache->set( $form->id(), 'count', $args, $allowed, $body );
			}
			$shown = self::number( (int) $body['count'], $format );
		}

		$prefix = self::text( $attributes['prefix'] ?? '' );
		$suffix = self::text( $attributes['suffix'] ?? '' );
		$label  = self::text( $attributes['label'] ?? '' );
		return sprintf(
			'<div %1$s><p class="qonnect-count__value">%2$s<span class="qonnect-count__number">%3$s</span>%4$s</p>%5$s%6$s</div>',
			$wrapper,
			'' === $prefix ? '' : '<span class="qonnect-count__prefix">' . esc_html( $prefix ) . '</span> ',
			esc_html( $shown ),
			'' === $suffix ? '' : ' <span class="qonnect-count__suffix">' . esc_html( $suffix ) . '</span>',
			'' === $label ? '' : '<p class="qonnect-count__label">' . esc_html( $label ) . '</p>',
			$warning
		);
	}

	/**
	 * Privacy choices (the minimum group size in force).
	 *
	 * @var PrivacyRules
	 */
	private PrivacyRules $rules;

	/**
	 * The number an aggregate-only form may show for these filters (FR-50,
	 * Privacy\SmallCounts): the exact count, "Fewer than k", or null for
	 * nothing. Cached with the same arguments as GET /count.
	 *
	 * @param Form                  $form    Form.
	 * @param array<string, string> $filters Valid filters.
	 * @param Allowlist             $allowed Shared fields now.
	 * @param string                $format  Number format.
	 */
	private function aggregateOnlyNumber( Form $form, array $filters, Allowlist $allowed, string $format ): ?string {
		$query          = new DataQuery();
		$query->filters = $filters;
		if ( null !== SmallCounts::refusal( $query ) ) {
			return null;
		}
		$k    = $this->rules->minGroupSize( $form );
		$args = [
			'filters'        => $filters,
			'aggregate_only' => true,
			'k'              => $k,
		];
		$body = $this->cache->get( $form->id(), 'count', $args, $allowed );
		if ( null === $body || ! array_key_exists( 'fewer_than', $body ) ) {
			$body = SmallCounts::body( $this->reader, $form, $query, $k );
			$this->cache->set( $form->id(), 'count', $args, $allowed, $body );
		}
		if ( null !== $body['count'] ) {
			return self::number( (int) $body['count'], $format );
		}
		if ( null !== $body['fewer_than'] ) {
			/* translators: %s: minimum group size, such as 5. */
			return sprintf( __( 'Fewer than %s', 'qonnect-for-kobotoolbox' ), self::number( (int) $body['fewer_than'], $format ) );
		}
		return null;
	}

	/**
	 * Why an aggregate-only count shows nothing, for editors.
	 *
	 * @param array<string, string> $filters Filters.
	 */
	private function hiddenReason( array $filters ): string {
		if ( count( $filters ) > 1 ) {
			return __( 'This form shares only summary counts, so a count can use one filter at most. Visitors see nothing here. Remove a filter.', 'qonnect-for-kobotoolbox' );
		}
		return __( 'This count is hidden so that smaller groups beside it cannot be worked out (the form shares only summary counts, with a minimum group size). Visitors see nothing here.', 'qonnect-for-kobotoolbox' );
	}

	/**
	 * Valid filters (path => value, sorted), or null when one is not a shared
	 * indexed field or not a short scalar value. A key may be a full path or
	 * a bare question name that matches exactly one shared indexed field
	 * (`lga` for `respondent/lga`), as people write in shortcodes.
	 *
	 * @param mixed     $value   Attribute value.
	 * @param Allowlist $allowed Shared fields now.
	 * @return array<string, string>|null
	 */
	public static function filters( $value, Allowlist $allowed ): ?array {
		if ( ! is_array( $value ) || count( $value ) > self::MAX_FILTERS ) {
			return null;
		}
		$indexed = $allowed->indexedPaths();
		$out     = [];
		foreach ( $value as $key => $wanted ) {
			if ( null === $wanted || '' === $wanted ) {
				continue; // "Any".
			}
			$path = FieldName::resolve( (string) $key, $indexed );
			if ( null === $path || ! is_scalar( $wanted ) || mb_strlen( (string) $wanted ) > 190 ) {
				return null;
			}
			$out[ $path ] = (string) $wanted;
		}
		ksort( $out );
		return $out;
	}

	/**
	 * A whole number in one of the FR-15 number formats.
	 *
	 * @param int    $number Number.
	 * @param string $format site, plain, comma_dot, dot_comma or space_comma.
	 */
	public static function number( int $number, string $format ): string {
		switch ( $format ) {
			case 'plain':
				return (string) $number;
			case 'comma_dot':
				return number_format( $number, 0, '.', ',' );
			case 'dot_comma':
				return number_format( $number, 0, ',', '.' );
			case 'space_comma':
				return number_format( $number, 0, ',', "\u{00A0}" );
			default:
				return number_format_i18n( $number );
		}
	}

	/**
	 * A string attribute, trimmed.
	 *
	 * @param mixed $value Attribute value.
	 */
	private static function text( $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}
}
