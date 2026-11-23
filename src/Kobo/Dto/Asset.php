<?php
/**
 * Kobo asset.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Dto;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Kobo\Exceptions\InvalidResponseException;

/**
 * One asset from /api/v2/assets/ (summary) or /api/v2/assets/{uid}/ (detail,
 * which adds `content` and `deployment__links`).
 */
final class Asset {

	/**
	 * Asset uid.
	 *
	 * @var string
	 */
	private string $uid;

	/**
	 * Asset name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Asset type: survey, block, question, template, collection.
	 *
	 * @var string
	 */
	private string $assetType;

	/**
	 * Whether the asset has an active deployment.
	 *
	 * @var bool
	 */
	private bool $deployed;

	/**
	 * Submission count, if reported.
	 *
	 * @var int|null
	 */
	private ?int $submissionCount;

	/**
	 * Last submission time, if reported.
	 *
	 * @var string|null
	 */
	private ?string $lastSubmissionTime;

	/**
	 * Current version id.
	 *
	 * @var string|null
	 */
	private ?string $versionId;

	/**
	 * Deployed version id.
	 *
	 * @var string|null
	 */
	private ?string $deployedVersionId;

	/**
	 * Form content (survey, choices, translations, settings); empty in list responses.
	 *
	 * @var array<string, mixed>
	 */
	private array $content;

	/**
	 * Enketo links keyed by link type.
	 *
	 * @var array<string, string>
	 */
	private array $deploymentLinks;

	/**
	 * Kobo deployment_status word (e.g. "deployed"), if reported.
	 *
	 * @var string|null
	 */
	private ?string $deploymentStatus;

	/**
	 * Permission codenames granted to the anonymous user; null when the
	 * response has no permissions list.
	 *
	 * @var string[]|null
	 */
	private ?array $anonymousPermissions;

	/**
	 * Constructor; use fromArray().
	 *
	 * @param string                $uid                Uid.
	 * @param string                $name               Name.
	 * @param string                $assetType          Type.
	 * @param bool                  $deployed           Deployed.
	 * @param int|null              $submissionCount    Count.
	 * @param string|null           $lastSubmissionTime Last submission.
	 * @param string|null           $versionId          Version id.
	 * @param string|null           $deployedVersionId  Deployed version id.
	 * @param array<string, mixed>  $content            Content.
	 * @param array<string, string> $deploymentLinks    Links.
	 * @param string|null           $deploymentStatus   deployment_status.
	 * @param string[]|null         $anonymousPermissions Anonymous codenames.
	 */
	private function __construct( string $uid, string $name, string $assetType, bool $deployed, ?int $submissionCount, ?string $lastSubmissionTime, ?string $versionId, ?string $deployedVersionId, array $content, array $deploymentLinks, ?string $deploymentStatus = null, ?array $anonymousPermissions = null ) {
		$this->uid                  = $uid;
		$this->name                 = $name;
		$this->assetType            = $assetType;
		$this->deployed             = $deployed;
		$this->submissionCount      = $submissionCount;
		$this->lastSubmissionTime   = $lastSubmissionTime;
		$this->versionId            = $versionId;
		$this->deployedVersionId    = $deployedVersionId;
		$this->content              = $content;
		$this->deploymentLinks      = $deploymentLinks;
		$this->deploymentStatus     = $deploymentStatus;
		$this->anonymousPermissions = $anonymousPermissions;
	}

	/**
	 * Builds an asset from decoded API JSON.
	 *
	 * @param array<mixed> $data Decoded asset object.
	 * @throws InvalidResponseException When uid is missing.
	 */
	public static function fromArray( array $data ): self {
		if ( ! isset( $data['uid'] ) || ! is_string( $data['uid'] ) || '' === $data['uid'] ) {
			throw new InvalidResponseException( esc_html( 'Asset without uid in Kobo response.' ) );
		}

		$links = [];
		if ( isset( $data['deployment__links'] ) && is_array( $data['deployment__links'] ) ) {
			foreach ( $data['deployment__links'] as $key => $url ) {
				if ( is_string( $key ) && is_string( $url ) && '' !== $url ) {
					$links[ $key ] = $url;
				}
			}
		}

		$content = isset( $data['content'] ) && is_array( $data['content'] ) ? $data['content'] : [];

		return new self(
			$data['uid'],
			isset( $data['name'] ) && is_string( $data['name'] ) ? $data['name'] : '',
			isset( $data['asset_type'] ) && is_string( $data['asset_type'] ) ? $data['asset_type'] : '',
			! empty( $data['deployment__active'] ),
			isset( $data['deployment__submission_count'] ) && is_numeric( $data['deployment__submission_count'] ) ? (int) $data['deployment__submission_count'] : null,
			self::stringOrNull( $data, 'deployment__last_submission_time' ),
			self::stringOrNull( $data, 'version_id' ),
			self::stringOrNull( $data, 'deployed_version_id' ),
			self::stringKeys( $content ),
			$links,
			self::stringOrNull( $data, 'deployment_status' ),
			self::anonymousCodenames( $data['permissions'] ?? null )
		);
	}

