<?php
/**
 * Cloudflare Worker + R2 sink.
 *
 * The full design (see the KB "Decision And Scope Record") is: a Worker in
 * front of an R2 bucket, one small JSON POST per mutation, append-only keys
 * derived from the sequence number, conditional writes, bucket locks, a
 * separate viewer key that never touches the site. Provisioning happens from
 * a pasted scoped Cloudflare token that the plugin discards immediately.
 *
 * is_configured() returns false until an endpoint and an ingest key are
 * stored, so the sink is skipped and only the local ring buffer is the sink
 * of record.
 *
 * @package AIGodmode
 */

namespace AIGodmode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cloudflare_Sink implements I_Audit_Sink {

	private Settings $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public function id(): string {
		return 'cloudflare';
	}

	public function is_remote(): bool {
		return true;
	}

	public function is_configured(): bool {
		$endpoint = (string) $this->settings->get( 'cf_endpoint', '' );
		$key      = (string) $this->settings->get( 'cf_ingest_key', '' );
		return '' !== $endpoint && '' !== $key;
	}

	// -----------------------------------------------------------------------
	// Section: This sink's own chain.
	//
	// The off-site log receives mutations, heartbeats and lifecycle events, and
	// not ordinary reads. Numbering it separately from the local buffer is what
	// makes its sequence dense, and a dense sequence is what lets a gap mean
	// exactly one thing: a record that should be there is not.
	//
	// Since 0.8.7 the position (last sequence number and last hash) lives in
	// its own option, godmode_cf_chain, written only here and only while the
	// "offsite" lock is held. Until then it lived inside godmode_settings,
	// where any settings save from a request that had loaded the settings
	// earlier could put it back to an older number. Two AI sessions working
	// one site at once did exactly that on 2026-11-30, and the site refused
	// every change until a human clicked through it.
	// -----------------------------------------------------------------------
	public const OPT_CHAIN = 'godmode_cf_chain';

	/** Numbers the sink skips on its own before asking for a human. */
	public const RESYNC_BUDGET = 64;

	/**
	 * What the AI is told to ask its human for when the sink still cannot
	 * land a record. Kept in one place: the error, the reference ability and
	 * the readme all say the same thing.
	 */
	public const HUMAN_RECOVERY = 'To unstick it, ask a human administrator to open wp-admin on this site, go to Settings, then AI Godmode, then the Maintenance tab, and click "Send a heartbeat now". If it shows an error, click it again until it shows "Heartbeat written to the off-site log." Each click skips past up to 1000 numbers that are already taken. Then retry. Do not use acknowledge_unlogged to get around this unless the human tells you to.';

	/**
	 * The chain position, read from the database, never from a cached copy.
	 *
	 * @return array{seq:int,hash:string}
	 */
	public function position(): array {
		wp_cache_delete( self::OPT_CHAIN, 'options' );
		$chain = get_option( self::OPT_CHAIN, null );
		if ( is_array( $chain ) && isset( $chain['seq'] ) ) {
			return array(
				'seq'  => (int) $chain['seq'],
				'hash' => Chain::is_hash( $chain['hash'] ?? '' ) ? (string) $chain['hash'] : Chain::ZERO_HASH,
			);
		}
		// Upgrade from 0.8.6 or earlier: seed from the legacy keys once.
		$legacy = array(
			'seq'  => (int) $this->settings->get( 'cf_seq', 0 ),
			'hash' => Chain::is_hash( $this->settings->get( 'cf_last_hash', '' ) ) ? (string) $this->settings->get( 'cf_last_hash', '' ) : Chain::ZERO_HASH,
		);
		self::store_chain( $legacy );
		return $legacy;
	}

