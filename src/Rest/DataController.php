<?php
/**
 * Public read routes over the stored submissions.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Blocks\Format\DisplayFormat;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Privacy\CoordinateSource;
use Qonnect\Kobo\Privacy\PrivacyRules;
use Qonnect\Kobo\Privacy\SmallCounts;
use Qonnect\Kobo\Privacy\StrictRules;
use Qonnect\Kobo\Store\DataQuery;
use Qonnect\Kobo\Store\StoredSubmission;
use Qonnect\Kobo\Store\SubmissionReader;
use Qonnect\Kobo\Store\Values;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Support\RateLimiter;
use Qonnect\Kobo\Support\ResponseCache;
use Qonnect\Kobo\Sync\SyncStateRepository;

/**
 * GET /data/{form}, /count/{form}, /geo/{form} (FR-40, FR-41, FR-42, FR-47;
 * SEC-04, SEC-07).
 *
 * These routes are public: any visitor may read the shared fields of a
 * registered, published form (the fields the administrator chose to share
 * are the ones blocks show to visitors). Aggregate only (FR-50) and the
 * privacy rules apply on top.
 *
 * - Local tables and caches only: this class has no Kobo client, so a
 *   page view never calls Kobo (FR-47).
 * - Every requested, sorted or filtered field is checked against the
 *   form's current allowlist; a field that is not shared is refused with
 *   400 and no value (SEC-04). Sorting is on shared fields outside
 *   repeats; filters are equality on shared indexed fields (select_one,
 *   integer, decimal, date) and a date range on _submission_time.
 * - Text search runs on stored values only (never keys), and only while
 *   the stored rows hold exactly the shared fields: just after a field was
 *   blocked, until the next sync purges it, search answers 409 so it cannot
 *   match the blocked answers. The map waits the same way (409) when the
 *   shared geopoint changed, as stored coordinates come from the old one.
 * - Responses are cached by the form's cache version and its shared fields
 *   (ResponseCache); by default 60 requests a minute per client IP
 *   (RateLimiter, filter qonnect_rate_limit),
 *   except for administrators.
 * - Only counts: no grouping.
 * - `display=1` on /data and /geo returns every value as text in the form's
 *   display formats (DisplayFormat), as the Table and Map blocks show them.
 */
final class DataController extends RestController {

	public const PER_PAGE_DEFAULT = 25;
	public const PER_PAGE_MAX     = 100;
	public const MAX_FIELDS       = 50;
	public const MAX_FILTERS      = 10;
	public const MAX_POINTS       = 2000;
	public const MAX_SEARCH       = 100;

	public const E_FORM_NOT_FOUND     = 'qonnect_form_not_found';
	public const E_FIELD_NOT_SHARED   = 'qonnect_field_not_shared';
	public const E_SORT_INVALID       = 'qonnect_sort_invalid';
	public const E_FILTER_INVALID     = 'qonnect_filter_invalid';
	public const E_DATE_INVALID       = 'qonnect_date_invalid';
	public const E_SEARCH_UNAVAILABLE = 'qonnect_search_unavailable';
	public const E_GEO_UNAVAILABLE    = 'qonnect_geo_unavailable';
	public const E_BBOX_INVALID       = 'qonnect_bbox_invalid';
	public const E_TOO_MANY_REQUESTS  = 'qonnect_too_many_requests';
	public const E_TOO_MANY_FIELDS    = 'qonnect_too_many_fields';
	public const E_GEO_PENDING        = 'qonnect_geo_pending';
	public const E_AGGREGATE_ONLY     = 'qonnect_aggregate_only';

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
	 * Sync state (whether stored rows match the shared fields).
	 *
	 * @var SyncStateRepository
	 */
	private SyncStateRepository $states;

	/**
	 * Response cache.
	 *
	 * @var ResponseCache
	 */
	private ResponseCache $cache;

	/**
	 * Rate limiter.
	 *
	 * @var RateLimiter
	 */
	private RateLimiter $limiter;

