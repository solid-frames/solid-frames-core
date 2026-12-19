<?php
/**
 * Plugin Name: Solid Frames Core Eintraege
 * Description: Abilities zum Lesen, Anlegen, Aendern und Loeschen von Eintraegen ausgewaehlter Inhaltstypen (inkl. ACF-Felder und SEO-Felder von The SEO Framework).
 * Version: 1.6.1
 * Author: Solid Frames
 *
 * Gehoert zu sf_core_security.php und wird zusammen mit ihr ausgerollt.
 *
 * Wozu: Inhaltstypen, die nicht fuer Bricks aktiviert und nicht in ACF registriert sind
 * (z. B. per Code im Theme angelegt), haben keine Ability zum Bearbeiten. Dieses Modul
 * stellt fuer die freigegebenen Inhaltstypen fuenf Abilities bereit:
 *
 *   sf/list-entries   Eintraege eines Typs auflisten (Suche, Status, Seiten)
 *   sf/get-entry      einen Eintrag lesen (Titel, Inhalt, Auszug, Status, ACF-Felder, SEO)
 *   sf/create-entry   neuen Eintrag anlegen (Standard: Entwurf)
 *   sf/update-entry   Eintrag aendern, auch den Status (veroeffentlichen, Entwurf, privat)
 *   sf/delete-entry   Eintrag in den Papierkorb verschieben
 *
 * Konfiguration in der wp-config.php, ohne die Konstante registriert das Modul nichts:
 *
 *   define( 'SF_ENTRY_TYPES', 'fallstudie,beispiel_typ' );   // Slugs, kommagetrennt
 *
 * Wer was darf, entscheidet allein die WordPress-Rolle des Benutzers (Entscheidung
 * docs/adr/0001): Lesen und Aendern pruefen edit_post fuer den Eintrag, Anlegen
 * create_posts des Typs, Veroeffentlichen und Privat publish_posts des Typs, Loeschen
 * delete_post. Es gibt bewusst keine eigene Rechte-Konstante. Wer zusaetzlich einzelne
 * Abilities pro MCP-Benutzer sperren will, nutzt SF_MCP_POLICY (sf_core_mcp_policy.php).
 *
 * Endgueltiges Loeschen gibt es hier nicht: geloescht wird nur in den Papierkorb, den
 * Papierkorb leert ein Mensch im Backend. Ist der Papierkorb abgeschaltet
 * (EMPTY_TRASH_DAYS = 0), lehnt sf/delete-entry ab.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direkten Dateizugriff blockieren
}

// Felder von The SEO Framework (Beitrags-Metafelder, siehe
// https://kb.theseoframework.com/kb/data-stored-in-your-database/). Nur Textfelder und
// Canonical; Robots-Einstellungen und Weiterleitung bleiben bewusst im Backend.
const SF_ENTRY_SEO_KEYS = [
	'title'               => '_genesis_title',
	'description'         => '_genesis_description',
	'og_title'            => '_open_graph_title',
	'og_description'      => '_open_graph_description',
	'twitter_title'       => '_twitter_title',
	'twitter_description' => '_twitter_description',
	'canonical'           => '_genesis_canonical_uri',
];

// Status, die ueber die Abilities gesetzt werden koennen.
const SF_ENTRY_STATUSES = [ 'draft', 'pending', 'publish', 'private' ];

add_action( 'wp_abilities_api_categories_init', 'sf_entries_register_category' );
add_action( 'wp_abilities_api_init', 'sf_entries_register_abilities' );

function sf_entries_register_category() {
	if ( ! function_exists( 'wp_register_ability_category' ) || ! sf_entries_types() ) {
		return;
	}
	wp_register_ability_category( 'sf-entries', [
		'label'       => 'Eintraege',
		'description' => 'Eintraege freigegebener Inhaltstypen lesen und bearbeiten (Solid Frames Core).',
	] );
}

function sf_entries_register_abilities() {
	$types = sf_entries_types();
	if ( ! function_exists( 'wp_register_ability' ) || ! $types ) {
		return;
	}
	$type_list = implode( ', ', $types );
	$id        = [ 'type' => 'integer', 'minimum' => 1, 'description' => 'ID des Eintrags.' ];
	$type      = [ 'type' => 'string', 'enum' => $types, 'description' => 'Inhaltstyp (Slug).' ];
	$writable  = [
		'title'   => [ 'type' => 'string', 'description' => 'Titel.' ],
		'content' => [ 'type' => 'string', 'description' => 'Inhalt (HTML). Ohne unfiltered_html wird wie im Editor gefiltert.' ],
		'excerpt' => [ 'type' => 'string', 'description' => 'Auszug.' ],
		'status'  => [ 'type' => 'string', 'enum' => SF_ENTRY_STATUSES, 'description' => 'Status. publish und private brauchen das Recht zum Veroeffentlichen.' ],
		'fields'  => [ 'type' => 'object', 'description' => 'ACF-Felder als Name => Wert. Nur Felder aus den Feldgruppen des Typs, Werte wie sf/get-entry sie liefert (unformatiert, z. B. Bild-IDs).' ],
		'seo'     => [
			'type'                 => 'object',
			'description'          => 'Felder von The SEO Framework (nur wenn aktiv). Leerer Text setzt das Feld zurueck auf automatisch.',
			'properties'           => array_map( function() { return [ 'type' => 'string' ]; }, SF_ENTRY_SEO_KEYS ),
			'additionalProperties' => false,
		],
	];

	$meta = function( $is_readonly, $destructive ) {
		return [
			'show_in_rest' => true,
			'annotations'  => [ 'readonly' => $is_readonly, 'destructive' => $destructive ],
			'mcp'          => [ 'public' => true ],
		];
	};

	wp_register_ability( 'sf/list-entries', [
		'label'               => 'Eintraege auflisten',
		'description'         => 'Listet Eintraege eines freigegebenen Inhaltstyps (' . $type_list . ') mit ID, Titel, Status und Aenderungsdatum. Nur Eintraege, die der Benutzer bearbeiten darf.',
		'category'            => 'sf-entries',
		'input_schema'        => [
			'type'                 => 'object',
			'properties'           => [
				'type'     => $type,
				'search'   => [ 'type' => 'string', 'description' => 'Suchbegriff in Titel und Inhalt.' ],
				'status'   => [ 'type' => 'string', 'enum' => array_merge( SF_ENTRY_STATUSES, [ 'any' ] ), 'description' => 'Standard: any (ohne Papierkorb).' ],
				'page'     => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Seite, Standard 1.' ],
				'per_page' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Eintraege pro Seite, Standard 20.' ],
			],
			'required'             => [ 'type' ],
			'additionalProperties' => false,
		],
		'execute_callback'    => 'sf_entries_list',
		'permission_callback' => function( $input = null ) { return sf_entries_can_type( $input, 'edit_posts' ); },
		'meta'                => $meta( true, false ),
	] );

	wp_register_ability( 'sf/get-entry', [
		'label'               => 'Eintrag lesen',
		'description'         => 'Liest einen Eintrag (' . $type_list . ') mit Titel, Inhalt, Auszug, Status, ACF-Feldern und SEO-Feldern. Das Feld modified_gmt kann bei sf/update-entry als expected_modified mitgegeben werden.',
		'category'            => 'sf-entries',
		'input_schema'        => [
			'type'                 => 'object',
			'properties'           => [ 'id' => $id ],
			'required'             => [ 'id' ],
			'additionalProperties' => false,
		],
		'execute_callback'    => 'sf_entries_get',
		'permission_callback' => function( $input = null ) { return sf_entries_can_post( $input, 'edit_post' ); },
		'meta'                => $meta( true, false ),
	] );

	wp_register_ability( 'sf/create-entry', [
		'label'               => 'Eintrag anlegen',
		'description'         => 'Legt einen neuen Eintrag eines freigegebenen Inhaltstyps (' . $type_list . ') an. Ohne status entsteht ein Entwurf.',
		'category'            => 'sf-entries',
		'input_schema'        => [
			'type'                 => 'object',
			'properties'           => array_merge( [ 'type' => $type, 'slug' => [ 'type' => 'string', 'description' => 'URL-Slug, sonst aus dem Titel.' ] ], $writable ),
			'required'             => [ 'type', 'title' ],
			'additionalProperties' => false,
		],
		'execute_callback'    => 'sf_entries_create',
		'permission_callback' => 'sf_entries_can_create',
		'meta'                => $meta( false, false ),
	] );

	wp_register_ability( 'sf/update-entry', [
		'label'               => 'Eintrag aendern',
		'description'         => 'Aendert einen Eintrag (' . $type_list . '): Titel, Inhalt, Auszug, Status, ACF-Felder, SEO-Felder. Nur mitgegebene Werte werden geaendert. Mit expected_modified (modified_gmt aus sf/get-entry) wird abgelehnt, wenn jemand den Eintrag inzwischen geaendert hat.',
		'category'            => 'sf-entries',
		'input_schema'        => [
			'type'                 => 'object',
			'properties'           => array_merge( [ 'id' => $id, 'expected_modified' => [ 'type' => 'string', 'description' => 'modified_gmt aus sf/get-entry.' ] ], $writable ),
			'required'             => [ 'id' ],
			'additionalProperties' => false,
		],
		'execute_callback'    => 'sf_entries_update',
		'permission_callback' => 'sf_entries_can_update',
		'meta'                => $meta( false, false ),
	] );

	wp_register_ability( 'sf/delete-entry', [
		'label'               => 'Eintrag loeschen',
		'description'         => 'Verschiebt einen Eintrag (' . $type_list . ') in den Papierkorb (wiederherstellbar). Endgueltig loeschen geht nur im Backend.',
		'category'            => 'sf-entries',
		'input_schema'        => [
			'type'                 => 'object',
			'properties'           => [ 'id' => $id ],
			'required'             => [ 'id' ],
			'additionalProperties' => false,
		],
		'execute_callback'    => 'sf_entries_delete',
		'permission_callback' => function( $input = null ) { return sf_entries_can_post( $input, 'delete_post' ); },
		'meta'                => $meta( false, true ),
	] );
}

// --- Konfiguration und Rechte ------------------------------------------------------

// Freigegebene Inhaltstypen aus SF_ENTRY_TYPES. Ob es den Typ gibt, wird erst bei der
// Ausfuehrung geprueft: die Abilities koennen registriert werden, bevor das Theme seine
// Inhaltstypen auf init anlegt.
function sf_entries_types() {
	if ( ! defined( 'SF_ENTRY_TYPES' ) || ! is_string( SF_ENTRY_TYPES ) ) {
		return [];
	}
	$types = array_filter( array_map( 'trim', explode( ',', strtolower( SF_ENTRY_TYPES ) ) ) );
	return array_values( array_unique( $types ) );
}

// Ist der Typ freigegeben und vorhanden? Liefert das Typ-Objekt oder null.
function sf_entries_type_object( $type ) {
	if ( ! is_string( $type ) || ! in_array( $type, sf_entries_types(), true ) ) {
		return null;
	}
	$pto = get_post_type_object( $type );
	return $pto ? $pto : null;
}

// Eintrag zur ID, nur wenn sein Typ freigegeben ist und er nicht im Papierkorb liegt.
function sf_entries_post( $input ) {
	$id   = is_array( $input ) ? (int) ( $input['id'] ?? 0 ) : 0;
	$post = $id > 0 ? get_post( $id ) : null;
	if ( ! $post || 'trash' === $post->post_status || ! sf_entries_type_object( $post->post_type ) ) {
		return new WP_Error( 'sf_entry_not_found', 'Eintrag nicht gefunden.', [ 'status' => 404 ] );
	}
	return $post;
}

// Recht auf den Typ (z. B. edit_posts des Typs).
function sf_entries_can_type( $input, $cap ) {
	$pto = sf_entries_type_object( is_array( $input ) ? ( $input['type'] ?? null ) : null );
	if ( ! $pto ) {
		return new WP_Error( 'sf_entry_type', 'Inhaltstyp nicht freigegeben.', [ 'status' => 400 ] );
	}
	return current_user_can( $pto->cap->$cap );
}

// Recht auf einen einzelnen Eintrag (edit_post, delete_post).
function sf_entries_can_post( $input, $cap ) {
	$post = sf_entries_post( $input );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	return current_user_can( $cap, $post->ID );
}

// Darf der Benutzer diesen Status setzen? publish und private brauchen publish_posts.
function sf_entries_can_status( $pto, $status ) {
	if ( null === $status ) {
		return true;
	}
	// Das Schema laesst nur diese Status zu; doppelt geprueft, falls es umgangen wird.
	if ( ! in_array( $status, SF_ENTRY_STATUSES, true ) ) {
		return false;
	}
	if ( in_array( $status, [ 'publish', 'private' ], true ) ) {
		return current_user_can( $pto->cap->publish_posts );
	}
	return true;
}

function sf_entries_can_create( $input = null ) {
	$pto = sf_entries_type_object( is_array( $input ) ? ( $input['type'] ?? null ) : null );
	if ( ! $pto ) {
		return new WP_Error( 'sf_entry_type', 'Inhaltstyp nicht freigegeben.', [ 'status' => 400 ] );
	}
	return current_user_can( $pto->cap->create_posts ) && sf_entries_can_status( $pto, $input['status'] ?? 'draft' );
}

function sf_entries_can_update( $input = null ) {
	$post = sf_entries_post( $input );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return false;
	}
	$status = $input['status'] ?? null;
	if ( null !== $status && $status === $post->post_status ) {
		return true; // Status bleibt, kein Veroeffentlichungsrecht noetig
	}
	return sf_entries_can_status( get_post_type_object( $post->post_type ), $status );
}

// --- Ausfuehrung -------------------------------------------------------------------

function sf_entries_list( $input = null ) {
	$type     = (string) $input['type'];
	$per_page = min( 50, max( 1, (int) ( $input['per_page'] ?? 20 ) ) );
	$status   = (string) ( $input['status'] ?? 'any' );
	$query    = new WP_Query( [
		'post_type'           => $type,
		'post_status'         => 'any' === $status ? [ 'publish', 'draft', 'pending', 'private', 'future' ] : $status,
		's'                   => (string) ( $input['search'] ?? '' ),
		'posts_per_page'      => $per_page,
		'paged'               => max( 1, (int) ( $input['page'] ?? 1 ) ),
		'orderby'             => 'modified',
		'order'               => 'DESC',
		'ignore_sticky_posts' => true,
		'no_found_rows'       => false,
	] );

	$items = [];
	foreach ( $query->posts as $post ) {
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			$items[] = [
				'id'           => (int) $post->ID,
				'title'        => (string) $post->post_title,
				'status'       => (string) $post->post_status,
				'modified_gmt' => sf_entries_modified( $post ),
				'link'         => (string) get_permalink( $post ),
			];
		}
	}
	return [ 'items' => $items, 'total' => (int) $query->found_posts, 'pages' => (int) $query->max_num_pages ];
}

function sf_entries_get( $input = null ) {
	$post = sf_entries_post( $input );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	return sf_entries_output( $post );
}

function sf_entries_create( $input = null ) {
	$pto = sf_entries_type_object( $input['type'] ?? null );
	if ( ! $pto ) {
		return new WP_Error( 'sf_entry_type', 'Inhaltstyp nicht freigegeben.', [ 'status' => 400 ] );
	}
	$checked = sf_entries_check_extras( $pto->name, $input );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$data = [
		'post_type'   => $pto->name,
		'post_status' => (string) ( $input['status'] ?? 'draft' ),
		'post_title'  => (string) $input['title'],
	];
	if ( isset( $input['slug'] ) ) {
		$data['post_name'] = sanitize_title( (string) $input['slug'] );
	}
	if ( isset( $input['content'] ) ) {
		$data['post_content'] = (string) $input['content'];
	}
	if ( isset( $input['excerpt'] ) ) {
		$data['post_excerpt'] = (string) $input['excerpt'];
	}
	$id = wp_insert_post( wp_slash( $data ), true );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	sf_entries_save_extras( $id, $checked );
	return sf_entries_output( get_post( $id ) );
}

/**
 * Zeitpunkt der letzten Aenderung in GMT. WordPress speichert bei neuen Entwuerfen
 * post_modified_gmt als 0000-00-00 00:00:00 (wie post_date_gmt); dann wird aus post_modified
 * (Ortszeit) umgerechnet. Gleicher Wert in Lesen, Auflisten und Konfliktpruefung.
 */