	/**
	 * Write the chain position straight to the options table (0.9.0).
	 *
	 * Not through update_option(): connectors that keep a change history
	 * (Easy MCP AI) record every option update made during a tool call, so
	 * each off-site record put two godmode_cf_chain rows in the site's undo
	 * history, next to the real change, inviting someone to "undo" the audit
	 * chain (found 2026-12-08). This is bookkeeping, not a site change, so it
	 * goes in under the hooks. One statement, so it is still atomic, and
	 * always under the "offsite" lock or at first seeding. Falls back to
	 * update_option() where there is no $wpdb (the harness).
	 *
	 * @param array{seq:int,hash:string} $chain Position to store.
	 */
	private static function store_chain( array $chain ): void {
		global $wpdb;
		$value = array(
			'seq'  => (int) $chain['seq'],
			'hash' => (string) $chain['hash'],
		);
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'prepare' ) || empty( $wpdb->options ) ) {
			update_option( self::OPT_CHAIN, $value, false );
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deliberately under the option hooks (see above); the cache is cleared below.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = %s",
				self::OPT_CHAIN,
				maybe_serialize( $value ),
				maybe_serialize( $value )
			)
		);
		wp_cache_delete( self::OPT_CHAIN, 'options' );
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $missing ) && isset( $missing[ self::OPT_CHAIN ] ) ) {
			unset( $missing[ self::OPT_CHAIN ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
	}

	/** Forget the chain position, for a site that disconnects its log. */
	public function reset_position(): void {
		Lock::run(
			'offsite',
			static function (): void {
				self::store_chain( array( 'seq' => 0, 'hash' => Chain::ZERO_HASH ) );
			}
		);
	}

	/** A preview of the next record. append() stamps again under the lock. */
	public function stamp( array $body ): array {
		$at = $this->position();
		return Chain::stamp( $body, $at['seq'] + 1, $at['hash'] );
	}

	private function advance( array $record ): void {
		self::store_chain( $record );
	}

	// -----------------------------------------------------------------------
	// Section: Send.
	//
	// append() is the whole operation: take the lock, read the position fresh,
	// stamp, post, and on success write the new position, all before anyone
	// else may start. send() keeps the old signature for callers holding a
	// pre-stamped record; it uses only the record's body and stamps it again,
	// because a number chosen outside the lock may already be gone.
	// -----------------------------------------------------------------------
	public function send( array $record ) {
		return $this->append( $record )['status'];
	}

	/**
	 * @param array    $body   The record body, as Audit builds it.
	 * @param int|null $budget How many taken numbers to skip before giving up.
	 *                         Null means RESYNC_BUDGET, through the
	 *                         godmode_offsite_resync_budget filter.
	 * @return array{status:true|\WP_Error, record:array|null}
	 */
	public function append( array $body, ?int $budget = null ): array {
		if ( ! $this->is_configured() ) {
			return array(
				'status' => new \WP_Error( 'godmode_audit_sink_unconfigured', 'Cloudflare audit sink is not provisioned.' ),
				'record' => null,
			);
		}
		$result = Lock::run(
			'offsite',
			function () use ( $body, $budget ): array {
				return $this->append_locked( $body, $budget );
			},
			20
		);
		if ( is_wp_error( $result ) ) {
			( new Health( $this->settings ) )->record_failure( $result->get_error_message() );
			return array(
				'status' => new \WP_Error( 'godmode_audit_sink_failed', 'The off-site log was not written: ' . $result->get_error_message() ),
				'record' => null,
			);
		}
		return $result;
	}

	private function append_locked( array $body, ?int $budget ): array {
		$at     = $this->position();
		$record = Chain::stamp( $body, $at['seq'] + 1, $at['hash'] );
		$result = $this->post( $record );

		// A 409 means the endpoint already holds a record at this number.
		// Before 0.8.7 that could happen through a rolled-back counter; it can
		// still happen when a request times out after the Worker stored the
		// record (a gateway error), or when a restored database backup carries
		// an old position. The numbers ahead are taken and cannot be reused,
		// so walk forward to the first free one and put a resync record there
		// saying what was skipped and why, then write the real record after
		// it. The broken link the chain viewer shows at that point is the
		// truthful record of the skip, and the resync record explains it.
		if ( 'sequence_exists' === $result ) {
			$first_taken = (int) $record['seq'];
			$budget      = max( 1, $budget ?? (int) apply_filters( 'godmode_offsite_resync_budget', self::RESYNC_BUDGET, $body ) );
			$seq         = $first_taken;
			$landed      = null;
			for ( $i = 0; $i < $budget; $i++ ) {
				$seq++;
				$marker = Chain::stamp(
					array(
						'time'     => gmdate( 'c' ),
						'site'     => (string) ( $body['site'] ?? '' ),
						'event'    => 'sequence_resync',
						'ability'  => '',
						'mutation' => false,
						'user_id'  => (int) ( $body['user_id'] ?? 0 ),
						'input'    => null,
						'extra'    => array(
							'taken_from' => $first_taken,
							'taken_to'   => $seq - 1,
							'reason'     => 'The off-site log already held these numbers, so this site skipped past them. Usually a request that timed out after its record was stored, or an older counter written back.',
						),
					),
					$seq,
					$at['hash']
				);
				$try = $this->post( $marker );
				if ( true === $try ) {
					$landed = $marker;
					break;
				}
				if ( 'sequence_exists' !== $try ) {
					return array( 'status' => $try, 'record' => null );
				}
			}
			if ( null === $landed ) {
				$message = sprintf(
					'AI Godmode refused this change because it could not record it in the off-site audit log: numbers %1$d to %2$d there are already taken, and this site skipped forward as far as it is allowed to on its own. %3$s',
					$first_taken,
					$seq,
					self::HUMAN_RECOVERY
				);
				( new Health( $this->settings ) )->record_failure( $message );
				return array( 'status' => new \WP_Error( 'godmode_audit_sink_failed', $message ), 'record' => null );
			}
			$this->advance( $landed );
			$record = Chain::stamp( $body, (int) $landed['seq'] + 1, (string) $landed['hash'] );
			$result = $this->post( $record );
			if ( 'sequence_exists' === $result ) {
				$message = 'AI Godmode refused this change because another writer took the off-site log number right after this site resynchronised. Something outside this site is writing with its key. ' . self::HUMAN_RECOVERY;
				( new Health( $this->settings ) )->record_failure( $message );
				return array( 'status' => new \WP_Error( 'godmode_audit_sink_failed', $message ), 'record' => null );
			}
		}

		if ( true !== $result ) {
			return array( 'status' => $result, 'record' => null );
		}

		$this->advance( $record );
		return array( 'status' => true, 'record' => $record );
	}

	/**
	 * One append attempt. Returns true, the string "sequence_exists", or a
	 * WP_Error. Health is recorded here because this is where the endpoint's
	 * behaviour is actually observed.
	 *
	 * @return true|string|\WP_Error
	 */
	private function post( array $record ) {
		$endpoint = (string) $this->settings->get( 'cf_endpoint', '' );
		$key      = (string) $this->settings->get( 'cf_ingest_key', '' );
		$response = wp_remote_post(
			trailingslashit( $endpoint ) . 'append',
			array(
				'timeout'  => 5,
				'blocking' => true,
				'headers'  => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $key,
				),
				'body'     => wp_json_encode( $record ),
			)
		);
		$health = new Health( $this->settings );

		if ( is_wp_error( $response ) ) {
			$message = 'The off-site log could not be reached: ' . $response->get_error_message();
			$health->record_failure( $message );
			return new \WP_Error( 'godmode_audit_sink_failed', $message );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 409 === $code ) {
			return 'sequence_exists';
		}
		if ( $code < 200 || $code > 299 ) {
			$message = 401 === $code
				? 'The off-site log rejected this site\'s ingest key (HTTP 401). The key it holds is no longer the one the endpoint expects, so this site is not registered on it any more.'
				: ( 403 === $code
					? 'The off-site log refused the record because it names a different site than the key belongs to (HTTP 403).'
					: 'The off-site log refused the record with HTTP ' . $code . '.' );
			$health->record_failure( $message );
			return new \WP_Error( 'godmode_audit_sink_failed', $message );
		}

		$health->record_success();
		return true;
	}
}