	/**
	 * Privacy choices (the minimum group size in force).
	 *
	 * @var PrivacyRules
	 */
	private PrivacyRules $rules;

	/**
	 * Constructor.
	 *
	 * @param FormRepository      $forms    Form storage.
	 * @param FieldPolicies       $policies Field sharing rules.
	 * @param SubmissionReader    $reader   Stored submissions.
	 * @param SyncStateRepository $states   Sync state.
	 * @param ResponseCache       $cache    Response cache.
	 * @param RateLimiter         $limiter  Rate limiter.
	 */
	public function __construct( FormRepository $forms, FieldPolicies $policies, SubmissionReader $reader, SyncStateRepository $states, ResponseCache $cache, RateLimiter $limiter, ?PrivacyRules $rules = null ) {
		$this->rules    = $rules ?? new StrictRules();
		$this->forms    = $forms;
		$this->policies = $policies;
		$this->reader   = $reader;
		$this->states   = $states;
		$this->cache    = $cache;
		$this->limiter  = $limiter;
	}

	/**
	 * Registers the routes. Runs on rest_api_init.
	 */
	public function registerRoutes(): void {
		foreach ( [
			'data'  => 'data',
			'count' => 'count',
			'geo'   => 'geo',
		] as $route => $handler ) {
			register_rest_route(
				self::NAMESPACE,
				'/' . $route . '/(?P<id>\d+)',
				[
					[
						'methods'             => 'GET',
						'callback'            => [ $this, $handler ],
						// Public by design: visitors read published data. The
						// handler checks the form's Publish switch, the field allowlist
						// and the rate limit before it reads anything.
						'permission_callback' => '__return_true',
					],
				]
			);
		}
	}

