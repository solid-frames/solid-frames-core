<?php
/**
 * Tests fuer das Eintraege-Modul (Core 1.6.1, sf_core_entries.php).
 *
 * Laeuft ohne WordPress: die benoetigten WordPress-, ACF- und SEO-Framework-Funktionen
 * sind unten nachgebaut (Beitraege, Metafelder und Rechte im Speicher). Geprueft wird
 * wie in WordPress: erst die permission_callback der Ability, nur bei true die
 * execute_callback.
 *
 * Konstanten lassen sich nur einmal setzen, darum startet der Hauptlauf (ohne
 * SF_TEST_MODE) die uebrigen Konfigurationen als eigene Prozesse mit SF_TEST_MODE=<name>.
 *
 * Aufruf: php tests/entries-test.php   (Exit 0 = alles gruen)
 *
 * phpcs:ignoreFile -- Testgeruest, kein Plugin-Code.
 */

define( 'ABSPATH', __DIR__ . '/' );
$mode = (string) getenv( 'SF_TEST_MODE' );

switch ( $mode ) {
	case 'aus':
		define( 'EMPTY_TRASH_DAYS', 30 );
		break;
	case 'kaputt':
		define( 'SF_ENTRY_TYPES', [ 'fallbeispiel' ] ); // kein Text: nichts registriert
		define( 'EMPTY_TRASH_DAYS', 30 );
		break;
	case 'kein-papierkorb':
		define( 'SF_ENTRY_TYPES', 'fallbeispiel' );
		define( 'EMPTY_TRASH_DAYS', 0 );
		break;
	case 'ohne-tsf':
		define( 'SF_ENTRY_TYPES', 'fallbeispiel' );
		define( 'EMPTY_TRASH_DAYS', 30 );
		break;
	default:
		// Neutrale Beispielnamen (das Repo ist oeffentlich). 'gibtsnicht' ist freigegeben,
		// aber nicht registriert; 'page' gibt es, ist aber nicht freigegeben.
		define( 'SF_ENTRY_TYPES', ' Fallbeispiel, experte ,gibtsnicht' );
		define( 'EMPTY_TRASH_DAYS', 30 );
		define( 'THE_SEO_FRAMEWORK_VERSION', '5.1.0' );
}

// --- Minimales WordPress ----------------------------------------------------------
$GLOBALS['hooks']      = [];
$GLOBALS['abilities']  = [];
$GLOBALS['categories'] = [];
$GLOBALS['caps']       = [];   // Rechte des angemeldeten Benutzers
$GLOBALS['deny_post']  = [];   // "cap:id", die fuer einzelne Eintraege fehlen
$GLOBALS['posts']      = [];
$GLOBALS['meta']       = [];
$GLOBALS['acf']        = [];   // post_id => [ field_key => Wert ]
$GLOBALS['next_id']    = 100;

class WP_Error {
	public $code; public $message; public $data;
	public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
}
class WP_Query {
	public $posts = []; public $found_posts = 0; public $max_num_pages = 0;
	public function __construct( $args ) {
		$GLOBALS['last_query'] = $args;
		$status = (array) $args['post_status'];
		$all    = array_values( array_filter( $GLOBALS['posts'], function( $p ) use ( $args, $status ) {
			return $p->post_type === $args['post_type'] && in_array( $p->post_status, $status, true )
				&& ( '' === $args['s'] || false !== stripos( $p->post_title . ' ' . $p->post_content, $args['s'] ) );
		} ) );
		$this->found_posts   = count( $all );
		$this->max_num_pages = (int) ceil( count( $all ) / $args['posts_per_page'] );
		$this->posts         = array_slice( $all, ( $args['paged'] - 1 ) * $args['posts_per_page'], $args['posts_per_page'] );
	}
}

