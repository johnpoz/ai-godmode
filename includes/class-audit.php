<?php
/**
 * Audit manager.
 *
 * Log intent before execution. Core fires wp_before_execute_ability after
 * input validation and the permission check and immediately before the
 * callback, so that is where the intent record is written. It is an action
 * (observational, cannot block), so the refusal for mutations happens inside
 * the registrar's execute wrapper, which asks this class whether the intent
 * record for the current request landed in every configured sink.
 *
 * Record shape:
 *   seq, prev_hash, hash, time, site, event, ability, mutation, user_id,
 *   input (redacted and capped), extra
 *
 * Hash chain: hash = sha256( prev_hash . canonical_json(record_without_hash) ).
 * Gaps and edits are detectable after the fact.
 *
 * Each sink keeps its own sequence numbers and its own chain. The off-site
 * log receives mutations and heartbeats; reads are never sent anywhere.
 *
 * There is no on-site log since 0.8.9 (John, 2026-12-07). Until 0.8.8 a local
 * buffer kept every call, reads included, in one option rewritten twice per
 * call, and plugins that snapshot changed options stored two copies of it per
 * record (655 MB on stattery.com, 872 MB on stepfile.com). The MCP server
 * plugin that carries the call (Easy MCP AI, AI Engine) already logs it on
 * the site; Godmode's job is the record the site cannot rewrite, off-site.
 * With no off-site log configured, nothing is recorded by Godmode and nothing
 * is refused for want of a record.
 *
 * @package AIGodmode
 */

namespace AIGodmode;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Audit {

	private Settings $settings;

	/** @var array<string, true|\WP_Error> Result of the intent write per ability for this request. */
	private array $intent_results = array();

	/** @var array<string, int> Seq of the intent record per ability for this request. */
	private array $intent_seq = array();

	/** @var array<string, bool> Ability name => is a mutation. Filled by the registrar. */
	private array $mutation_map = array();

	/** @var array<string, bool> Ability name => whether the call in progress counts as a mutation. */
	private array $call_mutation = array();

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	public function hooks(): void {
		add_action( 'wp_before_execute_ability', array( $this, 'on_before_execute' ), 10, 2 );
		add_action( 'wp_after_execute_ability', array( $this, 'on_after_execute' ), 10, 3 );
	}

	public function declare_mutation( string $ability, bool $is_mutation ): void {
		$this->mutation_map[ $ability ] = $is_mutation;
	}

	// -----------------------------------------------------------------------
	// Section: Sinks. Cloudflare when provisioned.
	// The godmode_audit_sinks filter lets tests (and later, other backends)
	// swap or add sinks.
	// -----------------------------------------------------------------------
	public function sinks(): array {
		$sinks = array(
			new Cloudflare_Sink( $this->settings ),
		);
		$sinks = apply_filters( 'godmode_audit_sinks', $sinks, $this->settings );
		return array_values(
			array_filter(
				(array) $sinks,
				static function ( $s ) {
					return $s instanceof I_Audit_Sink;
				}
			)
		);
	}

	/** Human readable sink status for the settings screen. */
	public function sink_status(): array {
		$out = array();
		foreach ( $this->sinks() as $sink ) {
			$out[] = array(
				'id'         => $sink->id(),
				'remote'     => $sink->is_remote(),
				'configured' => $sink->is_configured(),
			);
		}
		return $out;
	}

	// -----------------------------------------------------------------------
	// Section: Core hooks.
	// -----------------------------------------------------------------------
	public function on_before_execute( string $ability, $input ): void {
		if ( ! $this->is_ours( $ability ) ) {
			return;
		}
		$is_mutation = $this->is_mutation_call( $ability, $input );
		$this->call_mutation[ $ability ] = $is_mutation;
		$result      = $this->write( 'intent', $ability, $is_mutation, $input );
		$this->intent_results[ $ability ] = $result['status'];
		$this->intent_seq[ $ability ]     = $result['seq'];
	}

	public function on_after_execute( string $ability, $input = null, $output = null ): void {
		if ( ! $this->is_ours( $ability ) ) {
			return;
		}
		$is_mutation = $this->call_mutation[ $ability ] ?? ! empty( $this->mutation_map[ $ability ] );
		$this->write(
			'completed',
			$ability,
			$is_mutation,
			null,
			array(
				'intent_seq' => $this->intent_seq[ $ability ] ?? null,
				'ok'         => ! is_wp_error( $output ),
			)
		);
	}

	/**
	 * Asked by the registrar's execute wrapper for mutations. Returns true
	 * when the intent record landed everywhere it had to, or the WP_Error
	 * explaining which sink failed.
	 *
	 * @return true|\WP_Error
	 */
	public function intent_result( string $ability ) {
		if ( ! array_key_exists( $ability, $this->intent_results ) ) {
			return new \WP_Error( 'godmode_audit_missing', 'No audit intent record was written for this execution.' );
		}
		return $this->intent_results[ $ability ];
	}

	/** Mutation callback returned WP_Error. Best effort, local only. */
	public function write_failure( string $ability, \WP_Error $error ): void {
		$this->write(
			'failed',
			$ability,
			true,
			null,
			array(
				'intent_seq' => $this->intent_seq[ $ability ] ?? null,
				'code'       => $error->get_error_code(),
				'message'    => $error->get_error_message(),
			),
			true
		);
	}