function sf_entries_modified( $post ) {
	$gmt = (string) $post->post_modified_gmt;
	if ( '' === $gmt || 0 === strpos( $gmt, '0000-00-00' ) ) {
		$local = (string) ( $post->post_modified ?? '' );
		if ( '' !== $local && 0 !== strpos( $local, '0000-00-00' ) ) {
			return (string) get_gmt_from_date( $local );
		}
	}
	return $gmt;
}

function sf_entries_update( $input = null ) {
	$post = sf_entries_post( $input );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	if ( isset( $input['expected_modified'] ) && sf_entries_modified( $post ) !== (string) $input['expected_modified'] ) {
		return new WP_Error( 'sf_entry_conflict', 'Der Eintrag wurde inzwischen geaendert. Bitte neu lesen.', [ 'status' => 409 ] );
	}
	$checked = sf_entries_check_extras( $post->post_type, $input );
	if ( is_wp_error( $checked ) ) {
		return $checked;
	}
	$data = [ 'ID' => (int) $post->ID ];
	foreach ( [ 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt', 'status' => 'post_status' ] as $in => $field ) {
		if ( isset( $input[ $in ] ) ) {
			$data[ $field ] = (string) $input[ $in ];
		}
	}
	if ( count( $data ) > 1 ) {
		$done = wp_update_post( wp_slash( $data ), true );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
	}
	sf_entries_save_extras( (int) $post->ID, $checked );
	return sf_entries_output( get_post( $post->ID ) );
}

function sf_entries_delete( $input = null ) {
	$post = sf_entries_post( $input );
	if ( is_wp_error( $post ) ) {
		return $post;
	}
	// Ohne Papierkorb wuerde wp_trash_post endgueltig loeschen.
	if ( ! EMPTY_TRASH_DAYS ) {
		return new WP_Error( 'sf_entry_no_trash', 'Der Papierkorb ist abgeschaltet, Loeschen nur im Backend.', [ 'status' => 409 ] );
	}
	if ( ! wp_trash_post( $post->ID ) ) {
		return new WP_Error( 'sf_entry_trash_failed', 'Eintrag konnte nicht geloescht werden.', [ 'status' => 500 ] );
	}
	return [ 'id' => (int) $post->ID, 'trashed' => true ];
}

// --- ACF- und SEO-Felder -----------------------------------------------------------

// ACF-Felder (oberste Ebene) aus den Feldgruppen des Typs: Name => Feld. Leer ohne ACF.
function sf_entries_acf_fields( $type ) {
	if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
		return [];
	}
	$fields = [];
	foreach ( (array) acf_get_field_groups( [ 'post_type' => $type ] ) as $group ) {
		foreach ( (array) acf_get_fields( $group ) as $field ) {
			// Reine Layout-Felder haben keinen Wert.
			if ( is_array( $field ) && '' !== (string) ( $field['name'] ?? '' ) && ! in_array( $field['type'] ?? '', [ 'tab', 'message', 'accordion' ], true ) ) {
				$fields[ $field['name'] ] = $field;
			}
		}
	}
	return $fields;
}