function add_action( $hook, $cb ) { $GLOBALS['hooks'][ $hook ][] = $cb; return true; }
function do_action( $hook ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? [] as $cb ) { $cb(); } }
function wp_register_ability_category( $slug, $args ) { $GLOBALS['categories'][ $slug ] = $args; return true; }
function wp_register_ability( $name, $args ) { $GLOBALS['abilities'][ $name ] = $args; return true; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function get_post_type_object( $type ) {
	if ( ! in_array( $type, [ 'fallbeispiel', 'experte', 'page' ], true ) ) { return null; }
	return (object) [ 'name' => $type, 'cap' => (object) [ 'edit_posts' => 'edit_posts', 'create_posts' => 'edit_posts', 'publish_posts' => 'publish_posts' ] ];
}
function current_user_can( $cap, $id = null ) {
	if ( null !== $id ) {
		if ( in_array( "$cap:$id", $GLOBALS['deny_post'], true ) ) { return false; }
		$cap = [ 'edit_post' => 'edit_posts', 'delete_post' => 'delete_posts' ][ $cap ] ?? $cap;
	}
	return in_array( $cap, $GLOBALS['caps'], true );
}
function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
function get_permalink( $post ) { return 'https://example.test/?p=' . $post->ID; }
function wp_slash( $v ) { return $v; }
// Ortszeit = GMT + 1 Stunde (wie Berlin im Winter), nur fuer den Test.
function get_gmt_from_date( $d ) { return gmdate( 'Y-m-d H:i:s', strtotime( $d . ' UTC' ) - 3600 ); }
function sanitize_title( $t ) { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', $t ), '-' ) ); }
function sanitize_text_field( $t ) { return trim( strip_tags( $t ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $k ) ); }
function esc_url_raw( $url, $protocols ) {
	$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
	return in_array( $scheme, $protocols, true ) ? $url : '';
}
function wp_insert_post( $data, $wp_error ) {
	$id = $GLOBALS['next_id']++;
	$GLOBALS['posts'][ $id ] = (object) array_merge( [ 'ID' => $id, 'post_name' => sanitize_title( $data['post_title'] ), 'post_content' => '', 'post_excerpt' => '', 'post_modified' => '2026-12-16 11:00:00', 'post_modified_gmt' => '0000-00-00 00:00:00' ], $data );
	return $id;
}
function wp_update_post( $data, $wp_error ) {
	$GLOBALS['updates'][] = $data;
	foreach ( $data as $k => $v ) { $GLOBALS['posts'][ $data['ID'] ]->$k = $v; }
	$GLOBALS['posts'][ $data['ID'] ]->post_modified_gmt = '2026-12-16 12:00:00';
	return $data['ID'];
}
function wp_trash_post( $id ) { $GLOBALS['posts'][ $id ]->post_status = 'trash'; return $GLOBALS['posts'][ $id ]; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $v ) { $GLOBALS['meta'][ $id ][ $key ] = $v; return true; }
function delete_post_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); return true; }
// ACF: eine Feldgruppe fuer fallbeispiel, keine fuer experte.
function acf_get_field_groups( $filter ) { return 'fallbeispiel' === $filter['post_type'] ? [ [ 'key' => 'group_1' ] ] : []; }
function acf_get_fields( $group ) {
	return [
		[ 'key' => 'field_kunde', 'name' => 'kunde', 'type' => 'text' ],
		[ 'key' => 'field_bild', 'name' => 'bild', 'type' => 'image' ],
		[ 'key' => 'field_tab', 'name' => 'reiter', 'type' => 'tab' ],
	];
}
function update_field( $key, $v, $id ) { $GLOBALS['acf'][ $id ][ $key ] = $v; return true; }
function get_field( $key, $id, $format ) { return $GLOBALS['acf'][ $id ][ $key ] ?? null; }

require __DIR__ . '/../sf_core_entries.php';
do_action( 'wp_abilities_api_categories_init' );
do_action( 'wp_abilities_api_init' );

