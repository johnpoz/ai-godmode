<?php
/**
 * The drawer family: the four abilities that reach everything the compact
 * tool surface does not list. See includes/class-surface.php for the design.
 *
 *  godmode/find     search this plugin's abilities by words; returns name,
 *                   purpose, kind, switch state and input schema. An empty
 *                   query lists the whole drawer by family.
 *  godmode/call     run any registered ability by name through the Abilities
 *                   API, so every gate that applies to a direct call applies
 *                   here: the switches, the capability check, schema
 *                   validation and the audit intent record, all under the
 *                   inner ability's own name.
 *  godmode/wp-find  the same search over the MCP server's own tools: Easy MCP
 *                   AI's, or AI Engine's when the call comes through AI Engine.
 *  godmode/wp-call  run one of those tools through the server's own call
 *                   path: Easy MCP's composite call entry point (token
 *                   allowlist, per-tool switches, approvals, audit and undo
 *                   history), or AI Engine's own execute_tool() through
 *                   \AIGodmode\Ai_Engine_Bridge (access level, read-only
 *                   grants, approvals, undo journal and MCP Logs).
 *
 * find and wp-find are READ. call and wp-call are WRITE: a dispatcher cannot
 * promise to be harmless, so it carries the WRITE badge, writes its own intent
 * record (naming the inner tool) to the off-site log before anything runs,
 * and is refused when that log cannot record. The inner ability then records
 * its own intent under its own name as well, so a write through call appears
 * twice in the log, once as the door and once as the deed.
 *
 * @package AIGodmode
 */

