<?php
/**
 * Contraseña desde la ficha de estudiante y de docente (wp-admin).
 *
 * El colegio pone o cambia la contraseña de una cuenta suya. Lo que no puede
 * pasar: tocar la cuenta de un administrador del sitio, la de otra institución
 * o la propia; guardar a medias cuando la contraseña es inválida; o dejar la
 * contraseña escrita en la auditoría. Corre los handlers reales.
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

$sufijo = strtolower( wp_generate_password( 6, false ) );
$creados = array();

/** Crea un usuario de prueba y lo anota para borrarlo. */
$usuario = function ( $slug, $rol, $inst = 0 ) use ( $sufijo, &$creados ) {
	$id = wp_insert_user( array(
		'user_login' => "pw_{$slug}_{$sufijo}",
		'user_pass'  => 'original-' . $sufijo,
		'user_email' => "pw.{$slug}.{$sufijo}@ejemplo.test",
		'first_name' => ucfirst( $slug ),
		'last_name'  => 'Prueba',
		'role'       => $rol,
	) );
	if ( $inst ) {
		update_user_meta( $id, 'edu_institution_id', $inst );
	}
	$creados[] = $id;
	return $id;
};

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Clave ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Ajeno ' . $sufijo, 'regime' => 'sierra' ) );
$inst_b = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'media', 'name' => '7mo Clave', 'paralelo' => 'A' ) );
$grado = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst_b, 'level' => 'basica', 'sub_level' => 'media', 'name' => '7mo Ajeno', 'paralelo' => 'A' ) );
$grado_b = (int) $wpdb->insert_id;

$rector   = $usuario( 'rector', 'edu_rector', $inst );
$est      = $usuario( 'est', 'edu_estudiante' );            // Sin meta, como los importados.
$est_b    = $usuario( 'ajeno', 'edu_estudiante' );
$doc      = $usuario( 'doc', 'edu_docente', $inst );
$doc_adm  = $usuario( 'docadmin', 'administrator', $inst ); // Administrador que además es docente.
$rep      = $usuario( 'rep', 'edu_padre', $inst );

$wpdb->insert( $p . 'students', array( 'user_id' => $est, 'grade_id' => $grado, 'enrollment_date' => '2026-09-01', 'status' => 'active' ) );
$sid = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'students', array( 'user_id' => $est_b, 'grade_id' => $grado_b, 'enrollment_date' => '2026-09-01', 'status' => 'active' ) );
$wpdb->insert( $p . 'teachers', array( 'user_id' => $doc, 'is_active' => 1 ) );
$tid = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'teachers', array( 'user_id' => $doc_adm, 'is_active' => 1 ) );
$tid_adm = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'parents', array( 'user_id' => $rep ) );
$pid = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'parent_student', array( 'parent_id' => $pid, 'student_id' => $sid, 'relationship' => 'madre', 'is_primary' => 1 ) );

$audit_desde = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id), 0) FROM {$p}audit" );
$correo_nuevo = "pw.nuevo.{$sufijo}@ejemplo.test";

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $inst_b, $grado, $grado_b, &$creados, $audit_desde, $correo_nuevo ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$nuevo = get_user_by( 'email', $correo_nuevo );
		if ( $nuevo ) {
			$creados[] = $nuevo->ID;
		}
		foreach ( $creados as $uid ) {
			$wpdb->query( $wpdb->prepare( "DELETE ps FROM {$p}parent_student ps INNER JOIN {$p}parents pa ON pa.id = ps.parent_id WHERE pa.user_id = %d", $uid ) );
			$wpdb->delete( $p . 'parents', array( 'user_id' => $uid ) );
			$wpdb->delete( $p . 'students', array( 'user_id' => $uid ) );
			$wpdb->delete( $p . 'teachers', array( 'user_id' => $uid ) );
			wp_delete_user( $uid );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}grades WHERE id IN (%d, %d)", $grado, $grado_b ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}institutions WHERE id IN (%d, %d)", $inst, $inst_b ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}audit WHERE id > %d AND action = 'password_cambiada'", $audit_desde ) );
	}
);

