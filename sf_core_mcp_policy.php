<?php
/**
 * Plugin Name: Solid Frames Core MCP-Richtlinie
 * Description: Berechtigungen pro MCP-Benutzer (Erlaubnis- und Sperrliste) und globale Sperre fuer Abilities.
 * Version: 1.5.0
 * Author: Solid Frames
 *
 * Gehoert zu sf_core_security.php und wird zusammen mit ihr ausgerollt. Die Datei laedt
 * alphabetisch vor der Sicherheitsdatei und nutzt deren Hilfsfunktionen deshalb nur zur
 * Anfragezeit (sf_route_matches).
 *
 * Konfiguration in der wp-config.php, ohne beide Konstanten bleibt alles wie bisher:
 *
 *   // Richtlinie pro MCP-Benutzer (user_login, Gross-/Kleinschreibung egal). Jeder Eintrag
 *   // braucht 'allow' (Erlaubnisliste), 'deny' (Sperrliste) ist optional. In den Mustern
 *   // steht * fuer beliebige Zeichen (auch "/"), z. B. 'bricks/get-*'.
 *   define( 'SF_MCP_POLICY', [
 *       'agent.example'  => [ 'allow' => [ '*' ], 'deny' => [ 'bricks/delete-*' ] ],
 *       'kunde.example'  => [ 'allow' => [ 'bricks/get-*', 'bricks/create-post' ] ],
 *   ] );
 *
 *   // Globale Sperre fuer alle MCP-Benutzer, als Array oder kommagetrennte Zeichenkette.
 *   // Wirkt auch ohne SF_MCP_POLICY.
 *   define( 'SF_MCP_DENY', 'danger/*, bricks/purge-cache' );
 *
 * Entscheidung pro Aufruf: globale Sperre, dann Sperrliste des Benutzers, dann
 * Erlaubnisliste. Verboten gewinnt immer. Ist SF_MCP_POLICY gesetzt, darf ein Benutzer
 * ohne Eintrag nichts. Eine kaputte Konfiguration lehnt alles ab (fail closed).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direkten Dateizugriff blockieren
}

// Prioritaet 6: nach dem Access-Token (4) und der Application-Password-Pruefung (5), damit
// der Benutzer feststeht. Eine schon gesetzte Ablehnung bleibt bestehen.
add_filter( 'rest_pre_dispatch', 'sf_mcp_policy_dispatch', 6, 3 );

function sf_mcp_policy_dispatch( $result, $server, $request ) {
	if ( null !== $result || ( ! defined( 'SF_MCP_POLICY' ) && ! defined( 'SF_MCP_DENY' ) ) || ! is_user_logged_in() ) {
		return $result;
	}
	$login = (string) wp_get_current_user()->user_login;
	$cfg   = sf_mcp_policy_config();

	// Ohne die Routenpruefung der Sicherheitsdatei (halbes Ausrollen) laesst sich /mcp nicht
	// erkennen. Wer eine Richtlinie hat, wird dann abgelehnt: lieber gesperrt als offen.
	if ( ! function_exists( 'sf_route_matches' ) ) {
		if ( null !== $cfg['policy'] && '(nicht-in-richtlinie)' !== sf_mcp_policy_entry( $cfg['policy'], $login ) ) {
			return sf_mcp_policy_reject( $login, '(routenpruefung)' );
		}
		return $result;
	}
	if ( ! sf_route_matches( $request->get_route(), [ '/mcp' ] ) ) {
		return $result;
	}
	if ( ! $cfg['ok'] ) {
		return sf_mcp_policy_reject( $login, '(konfiguration)' );
	}

	// Ist eine Richtlinie gesetzt, braucht jeder MCP-Benutzer einen brauchbaren Eintrag.
	$entry = null;
	if ( null !== $cfg['policy'] ) {
		$entry = sf_mcp_policy_entry( $cfg['policy'], $login );
		if ( is_string( $entry ) ) {
			return sf_mcp_policy_reject( $login, $entry );
		}
	}

	// GET, HEAD, OPTIONS und DELETE tragen keine Aufrufe (DELETE weist die Sicherheitsdatei ab).
	if ( in_array( strtoupper( (string) $request->get_method() ), [ 'GET', 'HEAD', 'OPTIONS', 'DELETE' ], true ) ) {
		return $result;
	}

	$messages = sf_mcp_policy_messages( $request->get_body() );
	if ( null === $messages ) {
		return sf_mcp_policy_reject( $login, '(body)' );
	}

	$registry = null;
	foreach ( $messages as $message ) {
		$method = strtolower( $message['method'] );
		if ( 'tools/call' !== $method ) {
			// Mit Richtlinie nur Verbindung und Werkzeugliste, alles andere ist gesperrt,
			// damit eine neue Methode nicht an der Richtlinie vorbei etwas ausfuehren kann.
			if ( null !== $entry && ! sf_mcp_policy_free_method( $method ) ) {
				return sf_mcp_policy_reject( $login, '(methode:' . $message['method'] . ')' );
			}
			continue;
		}
		$targets = sf_mcp_policy_targets( $message['params'] ?? null, $registry );
		if ( is_string( $targets ) ) {
			return sf_mcp_policy_reject( $login, $targets );
		}
		foreach ( $targets as $ability ) {
			if ( ! sf_mcp_policy_allows( $ability, $cfg['deny'], $entry ) ) {
				return sf_mcp_policy_reject( $login, $ability );
			}
		}
	}
	return $result;
}

// Methoden, die jeder Benutzer mit Richtlinie nutzen darf (klein geschrieben).
function sf_mcp_policy_free_method( $method ) {
	return in_array( $method, [ 'initialize', 'ping', 'tools/list' ], true ) || 0 === strpos( $method, 'notifications/' );
}

// Liest die Konfiguration. 'ok' ist false, wenn sie nicht lesbar ist.
function sf_mcp_policy_config() {
	$cfg = [ 'ok' => true, 'deny' => [], 'policy' => null ];
	if ( defined( 'SF_MCP_POLICY' ) ) {
		if ( is_array( SF_MCP_POLICY ) ) {
			$cfg['policy'] = SF_MCP_POLICY;
		} else {
			$cfg['ok'] = false;
		}
	}
	if ( defined( 'SF_MCP_DENY' ) ) {
		$deny = sf_mcp_policy_list( SF_MCP_DENY, true );
		if ( false === $deny ) {
			$cfg['ok'] = false;
		} else {
			$cfg['deny'] = $deny;
		}
	}
	return $cfg;
}

// Eintrag des Benutzers in der Richtlinie (Name ohne Beachtung der Gross-/Kleinschreibung)
// als [ 'allow' => Muster, 'deny' => Muster ], oder ein Text fuers Log, wenn der Benutzer
// nichts darf: nicht aufgefuehrt, Name mehrdeutig, Eintrag ohne Erlaubnisliste oder sonst kaputt.
function sf_mcp_policy_entry( $policy, $login ) {
	$found = [];
	if ( '' !== $login ) {
		foreach ( $policy as $name => $entry ) {
			if ( strtolower( (string) $name ) === strtolower( $login ) ) {
				$found[] = $entry;
			}
		}
	}
	if ( ! $found ) {
		return '(nicht-in-richtlinie)';
	}
	if ( count( $found ) > 1 || ! is_array( $found[0] ) ) {
		return '(konfiguration)';
	}
	$allow = sf_mcp_policy_list( $found[0]['allow'] ?? null );
	$deny  = sf_mcp_policy_list( $found[0]['deny'] ?? [] );
	if ( false === $allow || false === $deny ) {
		return '(konfiguration)';
	}
	return [ 'allow' => $allow, 'deny' => $deny ];
}

// Darf der Benutzer diese Ability aufrufen? Reihenfolge: globale Sperre, Sperrliste des
// Benutzers, Erlaubnisliste. Verboten gewinnt immer. $entry ist null, wenn es keine
// Richtlinie gibt (nur die globale Sperre). discover und get-info der Adapter-Werkzeuge
// brauchen keine Erlaubnis, damit sich ein Agent seine Moeglichkeiten ansehen kann.
function sf_mcp_policy_allows( $ability, $global_deny, $entry ) {
	if ( sf_mcp_policy_match( $ability, $global_deny ) ) {
		return false;
	}
	if ( null === $entry ) {
		return true;
	}
	if ( sf_mcp_policy_match( $ability, $entry['deny'] ) ) {
		return false;
	}
	return in_array( $ability, [ 'mcp-adapter/discover-abilities', 'mcp-adapter/get-ability-info' ], true )
		|| sf_mcp_policy_match( $ability, $entry['allow'] );
}

// Liste von Mustern aus einem Array (oder, mit $csv, aus einer kommagetrennten Zeichenkette).
// false, wenn etwas anderes als Text darin steht.
function sf_mcp_policy_list( $value, $csv = false ) {
	if ( $csv && is_string( $value ) ) {
		$value = explode( ',', $value );
	}
	if ( ! is_array( $value ) ) {
		return false;
	}
	$out = [];
	foreach ( $value as $pattern ) {
		if ( ! is_string( $pattern ) ) {
			return false;
		}
		$pattern = trim( $pattern );
		if ( '' !== $pattern ) {
			$out[] = $pattern;
		}
	}
	return $out;
}

// Passt der Name auf eines der Muster? Nur * ist Platzhalter (auch fuer "/"), Gross-/Kleinschreibung egal.
function sf_mcp_policy_match( $name, $patterns ) {
	foreach ( $patterns as $pattern ) {
		$parts = array_map( function( $part ) { return preg_quote( $part, '/' ); }, explode( '*', $pattern ) );
		if ( 1 === preg_match( '/\A' . implode( '.*', $parts ) . '\z/is', $name ) ) {
			return true;
		}
	}
	return false;
}

// JSON-RPC-Nachrichten der Anfrage (einzeln oder als Batch). null, wenn der Body nicht
// auswertbar ist.
function sf_mcp_policy_messages( $body ) {
	$data = json_decode( (string) $body, true );
	if ( ! is_array( $data ) || ! $data ) {
		return null;
	}
	$messages = array_keys( $data ) === range( 0, count( $data ) - 1 ) ? $data : [ $data ];
	foreach ( $messages as $message ) {
		if ( ! is_array( $message ) || ! is_string( $message['method'] ?? null ) ) {
			return null;
		}
	}
	return $messages;
}

// Ability-Namen, die ein tools/call anspricht (klein geschrieben), oder ein Text fuer das
// Log, wenn der Aufruf nicht auswertbar ist. execute-ability geht selbst durch, geprueft
// wird der Name der inneren Ability.
function sf_mcp_policy_targets( $params, &$registry ) {
	if ( ! is_array( $params ) || ! is_string( $params['name'] ?? null ) || '' === $params['name'] ) {
		return '(parameter)';
	}
	// Namen werden getrimmt: Leerzeichen am Rand duerfen keinen Namen an der Pruefung vorbeifuehren.
	$tool = strtolower( trim( $params['name'] ) );
	if ( 'mcp-adapter-execute-ability' === $tool || 'mcp-adapter/execute-ability' === $tool ) {
		$arguments = $params['arguments'] ?? null;
		$inner     = is_array( $arguments ) && is_string( $arguments['ability_name'] ?? null ) ? strtolower( trim( $arguments['ability_name'] ) ) : '';
		return '' === $inner ? '(parameter)' : [ $inner ];
	}
	// Die beiden Erkundungs-Werkzeuge des Adapters brauchen die Registry nicht.
	if ( 'mcp-adapter-discover-abilities' === $tool || 'mcp-adapter-get-ability-info' === $tool ) {
		return [ 'mcp-adapter/' . substr( $tool, strlen( 'mcp-adapter-' ) ) ];
	}
	if ( null === $registry ) {
		$registry = sf_mcp_policy_registry();
	}
	if ( false === $registry ) {
		return '(registry)';
	}
	return $registry[ $tool ] ?? [ $tool ];
}

// Werkzeugname -> Ability-Namen aller registrierten Abilities. Mehrere Abilities koennen
// denselben Werkzeugnamen haben (foo-bar/baz und foo/bar-baz). false, wenn die Registry
// nicht lesbar ist.
function sf_mcp_policy_registry() {
	if ( ! function_exists( 'wp_get_abilities' ) ) {
		return false;
	}
	$abilities = wp_get_abilities();
	if ( ! is_array( $abilities ) ) {
		return false;
	}
	$map = [];
	foreach ( $abilities as $ability ) {
		$name = is_object( $ability ) && method_exists( $ability, 'get_name' ) ? $ability->get_name() : '';
		if ( is_string( $name ) && '' !== $name ) {
			$name = strtolower( $name );
			$tool = sf_mcp_policy_tool_name( $name );

			$map[ $tool ][] = $name;
		}
	}
	return $map;
}

// Werkzeugname zu einer Ability, wie ihn der MCP-Adapter bildet (McpNameSanitizer):
// trimmen, "/" wird "-"; ist das Ergebnis nicht gueltig, werden ungueltige Zeichen zu "-",
// mehrfache "-" zusammengezogen und "-"/"_" an den Raendern entfernt.
function sf_mcp_policy_tool_name( $ability ) {
	$name = str_replace( '/', '-', trim( $ability ) );
	if ( 1 === preg_match( '/\A[a-z0-9_.-]{1,128}\z/', $name ) ) {
		return $name;
	}
	$name = (string) preg_replace( '/[^a-z0-9_.-]/', '-', $name );
	return trim( (string) preg_replace( '/-+/', '-', $name ), '-_' );
}

// Ablehnung: 403 mit neutraler Meldung und eine Logzeile fuer das zentrale Logging.
// Protokolliert werden nur Benutzer und Name, keine Eingaben der Aufrufe.
function sf_mcp_policy_reject( $login, $what ) {
	// Bewusst: Protokollzeile fuer das zentrale Logging, keine Debug-Ausgabe.
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	error_log( sprintf( 'sf-mcp: policy abgelehnt user=%s ability=%s', sf_mcp_policy_log( $login ), sf_mcp_policy_log( $what ) ) );
	return new WP_Error( 'rest_forbidden', 'Nicht erlaubt.', [ 'status' => 403 ] );
}

// Text fuers Log: nur sichtbares ASCII (alles andere wird "?"), auf 100 Zeichen gekuerzt.
// Damit lassen sich weder Zeilen noch Felder faelschen.
function sf_mcp_policy_log( $text ) {
	return substr( (string) preg_replace( '/[^\x21-\x7e]/', '?', (string) $text ), 0, 100 );
}