namespace AIGodmode\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shared search helper: words in the query, all of which must appear. */
trait Drawer_Search {
	/** @return bool True when every word of $query appears in $haystack (case-insensitive). */
	private static function matches( string $query, string $haystack ): bool {
		$words = preg_split( '/[\s,]+/', strtolower( trim( $query ) ) );
		$hay   = strtolower( $haystack );
		foreach ( (array) $words as $w ) {
			$w = str_replace( array( '-', '_', '/' ), ' ', (string) $w );
			if ( '' === trim( $w ) ) {
				continue;
			}
			$h = str_replace( array( '-', '_', '/' ), ' ', $hay );
			if ( false === strpos( $h, trim( $w ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** First sentence or 160 characters of a description. */
	private static function purpose( string $description ): string {
		$d = trim( $description );
		$p = strpos( $d, '. ' );
		if ( false !== $p && $p < 200 ) {
			return substr( $d, 0, $p + 1 );
		}
		return strlen( $d ) > 160 ? rtrim( substr( $d, 0, 157 ) ) . '...' : $d;
	}
}

// ---------------------------------------------------------------------------
// godmode/find
// ---------------------------------------------------------------------------
final class Find extends Base {
	use Drawer_Search;

	public const MAX_RESULTS = 12;

	public static function name(): string {
		return 'godmode/find';
	}

	public static function definition(): array {
		return self::make(
			'drawer',
			'Find Ability',
			'The listed tools are a partial set. Search every AI Godmode ability, and other plugins\' abilities, listed or not, by words (for example "cron", "user create", "zip"). Returns name, purpose, READ or WRITE, whether its switch is on, and the input schema to pass to godmode/call. An empty query lists the whole drawer by family. Search here before saying something cannot be done.',
			self::obj(
				array(
					'query' => self::str( 200 ),
				)
			),
			self::obj(
				array(
					'matches' => self::list_of( self::map() ),
					'index'   => self::str(),
					'note'    => self::str(),
				),
				array( 'matches', 'note' )
			),
			false
		);
	}

	public function execute( $input ) {
		$plugin  = \AIGodmode\Plugin::instance();
		$query   = trim( (string) ( $input['query'] ?? '' ) );
		$surface = new \AIGodmode\Surface( $plugin->settings, $plugin->registrar );
		$always  = $surface->always_loaded();
		// Under AI Engine, "listed" means what AI Engine itself offers this
		// connection, not only this plugin's own ticks (0.9.0): AI Engine can
		// leave an ability out (run-php without its Beast Mode, for one).
		$aie     = \AIGodmode\Ai_Engine_Bridge::in_call() ? \AIGodmode\Ai_Engine_Bridge::listed_names() : null;
		$matches = array();
		$index   = array();
		foreach ( $plugin->registrar->classes() as $name => $class ) {
			$def     = $class::definition();
			$family  = $class::family();
			$tool    = \AIGodmode\Surface::tool_name_for_ability( $name );
			$in_aie  = null === $aie || isset( $aie[ \AIGodmode\Surface::ai_engine_tool_name( $name ) ] );
			$offered = $in_aie || ! $plugin->settings->is_active( $name ); // A switched-off one is simply off.
			$listed  = $in_aie && $surface->is_loaded( $tool, $always );
			$index[ $family ][] = $name . ( $offered ? ( $listed ? ' (listed)' : '' ) : ' (withheld by AI Engine)' );
			if ( '' === $query || count( $matches ) >= self::MAX_RESULTS ) {
				continue;
			}
			$hay = $name . ' ' . $family . ' ' . (string) $def['label'] . ' ' . (string) $def['description'];
			if ( ! self::matches( $query, $hay ) ) {
				continue;
			}
			$row = array(
				'name'         => $name,
				'family'       => $family,
				'kind'         => $class::is_mutation() ? 'WRITE' : 'READ',
				'switch'       => $plugin->settings->is_active( $name ) ? 'on' : 'off',
				'listed'       => $listed,
				'purpose'      => self::purpose( (string) $def['description'] ),
				'input_schema' => $def['input_schema'] ?? null,
			);
			if ( ! $offered ) {
				$row['note'] = 'AI Engine does not offer this ability to this connection, so godmode/call refuses it here.';
			}
			$matches[] = $row;
		}
		// Other plugins' abilities (0.9.0): the same answer, so the AI has
		// their input schemas instead of guessing.
		foreach ( self::foreign_abilities() as $name => $ability ) {
			$tool   = \AIGodmode\Surface::tool_name_for_ability( $name );
			if ( null !== $aie && ! isset( $aie[ \AIGodmode\Surface::ai_engine_tool_name( $name ) ] ) ) {
				continue; // AI Engine does not offer it here, and call would refuse it.
			}
			$listed = $surface->is_loaded( $tool, $always );
			$ns     = (string) strtok( $name, '/' );
			$index[ 'other: ' . $ns ][] = $name . ( $listed ? ' (listed)' : '' );
			if ( '' === $query || count( $matches ) >= self::MAX_RESULTS ) {
				continue;
			}
			$label = method_exists( $ability, 'get_label' ) ? (string) $ability->get_label() : '';
			$desc  = method_exists( $ability, 'get_description' ) ? (string) $ability->get_description() : '';
			if ( ! self::matches( $query, $name . ' ' . $label . ' ' . $desc ) ) {
				continue;
			}
			$meta      = method_exists( $ability, 'get_meta' ) ? (array) $ability->get_meta() : array();
			$matches[] = array(
				'name'         => $name,
				'family'       => 'other: ' . $ns,
				'kind'         => true === ( $meta['annotations']['readonly'] ?? null ) ? 'READ' : 'WRITE',
				'switch'       => 'on',
				'listed'       => $listed,
				'purpose'      => self::purpose( $desc ),
				'input_schema' => method_exists( $ability, 'get_input_schema' ) ? $ability->get_input_schema() : null,
			);
		}
		ksort( $index );
		$lines = array();
		foreach ( $index as $family => $names ) {
			sort( $names );
			$lines[] = $family . ': ' . implode( ', ', $names );
		}
		$note = '' === $query
			? 'Every ability by family, other plugins\' last. "(listed)" ones are already tools you hold; the rest run through godmode/call with the name and an input object. A switched-off ability refuses until an administrator turns it on.'
			: ( empty( $matches ) ? 'No ability matched. Try fewer or different words, or an empty query to see the whole index.' : 'Run a match with godmode/call: name plus an input object matching input_schema. Listed ones can also be called directly.' );
		$out = array( 'matches' => $matches, 'note' => $note );
		if ( '' === $query || empty( $matches ) ) {
			$out['index'] = implode( '; ', $lines );
		}
		return $out;
	}

	/**
	 * Other plugins' abilities an MCP server would publish (meta.mcp.public,
	 * or meta.show_in_rest when that is not set: the rule AI Engine and the
	 * MCP Adapter use), by name.
	 *
	 * @return array<string,object>
	 */
	public static function foreign_abilities(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) wp_get_abilities() as $key => $ability ) {
			if ( ! is_object( $ability ) ) {
				continue;
			}
			$name = method_exists( $ability, 'get_name' ) ? (string) $ability->get_name() : (string) $key;
			if ( '' === $name || 0 === strpos( $name, GODMODE_NAMESPACE . '/' ) ) {
				continue;
			}
			$meta   = method_exists( $ability, 'get_meta' ) ? (array) $ability->get_meta() : array();
			$public = $meta['mcp']['public'] ?? null;
			if ( false === $public || ( true !== $public && empty( $meta['show_in_rest'] ) ) ) {
				continue;
			}
			$out[ $name ] = $ability;
		}
		ksort( $out );
		return $out;
	}
}

// ---------------------------------------------------------------------------
// godmode/call
// ---------------------------------------------------------------------------
final class Call extends Base {
	public static function name(): string {
		return 'godmode/call';
	}

	public static function definition(): array {
		$def = self::make(
			'drawer',
			'Call Ability',
			'Run any registered WordPress ability by name, for example "godmode/cron-list" with input {}. Use godmode/find first to get the name and input schema. The ability runs with all of its own gates: switches, capability check, validation and audit log under its own name. Not for abilities already listed as tools; call those directly.',
			self::obj(
				array(
					'name'  => self::str( 120, 3 ),
					'input' => self::map(),
				) + self::ack(),
				array( 'name' )
			),
			self::obj(
				array(
					'name'   => self::str(),
					'result' => self::any(),
				),
				array( 'name', 'result' )
			),
			true,
			false
		);
		return $def;
	}

	public function execute( $input ) {
		$name = trim( (string) ( $input['name'] ?? '' ) );
		$args = isset( $input['input'] ) && is_array( $input['input'] ) ? $input['input'] : array();
		// The acknowledgement is for this door, not the deed behind it; the
		// inner ability decides for itself whether it can run unlogged.
		if ( ! empty( $input['acknowledge_unlogged'] ) && is_array( $args ) && ! array_key_exists( 'acknowledge_unlogged', $args ) ) {
			$args['acknowledge_unlogged'] = true;
		}

		if ( self::name() === $name || 'godmode/wp-call' === $name ) {
			return self::err( 'godmode_call_recursion', 'godmode/call does not call itself or godmode/wp-call. Name the ability you want to run.', 400 );
		}
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return self::err( 'godmode_no_abilities_api', 'The WordPress Abilities API is not available on this site.', 500 );
		}
		$ability = wp_get_ability( $name );
		if ( ! $ability ) {
			$close = self::close_names( $name );
			return self::err(
				'godmode_unknown_ability',
				sprintf( 'No ability named "%s" is registered.%s', $name, $close ? ' Did you mean: ' . implode( ', ', $close ) . '?' : ' Use godmode/find to search.' ),
				404
			);
		}
		// AI Engine decides for itself which abilities a connection may use.
		// Through AI Engine, call runs only what AI Engine would also offer
		// directly, so this door is never a way around AI Engine's own
		// switch (John's decision, 2026-12-09, before AI Engine 3.9.10 put
		// code execution behind Beast Mode).
		$refusal = self::connector_refusal( $name );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$result = $ability->execute( self::empty_input_for( $ability, $args ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// A read through this door leaves no change in AI Engine's undo
		// journal (it journals call as a write, which it is in general).
		if ( \AIGodmode\Ai_Engine_Bridge::in_call() && self::target_is_read_only( $name ) ) {
			\AIGodmode\Ai_Engine_Bridge::forget_pending_journal();
		}
		return array( 'name' => $name, 'result' => $result );
	}

	/**
	 * The input to hand core for the arguments given. Non-empty arguments go
	 * as they are. Empty ones (none, {} or []) go as null when the schema has
	 * a default, which core substitutes, and otherwise as an empty array when
	 * the schema wants an object: core accepts an empty array as an object
	 * but rejects null ("input is not of type object", found 2026-12-08 with
	 * ai-scratchpad/bootstrap).
	 *
	 * @param object $ability The ability to run.
	 * @param array  $args    Arguments as received.
	 * @return array|null
	 */
	public static function empty_input_for( $ability, array $args ): ?array {
		if ( ! empty( $args ) ) {
			return $args;
		}
		$schema = is_object( $ability ) && method_exists( $ability, 'get_input_schema' ) ? (array) $ability->get_input_schema() : array();
		if ( empty( $schema ) || array_key_exists( 'default', $schema ) ) {
			return null;
		}
		$type = $schema['type'] ?? null;
		return 'object' === $type || ( is_array( $type ) && in_array( 'object', $type, true ) ) ? array() : null;
	}

	/**
	 * Refuse an ability AI Engine does not offer this connection. Null when
	 * the call may go ahead: not through AI Engine, AI Engine offers it, or
	 * it is one of this plugin's abilities that is switched off (its own
	 * gate says so more usefully). When AI Engine's list cannot be read,
	 * only run-php is refused.
	 */
	private static function connector_refusal( string $name ): ?\WP_Error {
		if ( ! \AIGodmode\Ai_Engine_Bridge::in_call() ) {
			return null;
		}
		$plugin = \AIGodmode\Plugin::instance();
		if ( 0 === strpos( $name, GODMODE_NAMESPACE . '/' ) && ! $plugin->settings->is_active( $name ) ) {
			return null;
		}
		$offered = \AIGodmode\Ai_Engine_Bridge::listed_names();
		$hidden  = null === $offered ? 'godmode/run-php' === $name : ! isset( $offered[ \AIGodmode\Surface::ai_engine_tool_name( $name ) ] );
		if ( ! $hidden ) {
			return null;
		}
		return self::err(
			'godmode_withheld_by_connector',
			sprintf( 'AI Engine does not offer "%s" to this connection, so godmode/call will not run it either. Whether AI Engine offers it is a setting in AI Engine (for run-php, its Beast Mode); ask a site administrator rather than looking for another way in.', $name ),
			403
		);
	}

	/**
	 * Whether running this ability only reads: this plugin's READ abilities,
	 * and other plugins' abilities annotated readonly. Anything unknown is a
	 * write.
	 */
	public static function target_is_read_only( string $name ): bool {
		$classes = \AIGodmode\Plugin::instance()->registrar->classes();
		if ( isset( $classes[ $name ] ) ) {
			return ! $classes[ $name ]::is_mutation();
		}
		if ( 0 === strpos( $name, GODMODE_NAMESPACE . '/' ) || ! function_exists( 'wp_get_ability' ) ) {
			return false;
		}
		$ability = wp_get_ability( $name );
		if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_meta' ) ) {
			return false;
		}
		$meta = (array) $ability->get_meta();
		return true === ( $meta['annotations']['readonly'] ?? null );
	}

	/** Up to five registered names sharing words with the one asked for. */
	private static function close_names( string $wanted ): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$leaf  = strtolower( (string) preg_replace( '#^[^/]*/#', '', $wanted ) );
		$words = array_filter( preg_split( '/[^a-z0-9]+/', $leaf ) );
		$out   = array();
		foreach ( array_keys( (array) wp_get_abilities() ) as $name ) {
			foreach ( $words as $w ) {
				if ( strlen( $w ) >= 3 && false !== strpos( strtolower( $name ), $w ) ) {
					$out[] = $name;
					break;
				}
			}
			if ( count( $out ) >= 5 ) {
				break;
			}
		}
		return $out;
	}
}

// ---------------------------------------------------------------------------
// Server bridges: shared availability and registry access. wp-find and
// wp-call are offered when Easy MCP AI or AI Engine is there to reach.
// ---------------------------------------------------------------------------
trait Easy_Mcp_Bridge {
	/** Offered when Easy MCP AI or AI Engine is active with the entry points needed. */
	public static function is_available(): bool {
		return self::easy_mcp_available() || \AIGodmode\Ai_Engine_Bridge::is_supported();
	}

	/** Easy MCP AI is active with the entry points this needs. */
	public static function easy_mcp_available(): bool {
		return class_exists( '\\Easy_MCP_AI\\Plugin' )
			&& method_exists( '\\Easy_MCP_AI\\Plugin', 'instance' )
			&& method_exists( '\\Easy_MCP_AI\\Plugin', 'get_tool_registry' )
			&& class_exists( '\\Easy_MCP_AI\\MCP\\Server' )
			&& method_exists( '\\Easy_MCP_AI\\MCP\\Server', 'call_as_current_caller' );
	}

	/**
	 * Easy MCP's tool definitions as its own listing would send them, minus
	 * tools the current context could not use anyway.
	 *
	 * @return array<int,array>
	 */
	private static function site_tool_definitions(): array {
		try {
			$registry = \Easy_MCP_AI\Plugin::instance()->get_tool_registry();
			if ( ! is_object( $registry ) || ! method_exists( $registry, 'get_all_definitions' ) ) {
				return array();
			}
			$defs = (array) $registry->get_all_definitions();
			if ( method_exists( '\\Easy_MCP_AI\\MCP\\Server', 'available_tools' ) ) {
				$defs = (array) \Easy_MCP_AI\MCP\Server::available_tools( $registry, false, $defs );
			}
			return array_values( $defs );
		} catch ( \Throwable $e ) {
			return array();
		}
	}
}

// ---------------------------------------------------------------------------
// godmode/wp-find
// ---------------------------------------------------------------------------
final class Wp_Find extends Base {
	use Drawer_Search;
	use Easy_Mcp_Bridge;

	public const MAX_RESULTS = 10;

	public static function name(): string {
		return 'godmode/wp-find';
	}

	public static function definition(): array {
		return self::make(
			'drawer',
			'Find Site Tool',
			'The listed site tools are a partial set. Search every tool of the MCP server you are connected through (Easy MCP AI or AI Engine), listed or not, by words (for example "menu item", "comment approve", "woocommerce order", "theme mod"). Returns name, purpose and the input schema to pass to godmode/wp-call. An empty query lists the whole drawer by group. Search here before saying something cannot be done.',
			self::obj(
				array(
					'query' => self::str( 200 ),
				)
			),
			self::obj(
				array(
					'matches' => self::list_of( self::map() ),
					'index'   => self::str(),
					'note'    => self::str(),
				),
				array( 'matches', 'note' )
			),
			false
		);
	}

	public function execute( $input ) {
		$query   = trim( (string) ( $input['query'] ?? '' ) );
		$plugin  = \AIGodmode\Plugin::instance();
		$surface = new \AIGodmode\Surface( $plugin->settings, $plugin->registrar );
		$aie     = \AIGodmode\Ai_Engine_Bridge::in_call();
		if ( $aie ) {
			$defs = (array) \AIGodmode\Ai_Engine_Bridge::tools();
			$skip = $surface->ai_engine_map(); // Abilities: godmode/find and godmode/call reach those.
			if ( empty( $defs ) ) {
				return self::err( 'godmode_ai_engine_unavailable', 'AI Engine did not return a tool list.', 503 );
			}
		} else {
			$defs = self::easy_mcp_available() ? self::site_tool_definitions() : array();
			$skip = array();
			if ( empty( $defs ) ) {
				return self::err( 'godmode_easy_mcp_unavailable', 'Easy MCP AI did not return a tool list. It may be paused or inactive, or this call did not come through Easy MCP AI or AI Engine.', 503 );
			}
		}
		$always  = $surface->always_loaded();
		$matches = array();
		$names   = array();
		foreach ( $defs as $def ) {
			$name = (string) ( $def['name'] ?? '' );
			if ( '' === $name || \AIGodmode\Surface::is_godmode_tool( $name ) || isset( $skip[ $name ] ) ) {
				continue; // Abilities (this plugin's and others') belong to godmode/find.
			}
			// Under AI Engine its own tools are hidden only while wp-call can
			// reach them (switched on, and not a drafts-only site).
			$aie_doors = $surface->is_compact() && $plugin->settings->is_active( 'godmode/wp-call' ) && ! \AIGodmode\Ai_Engine_Bridge::drafts_only();
			$listed    = $aie ? ( ! $aie_doors || isset( $always[ $name ] ) ) : $surface->is_loaded( $name, $always );
			$names[] = $name;
			if ( '' === $query ) {
				continue;
			}
			$desc = (string) ( $def['description'] ?? '' );
			if ( ! self::matches( $query, $name . ' ' . $desc ) ) {
				continue;
			}
			$matches[] = array(
				'name'         => $name,
				'listed'       => $listed,
				'purpose'      => self::purpose( $desc ),
				'input_schema' => $def['inputSchema'] ?? null,
			);
			if ( count( $matches ) >= self::MAX_RESULTS ) {
				break;
			}
		}
		$note = '' === $query
			? 'Every site tool. Run an unlisted one with godmode/wp-call: name plus an arguments object.'
			: ( empty( $matches ) ? 'No site tool matched. Try fewer or different words, or an empty query for the whole index.' : 'Run a match with godmode/wp-call: name plus an arguments object matching input_schema. Listed ones can also be called directly.' );
		$out = array( 'matches' => $matches, 'note' => $note );
		if ( '' === $query || empty( $matches ) ) {
			$out['index'] = $surface->index( $names, 'site' );
		}
		return $out;
	}
}

// ---------------------------------------------------------------------------
// godmode/wp-call
// ---------------------------------------------------------------------------
final class Wp_Call extends Base {
	use Easy_Mcp_Bridge;

	public static function name(): string {
		return 'godmode/wp-call';
	}

	public static function definition(): array {
		$def = self::make(
			'drawer',
			'Call Site Tool',
			'Run any tool of the MCP server you are connected through (Easy MCP AI or AI Engine) by name, for example "wp_update_menu_item" with its arguments. Use godmode/wp-find first for the name and schema. The tool runs through that server exactly as a direct call would: its access checks, approvals, audit and undo history all apply. Not for tools already listed; call those directly.',
			self::obj(
				array(
					'name'      => self::str( 64, 3 ),
					'arguments' => self::map(),
				) + self::ack(),
				array( 'name' )
			),
			self::obj(
				array(
					'name'   => self::str(),
					'result' => self::any(),
				),
				array( 'name', 'result' )
			),
			true,
			false
		);
		return $def;
	}

	public function execute( $input ) {
		$name = trim( (string) ( $input['name'] ?? '' ) );
		$args = isset( $input['arguments'] ) && is_array( $input['arguments'] ) ? $input['arguments'] : array();

		if ( \AIGodmode\Surface::is_godmode_tool( $name ) ) {
			return self::err( 'godmode_wrong_door', 'That is an AI Godmode ability. Use godmode/call with the ability name (for example godmode/cron-list).', 400 );
		}
		if ( \AIGodmode\Ai_Engine_Bridge::in_call() ) {
			return $this->call_ai_engine( $name, $args );
		}
		if ( ! self::easy_mcp_available() ) {
			return self::err( 'godmode_no_server_context', 'godmode/wp-call only works when it is itself called through an Easy MCP AI or AI Engine connector.', 409 );
		}
		try {
			$answer = \Easy_MCP_AI\MCP\Server::call_as_current_caller( $name, $args );
		} catch ( \Throwable $e ) {
			return self::err( 'godmode_easy_mcp_failed', 'Easy MCP AI refused the call: ' . $e->getMessage(), 500 );
		}
		if ( null === $answer ) {
			return self::err( 'godmode_no_easy_mcp_context', 'godmode/wp-call only works when it is itself called through an Easy MCP AI or AI Engine connector; there is no server call to run inside.', 409 );
		}
		$response = is_array( $answer ) && isset( $answer['response'] ) ? $answer['response'] : $answer;
		if ( is_array( $response ) && isset( $response['error'] ) ) {
			$msg = is_array( $response['error'] ) ? (string) ( $response['error']['message'] ?? 'unknown error' ) : (string) $response['error'];
			return self::err( 'godmode_easy_mcp_error', sprintf( 'Easy MCP AI returned an error for "%s": %s', $name, $msg ), 400 );
		}
		$result = is_array( $response ) && isset( $response['result'] ) ? $response['result'] : $response;
		if ( is_array( $result ) && ! empty( $result['isError'] ) ) {
			return self::err( 'godmode_site_tool_error', sprintf( 'Tool "%s" reported an error: %s', $name, self::text_of( $result ) ), 400 );
		}
		if ( is_array( $result ) && array_key_exists( 'structuredContent', $result ) ) {
			return array( 'name' => $name, 'result' => $result['structuredContent'] );
		}
		return array( 'name' => $name, 'result' => is_array( $result ) ? self::text_of( $result ) : $result );
	}

	/**
	 * Whether the named server tool only reads, by the server's own account:
	 * AI Engine's is_write_call() or readOnlyHint, Easy MCP AI's readOnlyHint.
	 * Anything unknown is a write.
	 */
	public static function tool_is_read_only( string $name, array $args ): bool {
		if ( '' === $name || \AIGodmode\Surface::is_godmode_tool( $name ) ) {
			return false;
		}
		if ( \AIGodmode\Ai_Engine_Bridge::in_call() ) {
			return true === \AIGodmode\Ai_Engine_Bridge::is_read_only( $name, $args );
		}
		if ( ! self::easy_mcp_available() ) {
			return false;
		}
		foreach ( self::site_tool_definitions() as $def ) {
			if ( is_array( $def ) && $name === (string) ( $def['name'] ?? '' ) ) {
				return true === ( $def['annotations']['readOnlyHint'] ?? null );
			}
		}
		return false;
	}

	/**
	 * Run one of AI Engine's own tools through AI Engine's own call path.
	 * Abilities are refused here: godmode/call runs them by ability name.
	 */
	private function call_ai_engine( string $name, array $args ) {
		$plugin = \AIGodmode\Plugin::instance();
		$map    = ( new \AIGodmode\Surface( $plugin->settings, $plugin->registrar ) )->ai_engine_map();
		if ( isset( $map[ $name ] ) ) {
			return self::err( 'godmode_wrong_door', sprintf( '"%s" is an ability, not one of AI Engine\'s own tools. Use godmode/call with its ability name.', $name ), 400 );
		}
		$reply = \AIGodmode\Ai_Engine_Bridge::call( $name, $args );
		if ( null === $reply ) {
			return self::err( 'godmode_ai_engine_failed', 'AI Engine did not answer the call.', 500 );
		}
		if ( isset( $reply['error'] ) ) {
			$msg = is_array( $reply['error'] ) ? (string) ( $reply['error']['message'] ?? 'unknown error' ) : (string) $reply['error'];
			return self::err( 'godmode_ai_engine_error', sprintf( 'AI Engine refused "%s": %s', $name, $msg ), 400 );
		}
		$result = isset( $reply['result'] ) && is_array( $reply['result'] ) ? $reply['result'] : array();
		if ( ! empty( $result['isError'] ) ) {
			return self::err( 'godmode_site_tool_error', sprintf( 'Tool "%s" reported an error: %s', $name, self::text_of( $result ) ), 400 );
		}
		if ( array_key_exists( 'structuredContent', $result ) ) {
			return array( 'name' => $name, 'result' => $result['structuredContent'] );
		}
		if ( array_key_exists( 'data', $result ) ) {
			return array( 'name' => $name, 'result' => $result['data'] );
		}
		// Most of AI Engine's tools answer with JSON as text; hand it back
		// decoded so it is not encoded a second time.
		$text    = self::text_of( $result );
		$decoded = json_decode( $text, true );
		return array( 'name' => $name, 'result' => is_array( $decoded ) ? $decoded : $text );
	}

	/** Join the text parts of an MCP tool result. */
	private static function text_of( array $result ): string {
		$parts = array();
		foreach ( (array) ( $result['content'] ?? array() ) as $c ) {
			if ( is_array( $c ) && isset( $c['text'] ) ) {
				$parts[] = (string) $c['text'];
			}
		}
		return implode( "\n", $parts );
	}
}