	/**
	 * GET /data/{form}: one page of rows with the requested shared fields.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function data( \WP_REST_Request $request ) {
		return $this->serve(
			$request,
			'data',
			function ( Form $form, Allowlist $allowed ) use ( $request ) {
				$fields = $this->fields( $request->get_param( 'fields' ), $allowed, $allowed->paths(), true );
				if ( $fields instanceof \WP_Error ) {
					return $fields;
				}
				$query = $this->query( $request, $allowed, $form );
				if ( $query instanceof \WP_Error ) {
					return $query;
				}
				$display = self::flag( $request->get_param( 'display' ) );
				$args    = [
					'fields'   => $fields,
					'display'  => $display,
					'page'     => $query->page,
					'per_page' => $query->perPage,
					'search'   => $query->search,
					'sort'     => $query->sortPath,
					'order'    => $query->sortDir,
					'filters'  => $query->filters,
					'from'     => $query->from,
					'to'       => $query->to,
				];
				return [
					$args,
					function () use ( $form, $allowed, $query, $fields, $display ): array {
						$found  = $this->reader->search( $form->id(), $allowed, $query );
						$format = $display ? new DisplayFormat( $form ) : null;
						return [
							'form_id'     => $form->id(),
							'page'        => $query->page,
							'per_page'    => $query->perPage,
							'total'       => $found['total'],
							'total_pages' => (int) max( 1, ceil( $found['total'] / $query->perPage ) ),
							'fields'      => $fields,
							'rows'        => array_map( static fn( StoredSubmission $s ): array => self::row( $s, $fields, $allowed, $format ), $found['rows'] ),
						];
					},
				];
			}
		);
	}

	/**
	 * GET /count/{form}: number of matching submissions (FR-40).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function count( \WP_REST_Request $request ) {
		return $this->serve(
			$request,
			'count',
			function ( Form $form, Allowlist $allowed ) use ( $request ) {
				$query = $this->query( $request, $allowed, $form, false );
				if ( $query instanceof \WP_Error ) {
					return $query;
				}
				if ( $form->displaySettings()->aggregateOnly() ) {
					$refusal = SmallCounts::refusal( $query );
					if ( null !== $refusal ) {
						return self::error( self::E_AGGREGATE_ONLY, __( 'This form shares only summary counts: a count can use one filter and no date range.', 'qonnect-for-kobotoolbox' ), 400, [ 'reason' => $refusal ] );
					}
					$k = $this->rules->minGroupSize( $form );
					return [
						[
							'filters'        => $query->filters,
							'aggregate_only' => true,
							'k'              => $k,
						],
						fn(): array => SmallCounts::body( $this->reader, $form, $query, $k ),
					];
				}
				return [
					[
						'filters' => $query->filters,
						'from'    => $query->from,
						'to'      => $query->to,
					],
					fn(): array => [
						'form_id' => $form->id(),
						'count'   => $this->reader->countMatching( $form->id(), $query ),
					],
				];
			}
		);
	}

	/**
	 * GET /geo/{form}: points of the shared geopoint with popup fields (FR-42).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function geo( \WP_REST_Request $request ) {
		return $this->serve(
			$request,
			'geo',
			function ( Form $form, Allowlist $allowed ) use ( $request ) {
				if ( null === $allowed->geopointPath() ) {
					return self::error( self::E_GEO_UNAVAILABLE, __( 'This form shares no location field, so it has no map data.', 'qonnect-for-kobotoolbox' ), 400 );
				}
				$state = $this->states->state( $form->id() );
				if ( ! CoordinateSource::current( $form, $allowed, null === $state ? null : $state->syncedFields() ) ) {
					return self::error( self::E_GEO_PENDING, __( 'The map will be available after the next sync applies the latest field changes.', 'qonnect-for-kobotoolbox' ), 409 );
				}
				$fields = $this->fields( $request->get_param( 'fields' ), $allowed, [], false );
				if ( $fields instanceof \WP_Error ) {
					return $fields;
				}
				$bbox = self::bbox( $request->get_param( 'bbox' ) );
				if ( $bbox instanceof \WP_Error ) {
					return $bbox;
				}
				$display = self::flag( $request->get_param( 'display' ) );
				return [
					[
						'fields'  => $fields,
						'display' => $display,
						'bbox'    => $bbox,
					],
					function () use ( $form, $allowed, $fields, $bbox, $display ): array {
						$found  = $this->reader->points( $form->id(), $allowed, $bbox, self::MAX_POINTS );
						$format = $display ? new DisplayFormat( $form ) : null;
						$points = [];
						foreach ( $found['rows'] as $submission ) {
							$coordinates = $submission->coordinates();
							if ( null !== $coordinates ) {
								$points[] = [
									'lat'    => $coordinates[0],
									'lng'    => $coordinates[1],
									'values' => self::values( $submission->data(), $fields, $allowed, $format ),
								];
							}
						}
						return [
							'form_id'   => $form->id(),
							'total'     => $found['total'],
							'truncated' => $found['total'] > count( $points ),
							'points'    => $points,
						];
					},
				];
			}
		);
	}

	/**
	 * Rate limit, form, allowlist, then a cached or fresh response.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param string                                 $route   Route name.
	 * @param callable(Form, Allowlist): (\WP_Error|array{0: array<string, mixed>, 1: callable(): array<string, mixed>}) $prepare Validates; returns cache arguments and a builder.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function serve( \WP_REST_Request $request, string $route, callable $prepare ) {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			$wait = $this->limiter->hit( RateLimiter::clientIp() );
			if ( $wait > 0 ) {
				$error = self::error( self::E_TOO_MANY_REQUESTS, __( 'Too many requests. Try again in a minute.', 'qonnect-for-kobotoolbox' ), 429, [ 'retry_after' => $wait ] );
				return $error;
			}
		}
		$form = $this->forms->find( (int) $request->get_param( 'id' ) );
		if ( null === $form || ! $form->published() ) {
			// An unpublished form answers exactly like a missing one (FR-16).
			return self::error( self::E_FORM_NOT_FOUND, __( 'That form is not registered on this site.', 'qonnect-for-kobotoolbox' ), 404 );
		}
		if ( in_array( $route, [ 'data', 'geo' ], true ) && $form->displaySettings()->aggregateOnly() ) {
			// FR-50: this form's answers leave the site only as summary counts.
			return self::error( self::E_AGGREGATE_ONLY, __( 'This form shares only summary counts, not its submissions.', 'qonnect-for-kobotoolbox' ), 403 );
		}
		$allowed  = Allowlist::fromEffective( $form, $this->policies->effective( $form ) );
		$prepared = $prepare( $form, $allowed );
		if ( $prepared instanceof \WP_Error ) {
			return $prepared;
		}
		[ $args, $build ] = $prepared;
		$body             = $this->cache->get( $form->id(), $route, $args, $allowed );
		$hit              = null !== $body;
		if ( null === $body ) {
			$body = $build();
			$this->cache->set( $form->id(), $route, $args, $allowed, $body );
		}
		$response = new \WP_REST_Response( $body, 200 );
		$response->header( 'X-Qonnect-Cache', $hit ? 'hit' : 'miss' );
		return $response;
	}

	/**
	 * Requested fields, each shared (or `_submission_time`), else 400.
	 *
	 * @param mixed     $value      Request value: array or comma-separated.
	 * @param Allowlist $allowed    Shared fields now.
	 * @param string[]  $fallback   Fields when none are asked for.
	 * @param bool      $allowTime  Whether `_submission_time` may be asked for.
	 * @return string[]|\WP_Error
	 */
	private function fields( $value, Allowlist $allowed, array $fallback, bool $allowTime ) {
		if ( null === $value || '' === $value || [] === $value ) {
			return $fallback;
		}
		$list = is_array( $value ) ? $value : explode( ',', (string) $value );
		$list = array_values( array_unique( array_filter( array_map( static fn( $f ): string => trim( is_scalar( $f ) ? (string) $f : '' ), $list ), static fn( string $f ): bool => '' !== $f ) ) );
		if ( count( $list ) > self::MAX_FIELDS ) {
			return self::error( self::E_TOO_MANY_FIELDS, __( 'Too many fields requested.', 'qonnect-for-kobotoolbox' ), 400, [ 'max' => self::MAX_FIELDS ] );
		}
		$refused = array_values( array_filter( $list, static fn( string $f ): bool => ! $allowed->allows( $f ) && ! ( $allowTime && DataQuery::SORT_TIME === $f ) ) );
		if ( [] !== $refused ) {
			// The names come from the request; no value is ever returned.
			return self::error( self::E_FIELD_NOT_SHARED, __( 'Some requested fields are not shared on this site.', 'qonnect-for-kobotoolbox' ), 400, [ 'fields' => array_map( 'sanitize_text_field', $refused ) ] );
		}
		return $list;
	}

