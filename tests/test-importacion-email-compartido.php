<?php
/**
 * Importación con email compartido entre hermanos y su representante.
 *
 * Hasta octubre de 2026 el importador juntaba cuentas por email: el segundo
 * hermano no se creaba (y le cambiaba el nombre al primero) y el representante
 * quedaba DENTRO de la cuenta del hijo, que al entrar veía otro portal.
 *
 * 1. Daño ya hecho (como en giro22): se reproduce y se repara volviendo a
 *    importar representantes y luego estudiantes con «Actualizar datos».
 * 2. Importación nueva: cada persona queda con su cuenta; el email real es
 *    del representante.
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

$sufijo = strtolower( wp_generate_password( 6, false ) );
$base   = '97' . wp_rand( 10000, 99999 );   // Cédulas ficticias.
$c      = array(
	'h1' => $base . '001', 'h2' => $base . '002', 'rep' => $base . '003',   // Caso 1 (daño)
	'n1' => $base . '004', 'n2' => $base . '005', 'nrep' => $base . '006', // Caso 2 (nuevo)
);
$correo  = 'familia.' . $sufijo . '@ejemplo.test';
$correo2 = 'otra.' . $sufijo . '@ejemplo.test';

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Correo ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'media', 'name' => '6to Prueba', 'paralelo' => 'A' ) );
$grado = (int) $wpdb->insert_id;

$audit_desde = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$p}audit" );

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $grado, $c, $audit_desde, $admin ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$sids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$p}students WHERE grade_id = %d", $grado ) );
		foreach ( $sids as $sid ) {
			$wpdb->delete( $p . 'parent_student', array( 'student_id' => $sid ) );
		}
		foreach ( $c as $ced ) {
			$wpdb->delete( $p . 'parents', array( 'cedula' => $ced ) );
			$wpdb->delete( $p . 'students', array( 'cedula' => $ced ) );
			$u = get_user_by( 'login', $ced );
			if ( $u ) {
				wp_delete_user( $u->ID );
			}
		}
		$wpdb->delete( $p . 'grades', array( 'id' => $grado ) );
		$wpdb->delete( $p . 'institutions', array( 'id' => $inst ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}audit WHERE id > %d AND action LIKE %s", $audit_desde, '%import%' ) );
		foreach ( array( 'students', 'parents' ) as $k ) {
			delete_transient( 'edu_import_' . $k . '_' . $admin );
			delete_transient( 'edu_import_informe_' . $k . '_' . $admin );
		}
	}
);

edu_test_as( $admin, $inst );

/** Corre un handler real de importación y devuelve el resultado. */
function edu_test_importar( $clave, $contenido, $extra = array() ) {
	$tmp = wp_tempnam( 'edu-import' );
	file_put_contents( $tmp, $contenido );

	$campo = 'students' === $clave ? 'students_csv' : 'parents_csv';
	$_FILES[ $campo ]     = array( 'name' => 'x.csv', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'students' === $clave ? 'edu_import_students_csv' : 'edu_import_parents_csv' );
	$_POST                = $extra;

	$cortar = function () {
		throw new RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $cortar );
	try {
		'students' === $clave ? Edu_Student_Controller::handle_import_csv() : Edu_Parent_Controller::handle_import_csv();
	} catch ( RuntimeException $e ) {
		// Fin normal del handler.
	}
	remove_filter( 'wp_redirect', $cortar );
	unlink( $tmp );
	edu_test_as( $GLOBALS['edu_admin'], $GLOBALS['edu_inst'] );

	return Edu_Import_Helper::obtener_resultado( $clave );
}
$GLOBALS['edu_admin'] = $admin;
$GLOBALS['edu_inst']  = $inst;

/** Tipo de portal que la app le muestra a un usuario (GET /me). */
function edu_test_portal( $user_id ) {
	edu_test_as( $user_id );
	$r = rest_do_request( new WP_REST_Request( 'GET', '/edu/v1/me' ) );
	edu_test_as( $GLOBALS['edu_admin'], $GLOBALS['edu_inst'] );
	$d = $r->get_data();
	return $d['type'] ?? ( $d['profile']['type'] ?? ( $d['data']['type'] ?? '?' ) );
}

