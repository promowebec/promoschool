<?php
/**
 * Importación de docentes: usuario ya existente, columnas por cabecera y
 * materia acotada a la institución.
 *
 * - Un docente que ya tiene cuenta en el sitio (mismo email) no se duplica:
 *   recibe el rol de docente, conserva su rol y su contraseña.
 * - Con cabecera, `telefono` puede faltar; sin cabecera se aceptan 8 columnas.
 * - La materia se busca solo en la institución activa: otra institución con
 *   una materia del mismo nombre no se cruza.
 *
 * Crea sus propios colegios y los borra al terminar.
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

$sufijo  = strtolower( wp_generate_password( 6, false ) );
$base    = '98' . wp_rand( 10000, 99999 );   // Cédulas ficticias.
$ced     = array( $base . '001', $base . '002' );
$materia = 'Matemática Prueba ' . $sufijo;

// Colegio B se crea primero: su materia tiene el id más bajo, que es la que
// devolvía la búsqueda vieja sin institución.
$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Otro ' . $sufijo, 'regime' => 'sierra' ) );
$inst_b = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'subjects', array( 'institution_id' => $inst_b, 'name' => $materia, 'is_custom' => 1 ) );
$mat_b = (int) $wpdb->insert_id;

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Docentes ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'subjects', array( 'institution_id' => $inst, 'name' => $materia, 'is_custom' => 1 ) );
$mat_a = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'superior', 'name' => '8vo Prueba', 'paralelo' => 'A' ) );
$g_a = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'superior', 'name' => '8vo Prueba', 'paralelo' => 'B' ) );
$g_b = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'periods', array( 'institution_id' => $inst, 'name' => 'Prueba', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01', 'is_active' => 1 ) );
$periodo = (int) $wpdb->insert_id;

// Usuario normal del sitio, con otro login y un email conocido.
$email_existente = 'docente.' . $sufijo . '@ejemplo.test';
$existente       = wp_insert_user( array(
	'user_login' => 'docprueba_' . $sufijo,
	'user_pass'  => 'clave-original-' . $sufijo,
	'user_email' => $email_existente,
	'role'       => 'subscriber',
) );
$hash_antes = get_userdata( $existente )->user_pass;
$usuarios_antes = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );

$audit_desde = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$p}audit" );

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $inst_b, $ced, $existente, $audit_desde, $admin ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$ids = array( $existente );
		foreach ( $ced as $c ) {
			$u = get_user_by( 'login', $c );
			if ( $u ) {
				$ids[] = $u->ID;
			}
		}
		foreach ( $ids as $uid ) {
			$t = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}teachers WHERE user_id = %d", $uid ) );
			if ( $t ) {
				$wpdb->delete( $p . 'teacher_assignments', array( 'teacher_id' => $t ) );
				$wpdb->delete( $p . 'teachers', array( 'id' => $t ) );
			}
			wp_delete_user( $uid );
		}
		foreach ( array( $inst, $inst_b ) as $i ) {
			$wpdb->delete( $p . 'periods', array( 'institution_id' => $i ) );
			$wpdb->delete( $p . 'grades', array( 'institution_id' => $i ) );
			$wpdb->delete( $p . 'subjects', array( 'institution_id' => $i ) );
			$wpdb->delete( $p . 'institutions', array( 'id' => $i ) );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}audit WHERE id > %d AND action = 'import_teachers_csv'", $audit_desde ) );
		delete_transient( 'edu_import_teachers_' . $admin );
		delete_transient( 'edu_import_informe_teachers_' . $admin );
	}
);

edu_test_as( $admin, $inst );

/** Corre el handler real con un CSV y devuelve el resultado guardado. */
function edu_test_importar_docentes( $contenido ) {
	$tmp = wp_tempnam( 'edu-import' );
	file_put_contents( $tmp, $contenido );

	$_FILES['teachers_csv'] = array( 'name' => 'docentes.csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK );
	$_REQUEST['_wpnonce']   = wp_create_nonce( 'edu_import_teachers_csv' );

	$cortar = function () {
		throw new RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $cortar );
	try {
		Edu_Teacher_Controller::handle_import_csv();
	} catch ( RuntimeException $e ) {
		// Fin normal del handler.
	}
	remove_filter( 'wp_redirect', $cortar );
	unlink( $tmp );

	return Edu_Import_Helper::obtener_resultado( 'teachers' );
}

/* ── Cabecera sin telefono, docente que ya tiene cuenta ──────────────────── */

edu_test_case( 'Usuario existente + cabecera sin telefono' );

$csv = "cedula;nombres;apellidos;email;titulo;grado;paralelo;materia\r\n"
	. "{$ced[0]};Ana;Prueba;{$email_existente};Lcda.;8vo Prueba;A;{$materia}\r\n"
	. "{$ced[0]};Ana;Prueba;{$email_existente};Lcda.;8vo Prueba;B;{$materia}\r\n"
	. "{$ced[0]};Ana;Prueba;{$email_existente};Lcda.;8vo Prueba;A;{$materia}\r\n"
	. "{$ced[0]};Ana;Prueba;{$email_existente};Lcda.;8vo Prueba;A;Materia Que No Existe\r\n";
$res = edu_test_importar_docentes( $csv );
$det = array_column( $res['detalle'] ?? array(), null, 'fila' );

edu_assert( '1 docente, 2 asignaciones', 1 === ( $res['inserted'] ?? 0 ) && 2 === ( $res['asignaciones'] ?? 0 ), ( $res['inserted'] ?? '?' ) . '/' . ( $res['asignaciones'] ?? '?' ) );
edu_assert( 'no se creó otra cuenta', $usuarios_antes === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) );