// Ist The SEO Framework aktiv?
function sf_entries_tsf_active() {
	return defined( 'THE_SEO_FRAMEWORK_VERSION' ) || function_exists( 'tsf' );
}

// Prueft ACF- und SEO-Werte, bevor irgendetwas gespeichert wird (alles oder nichts).
// Liefert [ 'fields' => [ Feld, Wert ]..., 'seo' => [ Metakey => Wert ] ] oder WP_Error.
function sf_entries_check_extras( $type, $input ) {
	$out = [ 'fields' => [], 'seo' => [] ];
	if ( isset( $input['fields'] ) ) {
		$known   = sf_entries_acf_fields( $type );
		$unknown = array_diff( array_keys( (array) $input['fields'] ), array_keys( $known ) );
		if ( $unknown ) {
			return new WP_Error( 'sf_entry_field', 'Unbekannte Felder: ' . implode( ', ', array_map( 'sanitize_key', $unknown ) ), [ 'status' => 400 ] );
		}
		foreach ( (array) $input['fields'] as $name => $value ) {
			$out['fields'][] = [ $known[ $name ], $value ];
		}
	}
	if ( isset( $input['seo'] ) ) {
		if ( ! sf_entries_tsf_active() ) {
			return new WP_Error( 'sf_entry_seo', 'The SEO Framework ist nicht aktiv.', [ 'status' => 400 ] );
		}
		foreach ( (array) $input['seo'] as $key => $value ) {
			if ( ! isset( SF_ENTRY_SEO_KEYS[ $key ] ) || ! is_scalar( $value ) ) {
				return new WP_Error( 'sf_entry_seo', 'Unbekanntes SEO-Feld: ' . sanitize_key( (string) $key ), [ 'status' => 400 ] );
			}
			$value = (string) $value;
			if ( 'canonical' === $key ) {
				$value = '' === $value ? '' : esc_url_raw( $value, [ 'http', 'https' ] );
				if ( '' === $value && '' !== (string) $input['seo'][ $key ] ) {
					return new WP_Error( 'sf_entry_seo', 'Canonical muss eine http(s)-Adresse sein.', [ 'status' => 400 ] );
				}
			} else {
				$value = sanitize_text_field( $value );
			}
			$out['seo'][ SF_ENTRY_SEO_KEYS[ $key ] ] = $value;
		}
	}
	return $out;
}

