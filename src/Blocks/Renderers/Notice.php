<?php
/**
 * Editor-preview notices of the blocks.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks\Renderers;

defined( 'ABSPATH' ) || exit;

/**
 * A short explanation shown in the block editor's preview, or on the live
 * page to someone who can edit it; never to visitors (who get no output
 * when a block has nothing to show).
 */
final class Notice {

	/**
	 * Notice markup.
	 *
	 * @param string $message Plain text.
	 * @param string $wrapper Wrapper attributes, already escaped.
	 * @param bool   $onPage  Shown on the live page (adds who can see it).
	 */
	public static function html( string $message, string $wrapper, bool $onPage = false ): string {
		$note = $onPage ? ' <span class="qonnect-block-notice__who">' . esc_html__( 'Only people who can edit this page see this notice.', 'qonnect-for-kobotoolbox' ) . '</span>' : '';
		return sprintf( '<div %s><p class="qonnect-block-notice">%s%s</p></div>', $wrapper, esc_html( $message ), $note );
	}

	/**
	 * The minimum-group-size-off warning, inside a block that has content
	 * (a paragraph, not a wrapper): for the editor preview and people who
	 * can edit the page, never visitors.
	 *
	 * @param bool $onPage Shown on the live page (adds who can see it).
	 */
	public static function exactGroups( bool $onPage ): string {
		$note = $onPage ? ' <span class="qonnect-block-notice__who">' . esc_html__( 'Only people who can edit this page see this notice.', 'qonnect-for-kobotoolbox' ) . '</span>' : '';
		return '<p class="qonnect-block-notice qonnect-block-notice--warning">' . esc_html( self::exactGroupsText() ) . $note . '</p>';
	}

	/**
	 * The words of that warning, the same everywhere.
	 */
	public static function exactGroupsText(): string {
		return __( 'Exact groups are shown; small groups may identify people. The minimum group size is off for this form (Qonnect, Forms, Choose fields, Display settings).', 'qonnect-for-kobotoolbox' );
	}
}
