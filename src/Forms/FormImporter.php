<?php
/**
 * Registers a Kobo form on the site.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Kobo\Client;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Kobo\SchemaParser;

/**
 * Fetches an asset and the account, parses the definition and saves a
 * snapshot (FR-11, FR-12, FR-14, FR-25). Importing the same asset again
 * refreshes the snapshot of the existing form, in one transaction with the
 * policy changes it implies:
 *
 * - new fields have no policy row, so they start Blocked (default deny);
 * - policies of fields that left the form are kept and marked orphaned;
 * - a shared field that gained a privacy warning (e.g. text became
 *   geopoint) is set back to Blocked, so it needs a new decision.
 *
 * Only the form definition is stored: no submissions are fetched here.
 */
final class FormImporter {

	/**
	 * Layout version of the schema_json snapshot, stored with it.
	 */
	public const SNAPSHOT_VERSION = 1;

	/**
	 * Schema parser.
	 *
	 * @var SchemaParser
	 */
	private SchemaParser $parser;

	/**
	 * Form storage.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Policy storage.
	 *
	 * @var FieldPolicyRepository
	 */
	private FieldPolicyRepository $policies;

	/**
	 * Transaction helper.
	 *
	 * @var Transaction
	 */
	private Transaction $transaction;

	/**
	 * Constructor.
	 *
	 * @param SchemaParser          $parser      Schema parser.
	 * @param FormRepository        $forms       Form storage.
	 * @param FieldPolicyRepository $policies    Policy storage.
	 * @param Transaction           $transaction Transaction helper.
	 */
	public function __construct( SchemaParser $parser, FormRepository $forms, FieldPolicyRepository $policies, Transaction $transaction ) {
		$this->parser      = $parser;
		$this->forms       = $forms;
		$this->policies    = $policies;
		$this->transaction = $transaction;
	}

	/**
	 * Imports one asset of a saved connection.
	 *
	 * @param Connection $connection Saved connection.
	 * @param Client     $client     Client for that connection.
	 * @param string     $assetUid   Asset uid.
	 * @return ImportResult The form, whether it was created, and what changed.
	 * @throws KoboException             On any Kobo failure.
	 * @throws FormNotImportable         For library items and undeployed surveys.
	 * @throws FormNotSaved              When the row cannot be written.
	 * @throws \InvalidArgumentException For a malformed uid or a connection without id.
	 */
	public function import( Connection $connection, Client $client, string $assetUid ): ImportResult {
		$connectionId = $connection->id();
		if ( null === $connectionId ) {
			throw new \InvalidArgumentException( 'Only saved connections can import forms.' );
		}

		$asset = $client->getAsset( $assetUid );
		if ( ! $asset->isSurvey() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new FormNotImportable( FormNotImportable::REASON_NOT_A_SURVEY, 'This Kobo item is a library item, not a form.' );
		}
		if ( ! $asset->isDeployed() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new FormNotImportable( FormNotImportable::REASON_NOT_DEPLOYED, 'This form is not deployed in Kobo yet.' );
		}
		$account = $client->account();

		$content = $asset->content();
		$fields  = $this->parser->parse( $content );
		$embed   = EmbedAccess::fromKobo( $account, $asset );
		$schema  = [
			'snapshot_version'    => self::SNAPSHOT_VERSION,
			'fetched_at'          => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'version_id'          => $asset->versionId(),
			'deployed_version_id' => $asset->deployedVersionId(),
			'deployed'            => $asset->isDeployed(),
			'deployment_status'   => $asset->deploymentStatus(),
			'default_language'    => $asset->defaultLanguage(),
			'languages'           => $this->parser->languages( $content ),
			'fields'              => array_map( static fn( Field $f ): array => $f->toArray(), $fields ),
			'embed'               => $embed->toArray(),
			// The full-page form, for "Open the form in a new tab".
			'form_url'            => $asset->deploymentLinks()['url'] ?? null,
			// The definition as Kobo sent it, readable again without a Kobo call.
			'content'             => $content,
		];

		$previous = $this->forms->findByAsset( $connectionId, $asset->uid() );
		$diff     = SchemaDiff::compare( null === $previous ? [] : $previous->fields(), $fields );

		$result = $this->transaction->run(
			function () use ( $connectionId, $asset, $schema, $fields, $diff ): ImportResult {
				[ $form, $created ] = $this->forms->save(
					$connectionId,
					$asset->uid(),
					$asset->xformIdString() ?? $asset->uid(),
					'' !== $asset->name() ? $asset->name() : $asset->uid(),
					$asset->enketoUrl(),
					$schema,
					$asset->deployedVersionId() ?? $asset->versionId()
				);
				if ( $created ) {
					// Default deny: no policy rows, so every field starts Blocked.
					return new ImportResult( $form, true, $diff );
				}
				$current   = array_map( static fn( Field $f ): string => $f->path(), array_filter( $fields, static fn( Field $f ): bool => $f->hasValue() ) );
				$orphaned  = $this->policies->orphanMissing( $form->id(), array_values( $current ) );
				$reblocked = $this->policies->block( $form->id(), $diff->newlySensitive() );
				return new ImportResult( $form, false, $diff, $orphaned, $reblocked );
			}
		);
		if ( $result->created() ) {
			/**
			 * A form was registered (the scheduler gives it its sync event).
			 *
			 * @param int $formId Form id.
			 */
			do_action( 'qonnect_form_registered', $result->form()->id() );
		}
		return $result;
	}
}