function sf_entries_save_extras( $id, $checked ) {
	foreach ( $checked['fields'] as list( $field, $value ) ) {
		// Ueber den Feldschluessel, damit es auch bei neuen Eintraegen ohne Referenz klappt.
		update_field( $field['key'], $value, $id );
	}
	foreach ( $checked['seo'] as $meta_key => $value ) {
		if ( '' === $value ) {
			delete_post_meta( $id, $meta_key );
		} else {
			update_post_meta( $id, $meta_key, wp_slash( $value ) );
		}
	}
}

// Ausgabe eines Eintrags.
function sf_entries_output( $post ) {
	$fields = [];
	foreach ( sf_entries_acf_fields( $post->post_type ) as $name => $field ) {
		$fields[ $name ] = get_field( $field['key'], $post->ID, false );
	}
	$seo = null;
	if ( sf_entries_tsf_active() ) {
		$seo = [];
		foreach ( SF_ENTRY_SEO_KEYS as $key => $meta_key ) {
			$seo[ $key ] = (string) get_post_meta( $post->ID, $meta_key, true );
		}
	}
	return [
		'id'           => (int) $post->ID,
		'type'         => (string) $post->post_type,
		'title'        => (string) $post->post_title,
		'slug'         => (string) $post->post_name,
		'status'       => (string) $post->post_status,
		'content'      => (string) $post->post_content,
		'excerpt'      => (string) $post->post_excerpt,
		'modified_gmt' => sf_entries_modified( $post ),
		'link'         => (string) get_permalink( $post ),
		'fields'       => (object) $fields,
		'seo'          => null === $seo ? null : (object) $seo,
	];
}