	/** The off-site sequence number of the intent record, or null when none was kept. */
	public function intent_seq( string $ability ): ?int {
		return ! empty( $this->intent_seq[ $ability ] ) ? (int) $this->intent_seq[ $ability ] : null;
	}

	/** Called when a caller proceeds with acknowledge_unlogged after a sink failure. Best effort: tried off-site, where it lands if the failure was passing. */
	public function write_gap_marker( string $ability, $reason ): void {
		$this->write(
			'gap',
			$ability,
			true,
			null,
			array(
				'reason'    => is_wp_error( $reason ) ? $reason->get_error_message() : (string) $reason,
				'ack'       => true,
			),
			false
		);
	}

	/** Plugin lifecycle and admin events (activation, arm, disarm, toggles). */
	public function write_event( string $event, array $extra = array() ): void {
		$this->write( $event, '', false, null, $extra, true );
	}

	/**
	 * Periodic beacon, pushed off-site even though nothing was mutated.
	 *
	 * Without it a quiet site and a deleted logger look exactly the same from
	 * the outside. With it, silence is unambiguous: if the heartbeats stop, the
	 * site stopped talking, and that is itself the finding.
	 *
	 * @return true|\WP_Error
	 */
	public function write_heartbeat( array $extra = array() ) {
		$result = $this->write(
			'heartbeat',
			'',
			false,
			null,
			array_merge( array( 'version' => defined( 'GODMODE_VERSION' ) ? GODMODE_VERSION : '' ), $extra ),
			false,
			true
		);
		return $result['status'];
	}

	// -----------------------------------------------------------------------
	// Section: Record building and fan-out.
	//
	// Returns ['status' => true|WP_Error, 'seq' => int]. Status is true only
	// when every sink that had to accept the record did so: remote sinks take
	// mutations (and heartbeats, through $force_remote). $local_only records
	// (lifecycle and admin events) have had nowhere to go since 0.8.9.
	// -----------------------------------------------------------------------
	private function write( string $event, string $ability, bool $is_mutation, $input = null, array $extra = array(), bool $local_only = false, bool $force_remote = false ): array {
		$body = array(
			'time'     => gmdate( 'c' ),
			'site'     => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'event'    => $event,
			'ability'  => $ability,
			'mutation' => $is_mutation,
			'user_id'  => (int) get_current_user_id(),
			'input'    => null === $input ? null : Redactor::redact( $input ),
			'extra'    => $extra,
		);

		$status = true;
		$seq    = 0;

		foreach ( $this->sinks() as $sink ) {
			if ( ! $sink->is_configured() ) {
				continue;
			}
			if ( $sink->is_remote() && ! $force_remote && ( ! $is_mutation || $local_only ) ) {
				continue;
			}

			// Each sink numbers and chains the record itself, so the sequence
			// in one log never depends on what another log did or did not
			// receive. The seq reported back is the first sink's that kept it.
			//
			// Sinks with append() stamp, send and save their position as one
			// step under a lock (0.8.7), so two requests at once cannot take
			// the same number. A sink added through the filter may only have
			// stamp() and send(), and still works the old way.
			if ( method_exists( $sink, 'append' ) ) {
				$out    = $sink->append( $body );
				$result = $out['status'];
				$record = $out['record'];
			} else {
				$record = $sink->stamp( $body );
				$result = $sink->send( $record );
			}
			if ( 0 === $seq && ! is_wp_error( $result ) && is_array( $record ) ) {
				$seq = (int) $record['seq'];
			}

			if ( is_wp_error( $result ) && true === $status ) {
				$status = $result;
			}
		}

		return array(
			'status' => $status,
			'seq'    => $seq,
		);
	}

	/**
	 * Whether this call is a mutation. The two doors, godmode/call and
	 * godmode/wp-call, are WRITE because they can run writes, but when the
	 * tool behind them only reads, the call is a read (0.9.0): no off-site
	 * record and no round trip to Cloudflare, the same as calling a READ
	 * tool directly. Before 0.9.0 every read through a door cost about half
	 * a second and two chain writes (found 2026-12-08). Anything unknown
	 * stays a mutation.
	 *
	 * @param string $ability Ability being run.
	 * @param mixed  $input   Its prepared input.
	 */
	public function is_mutation_call( string $ability, $input ): bool {
		if ( empty( $this->mutation_map[ $ability ] ) ) {
			return false;
		}
		$inner = is_array( $input ) ? (string) ( $input['name'] ?? '' ) : '';
		if ( '' === $inner ) {
			return true;
		}
		try {
			if ( GODMODE_NAMESPACE . '/call' === $ability && class_exists( Abilities\Call::class, false ) ) {
				return ! Abilities\Call::target_is_read_only( $inner );
			}
			if ( GODMODE_NAMESPACE . '/wp-call' === $ability && class_exists( Abilities\Wp_Call::class, false ) ) {
				$args = isset( $input['arguments'] ) && is_array( $input['arguments'] ) ? $input['arguments'] : array();
				return ! Abilities\Wp_Call::tool_is_read_only( $inner, $args );
			}
		} catch ( \Throwable $e ) {
			return true;
		}
		return true;
	}

	private function is_ours( string $ability ): bool {
		return 0 === strpos( $ability, GODMODE_NAMESPACE . '/' );
	}
}