	/**
	 * Paging, search, sort, filters and dates, each checked.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request    Request.
	 * @param Allowlist                              $allowed    Shared fields now.
	 * @param Form                                   $form       Form.
	 * @param bool                                   $withRows   Whether paging, search and sort apply.
	 * @return DataQuery|\WP_Error
	 */
	private function query( \WP_REST_Request $request, Allowlist $allowed, Form $form, bool $withRows = true ) {
		$query = new DataQuery();
		if ( $withRows ) {
			$query->page    = self::intParam( $request->get_param( 'page' ), 1, 1, 100000 );
			$query->perPage = self::intParam( $request->get_param( 'per_page' ), self::PER_PAGE_DEFAULT, 1, self::PER_PAGE_MAX );

			$sort = $request->get_param( 'sort' );
			if ( is_string( $sort ) && '' !== $sort && DataQuery::SORT_TIME !== $sort ) {
				$field = $allowed->field( $sort );
				if ( null === $field || $field->inRepeat() ) {
					return self::error( self::E_SORT_INVALID, __( 'Results can be sorted only by a shared field outside repeat groups.', 'qonnect-for-kobotoolbox' ), 400 );
				}
				$query->sortPath    = $sort;
				$query->sortNumeric = in_array( $field->type(), [ 'integer', 'decimal' ], true );
			}
			$order = $request->get_param( 'order' );
			if ( null !== $order && '' !== $order ) {
				if ( ! in_array( $order, [ 'asc', 'desc' ], true ) ) {
					return self::error( self::E_SORT_INVALID, __( 'The order must be "asc" or "desc".', 'qonnect-for-kobotoolbox' ), 400 );
				}
				$query->sortDir = (string) $order;
			}

			$search = $request->get_param( 'search' );
			if ( is_string( $search ) && '' !== trim( $search ) ) {
				$state = $this->states->state( $form->id() );
				if ( null === $state || $state->syncedFields() !== $allowed->paths() ) {
					return self::error( self::E_SEARCH_UNAVAILABLE, __( 'Search is unavailable until the next sync applies the latest field changes.', 'qonnect-for-kobotoolbox' ), 409 );
				}
				$query->search = mb_substr( sanitize_text_field( $search ), 0, self::MAX_SEARCH );
			}
		}

		$filters = $request->get_param( 'filters' );
		if ( null !== $filters && '' !== $filters ) {
			if ( is_string( $filters ) ) {
				$filters = json_decode( $filters, true );
			}
			if ( ! is_array( $filters ) || count( $filters ) > self::MAX_FILTERS ) {
				return self::error( self::E_FILTER_INVALID, __( 'Filters must be an object of field to value.', 'qonnect-for-kobotoolbox' ), 400 );
			}
			$indexed = array_flip( $allowed->indexedPaths() );
			foreach ( $filters as $path => $value ) {
				if ( ! isset( $indexed[ (string) $path ] ) || ! is_scalar( $value ) || mb_strlen( (string) $value ) > 190 ) {
					return self::error( self::E_FILTER_INVALID, __( 'Filters work only on shared choice, number and date fields.', 'qonnect-for-kobotoolbox' ), 400 );
				}
				$query->filters[ (string) $path ] = (string) $value;
			}
			ksort( $query->filters );
		}

		foreach ( [
			'from' => '00:00:00',
			'to'   => '23:59:59',
		] as $param => $time ) {
			$value = $request->get_param( $param );
			if ( null === $value || '' === $value ) {
				continue;
			}
			$parsed = self::date( $value, $time );
			if ( null === $parsed ) {
				return self::error( self::E_DATE_INVALID, __( 'Dates must look like 2026-01-31.', 'qonnect-for-kobotoolbox' ), 400 );
			}
			$query->{$param} = $parsed;
		}
		return $query;
	}

