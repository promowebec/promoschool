<?php
/**
 * Importación CSV: separador, codificación e informe fila por fila.
 *
 * Excel en español guarda el CSV con punto y coma y, si no es «CSV UTF-8», en
 * Windows-1252. El importador tiene que leerlo igual, y el informe tiene que
 * decir qué fila se importó, cuál se omitió por estar ya registrada y cuál no
 * se importó y por qué. Corre el handler real de wp-admin.
 *
 * Crea su propio colegio y lo borra al terminar.
 *
 * @package SistemaEducativo
 */

require __DIR__ . '/bootstrap.php';

global $wpdb;
$p = $wpdb->prefix . 'edu_';

$admin = edu_test_admin_id();
if ( ! $admin ) {
	edu_test_skip( 'no hay administrador' );
}

/* ── Fixture ─────────────────────────────────────────────────────────────── */

$sufijo = wp_generate_password( 6, false );
$base   = '99' . wp_rand( 10000, 99999 );   // Cédulas ficticias: nunca reales.
$ced    = array( $base . '001', $base . '002', $base . '003', $base . '004' );

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Importa ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'media', 'name' => '5to Prueba', 'paralelo' => 'A' ) );
$grado = (int) $wpdb->insert_id;

$audit_desde = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$p}audit" );

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $grado, $ced, $audit_desde, $admin ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $ced as $c ) {
			$wpdb->delete( $p . 'students', array( 'cedula' => $c ) );
			$u = get_user_by( 'login', $c );
			if ( $u ) {
				wp_delete_user( $u->ID );
			}
		}
		$wpdb->delete( $p . 'grades', array( 'id' => $grado ) );
		$wpdb->delete( $p . 'institutions', array( 'id' => $inst ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}audit WHERE id > %d AND action = 'import_students_csv'", $audit_desde ) );
		delete_transient( 'edu_import_students_' . $admin );
		delete_transient( 'edu_import_informe_students_' . $admin );
	}
);

edu_test_as( $admin, $inst );

// Un estudiante ya registrado: su fila debe salir como omitida.
$wpdb->insert( $p . 'students', array( 'user_id' => 0, 'grade_id' => $grado, 'cedula' => $ced[1], 'enrollment_date' => '2026-01-01', 'status' => 'active' ) );

/** Corre el handler real con un CSV y devuelve el resultado guardado. */
function edu_test_importar( $contenido ) {
	$tmp = wp_tempnam( 'edu-import' );
	file_put_contents( $tmp, $contenido );

	$_FILES['students_csv']  = array( 'name' => 'estudiantes.csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK );
	$_REQUEST['_wpnonce']    = wp_create_nonce( 'edu_import_students_csv' );
	$_POST['_wpnonce']       = $_REQUEST['_wpnonce'];

	$cortar = function () {
		throw new RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $cortar );
	try {
		Edu_Student_Controller::handle_import_csv();
	} catch ( RuntimeException $e ) {
		// Fin normal del handler.
	}
	remove_filter( 'wp_redirect', $cortar );
	unlink( $tmp );

	return Edu_Import_Helper::obtener_resultado( 'students' );
}

/* ── Excel en español: punto y coma + Windows-1252 ───────────────────────── */

edu_test_case( 'CSV de Excel (punto y coma, Windows-1252)' );

$csv = "cedula;nombres;apellidos;email;fecha_nacimiento;grado;paralelo;cedula_padre;sexo;direccion\r\n"
	. "{$ced[0]};José Andrés;Peña Ñúñez;;2015-02-01;5to Prueba;A;0000000000;M;Calle 1\r\n"
	. "{$ced[1]};Ya;Existe;;;5to Prueba;A;;;\r\n"
	. "{$ced[2]};Sin;Grado;;;9no Inexistente;B;;;\r\n"
	. "{$ced[3]};Corta\r\n";
$res = edu_test_importar( mb_convert_encoding( $csv, 'Windows-1252', 'UTF-8' ) );

edu_assert( 'hay resultado', is_array( $res ) );
$det = $res['detalle'] ?? array();
$por_fila = array_column( $det, null, 'fila' );

edu_assert( '1 importado, 1 omitido', 1 === $res['inserted'] && 1 === $res['skipped'], $res['inserted'] . '/' . $res['skipped'] );
edu_assert( 'una entrada por fila de datos', 4 === count( $det ), (string) count( $det ) );
edu_assert( 'fila 2 importada', 'importado' === ( $por_fila[2]['estado'] ?? '' ) );
edu_assert( 'nombre con tildes y eñe intacto', 'Peña Ñúñez José Andrés' === ( $por_fila[2]['nombre'] ?? '' ), $por_fila[2]['nombre'] ?? '' );
edu_assert( 'avisa representante no encontrado', str_contains( $por_fila[2]['motivo'] ?? '', '0000000000' ), $por_fila[2]['motivo'] ?? '' );
edu_assert( 'fila 3 omitida (ya registrado)', 'omitido' === ( $por_fila[3]['estado'] ?? '' ), $por_fila[3]['motivo'] ?? '' );
edu_assert( 'fila 4 error: grado no encontrado', 'error' === ( $por_fila[4]['estado'] ?? '' ) && str_contains( $por_fila[4]['motivo'], '9no Inexistente' ) );
edu_assert( 'fila 5 error: faltan columnas', 'error' === ( $por_fila[5]['estado'] ?? '' ) && str_contains( $por_fila[5]['motivo'], 'tiene 2' ), $por_fila[5]['motivo'] ?? '' );

$guardado = $wpdb->get_row( $wpdb->prepare( "SELECT grade_id, sexo FROM {$p}students WHERE cedula = %s", $ced[0] ) );
edu_assert( 'estudiante guardado en su grado', $guardado && (int) $guardado->grade_id === $grado && 'M' === $guardado->sexo );
$u = get_user_by( 'login', $ced[0] );
edu_assert( 'apellido guardado en UTF-8', $u && 'Peña Ñúñez' === $u->last_name, $u ? $u->last_name : '' );

$audit = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}audit WHERE id > %d AND action = 'import_students_csv'", $audit_desde ) );
edu_assert( 'importación auditada', 1 === $audit, (string) $audit );