	/**
	 * Asset uid.
	 */
	public function uid(): string {
		return $this->uid;
	}

	/**
	 * Asset name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Asset type.
	 */
	public function assetType(): string {
		return $this->assetType;
	}

	/**
	 * Whether this is a survey (a form), as opposed to a library item (FR-10).
	 */
	public function isSurvey(): bool {
		return 'survey' === $this->assetType;
	}

	/**
	 * Whether the form has an active deployment (FR-25).
	 */
	public function isDeployed(): bool {
		return $this->deployed;
	}

	/**
	 * Submission count, if reported.
	 */
	public function submissionCount(): ?int {
		return $this->submissionCount;
	}

	/**
	 * Last submission time, if reported.
	 */
	public function lastSubmissionTime(): ?string {
		return $this->lastSubmissionTime;
	}

	/**
	 * Current version id.
	 */
	public function versionId(): ?string {
		return $this->versionId;
	}

	/**
	 * Deployed version id.
	 */
	public function deployedVersionId(): ?string {
		return $this->deployedVersionId;
	}

	/**
	 * Form content for SchemaParser; empty for list responses.
	 *
	 * @return array<string, mixed>
	 */
	public function content(): array {
		return $this->content;
	}

	/**
	 * Enketo links keyed by type (url, iframe_url, offline_url, ...).
	 *
	 * @return array<string, string>
	 */
	public function deploymentLinks(): array {
		return $this->deploymentLinks;
	}

	/**
	 * URL to embed in the Form block: the iframe link when present (FR-20).
	 */
	public function enketoUrl(): ?string {
		return $this->deploymentLinks['iframe_url'] ?? $this->deploymentLinks['url'] ?? null;
	}

	/**
	 * Kobo's deployment_status word (e.g. "deployed"), if reported.
	 */
	public function deploymentStatus(): ?string {
		return $this->deploymentStatus;
	}

	/**
	 * Whether visitors without a Kobo login may submit: the asset grants
	 * add_submissions to AnonymousUser. Null when the response
	 * carried no permissions list, so the answer is unknown.
	 */
	public function allowsAnonymousSubmissions(): ?bool {
		return null === $this->anonymousPermissions ? null : in_array( 'add_submissions', $this->anonymousPermissions, true );
	}

	/**
	 * XForm id string from content.settings.id_string (detail responses).
	 */
	public function xformIdString(): ?string {
		$settings = $this->content['settings'] ?? null;
		return is_array( $settings ) && isset( $settings['id_string'] ) && is_string( $settings['id_string'] ) && '' !== $settings['id_string'] ? $settings['id_string'] : null;
	}

	/**
	 * Default translation name from content.settings.default_language, e.g. "English (en)".
	 */
	public function defaultLanguage(): ?string {
		$settings = $this->content['settings'] ?? null;
		return is_array( $settings ) && isset( $settings['default_language'] ) && is_string( $settings['default_language'] ) ? $settings['default_language'] : null;
	}

	/**
	 * Permission codenames granted to Django's AnonymousUser. Entries are
	 * {url, user, permission, label} with API URLs that may carry a query
	 * string (?format=json), so only URL paths are compared.
	 *
	 * @param mixed $permissions The `permissions` value.
	 * @return string[]|null Null when there is no permissions list.
	 */
	private static function anonymousCodenames( $permissions ): ?array {
		if ( ! is_array( $permissions ) ) {
			return null;
		}
		$codes = [];
		foreach ( $permissions as $perm ) {
			if ( ! is_array( $perm ) || ! is_string( $perm['user'] ?? null ) || ! is_string( $perm['permission'] ?? null ) ) {
				continue;
			}
			$userPath = rtrim( (string) wp_parse_url( $perm['user'], PHP_URL_PATH ), '/' );
			if ( 'AnonymousUser' !== basename( $userPath ) ) {
				continue;
			}
			$codes[] = basename( rtrim( (string) wp_parse_url( $perm['permission'], PHP_URL_PATH ), '/' ) );
		}
		return array_values( array_unique( $codes ) );
	}

	/**
	 * Value of a key when it is a string.
	 *
	 * @param array<mixed> $data Data.
	 * @param string       $key  Key.
	 */
	private static function stringOrNull( array $data, string $key ): ?string {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : null;
	}

	/**
	 * Drops non-string keys.
	 *
	 * @param array<mixed> $data Data.
	 * @return array<string, mixed>
	 */
	private static function stringKeys( array $data ): array {
		$out = [];
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
