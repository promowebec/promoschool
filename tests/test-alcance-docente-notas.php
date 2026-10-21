<?php
/**
 * Un docente solo escribe notas en las materias que dicta (nivel 3).
 *
 * Existe porque la grilla (`save_batch`) y el examen/proyecto (`save_exam`)
 * solo validaban la institución: cualquier docente del colegio podía poner
 * notas en una materia o grado ajeno, por la API o por el formulario. Las
 * lecturas ya lo validaban; las escrituras no (corregido en 1.19.0).
 *
 * Crea su propio colegio y lo borra al terminar.
 *
 * @package SistemaEducativo
 */

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

global $wpdb;
$p = $wpdb->prefix . 'edu_';

$admin = edu_test_admin_id();
if ( ! $admin ) {
	edu_test_skip( 'no hay administrador' );
}

/* ── Fixture ─────────────────────────────────────────────────────────────── */

$sufijo = wp_generate_password( 6, false );
$users  = array();

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Alcance ' . $sufijo, 'regime' => 'sierra' ) );
$inst = (int) $wpdb->insert_id;

$wpdb->insert( $p . 'periods', array( 'institution_id' => $inst, 'name' => '2026-2027', 'regime' => 'sierra', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01', 'is_active' => 1 ) );
$period = (int) $wpdb->insert_id;

$wpdb->insert( $p . 'trimesters', array( 'period_id' => $period, 'number' => 1, 'start_date' => '2026-09-01', 'end_date' => '2026-12-01' ) );
$tri = (int) $wpdb->insert_id;

$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'superior', 'name' => 'Octavo', 'paralelo' => 'A' ) );
$grado = (int) $wpdb->insert_id;

$wpdb->insert( $p . 'subjects', array( 'institution_id' => $inst, 'name' => 'Propia ' . $sufijo ) );
$mia = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'subjects', array( 'institution_id' => $inst, 'name' => 'Ajena ' . $sufijo ) );
$ajena = (int) $wpdb->insert_id;

$componente = array();
foreach ( array( $mia, $ajena ) as $sub ) {
	$wpdb->insert( $p . 'grade_components', array( 'subject_id' => $sub, 'trimester_id' => $tri, 'parcial_num' => 1, 'name' => 'Lecciones', 'weight' => 1 ) );
	$componente[ $sub ] = (int) $wpdb->insert_id;
}

$u_doc   = wp_insert_user( array( 'user_login' => 'doc_alc_' . $sufijo, 'user_pass' => wp_generate_password(), 'role' => 'edu_docente' ) );
$users[] = $u_doc;
$wpdb->insert( $p . 'teachers', array( 'user_id' => $u_doc ) );
$teacher = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'teacher_assignments', array( 'teacher_id' => $teacher, 'grade_id' => $grado, 'subject_id' => $mia, 'period_id' => $period, 'is_active' => 1 ) );

$u_est   = wp_insert_user( array( 'user_login' => 'est_alc_' . $sufijo, 'user_pass' => wp_generate_password(), 'role' => 'edu_estudiante' ) );
$users[] = $u_est;
$wpdb->insert( $p . 'students', array( 'user_id' => $u_est, 'grade_id' => $grado, 'status' => 'active' ) );
$est = (int) $wpdb->insert_id;

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $period, $tri, $grado, $mia, $ajena, $teacher, $est, $users ) {
		$wpdb->delete( $p . 'grades_log', array( 'student_id' => $est ) );
		$wpdb->delete( $p . 'parcial_scores', array( 'student_id' => $est ) );
		$wpdb->delete( $p . 'trimester_scores', array( 'student_id' => $est ) );
		$wpdb->delete( $p . 'students', array( 'id' => $est ) );
		$wpdb->delete( $p . 'teacher_assignments', array( 'teacher_id' => $teacher ) );
		$wpdb->delete( $p . 'teachers', array( 'id' => $teacher ) );
		$wpdb->delete( $p . 'grade_components', array( 'trimester_id' => $tri ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}audit WHERE entity_type IN ('trimester_score','grade') AND entity_id = %d", $est ) );
		$wpdb->delete( $p . 'subjects', array( 'id' => $mia ) );
		$wpdb->delete( $p . 'subjects', array( 'id' => $ajena ) );
		$wpdb->delete( $p . 'grades', array( 'id' => $grado ) );
		$wpdb->delete( $p . 'trimesters', array( 'id' => $tri ) );
		$wpdb->delete( $p . 'periods', array( 'id' => $period ) );
		$wpdb->delete( $p . 'institutions', array( 'id' => $inst ) );
		foreach ( $users as $uid ) {
			wp_delete_user( $uid );
		}
	}
);

$grilla = function ( $subject ) use ( $grado, $tri, $est, $componente ) {
	return Edu_Score_Service::save_batch( array(
		'grade_id'     => $grado,
		'subject_id'   => $subject,
		'trimester_id' => $tri,
		'parcial_num'  => 1,
		'scores'       => array( array( 'student_id' => $est, 'component_id' => $componente[ $subject ], 'score' => '8' ) ),
	) );
};

$examen = function ( $subject ) use ( $grado, $tri, $est ) {
	return Edu_Trimester_Score_Service::save_exam( array(
		'grade_id'     => $grado,
		'subject_id'   => $subject,
		'trimester_id' => $tri,
		'students'     => array( array( 'student_id' => $est, 'exam' => '9', 'proyecto' => '8' ) ),
	) );
};

/* ── Docente ─────────────────────────────────────────────────────────────── */

edu_test_case( 'Docente: su materia sí, la ajena no' );

edu_test_as( $u_doc, $inst );

$r = $grilla( $mia );
edu_assert( 'grilla en su materia guarda', ! is_wp_error( $r ) && 1 === $r['saved'], is_wp_error( $r ) ? $r->get_error_code() : '' );
edu_assert_error( 'grilla en materia ajena se rechaza', $grilla( $ajena ), 'out_of_scope' );

$r = $examen( $mia );
edu_assert( 'examen en su materia guarda', ! is_wp_error( $r ) && 1 === $r['saved'], is_wp_error( $r ) ? $r->get_error_code() : '' );
edu_assert_error( 'examen en materia ajena se rechaza', $examen( $ajena ), 'out_of_scope' );

edu_assert(
	'la materia ajena quedó sin notas',
	0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}grades_log WHERE student_id = %d AND component_id = %d", $est, $componente[ $ajena ] ) )
	&& 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}trimester_scores WHERE student_id = %d AND subject_id = %d", $est, $ajena ) )
);

/* ── Rector / administrador ─────────────────────────────────────────────── */

edu_test_case( 'Administrador: toda la institución' );

edu_test_as( $admin, $inst );
edu_assert_ok( 'grilla en cualquier materia', $grilla( $ajena ) );
edu_assert_ok( 'examen en cualquier materia', $examen( $ajena ) );

edu_test_finish();
