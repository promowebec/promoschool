<?php
/**
 * Mejora de una tarea: el circuito que usa la app nueva.
 *
 *   1. El docente la habilita solo sobre una tarea cerrada.
 *   2. Solo la entrega un estudiante del grado, una vez y dentro del plazo.
 *   3. El docente la califica una vez y en el registro queda la mejor nota.
 *   4. La lista de entregas trae el estado de la mejora y separa sus archivos.
 *
 * Crea su propio colegio y lo borra al terminar.
 *
 * @package SistemaEducativo
 */

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

edu_test_case( 'Mejora de tareas' );

if ( ! Edu_Modules::is_active( 'entregas' ) ) {
	edu_test_skip( 'el plan de este sitio no incluye el módulo entregas' );
}

$admin = edu_test_admin_id();
if ( ! $admin ) {
	edu_test_skip( 'no hay administrador' );
}

global $wpdb;
$p = $wpdb->prefix . 'edu_';

/* ── Fixture ─────────────────────────────────────────────────────────────── */

$sufijo = wp_generate_password( 6, false );
$ids    = array( 'grado' => array(), 'est' => array(), 'user' => array() );

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Mejora ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'periods', array( 'institution_id' => $inst, 'name' => '2026-2027', 'regime' => 'sierra', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01', 'is_active' => 1 ) );
$period = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'trimesters', array( 'period_id' => $period, 'number' => 1, 'start_date' => '2026-09-01', 'end_date' => '2026-12-01' ) );
$tri = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'subjects', array( 'institution_id' => $inst, 'name' => 'Materia Mejora ' . $sufijo ) );
$sub = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'grade_components', array( 'subject_id' => $sub, 'trimester_id' => $tri, 'parcial_num' => 1, 'name' => 'Tareas', 'weight' => 1 ) );
$comp = (int) $wpdb->insert_id;

$grado = function ( $paralelo ) use ( $wpdb, $p, $inst, &$ids ) {
	$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'superior', 'name' => 'Octavo', 'paralelo' => $paralelo ) );
	$ids['grado'][] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
};

$estudiante = function ( $grade_id ) use ( $wpdb, $p, $sufijo, &$ids ) {
	$uid = wp_insert_user( array( 'user_login' => 'est_mejora_' . count( $ids['user'] ) . '_' . $sufijo, 'user_pass' => wp_generate_password(), 'role' => 'edu_estudiante' ) );
	$ids['user'][] = $uid;
	$wpdb->insert( $p . 'students', array( 'user_id' => $uid, 'grade_id' => $grade_id, 'status' => 'active' ) );
	$ids['est'][] = (int) $wpdb->insert_id;
	return array( $uid, (int) $wpdb->insert_id );
};

$grado_a = $grado( 'A' );
$grado_b = $grado( 'B' );

list( $u_est, $est )     = $estudiante( $grado_a );
list( $u_ajeno, $ajeno ) = $estudiante( $grado_b );

