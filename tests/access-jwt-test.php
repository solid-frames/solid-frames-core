<?php
/**
 * Tests fuer die Pruefung des Cloudflare-Access-Tokens auf /mcp (Core 1.4.0).
 *
 * Laeuft ohne WordPress: die benoetigten WordPress-Funktionen sind unten nachgebaut.
 * Erzeugt ein eigenes RSA-Schluesselpaar, stellt es als JWKS bereit (wie
 * https://<team>.cloudflareaccess.com/cdn-cgi/access/certs) und prueft gueltige und
 * manipulierte Tokens gegen den rest_pre_dispatch-Filter.
 *
 * Aufruf: php tests/access-jwt-test.php   (Exit 0 = alles gruen)
 *
 * phpcs:ignoreFile -- Testgeruest, kein Plugin-Code.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
$mode = (string) getenv( 'SF_TEST_MODE' );
if ( 'aus' !== $mode ) {
	define( 'SF_ACCESS_TEAM_DOMAIN', 'boese-team' === $mode ? 'boese.example.com' : 'https://Example-Team.cloudflareaccess.com/' );
	define( 'SF_ACCESS_AUD', 'aud-dieser-seite' );
}

// --- Minimales WordPress --------------------------------------------------------
$GLOBALS['filters'] = [];
$GLOBALS['options'] = [];
$GLOBALS['fetches'] = 0;
$GLOBALS['jwks']    = null; // JSON, das der Schluesselabruf liefert (null = Abruf schlaegt fehl)
$GLOBALS['logged']  = [];

class WP_Error {
	public $code; public $message; public $data;
	public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_codes() { return [ $this->code ]; }
}
class Fake_Request {
	public $route; public $headers; public $method;
	public function __construct( $route, $headers = [], $method = 'POST' ) { $this->route = $route; $this->headers = $headers; $this->method = $method; }
	public function get_route() { return $this->route; }
	public function get_method() { return $this->method; }
	public function get_header( $name ) { return $this->headers[ $name ] ?? null; }
}
class Fake_Server { public function get_namespaces() { return [ 'mcp', 'wp/v2' ]; } }

function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ][ $prio ][] = $cb; return true; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { return add_filter( $hook, $cb, $prio, $args ); }
function remove_action() { return true; }
function remove_filter() { return true; }
function apply_filters( $hook, $value ) { return $value; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function is_user_logged_in() { return true; }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][ $name ] = $value; return true; }
function wp_remote_get( $url, $args = [] ) {
	$GLOBALS['fetches']++;
	$GLOBALS['last_url'] = $url;
	if ( null === $GLOBALS['jwks'] ) { return new WP_Error( 'http', 'down' ); }
	return [ 'code' => 200, 'body' => $GLOBALS['jwks'] ];
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function rest_get_authenticated_app_password() { return null; }
function rest_authorization_required_code() { return 401; }

// error_log abfangen, damit die Ausgabe sauber bleibt
ini_set( 'error_log', '/dev/null' );

require __DIR__ . '/../sf_core_security.php';

// --- Helfer ---------------------------------------------------------------------
function b64u( $s ) { return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); }
function make_key() {
	$k = openssl_pkey_new( [ 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ] );
	$d = openssl_pkey_get_details( $k );
	return [ 'priv' => $k, 'n' => b64u( $d['rsa']['n'] ), 'e' => b64u( $d['rsa']['e'] ), 'pem' => $d['key'] ];
}
function jwks( array $keys ) {
	$out = [];
	foreach ( $keys as $kid => $k ) { $out[] = [ 'kid' => $kid, 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'e' => $k['e'], 'n' => $k['n'] ]; }
	return json_encode( [ 'keys' => $out ] );
}
function token( $key, $kid, array $claims, $alg = 'RS256' ) {
	$h = b64u( json_encode( [ 'alg' => $alg, 'kid' => $kid, 'typ' => 'JWT' ] ) );
	$p = b64u( json_encode( $claims ) );
	openssl_sign( "$h.$p", $sig, $key['priv'], OPENSSL_ALGO_SHA256 );
	return "$h.$p." . b64u( $sig );
}
function claims( array $over = [] ) {
	return array_merge( [ 'iss' => 'https://example-team.cloudflareaccess.com', 'aud' => [ 'aud-dieser-seite' ], 'exp' => time() + 600, 'iat' => time(), 'type' => 'app', 'common_name' => 'x.access' ], $over );
}
function dispatch( $route, $jwt = null, $method = 'POST' ) {
	$req = new Fake_Request( $route, null === $jwt ? [] : [ 'cf_access_jwt_assertion' => $jwt ], $method );
	ksort( $GLOBALS['filters']['rest_pre_dispatch'] );
	$result = null;
	foreach ( $GLOBALS['filters']['rest_pre_dispatch'] as $cbs ) {
		foreach ( $cbs as $cb ) { $result = $cb( $result, new Fake_Server(), $req ); }
	}
	return $result;
}

$pass = 0; $fail = 0;
function check( $name, $cond ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "ok   $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}
function blocked( $r ) { return $r instanceof WP_Error && 403 === ( $r->data['status'] ?? 0 ); }

// --- Unterlaeufe ----------------------------------------------------------------
if ( 'aus' === $mode ) {
	$ok = null === dispatch( '/mcp/mcp-adapter-default-server', null ) && 0 === $GLOBALS['fetches'];
	exit( $ok ? 0 : 1 );
}
if ( 'boese-team' === $mode ) {
	$GLOBALS['jwks'] = '{"keys":[]}';
	$ok = '' === sf_access_team() && blocked( dispatch( '/mcp/x', 'a.b.c' ) ) && 0 === $GLOBALS['fetches'];
	exit( $ok ? 0 : 1 );
}

// --- Tests ----------------------------------------------------------------------
$k1    = make_key();
$k2    = make_key();
$other = make_key();
$GLOBALS['jwks'] = jwks( [ 'kid-1' => $k1 ] );

// JWK -> PEM ergibt denselben Schluessel wie OpenSSL
$pem = sf_jwk_to_pem( $k1['n'], $k1['e'] );
check( 'JWK wird in denselben PEM-Schluessel umgewandelt', $pem && openssl_pkey_get_details( openssl_pkey_get_public( $pem ) )['key'] === $k1['pem'] );
check( 'Team-Domain wird normalisiert (Schema, Gross, Slash)', 'example-team.cloudflareaccess.com' === sf_access_team() );

// Gueltiges Token
check( 'gueltiges Token auf /mcp wird durchgelassen', null === dispatch( '/mcp/mcp-adapter-default-server', token( $k1, 'kid-1', claims() ) ) );
check( 'Schluessel wurden genau einmal abgerufen', 1 === $GLOBALS['fetches'] );
check( 'Abruf geht an die Team-Domain', 'https://example-team.cloudflareaccess.com/cdn-cgi/access/certs' === $GLOBALS['last_url'] );
dispatch( '/mcp/mcp-adapter-default-server', token( $k1, 'kid-1', claims() ) );
check( 'zweiter Aufruf nutzt den Zwischenspeicher', 1 === $GLOBALS['fetches'] );
check( 'aud als einzelner String wird akzeptiert', null === dispatch( '/mcp/x', token( $k1, 'kid-1', claims( [ 'aud' => 'aud-dieser-seite' ] ) ) ) );

// Die eigentliche Luecke: POST / mit rest_route=/mcp/... kommt ohne Access-Header an
check( 'ohne Header (POST-Umgehung) blockiert', blocked( dispatch( '/mcp/mcp-adapter-default-server', null ) ) );
check( 'Route in Grossbuchstaben ohne Header blockiert', blocked( dispatch( '/MCP/mcp-adapter-default-server', null ) ) );
check( 'Route /mcp selbst ohne Header blockiert', blocked( dispatch( '/mcp', null ) ) );
check( 'leerer Header blockiert', blocked( dispatch( '/mcp/x', '' ) ) );
check( 'Muell im Header blockiert', blocked( dispatch( '/mcp/x', 'a.b.c' ) ) );

// Manipulierte Tokens
check( 'fremder Schluessel (Signatur) blockiert', blocked( dispatch( '/mcp/x', token( $other, 'kid-1', claims() ) ) ) );
$t     = token( $k1, 'kid-1', claims() );
$parts = explode( '.', $t );
$parts[1] = b64u( json_encode( claims( [ 'aud' => [ 'aud-dieser-seite' ], 'common_name' => 'boese' ] ) ) );
check( 'veraenderter Inhalt bei alter Signatur blockiert', blocked( dispatch( '/mcp/x', implode( '.', $parts ) ) ) );
check( 'falsche Zielgruppe (andere Seite) blockiert', blocked( dispatch( '/mcp/x', token( $k1, 'kid-1', claims( [ 'aud' => [ 'aud-andere-seite' ] ] ) ) ) ) );
check( 'fehlende Zielgruppe blockiert', blocked( dispatch( '/mcp/x', token( $k1, 'kid-1', claims( [ 'aud' => [] ] ) ) ) ) );
check( 'falscher Aussteller blockiert', blocked( dispatch( '/mcp/x', token( $k1, 'kid-1', claims( [ 'iss' => 'https://boese.cloudflareaccess.com' ] ) ) ) ) );
check( 'abgelaufen blockiert', blocked( dispatch( '/mcp/x', token( $k1, 'kid-1', claims( [ 'exp' => time() - 120 ] ) ) ) ) );
check( 'ohne exp blockiert', blocked( dispatch( '/mcp/x', token( $k1, 'kid-1', array_diff_key( claims(), [ 'exp' => 1 ] ) ) ) ) );
check( 'knapp abgelaufen (Toleranz 60 s) durchgelassen', null === dispatch( '/mcp/x', token( $k1, 'kid-1', claims( [ 'exp' => time() - 30 ] ) ) ) );
check( 'nbf in der Zukunft blockiert', blocked( dispatch( '/mcp/x', token( $k1, 'kid-1', claims( [ 'nbf' => time() + 600 ] ) ) ) ) );
$h = b64u( json_encode( [ 'alg' => 'none', 'kid' => 'kid-1' ] ) );
check( 'alg=none blockiert', blocked( dispatch( '/mcp/x', $h . '.' . b64u( json_encode( claims() ) ) . '.' ) ) );
check( 'alg=HS256 blockiert', blocked( dispatch( '/mcp/x', token( $k1, 'kid-1', claims(), 'HS256' ) ) ) );

// Schluesselwechsel: unbekannte kid -> neu laden (hoechstens einmal pro Minute)
$before          = $GLOBALS['fetches'];
$GLOBALS['jwks'] = jwks( [ 'kid-1' => $k1, 'kid-2' => $k2 ] );
$GLOBALS['options']['sf_access_certs']['fetched'] = time() - 120;
check( 'neue kid nach Schluesselwechsel wird nachgeladen', null === dispatch( '/mcp/x', token( $k2, 'kid-2', claims() ) ) && $GLOBALS['fetches'] === $before + 1 );
$before = $GLOBALS['fetches'];
dispatch( '/mcp/x', token( $k2, 'kid-unbekannt', claims() ) );
dispatch( '/mcp/x', token( $k2, 'kid-unbekannt-2', claims() ) );
check( 'unbekannte kid loest innerhalb einer Minute keinen weiteren Abruf aus', $GLOBALS['fetches'] === $before );

// Abruf faellt aus: alte Schluessel gelten weiter, ohne Schluessel wird abgelehnt
$GLOBALS['jwks'] = null;
$GLOBALS['options']['sf_access_certs']['fetched'] = time() - 7200;
check( 'Abruf faellt aus: bekannte Schluessel gelten weiter', null === dispatch( '/mcp/x', token( $k1, 'kid-1', claims() ) ) );
$GLOBALS['options'] = [];
check( 'Abruf faellt aus, kein Schluessel: blockiert (fail closed)', blocked( dispatch( '/mcp/x', token( $k1, 'kid-1', claims() ) ) ) );
$GLOBALS['jwks'] = jwks( [ 'kid-1' => $k1 ] );
$GLOBALS['options'] = [];

// Andere Routen bleiben unberuehrt
check( 'andere Route (wp/v2) ohne Header unberuehrt', null === dispatch( '/wp/v2/posts', null, 'GET' ) );
check( 'aehnliche Route /mcpx ohne Header unberuehrt', null === dispatch( '/mcpx/foo', null, 'GET' ) );

// Unterlaeufe mit anderer Konfiguration (Konstanten lassen sich nur einmal setzen)
if ( '' === $mode ) {
	$run = function( $m ) { exec( 'SF_TEST_MODE=' . $m . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ), $o, $rc ); return $rc; };
	check( 'ohne Konstanten: /mcp unveraendert (Rueckwaertskompatibel)', 0 === $run( 'aus' ) );
	check( 'Team-Domain ausserhalb cloudflareaccess.com: blockiert, kein Abruf', 0 === $run( 'boese-team' ) );
}
echo "\n$pass bestanden, $fail fehlgeschlagen\n";
exit( $fail ? 1 : 0 );
