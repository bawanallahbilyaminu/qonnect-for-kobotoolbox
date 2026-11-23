<?php
/**
 * Deletes a connection and what belongs to it.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Store\SubmissionNotSaved;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Support\CacheVersion;

/**
 * FR-05 cascade, in one transaction so a failure leaves everything as it
 * was: the connection's synced submission values and submissions, field
 * policies, forms and the connection row; then each form's cache version
 * is bumped and its cache transients cleared.
 */
final class ConnectionRemover {

	/**
	 * Connection storage.
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $connections;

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
	 * Synced submission storage.
	 *
	 * @var SubmissionRepository
	 */
	private SubmissionRepository $submissions;

	/**
	 * Cache invalidation.
	 *
	 * @var CacheVersion
	 */
	private CacheVersion $cache;

	/**
	 * Constructor.
	 *
	 * @param ConnectionRepository  $connections Connection storage.
	 * @param FormRepository        $forms       Form storage.
	 * @param FieldPolicyRepository $policies    Policy storage.
	 * @param Transaction           $transaction Transaction helper.
	 * @param SubmissionRepository  $submissions Synced submission storage.
	 * @param CacheVersion          $cache       Cache invalidation.
	 */
	public function __construct( ConnectionRepository $connections, FormRepository $forms, FieldPolicyRepository $policies, Transaction $transaction, SubmissionRepository $submissions, CacheVersion $cache ) {
		$this->connections = $connections;
		$this->forms       = $forms;
		$this->policies    = $policies;
		$this->transaction = $transaction;
		$this->submissions = $submissions;
		$this->cache       = $cache;
	}

	/**
	 * Deletes the connection with its forms, field policies and synced data.
	 *
	 * @param int $id Connection id.
	 * @return array{forms: int, policies: int, submissions: int, values: int}|null Rows deleted, or null when the connection does not exist.
	 * @throws ConnectionNotSaved When any delete fails (everything is rolled back).
	 */
	public function remove( int $id ): ?array {
		if ( null === $this->connections->find( $id ) ) {
			return null;
		}
		$formIds = $this->forms->idsForConnection( $id );
		try {
			$removed = $this->transaction->run(
				function () use ( $id, $formIds ): array {
					$submitted = $this->submissions->deleteForForms( $formIds );
					$policies  = $this->policies->deleteForForms( $formIds );
					$forms     = $this->forms->deleteForConnection( $id );
					if ( ! $this->connections->delete( $id ) ) {
						throw new ConnectionNotSaved( esc_html( 'The connection could not be deleted.' ) );
					}
					// Last, once every delete succeeded: nothing cached for these
					// forms may be served again.
					$this->cache->invalidate( $formIds );
					return [
						'forms'       => $forms,
						'policies'    => $policies,
						'submissions' => $submitted['submissions'],
						'values'      => $submitted['values'],
					];
				}
			);
		} catch ( FormNotSaved | SubmissionNotSaved $e ) {
			throw new ConnectionNotSaved( esc_html( 'The connection could not be deleted.' ) );
		}
		/**
		 * A connection was deleted with its forms (the scheduler removes its
		 * sync event).
		 *
		 * @param int   $connectionId Connection id.
		 * @param int[] $formIds      Ids of the forms deleted with it.
		 */
		do_action( 'qonnect_connection_deleted', $id, $formIds );
		return $removed;
	}
}