	/**
	 * One table row: submission time when asked for, and the requested
	 * values; in display mode every value is text in the form's formats,
	 * and the submission time is one of the values.
	 *
	 * @param StoredSubmission   $submission Filtered submission.
	 * @param string[]           $fields     Requested fields.
	 * @param Allowlist          $allowed    Shared fields now.
	 * @param DisplayFormat|null $format     Display formats, or null for raw values.
	 * @return array<string, mixed>
	 */
	private static function row( StoredSubmission $submission, array $fields, Allowlist $allowed, ?DisplayFormat $format ): array {
		if ( null !== $format ) {
			$values = [];
			foreach ( $fields as $path ) {
				$values[ $path ] = DataQuery::SORT_TIME === $path
					? $format->value( null, $submission->submittedAt() )
					: $format->value( $allowed->field( $path ), Values::at( $submission->data(), $path ) );
			}
			return [ 'values' => $values ];
		}
		$row = [];
		if ( in_array( DataQuery::SORT_TIME, $fields, true ) ) {
			$row['submitted_at'] = self::iso( $submission->submittedAt() );
		}
		$row['values'] = self::values( $submission->data(), array_values( array_diff( $fields, [ DataQuery::SORT_TIME ] ) ), $allowed, null );
		return $row;
	}

	/**
	 * Values of the requested paths from filtered answers; a question inside a
	 * repeat gives the list of its answers across the items (text in display
	 * mode).
	 *
	 * @param array<string, mixed> $data    Filtered answers.
	 * @param string[]             $fields  Paths.
	 * @param Allowlist            $allowed Shared fields now.
	 * @param DisplayFormat|null   $format  Display formats, or null for raw values.
	 * @return array<string, mixed>
	 */
	private static function values( array $data, array $fields, Allowlist $allowed, ?DisplayFormat $format ): array {
		$out = [];
		foreach ( $fields as $path ) {
			$value        = Values::at( $data, $path );
			$out[ $path ] = null === $format ? $value : $format->value( $allowed->field( $path ), $value );
		}
		return $out;
	}