$wpdb->insert(
	$p . 'assignments',
	array(
		'teacher_id'   => 0,
		'grade_id'     => $grado_a,
		'subject_id'   => $sub,
		'trimester_id' => $tri,
		'parcial_num'  => 1,
		'component_id' => $comp,
		'type'         => 'tarea',
		'title'        => 'Tarea con mejora',
		'max_score'    => 10.00,
		'status'       => 'published',
	)
);
$tarea = (int) $wpdb->insert_id;

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $period, $tri, $sub, $tarea, &$ids ) {
		$in = static fn( $a ) => implode( ',', array_map( 'intval', $a ?: array( 0 ) ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listas de IDs pasadas por intval.
		$wpdb->query( "DELETE FROM {$p}submission_files WHERE submission_id IN (SELECT id FROM {$p}submissions WHERE assignment_id = " . (int) $tarea . ')' );
		$wpdb->query( "DELETE FROM {$p}grades_log WHERE student_id IN (" . $in( $ids['est'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}parcial_scores WHERE student_id IN (" . $in( $ids['est'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}trimester_scores WHERE student_id IN (" . $in( $ids['est'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}submissions WHERE assignment_id = " . (int) $tarea );
		$wpdb->query( "DELETE FROM {$p}assignments WHERE id = " . (int) $tarea );
		$wpdb->query( "DELETE FROM {$p}students WHERE id IN (" . $in( $ids['est'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}grade_components WHERE trimester_id = " . (int) $tri );
		$wpdb->query( "DELETE FROM {$p}subjects WHERE id = " . (int) $sub );
		$wpdb->query( "DELETE FROM {$p}grades WHERE id IN (" . $in( $ids['grado'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}trimesters WHERE id = " . (int) $tri );
		$wpdb->query( "DELETE FROM {$p}periods WHERE id = " . (int) $period );
		$wpdb->query( "DELETE FROM {$p}institutions WHERE id = " . (int) $inst );
		// phpcs:enable
		foreach ( $ids['user'] as $uid ) {
			wp_delete_user( $uid );
		}
	}
);

$habilitar = fn( $si, $hasta = '' ) => Edu_Submission_Service::save_recovery_settings(
	array( 'assignment_id' => $tarea, 'allow_recovery' => $si, 'recovery_due_date' => $hasta )
);
$mejorar   = fn() => Edu_Submission_Service::submit_recovery(
	array( 'assignment_id' => $tarea, 'comment' => 'mi mejora', 'files' => array() )
);
$mi_fila   = static function ( $lista, $student_id ) {
	foreach ( (array) $lista as $s ) {
		if ( (int) $s['student_id'] === (int) $student_id ) {
			return $s;
		}
	}
	return null;
};

/* ── 1. Entrega original y nota de 6 ─────────────────────────────────────── */

edu_test_as( $u_est, $inst );
edu_assert_ok( 'el estudiante entrega la tarea', Edu_Submission_Service::submit( array( 'assignment_id' => $tarea, 'comment' => 'original', 'files' => array() ) ) );
$entrega = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}submissions WHERE assignment_id = %d AND student_id = %d", $tarea, $est ) );

edu_test_as( $admin, $inst );
edu_assert_ok( 'el docente la califica con 6', Edu_Submission_Service::grade( array( 'submission_id' => $entrega, 'score' => 6, 'feedback' => '' ) ) );

/* ── 2. Habilitar: solo sobre una tarea cerrada ──────────────────────────── */

edu_assert_error( 'no se habilita en una tarea publicada', $habilitar( true ), 'assignment_not_available' );

Edu_Assignment_Service::close( $tarea );
edu_assert_ok( 'se habilita al cerrarla', $habilitar( true, gmdate( 'Y-m-d\TH:i', time() + DAY_IN_SECONDS ) ) );

$fila = $mi_fila( Edu_Activity_Service::submissions( $tarea ), $est );
edu_assert( 'la lista de entregas trae la mejora disponible', $fila && 'available' === $fila['recovery']['status'], $fila ? $fila['recovery']['status'] : 'sin fila' );

/* ── 3. Entregar la mejora ───────────────────────────────────────────────── */

edu_test_as( $u_ajeno, $inst );
edu_assert_error( 'un estudiante de otro grado no la entrega', $mejorar(), 'out_of_scope' );
edu_assert(
	'y no queda una entrega suya en la tarea',
	0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}submissions WHERE assignment_id = %d AND student_id = %d", $tarea, $ajeno ) )
);

edu_test_as( $u_est, $inst );
edu_assert_ok( 'el estudiante del grado entrega la mejora', $mejorar() );
edu_assert_error( 'la mejora se entrega una sola vez', $mejorar(), 'recovery_already_submitted' );

// Un archivo de la mejora y uno de la original, como los deja store_files().
$base = 'https://ejemplo.test/wp-content/uploads/edu-privado/submissions/' . $tarea . '/' . $entrega;
$wpdb->insert( $p . 'submission_files', array( 'submission_id' => $entrega, 'file_url' => $base . '/original.pdf', 'file_name' => 'original.pdf', 'file_type' => 'pdf', 'file_size' => 10 ) );
$wpdb->insert( $p . 'submission_files', array( 'submission_id' => $entrega, 'file_url' => $base . '/recovery/mejora.pdf', 'file_name' => 'mejora_mejora.pdf', 'file_type' => 'pdf', 'file_size' => 10 ) );

$fila     = $mi_fila( Edu_Activity_Service::submissions( $tarea ), $est );
$de_mejora = $fila ? array_values( array_filter( $fila['files'], static fn( $f ) => $f['is_recovery'] ) ) : array();
edu_assert( 'el estudiante ve su mejora enviada', $fila && 'submitted' === $fila['recovery']['status'] && 'mi mejora' === $fila['recovery']['comment'] );
edu_assert( 'los archivos de la mejora vienen marcados', 1 === count( $de_mejora ) && 'mejora_mejora.pdf' === $de_mejora[0]['file_name'], (string) count( $de_mejora ) );
edu_assert( 'la lista no expone file_url', $fila && ! isset( $fila['files'][0]['file_url'] ) );

/* ── 4. Calificar la mejora ──────────────────────────────────────────────── */

edu_test_as( $admin, $inst );
$calificar = fn( $nota ) => Edu_Submission_Service::grade_recovery( array( 'submission_id' => $entrega, 'recovery_score' => $nota, 'recovery_feedback' => 'mejor' ) );

edu_assert_ok( 'el docente califica la mejora con 9', $calificar( 9 ) );
edu_assert_error( 'la mejora se califica una sola vez', $calificar( 4 ), 'recovery_already_graded' );

$notas = $wpdb->get_col( $wpdb->prepare( "SELECT score FROM {$p}grades_log WHERE assignment_id = %d AND student_id = %d", $tarea, $est ) );
edu_assert( 'en el registro queda una sola nota, la mejor', 1 === count( $notas ) && 9.0 === (float) $notas[0], implode( ',', $notas ) );

$fila = $mi_fila( Edu_Activity_Service::submissions( $tarea ), $est );
edu_assert( 'la lista trae la mejora calificada', $fila && 'graded' === $fila['recovery']['status'] && 9.0 === $fila['recovery']['score'] && 6.0 === $fila['score'] );

/* ── 5. Plazo vencido ────────────────────────────────────────────────────── */

$wpdb->update( $p . 'submissions', array( 'recovery_status' => 'available' ), array( 'id' => $entrega ) );
$habilitar( true, gmdate( 'Y-m-d\TH:i', time() - DAY_IN_SECONDS ) );

edu_test_as( $u_est, $inst );
edu_assert_error( 'con el plazo vencido no se entrega', $mejorar(), 'recovery_expired' );

edu_test_finish();
