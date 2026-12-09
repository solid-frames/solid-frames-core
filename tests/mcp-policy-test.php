<?php
/**
 * Tests fuer die MCP-Richtlinie (Core 1.5.0, sf_core_mcp_policy.php).
 *
 * Laeuft ohne WordPress: die benoetigten WordPress-Funktionen sind unten nachgebaut.
 * Geprueft wird nur von aussen: eine REST-Anfrage auf der MCP-Route (Benutzer, Body,
 * Konstanten) geht durch den rest_pre_dispatch-Filter des Moduls und wird durchgelassen
 * oder mit 403 abgelehnt (samt Logzeile). Die Dateien werden in der Reihenfolge
 * geladen wie auf dem Server (alphabetisch): erst die Richtlinie, dann die Sicherheitsdatei.
 *
 * Konstanten lassen sich nur einmal setzen, darum startet der Hauptlauf (ohne
 * SF_TEST_MODE) die uebrigen Konfigurationen als eigene Prozesse mit SF_TEST_MODE=<name>.
 *
 * Aufruf: php tests/mcp-policy-test.php   (Exit 0 = alles gruen)
 *
 * phpcs:ignoreFile -- Testgeruest, kein Plugin-Code.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

$mode = (string) getenv( 'SF_TEST_MODE' );

// --- Konfigurationen --------------------------------------------------------------
// Beispielnamen sind neutral (kein Kundenbezug, das Repo ist oeffentlich).
$policy = [
	'agent.example'       => [ 'allow' => [ '*' ], 'deny' => [ 'bricks/delete-*', 'wp/*-user' ] ],
	'Kunde.Example'       => [ 'allow' => [ 'bricks/get-*', 'bricks/create-post', 'foo-bar/baz' ] ],
	'nur-sperre.example'  => [ 'deny' => [ 'x/*' ] ],     // Erlaubnisliste fehlt: alles abgelehnt
	'kaputt.example'      => 'bricks/*',                  // kein Array: alles abgelehnt
	'zahl.example'        => [ 'allow' => [ 'bricks/get-*', 42 ] ], // Muster ohne Text: alles abgelehnt
	'leer.example'        => [ 'allow' => [] ],           // darf nichts aufrufen, ist aber bekannt
	'doppelt.example'     => [ 'allow' => [ 'bricks/*' ] ],
	'DOPPELT.example'     => [ 'allow' => [ 'bricks/*' ] ], // zweimal derselbe Name: mehrdeutig
];
switch ( $mode ) {
	case 'aus':
		break;
	case 'global':
		define( 'SF_MCP_DENY', [ 'danger/*', 'Bricks/Purge-Cache' ] );
		break;
	case 'kaputt-richtlinie':
		define( 'SF_MCP_POLICY', 'agent.example' );
		break;
	case 'kaputt-global':
		define( 'SF_MCP_DENY', 123 );
		break;
	default: // Hauptlauf und die Laeufe ohne Routenpruefung bzw. ohne Registry
		define( 'SF_MCP_POLICY', $policy );
		define( 'SF_MCP_DENY', 'danger/*, bricks/purge-cache' );
}

// --- Minimales WordPress ----------------------------------------------------------
$GLOBALS['filters'] = [];
$GLOBALS['user']    = null;   // Login des angemeldeten Benutzers, null = Gast
$GLOBALS['abilities'] = [
	'bricks/get-page', 'bricks/get-design-context', 'bricks/create-post', 'bricks/delete-post',
	'bricks/purge-cache', 'danger/wipe', 'wp/delete-user', 'foo-bar/baz', 'foo/bar-baz',
	'mcp-adapter/discover-abilities', 'mcp-adapter/get-ability-info', 'mcp-adapter/execute-ability',
];
$GLOBALS['logfile'] = tempnam( sys_get_temp_dir(), 'sfmcp' );
register_shutdown_function( function() { @unlink( $GLOBALS['logfile'] ); } );
ini_set( 'error_log', $GLOBALS['logfile'] );

class WP_Error {
	public $code; public $message; public $data;
	public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_codes() { return [ $this->code ]; }
}
class Fake_Request {
	public $route; public $body; public $method;
	public function __construct( $route, $body, $method ) { $this->route = $route; $this->body = $body; $this->method = $method; }
	public function get_route() { return $this->route; }
	public function get_method() { return $this->method; }
	public function get_body() { return $this->body; }
	public function get_header( $name ) { return null; }
}
class Fake_Ability {
	private $name;
	public function __construct( $name ) { $this->name = $name; }
	public function get_name() { return $this->name; }
}
class Fake_Server { public function get_namespaces() { return [ 'mcp', 'wp/v2' ]; } }

function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ][ $prio ][] = $cb; return true; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { return add_filter( $hook, $cb, $prio, $args ); }
function remove_action() { return true; }
function apply_filters( $hook, $value ) { return $value; }
function is_user_logged_in() { return null !== $GLOBALS['user']; }
function wp_get_current_user() { return (object) [ 'user_login' => (string) $GLOBALS['user'] ]; }
function rest_get_authenticated_app_password() { return null; }
function rest_authorization_required_code() { return 401; }
if ( 'ohne-registry' !== $mode ) {
	function wp_get_abilities() {
		return array_map( function( $n ) { return new Fake_Ability( $n ); }, $GLOBALS['abilities'] );
	}
}

require __DIR__ . '/../sf_core_mcp_policy.php';
if ( 0 !== strpos( $mode, 'ohne-security' ) ) {
	require __DIR__ . '/../sf_core_security.php';
}

// --- Helfer -----------------------------------------------------------------------
$pass = 0; $fail = 0; $php_errors = 0;
error_reporting( E_ALL );
set_error_handler( function( $no, $msg ) { $GLOBALS['php_errors']++; echo "PHP-Meldung: $msg\n"; return true; } );
function check( $name, $cond ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "ok   $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}
function blocked( $r ) { return $r instanceof WP_Error && 403 === ( $r->data['status'] ?? 0 ); }

// Schickt eine Anfrage durch alle rest_pre_dispatch-Filter (nach Prioritaet), wie WordPress.
function dispatch( $user, $body, $route = '/mcp/mcp-adapter-default-server', $method = 'POST' ) {
	$GLOBALS['user'] = $user;
	if ( ! is_string( $body ) ) { $body = json_encode( $body ); }
	$req = new Fake_Request( $route, $body, $method );
	ksort( $GLOBALS['filters']['rest_pre_dispatch'] );
	$result = null;
	try {
		foreach ( $GLOBALS['filters']['rest_pre_dispatch'] as $cbs ) {
			foreach ( $cbs as $cb ) { $result = $cb( $result, new Fake_Server(), $req ); }
		}
	} catch ( Throwable $e ) {
		$GLOBALS['php_errors']++;
		echo 'PHP-Ausnahme: ' . $e->getMessage() . "\n";
		return 'PHP-FEHLER';
	}
	return $result;
}
function rpc( $method, $params = null, $id = 1 ) {
	$m = [ 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method ];
	if ( null !== $params ) { $m['params'] = $params; }
	return $m;
}
// tools/call auf ein direktes Werkzeug, z. B. 'bricks-get-page'
function tool( $name, $arguments = [] ) { return rpc( 'tools/call', [ 'name' => $name, 'arguments' => (object) $arguments ] ); }
// tools/call ueber das Werkzeug execute-ability mit innerem Ability-Namen
function exec_ability( $ability, $parameters = [] ) {
	return tool( 'mcp-adapter-execute-ability', [ 'ability_name' => $ability, 'parameters' => (object) $parameters ] );
}
function log_lines() { return array_values( array_filter( explode( "\n", (string) file_get_contents( $GLOBALS['logfile'] ) ) ) ); }
function log_clear() { file_put_contents( $GLOBALS['logfile'], '' ); }
function last_log() { $l = log_lines(); return $l ? end( $l ) : ''; }
function finish() { global $pass, $fail, $php_errors; check( 'kein PHP-Fehler, keine Warnung', 0 === $php_errors ); echo "\n$pass bestanden, $fail fehlgeschlagen\n"; exit( $fail ? 1 : 0 ); }

// --- Ohne Konstanten: alles wie bisher --------------------------------------------
if ( 'aus' === $mode ) {
	check( 'ohne Konstanten: jeder Aufruf geht durch', null === dispatch( 'irgendwer', tool( 'danger-wipe' ) ) );
	check( 'ohne Konstanten: sogar kaputter Body geht durch', null === dispatch( 'irgendwer', 'kein json' ) );
	check( 'ohne Konstanten: keine Logzeile', [] === log_lines() );
	finish();
}

// --- Nur globale Sperre (als Array) -----------------------------------------------
if ( 'global' === $mode ) {
	check( 'global: gesperrte Ability ueber direktes Werkzeug abgelehnt', blocked( dispatch( 'jemand', tool( 'danger-wipe' ) ) ) );
	check( 'global: gesperrte Ability ueber execute-ability abgelehnt', blocked( dispatch( 'jemand', exec_ability( 'danger/wipe' ) ) ) );
	check( 'global: Muster ohne Beachtung der Gross-/Kleinschreibung', blocked( dispatch( 'jemand', tool( 'bricks-purge-cache' ) ) ) );
	check( 'global: nicht gesperrte Ability geht durch', null === dispatch( 'jemand', tool( 'bricks-get-page' ) ) );
	check( 'global: ohne Richtlinie braucht niemand einen Eintrag (execute-ability)', null === dispatch( 'jemand', exec_ability( 'bricks/create-post' ) ) );
	check( 'global: Gast wird nicht angefasst', null === dispatch( null, tool( 'danger-wipe' ) ) );
	check( 'global: andere Route unberuehrt', null === dispatch( 'jemand', tool( 'danger-wipe' ), '/wp/v2/posts' ) );
	check( 'global: aehnliche Route /mcpx unberuehrt', null === dispatch( 'jemand', tool( 'danger-wipe' ), '/mcpx/foo' ) );
	check( 'global: Route in Grossbuchstaben wird geprueft', blocked( dispatch( 'jemand', tool( 'danger-wipe' ), '/MCP/mcp-adapter-default-server' ) ) );
	check( 'global: unbekannte Methode geht ohne Richtlinie durch', null === dispatch( 'jemand', rpc( 'resources/list' ) ) );
	check( 'global: kaputter Body wird abgelehnt', blocked( dispatch( 'jemand', 'kein json' ) ) );
	check( 'global: Aufruf ohne Parameter wird abgelehnt', blocked( dispatch( 'jemand', rpc( 'tools/call' ) ) ) );
	check( 'global: GET ohne Body geht durch', null === dispatch( 'jemand', '', '/mcp/mcp-adapter-default-server', 'GET' ) );
	finish();
}

// --- Kaputte Konfiguration: alles ablehnen statt alles erlauben ------------------------
if ( 'kaputt-richtlinie' === $mode || 'kaputt-global' === $mode ) {
	foreach ( [ 'agent.example', 'jemand' ] as $who ) {
		check( "kaputte Konfiguration: Aufruf von $who abgelehnt", blocked( dispatch( $who, tool( 'bricks-get-page' ) ) ) );
		check( "kaputte Konfiguration: tools/list von $who abgelehnt", blocked( dispatch( $who, rpc( 'tools/list' ) ) ) );
	}
	check( 'kaputte Konfiguration: Logzeile nennt die Konfiguration', false !== strpos( last_log(), 'user=jemand ability=(konfiguration)' ) );
	check( 'kaputte Konfiguration: Gast wird nicht angefasst', null === dispatch( null, tool( 'bricks-get-page' ) ) );
	check( 'kaputte Konfiguration: andere Route unberuehrt', null === dispatch( 'jemand', tool( 'bricks-get-page' ), '/wp/v2/posts' ) );
	finish();
}

// --- Sicherheitsdatei fehlt (halbes Ausrollen): wer eine Richtlinie hat, wird abgelehnt ---
if ( 'ohne-security' === $mode ) {
	check( 'ohne Routenpruefung: Benutzer mit Richtlinie abgelehnt', blocked( dispatch( 'agent.example', tool( 'bricks-get-page' ) ) ) );
	check( 'ohne Routenpruefung: Logzeile nennt die fehlende Pruefung', false !== strpos( last_log(), 'user=agent.example ability=(routenpruefung)' ) );
	check( 'ohne Routenpruefung: auch Benutzer mit kaputtem Eintrag abgelehnt', blocked( dispatch( 'nur-sperre.example', tool( 'bricks-get-page' ) ) ) );
	check( 'ohne Routenpruefung: Gast wird nicht angefasst', null === dispatch( null, tool( 'bricks-get-page' ) ) );
	finish();
}

// --- Registry fehlt: direkte Werkzeuge lassen sich nicht zuordnen -----------------------
if ( 'ohne-registry' === $mode ) {
	check( 'ohne Registry: direktes Werkzeug abgelehnt', blocked( dispatch( 'agent.example', tool( 'bricks-get-page' ) ) ) );
	check( 'ohne Registry: Logzeile nennt die Registry', false !== strpos( last_log(), 'user=agent.example ability=(registry)' ) );
	check( 'ohne Registry: execute-ability braucht keine Registry', null === dispatch( 'agent.example', exec_ability( 'bricks/get-page' ) ) );
	check( 'ohne Registry: gesperrte Ability ueber execute-ability weiter abgelehnt', blocked( dispatch( 'agent.example', exec_ability( 'bricks/delete-post' ) ) ) );
	check( 'ohne Registry: discover und get-info sind trotzdem frei', null === dispatch( 'kunde.example', tool( 'mcp-adapter-discover-abilities' ) ) && null === dispatch( 'kunde.example', tool( 'mcp-adapter-get-ability-info' ) ) );
	check( 'ohne Registry: tools/list geht durch', null === dispatch( 'agent.example', rpc( 'tools/list' ) ) );
	finish();
}

// --- Hauptlauf: Richtlinie und globale Sperre (Zeichenkette) ------------------------
if ( '' === $mode ) {
	// Weiter Zugriff: alles ausser der eigenen Sperrliste und der globalen Sperre
	check( 'weit: nicht gesperrte Ability ueber direktes Werkzeug', null === dispatch( 'agent.example', tool( 'bricks-get-page' ) ) );
	check( 'weit: nicht gesperrte Ability ueber execute-ability', null === dispatch( 'agent.example', exec_ability( 'bricks/create-post' ) ) );
	check( 'weit: Sperrliste gewinnt trotz allow * (direkt)', blocked( dispatch( 'agent.example', tool( 'bricks-delete-post' ) ) ) );
	check( 'weit: Sperrliste gewinnt trotz allow * (execute-ability)', blocked( dispatch( 'agent.example', exec_ability( 'bricks/delete-post' ) ) ) );
	check( 'weit: * mitten im Muster (wp/*-user)', blocked( dispatch( 'agent.example', exec_ability( 'wp/delete-user' ) ) ) );
	check( 'weit: globale Sperre (Zeichenkette) gilt auch bei allow *', blocked( dispatch( 'agent.example', tool( 'danger-wipe' ) ) ) );
	check( 'weit: globale Sperre mit anderer Schreibweise des Namens', blocked( dispatch( 'agent.example', exec_ability( 'Bricks/Purge-Cache' ) ) ) );
	check( 'weit: mehrdeutiger Werkzeugname geht durch, wenn beide Abilities erlaubt sind', null === dispatch( 'agent.example', tool( 'foo-bar-baz' ) ) );
	check( 'weit: unbekanntes Werkzeug wird mit unveraendertem Namen geprueft und geht durch', null === dispatch( 'agent.example', tool( 'gibt-es-nicht' ) ) );

	// Leerzeichen am Rand fuehren keinen Namen an der Pruefung vorbei
	check( 'Werkzeugname mit Leerzeichen am Rand wird wie ohne geprueft', blocked( dispatch( 'agent.example', tool( ' bricks-delete-post ' ) ) ) );
	check( 'execute-ability mit Leerzeichen im Werkzeugnamen prueft den inneren Namen', blocked( dispatch( 'agent.example', tool( ' mcp-adapter-execute-ability', [ 'ability_name' => 'bricks/delete-post', 'parameters' => (object) [] ] ) ) ) );
	check( 'innerer Ability-Name mit Leerzeichen am Rand wird wie ohne geprueft', blocked( dispatch( 'agent.example', exec_ability( " bricks/delete-post\t" ) ) ) );

	// Eingeschraenkter Zugriff: nur die Erlaubnisliste (Benutzername ohne Beachtung der Schreibweise)
	check( 'eng: erlaubte Ability ueber direktes Werkzeug (Muster bricks/get-*)', null === dispatch( 'kunde.example', tool( 'bricks-get-page' ) ) );
	check( 'eng: erlaubte Ability ueber execute-ability', null === dispatch( 'kunde.example', exec_ability( 'bricks/get-design-context' ) ) );
	check( 'eng: einzeln erlaubte Ability', null === dispatch( 'kunde.example', tool( 'bricks-create-post' ) ) );
	check( 'eng: Benutzername wird ohne Beachtung der Schreibweise gefunden', null === dispatch( 'KUNDE.example', tool( 'bricks-get-page' ) ) );
	check( 'eng: nicht erlaubte Ability ueber direktes Werkzeug abgelehnt', blocked( dispatch( 'kunde.example', tool( 'bricks-delete-post' ) ) ) );
	check( 'eng: nicht erlaubte Ability ueber execute-ability abgelehnt', blocked( dispatch( 'kunde.example', exec_ability( 'bricks/delete-post' ) ) ) );
	check( 'eng: Ability ausserhalb der Muster abgelehnt', blocked( dispatch( 'kunde.example', exec_ability( 'wp/delete-user' ) ) ) );
	check( 'eng: unbekanntes Werkzeug abgelehnt', blocked( dispatch( 'kunde.example', tool( 'gibt-es-nicht' ) ) ) );
	check( 'eng: Muster passt nicht auf Teile mitten im Namen', blocked( dispatch( 'kunde.example', exec_ability( 'x/bricks/get-page' ) ) ) );
	check( 'eng: Name mit Zeilenumbruch am Ende passt nicht auf ein festes Muster', blocked( dispatch( 'kunde.example', exec_ability( 'bricks/create-post' . "\n" . 'x' ) ) ) );
	check( 'eng: mehrdeutiger Werkzeugname nur durchgelassen, wenn alle erlaubt sind', blocked( dispatch( 'kunde.example', tool( 'foo-bar-baz' ) ) ) );
	check( 'eng: discover (Adapter-Werkzeug) ist frei', null === dispatch( 'kunde.example', tool( 'mcp-adapter-discover-abilities' ) ) );
	check( 'eng: get-info (Adapter-Werkzeug) ist frei', null === dispatch( 'kunde.example', tool( 'mcp-adapter-get-ability-info', [ 'ability_name' => 'bricks/create-post' ] ) ) );
	check( 'eng: execute-ability ohne inneren Namen abgelehnt', blocked( dispatch( 'kunde.example', tool( 'mcp-adapter-execute-ability', [ 'parameters' => (object) [] ] ) ) ) );
	check( 'eng: globale Sperre gilt auch fuer erlaubte Muster', blocked( dispatch( 'kunde.example', exec_ability( 'danger/wipe' ) ) ) );

	// Benutzer ohne brauchbaren Eintrag duerfen nichts
	foreach ( [ 'vergessen.example' => 'nicht in der Richtlinie', 'nur-sperre.example' => 'ohne Erlaubnisliste', 'kaputt.example' => 'Eintrag kein Array', 'zahl.example' => 'Muster kein Text', 'leer.example' => 'leere Erlaubnisliste', 'doppelt.example' => 'Name doppelt (Schreibweise)' ] as $who => $why ) {
		check( "ohne Eintrag ($why): Ability abgelehnt", blocked( dispatch( $who, tool( 'bricks-get-page' ) ) ) );
	}
	check( 'nicht in der Richtlinie: auch discover abgelehnt', blocked( dispatch( 'vergessen.example', tool( 'mcp-adapter-discover-abilities' ) ) ) );
	check( 'nicht in der Richtlinie: auch tools/list abgelehnt', blocked( dispatch( 'vergessen.example', rpc( 'tools/list' ) ) ) );
	check( 'Gast wird nicht angefasst', null === dispatch( null, tool( 'danger-wipe' ) ) );
	check( 'andere Route (wp/v2) unberuehrt', null === dispatch( 'vergessen.example', tool( 'danger-wipe' ), '/wp/v2/posts' ) );
	check( 'aehnliche Route /mcpx unberuehrt', null === dispatch( 'vergessen.example', tool( 'danger-wipe' ), '/mcpx/foo' ) );

	// Antwort und Log
	log_clear();
	$r = dispatch( 'kunde.example', exec_ability( 'bricks/delete-post' ) );
	check( 'Ablehnung: neutrale Meldung ohne Ability-Namen', $r instanceof WP_Error && 'Nicht erlaubt.' === $r->message );
	check( 'Ablehnung: genau eine Logzeile mit Benutzer und Ability', [ 'sf-mcp: policy abgelehnt user=kunde.example ability=bricks/delete-post' ] === array_map( function( $l ) { return preg_replace( '/^\[[^\]]*\] /', '', $l ); }, log_lines() ) );
	log_clear();
	dispatch( 'agent.example', tool( 'bricks-get-page' ) );
	check( 'Erlaubter Aufruf: keine Logzeile', [] === log_lines() );
	check( 'Eingaben der Aufrufe landen nicht im Log', ( function() {
		log_clear();
		dispatch( 'kunde.example', exec_ability( 'bricks/delete-post', [ 'titel' => 'GEHEIMER-INHALT' ] ) );
		return false === strpos( implode( "\n", log_lines() ), 'GEHEIMER-INHALT' );
	} )() );

	// Freie Methoden (Verbindung, Werkzeugliste) und alles andere fuer Benutzer mit Richtlinie
	foreach ( [ 'kunde.example', 'agent.example', 'leer.example' ] as $who ) {
		foreach ( [ 'initialize', 'ping', 'tools/list', 'notifications/initialized', 'notifications/cancelled' ] as $method ) {
			check( "frei: $method fuer $who", null === dispatch( $who, rpc( $method ) ) );
		}
	}
	foreach ( [ 'resources/list', 'prompts/get', 'logging/setLevel', 'tools', 'notifications', 'x/tools/list' ] as $method ) {
		check( "unbekannte Methode $method gesperrt (auch bei allow *)", blocked( dispatch( 'agent.example', rpc( $method ) ) ) );
	}
	check( 'Methode tools/call in anderer Schreibweise wird wie tools/call geprueft', blocked( dispatch( 'kunde.example', rpc( 'TOOLS/CALL', [ 'name' => 'danger-wipe', 'arguments' => (object) [] ] ) ) ) );
	check( 'Werkzeugname in Grossbuchstaben wird wie klein geschrieben geprueft', blocked( dispatch( 'agent.example', tool( 'BRICKS-DELETE-POST' ) ) ) );

	// Defekte Bodies und fehlende Parameter: abgelehnt, ohne PHP-Fehler
	foreach ( [ 'kein json', '', 'null', '"text"', '42', 'true', '[]', '{}', '[1]', '[[]]', '{"method":123}', '{"jsonrpc":"2.0","id":1,"result":{}}', "\xEF\xBB\xBF" . '{"method":"ping"}', '{"method":"ping"' ] as $bad ) {
		check( 'defekter Body abgelehnt: ' . substr( str_replace( "\xEF\xBB\xBF", '[BOM]', $bad ), 0, 40 ), blocked( dispatch( 'agent.example', $bad ) ) );
	}
	$kaputt = [
		'tools/call ohne params'                 => rpc( 'tools/call' ),
		'params ist Text'                        => rpc( 'tools/call', 'danger-wipe' ),
		'params ohne name'                       => rpc( 'tools/call', [ 'arguments' => (object) [] ] ),
		'name ist Zahl'                          => rpc( 'tools/call', [ 'name' => 5 ] ),
		'name ist Liste'                         => rpc( 'tools/call', [ 'name' => [ 'bricks-get-page' ] ] ),
		'name leer'                              => rpc( 'tools/call', [ 'name' => '' ] ),
		'execute-ability ohne arguments'         => rpc( 'tools/call', [ 'name' => 'mcp-adapter-execute-ability' ] ),
		'execute-ability, arguments ist Text'    => rpc( 'tools/call', [ 'name' => 'mcp-adapter-execute-ability', 'arguments' => 'bricks/get-page' ] ),
		'execute-ability, ability_name Zahl'     => exec_ability( 5 ),
		'execute-ability, ability_name Liste'    => tool( 'mcp-adapter-execute-ability', [ 'ability_name' => [ 'bricks/get-page' ] ] ),
		'execute-ability, ability_name leer'     => exec_ability( '' ),
	];
	foreach ( $kaputt as $what => $body ) {
		check( "fehlender/falscher Parameter abgelehnt: $what", blocked( dispatch( 'agent.example', $body ) ) );
	}

	// Batch: alles oder nichts
	check( 'Batch mit lauter erlaubten Aufrufen geht durch', null === dispatch( 'kunde.example', [ rpc( 'ping' ), tool( 'bricks-get-page' ), exec_ability( 'bricks/create-post' ) ] ) );
	check( 'Batch mit einem verbotenen Aufruf wird ganz abgelehnt', blocked( dispatch( 'kunde.example', [ tool( 'bricks-get-page' ), exec_ability( 'bricks/delete-post' ), tool( 'bricks-create-post' ) ] ) ) );
	check( 'Batch: verbotener Aufruf ganz am Ende', blocked( dispatch( 'kunde.example', [ rpc( 'ping' ), rpc( 'ping' ), tool( 'danger-wipe' ) ] ) ) );
	check( 'Batch mit unbekannter Methode wird abgelehnt', blocked( dispatch( 'kunde.example', [ rpc( 'ping' ), rpc( 'resources/list' ) ] ) ) );
	check( 'Batch mit defekter Nachricht wird abgelehnt', blocked( dispatch( 'kunde.example', [ rpc( 'ping' ), 'text' ] ) ) );
	check( 'Batch mit Aufruf ohne Parameter wird abgelehnt', blocked( dispatch( 'kunde.example', [ rpc( 'ping' ), rpc( 'tools/call' ) ] ) ) );

	// Andere HTTP-Methoden: nichts auszufuehren, DELETE trifft weiter auf die 405-Sperre der Sicherheitsdatei
	check( 'GET ohne Body geht durch', null === dispatch( 'kunde.example', '', '/mcp/mcp-adapter-default-server', 'GET' ) );
	$del = dispatch( 'kunde.example', '', '/mcp/mcp-adapter-default-server', 'DELETE' );
	check( 'DELETE bleibt bei 405 der Sicherheitsdatei', $del instanceof WP_Error && 405 === $del->data['status'] );

	// Log: keine Steuerzeichen, keine Zeilenumbrueche, gekuerzt
	log_clear();
	dispatch( 'kunde.example', exec_ability( "bricks/x\n[01-Jan-2026] sf-mcp: policy abgelehnt user=root\x1b[2J\xE2\x80\xAEelif" . str_repeat( 'a', 500 ) ) );
	$lines = log_lines();
	check( 'Log: manipulierter Ability-Name ergibt genau eine Zeile', 1 === count( $lines ) );
	check( 'Log: keine Steuerzeichen oder Richtungszeichen', 1 !== preg_match( '/[\x00-\x08\x0b-\x1f\x7f]|\xE2\x80\xAE/', implode( '', $lines ) ) );
	check( 'Log: Ability-Name auf 100 Zeichen gekuerzt', $lines && strlen( preg_replace( '/^.*ability=/', '', $lines[0] ) ) <= 100 );
	log_clear();
	dispatch( "boese\nuser=root", tool( 'bricks-get-page' ) );
	check( 'Log: manipulierter Benutzername ergibt genau eine Zeile', 1 === count( log_lines() ) && false === strpos( last_log(), "\n" ) );
}

// --- Hauptlauf: weitere Konfigurationen als eigene Prozesse -------------------------
if ( '' === $mode ) {
	$run = function( $m ) {
		exec( 'SF_TEST_MODE=' . $m . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ), $out, $rc );
		if ( $rc ) { echo implode( "\n", $out ) . "\n"; }
		return 0 === $rc;
	};
	check( 'ohne Konstanten: alles wie bisher', $run( 'aus' ) );
	check( 'nur globale Sperre (Array): wirkt auch ohne Richtlinie', $run( 'global' ) );
	check( 'Richtlinie kein Array: alles abgelehnt', $run( 'kaputt-richtlinie' ) );
	check( 'globale Sperre kein Array/Text: alles abgelehnt', $run( 'kaputt-global' ) );
	check( 'fehlende Routenpruefung (Sicherheitsdatei fehlt): abgelehnt, Logzeile', $run( 'ohne-security' ) );
	check( 'fehlende Registry: direkte Werkzeuge abgelehnt, execute-ability laeuft', $run( 'ohne-registry' ) );
}

finish();