/** Corre un handler de guardado y devuelve los parámetros de la redirección. */
function edu_test_guardar( $clase, $nonce, array $post ) {
	$_POST                = $post;
	$_REQUEST['_wpnonce'] = wp_create_nonce( $nonce );

	$destino = '';
	$cortar  = function ( $url ) use ( &$destino ) {
		$destino = $url;
		throw new RuntimeException( 'redirect' );
	};
	add_filter( 'wp_redirect', $cortar );
	try {
		call_user_func( array( $clase, 'handle_save' ) );
	} catch ( RuntimeException $e ) {
		// Fin normal del handler.
	}
	remove_filter( 'wp_redirect', $cortar );

	parse_str( (string) wp_parse_url( $destino, PHP_URL_QUERY ), $q );
	return $q;
}

/** ¿Esa contraseña abre esa cuenta? Se lee de la base, sin caché. */
function edu_test_clave( $user_id, $clave ) {
	clean_user_cache( $user_id );
	return wp_check_password( $clave, get_userdata( $user_id )->user_pass, $user_id );
}

$ficha_est = function ( array $extra ) use ( $sid, $grado, $sufijo ) {
	return array_merge( array(
		'id' => $sid, 'email' => "pw.est.{$sufijo}@ejemplo.test", 'first_name' => 'Est', 'last_name' => 'Prueba',
		'grade_id' => $grado, 'status' => 'active',
	), $extra );
};
$ficha_doc = function ( $id, $slug, array $extra ) use ( $sufijo ) {
	return array_merge( array(
		'id' => $id, 'email' => "pw.{$slug}.{$sufijo}@ejemplo.test", 'first_name' => ucfirst( $slug ), 'last_name' => 'Prueba', 'is_active' => 1,
	), $extra );
};

edu_test_as( $rector, $inst );

/* ── Estudiante ──────────────────────────────────────────────────────────── */

edu_test_case( 'Ficha del estudiante' );

$q = edu_test_guardar( 'Edu_Student_Controller', 'edu_save_student', $ficha_est( array( 'edu_password' => '' ) ) );
edu_assert( 'vacía: guarda sin tocar la contraseña', 'updated' === ( $q['status'] ?? '' ) && empty( $q['pw'] ) && edu_test_clave( $est, 'original-' . $sufijo ) );

$q = edu_test_guardar( 'Edu_Student_Controller', 'edu_save_student', $ficha_est( array( 'edu_password' => 'abc', 'first_name' => 'NoDebeGuardarse' ) ) );
edu_assert( 'muy corta: error password_length', 'password_length' === ( $q['code'] ?? '' ), $q['code'] ?? '' );
clean_user_cache( $est );
edu_assert( 'muy corta: no se guardó nada más', 'Est' === get_userdata( $est )->first_name && edu_test_clave( $est, 'original-' . $sufijo ) );

$clave = 'Ñandú "2026" \\ ok';
$q = edu_test_guardar( 'Edu_Student_Controller', 'edu_save_student', wp_slash( $ficha_est( array( 'edu_password' => $clave ) ) ) );
edu_assert( 'cambia la contraseña y lo avisa', 'updated' === ( $q['status'] ?? '' ) && '1' === ( $q['pw'] ?? '' ), wp_json_encode( $q ) );
edu_assert( 'la nueva abre la cuenta (tildes, comillas y barras intactas)', edu_test_clave( $est, $clave ) );
edu_assert( 'la anterior ya no sirve', ! edu_test_clave( $est, 'original-' . $sufijo ) );

$fila = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}audit WHERE id > %d AND action = 'password_cambiada' AND entity_id = %d", $audit_desde, $est ), ARRAY_A );
edu_assert( 'queda auditado', ! empty( $fila ) );
edu_assert( 'la auditoría no guarda la contraseña', $fila && false === strpos( wp_json_encode( $fila ), 'andú' ) );

/* ── Docente ─────────────────────────────────────────────────────────────── */

edu_test_case( 'Ficha del docente' );

$q = edu_test_guardar( 'Edu_Teacher_Controller', 'edu_save_teacher', $ficha_doc( $tid, 'doc', array( 'edu_password' => 'Docente2026' ) ) );
edu_assert( 'cambia la contraseña del docente', '1' === ( $q['pw'] ?? '' ) && edu_test_clave( $doc, 'Docente2026' ), wp_json_encode( $q ) );