$u = get_userdata( $existente );
edu_assert( 'recibe el rol docente', in_array( 'edu_docente', $u->roles, true ), implode( ',', $u->roles ) );
edu_assert( 'conserva su rol anterior', in_array( 'subscriber', $u->roles, true ) );
edu_assert( 'contraseña sin cambios', $hash_antes === $u->user_pass );
edu_assert( 'vinculado a la institución', $inst === (int) get_user_meta( $existente, 'edu_institution_id', true ) );

$teacher = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}teachers WHERE user_id = %d", $existente ) );
$asig    = $wpdb->get_results( $wpdb->prepare( "SELECT grade_id, subject_id, period_id FROM {$p}teacher_assignments WHERE teacher_id = %d ORDER BY grade_id", $teacher ) );
edu_assert( 'asignado a 8vo A y 8vo B', 2 === count( $asig ) && $g_a === (int) $asig[0]->grade_id && $g_b === (int) $asig[1]->grade_id );
edu_assert( 'materia de SU institución, no la del otro colegio', $asig && $mat_a === (int) $asig[0]->subject_id && $mat_a === (int) $asig[1]->subject_id, $asig ? $asig[0]->subject_id . ' (otro colegio: ' . $mat_b . ')' : '' );
edu_assert( 'en el período activo', $asig && $periodo === (int) $asig[0]->period_id );
edu_assert( 'título tomado por cabecera', 'Lcda.' === $wpdb->get_var( $wpdb->prepare( "SELECT title FROM {$p}teachers WHERE id = %d", $teacher ) ) );

edu_assert( 'fila 4 omitida: asignación repetida', 'omitido' === ( $det[4]['estado'] ?? '' ), $det[4]['motivo'] ?? '' );
edu_assert( 'fila 5 error: materia no encontrada', 'error' === ( $det[5]['estado'] ?? '' ) && str_contains( $det[5]['motivo'], 'Materia Que No Existe' ) );

/* ── Sin cabecera, 8 columnas ────────────────────────────────────────────── */

edu_test_case( 'Sin cabecera, 8 columnas (sin telefono)' );

$res = edu_test_importar_docentes( "{$ced[1]},Luis,Prueba,,Ing.,8vo Prueba,B,{$materia}\n" );
$nuevo = get_user_by( 'login', $ced[1] );
edu_assert( 'docente nuevo creado con su asignación', $nuevo && 1 === ( $res['asignaciones'] ?? 0 ), $res['detalle'][0]['motivo'] ?? '' );

/* ── Cabecera incompleta ─────────────────────────────────────────────────── */

edu_test_case( 'Cabecera sin columna obligatoria' );

$res = edu_test_importar_docentes( "cedula,nombres,apellidos,grado,paralelo\n{$ced[1]},Luis,Prueba,8vo Prueba,A\n" );
edu_assert( 'error claro: falta materia', str_contains( $res['error_fatal'] ?? '', 'materia' ), $res['error_fatal'] ?? '' );

edu_test_finish();