// --- Helfer -----------------------------------------------------------------------
$pass = 0; $fail = 0; $php_errors = 0;
error_reporting( E_ALL );
set_error_handler( function( $no, $msg ) { $GLOBALS['php_errors']++; echo "PHP-Meldung: $msg\n"; return true; } );
function check( $name, $cond ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; echo "ok   $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}
function finish() { global $pass, $fail, $php_errors; check( 'kein PHP-Fehler, keine Warnung', 0 === $php_errors ); echo "\n$pass bestanden, $fail fehlgeschlagen\n"; exit( $fail ? 1 : 0 ); }

// Ruft eine Ability auf wie WordPress: erst Rechte, dann Ausfuehrung.
// Ergebnis: 'verweigert', ein WP_Error oder die Ausgabe.
function run( $name, $input ) {
	$a    = $GLOBALS['abilities'][ $name ];
	$perm = call_user_func( $a['permission_callback'], $input );
	if ( is_wp_error( $perm ) ) { return $perm; }
	if ( true !== $perm ) { return 'verweigert'; }
	return call_user_func( $a['execute_callback'], $input );
}
function err( $r, $code ) { return is_wp_error( $r ) && $code === $r->code; }
function post( $id, $type, $status, $title = 'Titel', $author_ok = true ) {
	$GLOBALS['posts'][ $id ] = (object) [ 'ID' => $id, 'post_type' => $type, 'post_status' => $status, 'post_title' => $title, 'post_name' => sanitize_title( $title ), 'post_content' => 'Text ' . $title, 'post_excerpt' => '', 'post_modified_gmt' => '2026-12-01 08:00:00' ];
}
$editor = [ 'edit_posts', 'publish_posts', 'delete_posts' ];
$autor  = [ 'edit_posts', 'delete_posts' ];   // darf nicht veroeffentlichen

// --- Nebenlaeufe ------------------------------------------------------------------
if ( 'aus' === $mode || 'kaputt' === $mode ) {
	check( "$mode: keine Abilities registriert", [] === $GLOBALS['abilities'] );
	check( "$mode: keine Kategorie registriert", [] === $GLOBALS['categories'] );
	finish();
}
if ( 'kein-papierkorb' === $mode ) {
	$GLOBALS['caps'] = $editor;
	post( 1, 'fallbeispiel', 'publish' );
	$r = run( 'sf/delete-entry', [ 'id' => 1 ] );
	check( 'ohne Papierkorb: Loeschen abgelehnt', err( $r, 'sf_entry_no_trash' ) );
	check( 'ohne Papierkorb: Eintrag unveraendert', 'publish' === $GLOBALS['posts'][1]->post_status );
	finish();
}
if ( 'ohne-tsf' === $mode ) {
	$GLOBALS['caps'] = $editor;
	post( 1, 'fallbeispiel', 'draft' );
	$r = run( 'sf/get-entry', [ 'id' => 1 ] );
	check( 'ohne SEO Framework: seo ist null', is_array( $r ) && null === $r['seo'] );
	$r = run( 'sf/update-entry', [ 'id' => 1, 'title' => 'Neu', 'seo' => [ 'title' => 'x' ] ] );
	check( 'ohne SEO Framework: seo abgelehnt', err( $r, 'sf_entry_seo' ) );
	check( 'ohne SEO Framework: nichts gespeichert (alles oder nichts)', 'Titel' === $GLOBALS['posts'][1]->post_title );
	finish();
}

// --- Hauptlauf --------------------------------------------------------------------

// Registrierung
check( 'fuenf Abilities registriert', [ 'sf/list-entries', 'sf/get-entry', 'sf/create-entry', 'sf/update-entry', 'sf/delete-entry' ] === array_keys( $GLOBALS['abilities'] ) );
check( 'Kategorie sf-entries registriert', isset( $GLOBALS['categories']['sf-entries'] ) );
check( 'alle in Kategorie sf-entries', [ 'sf-entries' ] === array_values( array_unique( array_column( $GLOBALS['abilities'], 'category' ) ) ) );
check( 'alle fuer MCP freigegeben', ! in_array( false, array_map( function( $a ) { return true === ( $a['meta']['mcp']['public'] ?? null ); }, $GLOBALS['abilities'] ), true ) );
check( 'nur delete ist destruktiv', [ 'sf/delete-entry' ] === array_keys( array_filter( $GLOBALS['abilities'], function( $a ) { return $a['meta']['annotations']['destructive']; } ) ) );
check( 'Typen getrimmt und klein (enum)', [ 'fallbeispiel', 'experte', 'gibtsnicht' ] === $GLOBALS['abilities']['sf/list-entries']['input_schema']['properties']['type']['enum'] );

// Testdaten
post( 1, 'fallbeispiel', 'publish', 'Erstes Beispiel' );
post( 2, 'fallbeispiel', 'draft', 'Zweites Beispiel' );
post( 3, 'experte', 'publish', 'Expertin' );
post( 4, 'page', 'publish', 'Startseite' );          // nicht freigegeben
post( 5, 'fallbeispiel', 'trash', 'Im Papierkorb' );
post( 6, 'fallbeispiel', 'publish', 'Fremder Eintrag' );
$GLOBALS['deny_post'] = [ 'edit_post:6', 'delete_post:6' ];
$GLOBALS['meta'][1]['_genesis_title'] = 'SEO-Titel';
$GLOBALS['acf'][1]['field_kunde']     = 'Beispiel GmbH';

// Auflisten
$GLOBALS['caps'] = $editor;
$r = run( 'sf/list-entries', [ 'type' => 'fallbeispiel' ] );
check( 'Liste: nur bearbeitbare, ohne Papierkorb', is_array( $r ) && [ 1, 2 ] === array_column( $r['items'], 'id' ) );
check( 'Liste: Standard 20 pro Seite', 20 === $GLOBALS['last_query']['posts_per_page'] );
check( 'Liste: any ohne trash', ! in_array( 'trash', $GLOBALS['last_query']['post_status'], true ) );
$r = run( 'sf/list-entries', [ 'type' => 'fallbeispiel', 'search' => 'zweites' ] );
check( 'Liste: Suche', is_array( $r ) && [ 2 ] === array_column( $r['items'], 'id' ) );
$r = run( 'sf/list-entries', [ 'type' => 'fallbeispiel', 'per_page' => 500 ] );
check( 'Liste: hoechstens 50 pro Seite', 50 === $GLOBALS['last_query']['posts_per_page'] );
check( 'Liste: Typ nicht freigegeben', err( run( 'sf/list-entries', [ 'type' => 'page' ] ), 'sf_entry_type' ) );
check( 'Liste: freigegeben, aber nicht registriert', err( run( 'sf/list-entries', [ 'type' => 'gibtsnicht' ] ), 'sf_entry_type' ) );
check( 'Liste: ohne Typ', err( run( 'sf/list-entries', [] ), 'sf_entry_type' ) );
$GLOBALS['caps'] = [];
check( 'Liste: ohne edit_posts verweigert', 'verweigert' === run( 'sf/list-entries', [ 'type' => 'fallbeispiel' ] ) );

// Lesen
$GLOBALS['caps'] = $editor;
$r = run( 'sf/get-entry', [ 'id' => 1 ] );
check( 'Lesen: Grunddaten', is_array( $r ) && 'Erstes Beispiel' === $r['title'] && 'publish' === $r['status'] && 'fallbeispiel' === $r['type'] );
check( 'Lesen: ACF-Felder ohne Layout-Felder', is_array( $r ) && [ 'kunde' => 'Beispiel GmbH', 'bild' => null ] === (array) $r['fields'] );
check( 'Lesen: SEO-Felder', is_array( $r ) && 'SEO-Titel' === $r['seo']->title && '' === $r['seo']->canonical );
check( 'Lesen: modified_gmt', is_array( $r ) && '2026-12-01 08:00:00' === $r['modified_gmt'] );
check( 'Lesen: Typ nicht freigegeben -> nicht gefunden', err( run( 'sf/get-entry', [ 'id' => 4 ] ), 'sf_entry_not_found' ) );
check( 'Lesen: Papierkorb -> nicht gefunden', err( run( 'sf/get-entry', [ 'id' => 5 ] ), 'sf_entry_not_found' ) );
check( 'Lesen: unbekannte ID', err( run( 'sf/get-entry', [ 'id' => 999 ] ), 'sf_entry_not_found' ) );
check( 'Lesen: ohne ID', err( run( 'sf/get-entry', null ), 'sf_entry_not_found' ) );
check( 'Lesen: fremder Eintrag verweigert', 'verweigert' === run( 'sf/get-entry', [ 'id' => 6 ] ) );

// Anlegen
$r = run( 'sf/create-entry', [ 'type' => 'fallbeispiel', 'title' => 'Neues Beispiel', 'fields' => [ 'kunde' => 'Neu AG' ], 'seo' => [ 'description' => '<b>Kurz</b>' ] ] );
check( 'Anlegen: Standard Entwurf', is_array( $r ) && 'draft' === $r['status'] );
$new = is_array( $r ) ? $r['id'] : 0;
check( 'Anlegen: ACF ueber Feldschluessel', 'Neu AG' === ( $GLOBALS['acf'][ $new ]['field_kunde'] ?? null ) );
check( 'Anlegen: SEO bereinigt', 'Kurz' === ( $GLOBALS['meta'][ $new ]['_genesis_description'] ?? null ) );
$r = run( 'sf/create-entry', [ 'type' => 'experte', 'title' => 'Sofort online', 'status' => 'publish', 'slug' => 'Mein Slug!' ] );
check( 'Anlegen: veroeffentlicht mit Slug', is_array( $r ) && 'publish' === $r['status'] && 'mein-slug' === $r['slug'] );
check( 'Anlegen: modified_gmt nie 0000', is_array( $r ) && '2026-12-16 10:00:00' === $r['modified_gmt'] );
$new_id = is_array( $r ) ? $r['id'] : 0;
$g = run( 'sf/get-entry', [ 'id' => $new_id ] );
check( 'Lesen nach Anlegen: gleicher modified_gmt', is_array( $g ) && '2026-12-16 10:00:00' === $g['modified_gmt'] );
check( 'Aendern direkt nach Anlegen: expected_modified passt', is_array( run( 'sf/update-entry', [ 'id' => $new_id, 'expected_modified' => '2026-12-16 10:00:00', 'title' => 'z' ] ) ) );
check( 'Anlegen: Typ nicht freigegeben', err( run( 'sf/create-entry', [ 'type' => 'page', 'title' => 'x' ] ), 'sf_entry_type' ) );
$count = count( $GLOBALS['posts'] );
check( 'Anlegen: unbekanntes Feld abgelehnt', err( run( 'sf/create-entry', [ 'type' => 'fallbeispiel', 'title' => 'x', 'fields' => [ 'geheim' => 1 ] ] ), 'sf_entry_field' ) );
check( 'Anlegen: Layout-Feld abgelehnt', err( run( 'sf/create-entry', [ 'type' => 'fallbeispiel', 'title' => 'x', 'fields' => [ 'reiter' => 1 ] ] ), 'sf_entry_field' ) );
check( 'Anlegen: Feld eines anderen Typs abgelehnt', err( run( 'sf/create-entry', [ 'type' => 'experte', 'title' => 'x', 'fields' => [ 'kunde' => 1 ] ] ), 'sf_entry_field' ) );
check( 'Anlegen: bei Fehler kein Eintrag', count( $GLOBALS['posts'] ) === $count );
$GLOBALS['caps'] = $autor;
check( 'Anlegen: Autor darf Entwurf', is_array( run( 'sf/create-entry', [ 'type' => 'fallbeispiel', 'title' => 'Entwurf' ] ) ) );
check( 'Anlegen: Autor darf nicht veroeffentlichen', 'verweigert' === run( 'sf/create-entry', [ 'type' => 'fallbeispiel', 'title' => 'x', 'status' => 'publish' ] ) );
check( 'Anlegen: Autor darf nicht privat', 'verweigert' === run( 'sf/create-entry', [ 'type' => 'fallbeispiel', 'title' => 'x', 'status' => 'private' ] ) );
check( 'Anlegen: Autor darf zur Pruefung', is_array( run( 'sf/create-entry', [ 'type' => 'fallbeispiel', 'title' => 'x', 'status' => 'pending' ] ) ) );
$GLOBALS['caps'] = [];
check( 'Anlegen: ohne Rechte verweigert', 'verweigert' === run( 'sf/create-entry', [ 'type' => 'fallbeispiel', 'title' => 'x' ] ) );

// Aendern
$GLOBALS['caps']   = $editor;
$GLOBALS['updates'] = [];
$r = run( 'sf/update-entry', [ 'id' => 2, 'title' => 'Geaendert', 'fields' => [ 'bild' => 42 ], 'seo' => [ 'canonical' => 'https://example.test/x', 'title' => 'Neu' ] ] );
check( 'Aendern: Titel', is_array( $r ) && 'Geaendert' === $r['title'] );
check( 'Aendern: nur mitgegebene Felder', [ [ 'ID' => 2, 'post_title' => 'Geaendert' ] ] === $GLOBALS['updates'] );
check( 'Aendern: Status bleibt', is_array( $r ) && 'draft' === $r['status'] );
check( 'Aendern: ACF', 42 === $GLOBALS['acf'][2]['field_bild'] );
check( 'Aendern: Canonical', 'https://example.test/x' === $GLOBALS['meta'][2]['_genesis_canonical_uri'] );
$r = run( 'sf/update-entry', [ 'id' => 2, 'seo' => [ 'title' => '' ] ] );
check( 'Aendern: leerer SEO-Text setzt zurueck', ! isset( $GLOBALS['meta'][2]['_genesis_title'] ) );
check( 'Aendern: nur Metafelder ohne wp_update_post', 1 === count( $GLOBALS['updates'] ) );
check( 'Aendern: Canonical ohne http(s) abgelehnt', err( run( 'sf/update-entry', [ 'id' => 2, 'seo' => [ 'canonical' => 'javascript:alert(1)' ] ] ), 'sf_entry_seo' ) );
check( 'Aendern: unbekanntes SEO-Feld abgelehnt', err( run( 'sf/update-entry', [ 'id' => 2, 'seo' => [ '_genesis_noindex' => '1' ] ] ), 'sf_entry_seo' ) );
check( 'Aendern: unbekannter Status verweigert', 'verweigert' === run( 'sf/update-entry', [ 'id' => 2, 'status' => 'future' ] ) );
check( 'Aendern: Canonical blieb', 'https://example.test/x' === $GLOBALS['meta'][2]['_genesis_canonical_uri'] );
$r = run( 'sf/update-entry', [ 'id' => 2, 'status' => 'publish' ] );
check( 'Aendern: veroeffentlichen', is_array( $r ) && 'publish' === $r['status'] );
$r = run( 'sf/update-entry', [ 'id' => 2, 'status' => 'draft' ] );
check( 'Aendern: zurueck auf Entwurf (deaktivieren)', is_array( $r ) && 'draft' === $r['status'] );
check( 'Aendern: Konflikt bei veraltetem expected_modified', err( run( 'sf/update-entry', [ 'id' => 2, 'expected_modified' => '2026-12-01 08:00:00', 'title' => 'x' ] ), 'sf_entry_conflict' ) );
check( 'Aendern: passendes expected_modified', is_array( run( 'sf/update-entry', [ 'id' => 2, 'expected_modified' => $GLOBALS['posts'][2]->post_modified_gmt, 'title' => 'y' ] ) ) );
check( 'Aendern: Typ nicht freigegeben', err( run( 'sf/update-entry', [ 'id' => 4, 'title' => 'x' ] ), 'sf_entry_not_found' ) );
check( 'Aendern: Seite unveraendert', 'Startseite' === $GLOBALS['posts'][4]->post_title );
check( 'Aendern: fremder Eintrag verweigert', 'verweigert' === run( 'sf/update-entry', [ 'id' => 6, 'title' => 'x' ] ) );
$GLOBALS['caps'] = $autor;
check( 'Aendern: Autor darf nicht veroeffentlichen', 'verweigert' === run( 'sf/update-entry', [ 'id' => 2, 'status' => 'publish' ] ) );
check( 'Aendern: Autor darf veroeffentlichten Eintrag mit gleichem Status aendern', is_array( run( 'sf/update-entry', [ 'id' => 1, 'title' => 'z', 'status' => 'publish' ] ) ) );
check( 'Aendern: Autor darf auf Entwurf setzen', is_array( run( 'sf/update-entry', [ 'id' => 1, 'status' => 'draft' ] ) ) );

// Loeschen
$GLOBALS['caps'] = $editor;
$r = run( 'sf/delete-entry', [ 'id' => 3 ] );
check( 'Loeschen: in den Papierkorb', is_array( $r ) && true === $r['trashed'] && 'trash' === $GLOBALS['posts'][3]->post_status );
check( 'Loeschen: zweites Mal nicht gefunden', err( run( 'sf/delete-entry', [ 'id' => 3 ] ), 'sf_entry_not_found' ) );
check( 'Loeschen: Typ nicht freigegeben', err( run( 'sf/delete-entry', [ 'id' => 4 ] ), 'sf_entry_not_found' ) );
check( 'Loeschen: fremder Eintrag verweigert', 'verweigert' === run( 'sf/delete-entry', [ 'id' => 6 ] ) );
$GLOBALS['caps'] = [ 'edit_posts' ];
check( 'Loeschen: ohne delete_posts verweigert', 'verweigert' === run( 'sf/delete-entry', [ 'id' => 1 ] ) );

// Nebenlaeufe als eigene Prozesse
foreach ( [ 'aus', 'kaputt', 'kein-papierkorb', 'ohne-tsf' ] as $m ) {
	$out = [];
	exec( 'SF_TEST_MODE=' . $m . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ), $out, $rc );
	echo '  [' . $m . '] ' . end( $out ) . "\n";
	check( "Lauf $m gruen", 0 === $rc );
}
finish();