/* ── Pantalla ────────────────────────────────────────────────────────────── */

edu_test_case( 'Aviso en wp-admin' );

ob_start();
Edu_Import_Helper::render_resultado( $res, 'estudiante(s)', 'students' );
$html = ob_get_clean();
edu_assert( 'aviso en amarillo si hubo errores', str_contains( $html, 'notice-warning' ) );
edu_assert( 'grupo «No importados» abierto', (bool) preg_match( '/<details[^>]*open><summary[^>]*>No importados[^<]*\(2\)/', $html ) );
edu_assert( 'grupos de omitidos e importados', str_contains( $html, 'Omitidos' ) && str_contains( $html, 'Importados (1)' ) );
edu_assert( 'botón de descarga', str_contains( $html, 'edu_import_informe' ) );

/* ── Plantilla del sistema (coma, UTF-8 con BOM) sigue funcionando ───────── */

edu_test_case( 'Plantilla descargada (coma, BOM, comentarios y notas)' );

$wpdb->delete( $p . 'students', array( 'cedula' => $ced[0] ) );
$csv = "\xEF\xBB\xBF\"# Plantilla\"\n\ncedula,nombres,apellidos,email,fecha_nacimiento,grado,paralelo,cedula_padre,sexo,direccion\n"
	. "{$ced[0]},José Andrés,Peña Ñúñez,,,5to Prueba,A,,,\"Av. 1, y 2\"\n\n\"--- NOTAS ---\",,,\ncedula,Obligatorio.,,\n";
$res = edu_test_importar( $csv );
edu_assert( 'solo la fila de datos, sin cabecera ni notas', 1 === count( $res['detalle'] ?? array() ), (string) count( $res['detalle'] ?? array() ) );
edu_assert( 'reutiliza la cuenta y matricula', 1 === $res['inserted'], $res['detalle'][0]['motivo'] ?? '' );

/* ── Descarga ────────────────────────────────────────────────────────────── */

edu_test_case( 'Descarga del informe' );

$informe = get_transient( 'edu_import_informe_students_' . $admin );
edu_assert( 'informe guardado una hora', is_array( $informe ) && 1 === count( $informe['detalle'] ) );

// El handler termina con exit: PHP vacía el búfer antes de los cierres, así
// que la salida se junta en una global y se revisa en el cierre.
$_POST['clave']       = 'students';
$_REQUEST['_wpnonce'] = wp_create_nonce( 'edu_import_informe' );
$GLOBALS['edu_csv']   = '';
register_shutdown_function(
	function () use ( $ced ) {
		$csv = $GLOBALS['edu_csv'];
		edu_assert( 'CSV con BOM y punto y coma', str_starts_with( $csv, "\xEF\xBB\xBF" . 'Fila;Estado;' ), substr( $csv, 3, 30 ) );
		edu_assert( 'incluye la fila importada', str_contains( $csv, $ced[0] ) && str_contains( $csv, 'Importado' ) );
		edu_test_finish();
	}
);
ob_start(
	function ( $b ) {
		$GLOBALS['edu_csv'] .= $b;
		return '';
	}
);
error_reporting( E_ALL & ~E_WARNING ); // header() en CLI avisa «headers already sent».
Edu_Import_Helper::handle_descargar_informe();