$q = edu_test_guardar( 'Edu_Teacher_Controller', 'edu_save_teacher', $ficha_doc( $tid_adm, 'docadmin', array( 'edu_password' => 'Intruso2026', 'first_name' => 'Cambiado' ) ) );
edu_assert( 'administrador del sitio: password_protected', 'password_protected' === ( $q['code'] ?? '' ), $q['code'] ?? '' );
clean_user_cache( $doc_adm );
edu_assert( 'su contraseña y sus datos quedan intactos', edu_test_clave( $doc_adm, 'original-' . $sufijo ) && 'Docadmin' === get_userdata( $doc_adm )->first_name );

/* ── Representante ───────────────────────────────────────────────────────── */

edu_test_case( 'Ficha del representante' );

$ficha_rep = array(
	'id' => $pid, 'email' => "pw.rep.{$sufijo}@ejemplo.test", 'first_name' => 'Rep', 'last_name' => 'Prueba',
	'student_ids' => array( $sid ), 'relationships' => array( 'madre' ), 'is_primary' => array( 1 ),
);
$vinculos = function () use ( $wpdb, $p, $pid ) {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}parent_student WHERE parent_id = %d", $pid ) );
};

$q = edu_test_guardar( 'Edu_Parent_Controller', 'edu_save_parent', array_merge( $ficha_rep, array( 'edu_password' => '123' ) ) );
edu_assert( 'muy corta: error y nada guardado', 'password_length' === ( $q['code'] ?? '' ) && edu_test_clave( $rep, 'original-' . $sufijo ) && 1 === $vinculos(), $q['code'] ?? '' );

$q = edu_test_guardar( 'Edu_Parent_Controller', 'edu_save_parent', array_merge( $ficha_rep, array( 'edu_password' => 'Familia2026' ) ) );
edu_assert( 'cambia la contraseña del representante', '1' === ( $q['pw'] ?? '' ) && edu_test_clave( $rep, 'Familia2026' ), wp_json_encode( $q ) );
edu_assert( 'conserva el vínculo con su hijo', 1 === $vinculos(), (string) $vinculos() );

/* ── Alcance, directo en el servicio ─────────────────────────────────────── */

edu_test_case( 'Alcance' );

edu_assert_error( 'estudiante de otra institución', Edu_People_Service::set_password( array( 'user_id' => $est_b, 'password' => 'Ajeno2026' ) ), 'out_of_scope' );
edu_assert_error( 'la propia cuenta', Edu_People_Service::set_password( array( 'user_id' => $rector, 'password' => 'Propia2026' ) ), 'password_self' );
edu_assert_error( 'espacios al borde', Edu_People_Service::password_check( 0, ' clave123 ' ), 'password_spaces' );

edu_test_as( $doc, $inst );
edu_assert_error( 'un docente no puede', Edu_People_Service::set_password( array( 'user_id' => $est, 'password' => 'Docente9999' ) ), 'forbidden' );
edu_assert( 'y no cambió nada', edu_test_clave( $est, $clave ) );

edu_test_as( $admin, $inst );
edu_assert_ok( 'el superadmin sí puede con la del administrador-docente', Edu_People_Service::set_password( array( 'user_id' => $doc_adm, 'password' => 'Super2026' ) ) );

/* ── Alta nueva con contraseña ───────────────────────────────────────────── */

edu_test_case( 'Alta nueva' );

edu_test_as( $rector, $inst );
$q = edu_test_guardar( 'Edu_Student_Controller', 'edu_save_student', array(
	'email' => $correo_nuevo, 'first_name' => 'Nuevo', 'last_name' => 'Prueba', 'grade_id' => $grado, 'status' => 'active',
	'edu_password' => 'Inicial2026',
) );
$nuevo = get_user_by( 'email', $correo_nuevo );
edu_assert( 'se matricula con la contraseña elegida', $nuevo && '1' === ( $q['pw'] ?? '' ) && edu_test_clave( $nuevo->ID, 'Inicial2026' ), wp_json_encode( $q ) );

edu_test_finish();