function edu_test_uid( $cedula ) {
	$u = get_user_by( 'login', $cedula );
	return $u ? $u->ID : 0;
}

$cab_est = "cedula;nombres;apellidos;email;fecha_nacimiento;grado;paralelo\r\n";
$cab_rep = "cedula;nombres;apellidos;email;telefono;whatsapp;cedula_estudiante;parentesco\r\n";

/* ── 1. El daño ya hecho, como quedó en producción ───────────────────────── */

edu_test_case( 'Reproducir el daño (cuentas juntadas por email)' );

// Hermano 1 creado con el email familiar; el hermano 2 «se juntó» y le cambió
// el nombre; el representante también se juntó y le volvió a cambiar el nombre.
$h1 = wp_insert_user( array( 'user_login' => $c['h1'], 'user_pass' => $c['h1'], 'user_email' => $correo,
	'first_name' => 'Rosa', 'last_name' => 'Repr Prueba', 'display_name' => 'Rosa Repr Prueba', 'role' => 'edu_estudiante' ) );
get_userdata( $h1 )->add_role( 'edu_padre' );
$wpdb->insert( $p . 'students', array( 'user_id' => $h1, 'grade_id' => $grado, 'cedula' => $c['h1'], 'enrollment_date' => '2026-09-01', 'status' => 'active' ) );
$sid_h1 = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'parents', array( 'user_id' => $h1, 'cedula' => $c['rep'] ) );
$pid = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'parent_student', array( 'parent_id' => $pid, 'student_id' => $sid_h1, 'relationship' => 'madre', 'is_primary' => 1 ) );

edu_assert( 'antes: el representante no tiene cuenta propia', 0 === edu_test_uid( $c['rep'] ) );

edu_test_case( 'Reparar: volver a importar representantes' );

$res = edu_test_importar( 'parents', $cab_rep . "{$c['rep']};Rosa;Repr Prueba;{$correo};;;{$c['h1']};madre\r\n" );
$d   = $res['detalle'][0] ?? array();
edu_assert( 'fila marcada como actualizada', 'actualizado' === ( $d['estado'] ?? '' ), $d['motivo'] ?? '' );