	/**
	 * A boolean query parameter (1, true, yes).
	 *
	 * @param mixed $value Request value.
	 */
	private static function flag( $value ): bool {
		return true === $value || in_array( is_scalar( $value ) ? strtolower( (string) $value ) : '', [ '1', 'true', 'yes' ], true );
	}

	/**
	 * Bounding box "south,west,north,east", or null.
	 *
	 * @param mixed $value Request value.
	 * @return array{0: float, 1: float, 2: float, 3: float}|\WP_Error|null
	 */
	private static function bbox( $value ) {
		if ( null === $value || '' === $value ) {
			return null;
		}
		$parts = array_map( 'trim', explode( ',', is_scalar( $value ) ? (string) $value : '' ) );
		if ( 4 !== count( $parts ) || [] !== array_filter( $parts, static fn( string $p ): bool => ! is_numeric( $p ) ) ) {
			return self::error( self::E_BBOX_INVALID, __( 'The map area must be south,west,north,east.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		[ $south, $west, $north, $east ] = array_map( 'floatval', $parts );
		if ( $south < -90 || $north > 90 || $south > $north || $west < -180 || $east > 180 || $west > $east ) {
			return self::error( self::E_BBOX_INVALID, __( 'The map area must be south,west,north,east.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		return [ $south, $west, $north, $east ];
	}

	/**
	 * Y-m-d (with $time) or an ISO date-time to a valid DATETIME (UTC), or
	 * null. MySQL 8 refuses a query with a date that does not exist, so a day
	 * past the end of its month (2026-02-31) becomes the nearest limit: the
	 * start of the next month for `from`, the end of that month for `to`.
	 *
	 * @param mixed  $value Request value.
	 * @param string $time  Time for a date alone: 00:00:00 for `from`.
	 */
	private static function date( $value, string $time ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			$stamp = strtotime( $value . ' ' . $time . ' UTC' );
			if ( false !== $stamp && ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				$next  = strtotime( sprintf( '%s-%02d-01 00:00:00 UTC', $m[1], max( 1, (int) $m[2] ) ) . ( (int) $m[2] > 0 && (int) $m[3] > 0 ? ' +1 month' : '' ) );
				$stamp = false === $next || '00:00:00' === $time ? $next : $next - 1;
			}
		} elseif ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})?$/', $value ) ) {
			$stamp = strtotime( $value );
		} else {
			return null;
		}
		if ( false === $stamp ) {
			return null;
		}
		// The years a DATETIME can hold.
		$first = (int) strtotime( '1000-01-01 00:00:00 UTC' );
		$last  = (int) strtotime( '9999-12-31 23:59:59 UTC' );
		return gmdate( 'Y-m-d H:i:s', max( $first, min( $last, $stamp ) ) );
	}

	/**
	 * Integer request parameter, clamped; the default when not numeric.
	 *
	 * @param mixed $value    Request value.
	 * @param int   $fallback Default.
	 * @param int   $min      Minimum.
	 * @param int   $max      Maximum.
	 */
	private static function intParam( $value, int $fallback, int $min, int $max ): int {
		return is_numeric( $value ) ? max( $min, min( $max, (int) $value ) ) : $fallback;
	}
}
