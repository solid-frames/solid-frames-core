<?php
/**
 * Plugin Name: Solid Frames Core
 * Description: Globale Sicherheits- und Performance-Standards (MU-Plugin).
 * Version: 1.3.2
 * Author: Solid Frames
 *
 * Texte (Login-Meldungen, Fehler) stehen bewusst auf Deutsch ohne Uebersetzungs-
 * funktionen: alle Seiten, auf denen das Plugin laeuft, sind deutschsprachig.
 * Kommt eine mehrsprachige Seite dazu, die Texte mit __() und Text Domain 'sf-core'
 * versehen (Audit 2026-12-02, Fund 4).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direkten Dateizugriff blockieren
}

// ==============================================================================
// 1. FUNKTIONALITÄT & WORKFLOW
// ==============================================================================

// vCard-Upload (.vcf) fuer alle Rollen mit upload_files, bewusst: Kontaktdaten zum Download,
// z. B. auf 7hills-consulting.de. Reiner Text, wird nicht ausgefuehrt (Audit-Fund 6).
add_filter( 'upload_mimes', function( $mimes ) {
	$mimes['vcf'] = 'text/vcard';
	return $mimes;
} );

add_filter( 'admin_email_check_interval', '__return_false' );
add_filter( 'auto_plugin_update_send_email', '__return_false' );
add_filter( 'auto_theme_update_send_email', '__return_false' );
add_filter( 'auto_core_update_send_email', '__return_false' );

add_action( 'init', function() {
	remove_action( 'wp_head', 'rsd_link' );
	remove_action( 'wp_head', 'wlwmanifest_link' );
	remove_action( 'wp_head', 'wp_shortlink_wp_head' );
	remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
	remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
} );


// ==============================================================================
// 2. SICHERHEIT & HARDENING
// ==============================================================================

add_filter( 'the_generator', '__return_empty_string' );
add_filter( 'xmlrpc_enabled', '__return_false' );

add_filter( 'wp_headers', function( $headers ) {
	unset( $headers['X-Pingback'] );
	return $headers;
});

add_filter( 'rest_endpoints', function( $endpoints ) {
	if ( ! is_user_logged_in() ) {
		if ( isset( $endpoints['/wp/v2/users'] ) ) unset( $endpoints['/wp/v2/users'] );
		if ( isset( $endpoints['/wp/v2/users/(?P<id>[\d]+)'] ) ) unset( $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );
	}
	return $endpoints;
});

// REST-Index (/wp-json/) und Namespace-Listen (/wp-json/<namespace>) verraten alle
// Plugins samt Routen. Fuer Gaeste gesperrt; die eigentlichen Routen (burst/v1/track,
// bricks/v1/..., Formulare) bleiben unberuehrt, sie nutzen den Index nicht.
// MCP: DELETE (Session-Ende) wird nicht gebraucht und mit 405 abgewiesen.
add_filter( 'rest_pre_dispatch', function( $result, $server, $request ) {
	$route = '/' . trim( $request->get_route(), '/' );

	if ( 'DELETE' === $request->get_method() && ( '/mcp' === $route || 0 === strpos( $route, '/mcp/' ) ) ) {
		return new WP_Error( 'sf_rest_method_not_allowed', 'Methode nicht erlaubt.', [ 'status' => 405 ] );
	}

	if ( ! is_user_logged_in() ) {
		$namespaces = array_map( function( $ns ) { return '/' . $ns; }, $server->get_namespaces() );
		if ( '/' === $route || in_array( $route, $namespaces, true ) ) {
			return new WP_Error( 'rest_forbidden', 'Nicht erlaubt.', [ 'status' => rest_authorization_required_code() ] );
		}
	}
	return $result;
}, 10, 3 );

// Fingerprinting: REST-Link im <head> und als HTTP-Header entfernen.
add_action( 'init', function() {
	remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );
	remove_action( 'template_redirect', 'rest_output_link_header', 11 );
} );

// ?ver=<Version> bei Skripten/Styles (Core, Plugins, Theme) durch einen Hash ersetzen:
// verraet keine Versionen, aendert sich aber bei jedem Update (Cache-Busting fuer
// Cloudflare/Browser). Der Hash haengt an NONCE_SALT, Versionen lassen sich nicht
// zurueckrechnen.
function sf_mask_wp_version( $src ) {
	if ( ! is_string( $src ) || false === strpos( $src, 'ver=' ) ) {
		return $src;
	}
	parse_str( (string) wp_parse_url( $src, PHP_URL_QUERY ), $query );
	if ( isset( $query['ver'] ) && is_string( $query['ver'] ) && '' !== $query['ver'] ) {
		// wp_hash() nutzt immer ein Salt (notfalls von WordPress in der DB erzeugt). Ein
		// md5 ohne Salt liesse sich per Tabelle auf die WP-Version zurueckrechnen (Fund 5).
		return add_query_arg( 'ver', substr( wp_hash( $query['ver'] ), 0, 8 ), $src );
	}
	return $src;
}
add_filter( 'script_loader_src', 'sf_mask_wp_version', 15 );
add_filter( 'style_loader_src', 'sf_mask_wp_version', 15 );

// Priorität 1: muss vor Cores redirect_canonical (Prio 10) laufen, sonst steht
// der Nicename schon im Location-Header von dessen /?author=1-Redirect.
add_action( 'template_redirect', function() {
	if ( is_author() ) {
		wp_safe_redirect( home_url( '/' ), 301 );
		exit;
	}
}, 1 );

add_filter( 'oembed_response_data', function( $data ) {
	unset( $data['author_name'], $data['author_url'] );
	return $data;
} );

add_filter( 'wp_sitemaps_add_provider', function( $provider, $name ) {
	return 'users' === $name ? false : $provider;
}, 10, 2 );

// Standardmaessig aus; pro Projekt per SF_ALLOW_APP_PASSWORDS in der wp-config.php
// freischaltbar (z. B. fuer den Bricks-Builder-MCP).
if ( ! defined( 'SF_ALLOW_APP_PASSWORDS' ) || ! SF_ALLOW_APP_PASSWORDS ) {
	add_filter( 'wp_is_application_passwords_available', '__return_false' );
}

// ------------------------------------------------------------------------------
// MCP-Zugang (SOL-141): Application Passwords nur fuer die MCP-Schnittstelle
// ------------------------------------------------------------------------------

// Optional: nur bestimmte Benutzer duerfen Application Passwords haben und nutzen,
// z. B. define( 'SF_APP_PASSWORD_USERS', 'sf.agent,michael.agent' ); in der wp-config.php.
// Fuer alle anderen verschwindet der Bereich im Profil, vorhandene Passwoerter greifen
// nicht mehr. Ohne Konstante bleibt es wie bisher (alle Benutzer).
// Benutzer aus SF_AGENT_USERS gehoeren automatisch dazu: Ein Agent soll sich nicht
// dadurch aussperren lassen, dass er nur in einer der beiden Listen steht (Review 3).
add_filter( 'wp_is_application_passwords_available_for_user', function( $available, $user ) {
	if ( ! $available || ! defined( 'SF_APP_PASSWORD_USERS' ) || ! $user instanceof WP_User ) {
		return $available;
	}
	$allowed = array_filter( array_map( 'trim', explode( ',', strtolower( (string) SF_APP_PASSWORD_USERS ) ) ) );
	return in_array( strtolower( $user->user_login ), $allowed, true ) || sf_is_agent_user( $user );
}, 10, 2 );

// Ein Application Password oeffnet sonst die gesamte REST-API mit den Rechten des
// Benutzers (auch wp/v2, wp-abilities/v1, batch/v1). Hier nur fuer /mcp/... zulassen.
// Geprueft wird die Route, wie WordPress sie aufgeloest hat (Gross-/Kleinschreibung,
// URL-Kodierung und ?rest_route= sind damit abgedeckt). Batch-Anfragen laufen fuer
// jede Teilanfrage erneut durch rest_pre_dispatch.
// Weitere Routen bei Bedarf per Filter: add_filter( 'sf_app_password_routes', ... ).
add_filter( 'rest_pre_dispatch', function( $result, $server, $request ) {
	if ( null !== $result || ! rest_get_authenticated_app_password() ) {
		return $result;
	}
	$route  = strtolower( '/' . trim( $request->get_route(), '/' ) );
	$routes = (array) apply_filters( 'sf_app_password_routes', [ '/mcp' ] );
	foreach ( $routes as $allowed ) {
		$allowed = strtolower( '/' . trim( (string) $allowed, '/' ) );
		if ( $route === $allowed || 0 === strpos( $route, $allowed . '/' ) ) {
			return $result;
		}
	}
	return new WP_Error( 'rest_forbidden', 'Nicht erlaubt.', [ 'status' => 403 ] );
}, 5, 3 );

// Protokoll: welche Ability hat welcher Benutzer per Application Password ausgefuehrt.
// Nur Name und Benutzer, keine Eingaben (koennen Inhalte enthalten). Landet im
// PHP-Fehlerlog der Seite und von dort im zentralen Logging (SOL-132).
add_action( 'wp_before_execute_ability', function( $ability_name ) {
	if ( ! function_exists( 'rest_get_authenticated_app_password' ) || ! rest_get_authenticated_app_password() ) {
		return;
	}
	$user = wp_get_current_user();
	// Bewusst: Protokollzeile fuer das zentrale Logging, keine Debug-Ausgabe.
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	error_log( sprintf( 'sf-mcp: user=%s ability=%s', $user->user_login, (string) $ability_name ) );
}, 10, 1 );

// ------------------------------------------------------------------------------
// Agent-Benutzer (SOL-141): nur per Application Password, nie per Login
// ------------------------------------------------------------------------------

// Benutzer, die ausschliesslich fuer den KI-Zugang da sind, z. B.
// define( 'SF_AGENT_USERS', 'sf.agent,michael.agent' ); in der wp-config.php.
// Sie koennen sich nicht ueber die Login-Maske anmelden, kein Passwort zuruecksetzen
// und keine Cookie-Sitzung nutzen. Application Passwords funktionieren weiter, auch wenn
// SF_APP_PASSWORD_USERS gesetzt ist und sie dort nicht stehen.
function sf_is_agent_user( $user ) {
	if ( ! defined( 'SF_AGENT_USERS' ) ) {
		return false;
	}
	if ( is_numeric( $user ) ) {
		$user = get_userdata( (int) $user );
	}
	if ( ! $user instanceof WP_User ) {
		return false;
	}
	$agents = array_filter( array_map( 'trim', explode( ',', strtolower( (string) SF_AGENT_USERS ) ) ) );
	return in_array( strtolower( $user->user_login ), $agents, true );
}

// Login mit Benutzername/E-Mail und Passwort (wp-login.php und alles ueber wp_signon).
// Prioritaet 30: nach der Passwortpruefung von Core (20), vor der Vereinheitlichung der
// Fehlermeldungen (100). Der Fehlercode incorrect_password sorgt dafuer, dass ein Agent
// dieselbe Meldung bekommt wie ein falsches Passwort, und die Passwortpruefung laeuft fuer
// Agenten genauso lange wie fuer alle. So laesst sich nicht erkennen, welche Namen
// Agent-Konten sind (Review 2, Fund A). Application Passwords per REST laufen nicht durch
// diesen Filter, per XML-RPC sind sie abgeschaltet.
add_filter( 'authenticate', function( $user ) {
	if ( $user instanceof WP_User && sf_is_agent_user( $user ) && ! did_action( 'application_password_did_authenticate' ) ) {
		return new WP_Error( 'incorrect_password', 'Anmeldung nicht möglich.' );
	}
	return $user;
}, 30 );

// Kein "Passwort vergessen" fuer Agent-Benutzer.
add_filter( 'allow_password_reset', function( $allow, $user_id ) {
	return sf_is_agent_user( $user_id ) ? false : $allow;
}, 10, 2 );

// Bestehende oder untergeschobene Login-Cookies ignorieren: Ein Agent gilt nur als
// angemeldet, wenn die Anfrage per Application Password authentifiziert wurde.
add_filter( 'determine_current_user', function( $user_id ) {
	if ( $user_id && sf_is_agent_user( $user_id ) && ! ( function_exists( 'rest_get_authenticated_app_password' ) && rest_get_authenticated_app_password() ) ) {
		return false;
	}
	return $user_id;
}, 30 );

// Zugangsdaten-Fehler vereinheitlichen (Login, WooCommerce, XML-RPC – alles was
// wp_authenticate() nutzt). Andere Meldungen (Passwort-Richtlinie, Cookies) bleiben sichtbar.
add_filter( 'authenticate', function( $user ) {
	if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), [ 'invalid_username', 'invalid_email', 'incorrect_password' ] ) ) {
		return new WP_Error( 'sf_invalid_login', '<strong>FEHLER</strong>: Die Eingaben sind nicht korrekt.' );
	}
	return $user;
}, 100 );

// ==============================================================================
// PASSWORT-RESET ABSICHERN
// ==============================================================================

// 1. Umleitung bei Fehlern (Erfolgreiche Resets leiten schon vorher um).
// $user_data (seit WP 5.4) zeigt zuverlässig, ob der Nutzer gefunden wurde -
// Core setzt bei unbekanntem Benutzernamen den Code 'invalidcombo', nicht
// 'invalid_username', daher genügt eine Prüfung auf $user_data.
// Agent-Benutzer werden wie unbekannte behandelt, sonst verriete Cores Meldung
// "Password reset is not allowed for this user." den Namen (Review 2, Fund B).
add_action( 'lostpassword_post', function( $errors, $user_data ) {
	$masked = ! $user_data || ( function_exists( 'sf_is_agent_user' ) && sf_is_agent_user( $user_data ) );
	if ( $masked && ! in_array( 'empty_username', $errors->get_error_codes(), true ) ) {
		wp_safe_redirect( add_query_arg( 'checkemail', 'confirm', wp_login_url() ) );
		exit;
	}
}, 10, 2 );

// 2. Standard-Nachricht auf der Bestätigungsseite überschreiben
add_filter( 'login_message', function( $message ) {
	// Nur Anzeige eines festen Textes, keine Aenderung: kein Nonce noetig (Fund 3).
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( isset( $_GET['checkemail'] ) && 'confirm' === sanitize_key( wp_unslash( $_GET['checkemail'] ) ) ) {
		$custom_text = 'Sofern ein Konto mit diesen Angaben existiert, wird in Kürze eine E-Mail zum Zurücksetzen des Passworts versendet.';
		return '<p class="message">' . esc_html( $custom_text ) . '</p>';
	}
	return $message;
} );

// ==============================================================================

// NIST 800-63B: Laenge schlaegt erzwungene Komplexitaet, daher nur Mindestlaenge pruefen.
function sf_password_too_short( $password ) {
	return is_string( $password ) && mb_strlen( $password ) < 14;
}

// user_profile_update_errors und validate_password_reset uebergeben als zweites Argument
// ein bool bzw. $user, beides wird nicht gebraucht. Den Nonce prueft WordPress selbst,
// bevor diese Hooks laufen (profile.php bzw. wp-login.php?action=rp).
function sf_enforce_password_security( $errors ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing
	$raw = isset( $_POST['pass1'] ) ? wp_unslash( $_POST['pass1'] ) : null;
	if ( null !== $raw && ! is_string( $raw ) ) {
		// pass1[]=... wuerde sonst in trim() einen TypeError ausloesen (Fund 2).
		$errors->add( 'pass', '<strong>FEHLER</strong>: Ungültiges Passwort.' );
		return $errors;
	}
	$password = is_string( $raw ) ? trim( $raw ) : '';

	if ( '' !== $password && sf_password_too_short( $password ) ) {
		$errors->add( 'pass', '<strong>FEHLER</strong>: Das Passwort muss mindestens 14 Zeichen lang sein.' );
	}

	return $errors;
}
add_action( 'user_profile_update_errors', 'sf_enforce_password_security', 10, 1 );
add_action( 'validate_password_reset', 'sf_enforce_password_security', 10, 1 );

// Gleiche Regel auch bei Passwortaenderung ueber die REST-API (/wp/v2/users/...) durchsetzen.
add_filter( 'rest_pre_insert_user', function( $prepared_user, $request ) {
	$password = $request->get_param( 'password' );
	if ( $password && sf_password_too_short( $password ) ) {
		return new WP_Error( 'sf_rest_password_policy', 'Das Passwort muss mindestens 14 Zeichen lang sein.', [ 'status' => 400 ] );
	}
	return $prepared_user;
}, 10, 2 );


// ==============================================================================
// 3. KOMMENTARE GLOBAL DEAKTIVIEREN
// ==============================================================================

add_action( 'admin_init', function () {
	global $pagenow;
	
	if ( 'edit-comments.php' === $pagenow ) {
		wp_safe_redirect( admin_url() );
		exit;
	}

	remove_meta_box( 'dashboard_recent_comments', 'dashboard', 'normal' );

	foreach ( get_post_types() as $post_type ) {
		if ( post_type_supports( $post_type, 'comments' ) ) {
			remove_post_type_support( $post_type, 'comments' );
			remove_post_type_support( $post_type, 'trackbacks' );
		}
	}
});

add_filter( 'comments_open', '__return_false', 20, 2 );
add_filter( 'pings_open', '__return_false', 20, 2 );
add_filter( 'comments_array', '__return_empty_array', 10, 2 );

add_action( 'admin_menu', function () {
	remove_menu_page( 'edit-comments.php' );
});

add_action( 'admin_bar_menu', function ( $wp_admin_bar ) {
	$wp_admin_bar->remove_node( 'comments' );
}, 999 );