$rep_uid = edu_test_uid( $c['rep'] );
edu_assert( 'representante con cuenta propia (usuario = cédula)', $rep_uid && $rep_uid !== $h1 );
edu_assert( 'la ficha del representante apunta a su cuenta', $rep_uid === (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$p}parents WHERE id = %d", $pid ) ) );
edu_assert( 'el email familiar es del representante', $rep_uid && $correo === get_userdata( $rep_uid )->user_email );
edu_assert( 'el hijo queda con email provisional', Edu_Import_Helper::email_provisional( $c['h1'] ) === get_userdata( $h1 )->user_email );
edu_assert( 'al hijo se le quita el rol de representante', ! in_array( 'edu_padre', get_userdata( $h1 )->roles, true ) );
edu_assert( 'el vínculo con el hijo se conserva', (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}parent_student WHERE parent_id = %d AND student_id = %d", $pid, $sid_h1 ) ) );
edu_assert( 'separación auditada', (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}audit WHERE id > %d AND action = 'import_separa_representante'", $audit_desde ) ) );
edu_assert( 'el representante ve el portal de representante', 'parent' === edu_test_portal( $rep_uid ), edu_test_portal( $rep_uid ) );
edu_assert( 'el hijo ve el portal de estudiante', 'student' === edu_test_portal( $h1 ), edu_test_portal( $h1 ) );

edu_test_case( 'Reparar: estudiantes con «Actualizar datos»' );

$csv = $cab_est
	. "{$c['h1']};Ana;Hermana Prueba;{$correo};2014-01-01;6to Prueba;A\r\n"
	. "{$c['h2']};Luis;Hermano Prueba;{$correo};2016-01-01;6to Prueba;A\r\n";

$sin = edu_test_importar( 'students', $csv );
edu_assert( 'sin la casilla: el hermano 1 solo se omite', 'omitido' === ( $sin['detalle'][0]['estado'] ?? '' ) );
edu_assert( 'el nombre sigue mal sin la casilla', 'Rosa' === get_userdata( $h1 )->first_name );
$wpdb->delete( $p . 'students', array( 'cedula' => $c['h2'] ) ); // Se repite con la casilla.

$res = edu_test_importar( 'students', $csv, array( 'actualizar_existentes' => '1' ) );
$det = $res['detalle'] ?? array();
edu_assert( 'hermano 1 actualizado', 'actualizado' === ( $det[0]['estado'] ?? '' ), $det[0]['motivo'] ?? '' );
edu_assert( 'nombre del hermano 1 restaurado', 'Ana' === get_userdata( $h1 )->first_name && 'Hermana Prueba' === get_userdata( $h1 )->last_name );
edu_assert( 'fecha de nacimiento corregida', '2014-01-01' === $wpdb->get_var( $wpdb->prepare( "SELECT birth_date FROM {$p}students WHERE id = %d", $sid_h1 ) ) );
edu_assert( 'hermano 2 importado con su cuenta', 'importado' === ( $det[1]['estado'] ?? '' ) && edu_test_uid( $c['h2'] ), $det[1]['motivo'] ?? '' );
edu_assert( 'hermano 2 con email provisional', edu_test_uid( $c['h2'] ) && Edu_Import_Helper::email_provisional( $c['h2'] ) === get_userdata( edu_test_uid( $c['h2'] ) )->user_email );
edu_assert( 'el email sigue siendo del representante', $correo === get_userdata( $rep_uid )->user_email );

/* ── 2. Importación nueva con email compartido ───────────────────────────── */

edu_test_case( 'Importación nueva: hermanos y representante con el mismo email' );

$res = edu_test_importar( 'students', $cab_est
	. "{$c['n1']};Eva;Nueva Prueba;{$correo2};;6to Prueba;A\r\n"
	. "{$c['n2']};Leo;Nuevo Prueba;{$correo2};;6to Prueba;A\r\n" );
edu_assert( 'los dos hermanos importados', 2 === ( $res['inserted'] ?? 0 ), wp_json_encode( array_column( $res['detalle'] ?? array(), 'motivo' ) ) );
$n1 = edu_test_uid( $c['n1'] );
$n2 = edu_test_uid( $c['n2'] );
edu_assert( 'cada hermano con su cuenta y su nombre', $n1 && $n2 && 'Eva' === get_userdata( $n1 )->first_name && 'Leo' === get_userdata( $n2 )->first_name );

$res = edu_test_importar( 'parents', $cab_rep
	. "{$c['nrep']};Marta;Madre Prueba;{$correo2};;;{$c['n1']};madre\r\n"
	. "{$c['nrep']};Marta;Madre Prueba;{$correo2};;;{$c['n2']};madre\r\n" );
$nrep = edu_test_uid( $c['nrep'] );
edu_assert( 'representante con cuenta propia', $nrep && ! in_array( $nrep, array( $n1, $n2 ), true ), wp_json_encode( array_column( $res['detalle'] ?? array(), 'motivo' ) ) );
edu_assert( 'email familiar del representante', $nrep && $correo2 === get_userdata( $nrep )->user_email );
edu_assert( 'el hermano conserva su nombre', 'Eva' === get_userdata( $n1 )->first_name );
$hijos = (int) $wpdb->get_var( $wpdb->prepare(
	"SELECT COUNT(*) FROM {$p}parent_student ps JOIN {$p}parents pa ON pa.id = ps.parent_id WHERE pa.user_id = %d", $nrep ) );
edu_assert( 'vinculado a los dos hijos', 2 === $hijos, (string) $hijos );
edu_assert( 'portales correctos', 'parent' === edu_test_portal( $nrep ) && 'student' === edu_test_portal( $n1 ) && 'student' === edu_test_portal( $n2 ) );

edu_test_finish();
