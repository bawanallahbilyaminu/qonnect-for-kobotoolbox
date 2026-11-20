<?php
/**
 * Registered form entity.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * A Kobo form registered on the site (row of qonnect_forms; FR-11).
 *
 * The schema is a snapshot of the Kobo definition taken at import:
 * parsed fields, languages, version ids, embed access and the raw content.
 */
final class Form {

	/**
	 * Row id.
	 *
	 * @var int
	 */
	private int $id;

	/**
	 * Connection id.
	 *
	 * @var int
	 */
	private int $connectionId;

	/**
	 * Kobo asset uid.
	 *
	 * @var string
	 */
	private string $assetUid;

	/**
	 * XForm id string.
	 *
	 * @var string
	 */
	private string $xformIdString;

	/**
	 * Form name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Enketo URL for embedding.
	 *
	 * @var string|null
	 */
	private ?string $enketoUrl;

	/**
	 * Decoded schema snapshot.
	 *
	 * @var array<string, mixed>
	 */
	private array $schema;

	/**
	 * Kobo version id of the snapshot.
	 *
	 * @var string|null
	 */
	private ?string $schemaVersion;

	/**
	 * Creation time (UTC).
	 *
	 * @var string|null
	 */
	private ?string $createdAt;

	/**
	 * Last update time (UTC).
	 *
	 * @var string|null
	 */
	private ?string $updatedAt;

	/**
	 * When the shared fields were published to visitors (UTC), or null.
	 *
	 * @var string|null
	 */
	private ?string $publishedAt;

	/**
	 * Decoded settings_json.
	 *
	 * @var array<string, mixed>
	 */
	private array $settings;

	/**
	 * Constructor.
	 *
	 * @param int                  $id            Row id.
	 * @param int                  $connectionId  Connection id.
	 * @param string               $assetUid      Asset uid.
	 * @param string               $xformIdString XForm id string.
	 * @param string               $name          Name.
	 * @param string|null          $enketoUrl     Enketo URL.
	 * @param array<string, mixed> $schema        Schema snapshot.
	 * @param string|null          $schemaVersion Kobo version id.
	 * @param string|null          $createdAt     Creation time.
	 * @param string|null          $updatedAt     Update time.
	 * @param array<string, mixed> $settings      Decoded settings_json.
	 * @param string|null          $publishedAt   Publication time, or null.
	 */
	public function __construct( int $id, int $connectionId, string $assetUid, string $xformIdString, string $name, ?string $enketoUrl, array $schema, ?string $schemaVersion, ?string $createdAt = null, ?string $updatedAt = null, array $settings = [], ?string $publishedAt = null ) {
		$this->id            = $id;
		$this->connectionId  = $connectionId;
		$this->assetUid      = $assetUid;
		$this->xformIdString = $xformIdString;
		$this->name          = $name;
		$this->enketoUrl     = $enketoUrl;
		$this->schema        = $schema;
		$this->schemaVersion = $schemaVersion;
		$this->createdAt     = $createdAt;
		$this->updatedAt     = $updatedAt;
		$this->settings      = $settings;
		$this->publishedAt   = $publishedAt;
	}

	/**
	 * Whether visitors may see the shared fields (FR-16). Unpublished by
	 * default: public routes and blocks treat the form as absent.
	 */
	public function published(): bool {
		return null !== $this->publishedAt;
	}

	/**
	 * When the form was published (UTC, Y-m-d H:i:s), or null.
	 */
	public function publishedAt(): ?string {
		return $this->publishedAt;
	}

	/**
	 * Row id.
	 */
	public function id(): int {
		return $this->id;
	}

	/**
	 * Connection id.
	 */
	public function connectionId(): int {
		return $this->connectionId;
	}

	/**
	 * Kobo asset uid.
	 */
	public function assetUid(): string {
		return $this->assetUid;
	}

	/**
	 * XForm id string.
	 */
	public function xformIdString(): string {
		return $this->xformIdString;
	}

	/**
	 * Form name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Enketo URL for the Form block (FR-20).
	 */
	public function enketoUrl(): ?string {
		return $this->enketoUrl;
	}

	/**
	 * Kobo's normal (full-page) form address from the deployment links stored
	 * at import, or null for forms imported before it was stored.
	 */
	public function formUrl(): ?string {
		$url = $this->schema['form_url'] ?? null;
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	/**
	 * Kobo version id of the snapshot.
	 */
	public function schemaVersion(): ?string {
		return $this->schemaVersion;
	}

	/**
	 * Raw schema snapshot.
	 *
	 * @return array<string, mixed>
	 */
	public function schema(): array {
		return $this->schema;
	}

	/**
	 * Parsed fields (FR-12).
	 *
	 * @return Field[]
	 */
	public function fields(): array {
		$fields = [];
		foreach ( is_array( $this->schema['fields'] ?? null ) ? $this->schema['fields'] : [] as $data ) {
			if ( is_array( $data ) ) {
				$fields[] = Field::fromArray( $data );
			}
		}
		return $fields;
	}

	/**
	 * Language keys, e.g. ["English (en)", "Hausa (ha)"] or ["default"].
	 *
	 * @return string[]
	 */
	public function languages(): array {
		$languages = $this->schema['languages'] ?? [];
		return is_array( $languages ) ? array_values( array_filter( $languages, 'is_string' ) ) : [];
	}

	/**
	 * Whether the form was deployed when imported.
	 */
	public function deployed(): bool {
		return ! empty( $this->schema['deployed'] );
	}

	/**
	 * Embed access recorded at import (FR-25).
	 */
	public function embedAccess(): EmbedAccess {
		$embed = $this->schema['embed'] ?? [];
		return EmbedAccess::fromArray( is_array( $embed ) ? $embed : [] );
	}

	/**
	 * Raw settings_json (all keys).
	 *
	 * @return array<string, mixed>
	 */
	public function settings(): array {
		return $this->settings;
	}

	/**
	 * Display settings (FR-15).
	 */
	public function displaySettings(): FormSettings {
		return FormSettings::fromArray( $this->settings );
	}

	/**
	 * Creation time (UTC "Y-m-d H:i:s").
	 */
	public function createdAt(): ?string {
		return $this->createdAt;
	}

	/**
	 * Last update time (UTC "Y-m-d H:i:s").
	 */
	public function updatedAt(): ?string {
		return $this->updatedAt;
	}
}
