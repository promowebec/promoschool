<?php
/**
 * Portal docente en la app: lo que faltaba frente al portal viejo.
 *
 *   1. Inicio: próximas entregas y alertas (faltas y parciales bajos, solo
 *      de sus materias).
 *   2. Entregas: con `include_pending`, también quién no entregó.
 *   3. Asistencia: resumen del mes y toma por materia, solo en las suyas.
 *   4. Comunicados: avisa cuando el WhatsApp pedido no sale.
 *
 * Crea su propio colegio y lo borra al terminar.
 *
 * @package SistemaEducativo
 */

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

edu_test_case( 'Docente: paridad con el portal' );

global $wpdb;
$p = $wpdb->prefix . 'edu_';

/* ── Fixture ─────────────────────────────────────────────────────────────── */

$sufijo = wp_generate_password( 6, false );
$users  = array();
$ests   = array();

$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Paridad ' . $sufijo, 'regime' => 'sierra' ) );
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

$u_doc   = wp_insert_user( array( 'user_login' => 'doc_par_' . $sufijo, 'user_pass' => wp_generate_password(), 'role' => 'edu_docente' ) );
$users[] = $u_doc;
$wpdb->insert( $p . 'teachers', array( 'user_id' => $u_doc ) );
$teacher = (int) $wpdb->insert_id;
$wpdb->insert( $p . 'teacher_assignments', array( 'teacher_id' => $teacher, 'grade_id' => $grado, 'subject_id' => $mia, 'period_id' => $period, 'is_active' => 1 ) );

$estudiante = function ( $n ) use ( $wpdb, $p, $grado, $sufijo, &$users, &$ests ) {
	$uid     = wp_insert_user( array( 'user_login' => 'est_par_' . $n . '_' . $sufijo, 'user_pass' => wp_generate_password(), 'role' => 'edu_estudiante', 'first_name' => 'Estudiante', 'last_name' => 'Prueba ' . $n ) );
	$users[] = $uid;
	$wpdb->insert( $p . 'students', array( 'user_id' => $uid, 'grade_id' => $grado, 'status' => 'active' ) );
	$ests[] = (int) $wpdb->insert_id;
	return array( $uid, (int) $wpdb->insert_id );
};

list( $u_a, $est_a ) = $estudiante( 'A' );
list( $u_b, $est_b ) = $estudiante( 'B' );

$wpdb->insert( $p . 'assignments', array( 'teacher_id' => $teacher, 'grade_id' => $grado, 'subject_id' => $mia, 'trimester_id' => $tri, 'parcial_num' => 1, 'type' => 'tarea', 'title' => 'Tarea próxima', 'max_score' => 10, 'status' => 'published', 'due_date' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ) ) );
$tarea = (int) $wpdb->insert_id;

$ann_ids    = array();
$wa_previo  = get_option( 'edu_wa_provider', false );

edu_test_cleanup(
	function () use ( $wpdb, $p, $inst, $period, $tri, $grado, $mia, $ajena, $teacher, $tarea, $wa_previo, &$users, &$ests, &$ann_ids ) {
		$in = static fn( $a ) => implode( ',', array_map( 'intval', $a ?: array( 0 ) ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listas de IDs pasadas por intval.
		$wpdb->query( "DELETE FROM {$p}announcement_recipients WHERE announcement_id IN (" . $in( $ann_ids ) . ')' );
		$wpdb->query( "DELETE FROM {$p}announcements WHERE id IN (" . $in( $ann_ids ) . ')' );
		$wpdb->query( "DELETE FROM {$p}attendance WHERE student_id IN (" . $in( $ests ) . ')' );
		$wpdb->query( "DELETE FROM {$p}parcial_scores WHERE student_id IN (" . $in( $ests ) . ')' );
		$wpdb->query( "DELETE FROM {$p}submissions WHERE assignment_id = " . (int) $tarea );
		$wpdb->query( "DELETE FROM {$p}assignments WHERE id = " . (int) $tarea );
		$wpdb->query( "DELETE FROM {$p}audit WHERE entity_type IN ('attendance','submission','announcement') AND user_id IN (" . $in( $users ) . ')' );
		$wpdb->query( "DELETE FROM {$p}students WHERE id IN (" . $in( $ests ) . ')' );
		$wpdb->query( "DELETE FROM {$p}teacher_assignments WHERE teacher_id = " . (int) $teacher );
		$wpdb->query( "DELETE FROM {$p}teachers WHERE id = " . (int) $teacher );
		$wpdb->query( "DELETE FROM {$p}subjects WHERE id IN (" . (int) $mia . ',' . (int) $ajena . ')' );
		$wpdb->query( "DELETE FROM {$p}grades WHERE id = " . (int) $grado );
		$wpdb->query( "DELETE FROM {$p}trimesters WHERE id = " . (int) $tri );
		$wpdb->query( "DELETE FROM {$p}periods WHERE id = " . (int) $period );
		$wpdb->query( "DELETE FROM {$p}institutions WHERE id = " . (int) $inst );
		// phpcs:enable
		foreach ( $users as $uid ) {
			wp_delete_user( $uid );
		}
		false === $wa_previo ? delete_option( 'edu_wa_provider' ) : update_option( 'edu_wa_provider', $wa_previo );
	}
);

$hoy = current_time( 'Y-m-d' );

/* ── 1. Inicio ───────────────────────────────────────────────────────────── */

// Tres faltas de A en la semana, un parcial bajo de B en su materia y otro en la ajena.
foreach ( array( 1, 2, 3 ) as $d ) {
	$wpdb->insert( $p . 'attendance', array( 'student_id' => $est_a, 'teacher_id' => $teacher, 'date' => gmdate( 'Y-m-d', strtotime( $hoy ) - $d * DAY_IN_SECONDS ), 'status' => 'falta_injustificada' ) );
}
$wpdb->insert( $p . 'parcial_scores', array( 'student_id' => $est_b, 'subject_id' => $mia, 'trimester_id' => $tri, 'parcial_num' => 1, 'computed_score' => 4.20 ) );
$wpdb->insert( $p . 'parcial_scores', array( 'student_id' => $est_a, 'subject_id' => $ajena, 'trimester_id' => $tri, 'parcial_num' => 1, 'computed_score' => 2.00 ) );

edu_test_as( $u_doc, $inst );
$panel = Edu_Report_Service::dashboard_docente();
edu_assert_ok( 'el inicio del docente responde', $panel );

$proximas = is_wp_error( $panel ) ? array() : $panel['proximas'];
edu_assert( 'trae la tarea que vence pronto', 1 === count( $proximas ) && $tarea === $proximas[0]['assignment_id'], (string) count( $proximas ) );

$alertas = is_wp_error( $panel ) ? array() : $panel['alertas'];
$tipos   = array();
foreach ( $alertas as $a ) {
	$tipos[ $a['tipo'] . ':' . $a['student_id'] ] = $a['detalle'];
}
edu_assert( 'alerta de faltas del estudiante A', isset( $tipos[ 'faltas:' . $est_a ] ), implode( ' | ', array_keys( $tipos ) ) );
edu_assert( 'alerta de parcial bajo en su materia (B)', isset( $tipos[ 'nota_baja:' . $est_b ] ) );
edu_assert( 'sin alerta por la materia que no dicta', ! isset( $tipos[ 'nota_baja:' . $est_a ] ) );

/* ── 2. Entregas con quién no entregó ────────────────────────────────────── */

edu_test_as( $u_a, $inst );
edu_assert_ok( 'A entrega la tarea', Edu_Submission_Service::submit( array( 'assignment_id' => $tarea, 'comment' => 'mi trabajo', 'files' => array() ) ) );

edu_test_as( $u_doc, $inst );
$solo = Edu_Activity_Service::submissions( $tarea );
$todo = Edu_Activity_Service::submissions( $tarea, array( 'include_pending' => true ) );
edu_assert( 'sin el parámetro, solo las entregas', ! is_wp_error( $solo ) && 1 === count( $solo ) );

$fila_b = null;
foreach ( (array) $todo as $f ) {
	if ( $est_b === $f['student_id'] ) {
		$fila_b = $f;
	}
}
edu_assert( 'con include_pending, el grado completo', ! is_wp_error( $todo ) && 2 === count( $todo ), is_wp_error( $todo ) ? '' : (string) count( $todo ) );
edu_assert( 'B aparece sin entregar y sin id', $fila_b && null === $fila_b['id'] && 'not_submitted' === $fila_b['status'] );
edu_assert( 'la entrega de A trae su comentario', 'mi trabajo' === ( $solo[0]['comment'] ?? '' ) );

edu_test_as( $u_a, $inst );
$propia = Edu_Activity_Service::submissions( $tarea, array( 'include_pending' => true ) );
edu_assert( 'el estudiante no ve a los compañeros que faltan', ! is_wp_error( $propia ) && 1 === count( $propia ) && $est_a === $propia[0]['student_id'] );

/* ── 3. Asistencia ───────────────────────────────────────────────────────── */

edu_test_as( $u_doc, $inst );
$lista = Edu_Activity_Service::attendance( array( 'grade_id' => $grado, 'date' => $hoy ) );
$mes_a = null;
foreach ( ( is_wp_error( $lista ) ? array() : $lista['items'] ) as $i ) {
	if ( $est_a === $i['student_id'] ) {
		$mes_a = $i['month'];
	}
}
// Las faltas pueden caer en el mes anterior si hoy es 1, 2 o 3.
$en_mes = count( array_filter( array( 1, 2, 3 ), static fn( $d ) => gmdate( 'Y-m', strtotime( $hoy ) - $d * DAY_IN_SECONDS ) === substr( $hoy, 0, 7 ) ) );
edu_assert( 'el resumen del mes cuenta las faltas', $mes_a && $en_mes === $mes_a['falta_injustificada'], $mes_a ? (string) $mes_a['falta_injustificada'] : 'sin fila' );
edu_assert( 'y calcula el porcentaje en el servidor', $mes_a && ( $en_mes ? 0 === $mes_a['porcentaje'] : null === $mes_a['porcentaje'] ) );

$tomar = fn( $subject ) => Edu_Attendance_Service::save( array(
	'grade_id'   => $grado,
	'subject_id' => $subject,
	'date'       => $hoy,
	'students'   => array(
		array( 'student_id' => $est_a, 'status' => 'presente' ),
		array( 'student_id' => $est_b, 'status' => 'atraso' ),
	),
) );

edu_assert_error( 'no toma asistencia de una materia que no dicta', $tomar( $ajena ), 'out_of_scope' );
edu_assert_ok( 'sí de la suya', $tomar( $mia ) );

$por_materia = Edu_Activity_Service::attendance( array( 'grade_id' => $grado, 'date' => $hoy, 'subject_id' => $mia ) );
$general     = Edu_Activity_Service::attendance( array( 'grade_id' => $grado, 'date' => $hoy ) );
$mes_b_mat   = null;
$mes_b_gen   = null;
foreach ( ( is_wp_error( $por_materia ) ? array() : $por_materia['items'] ) as $i ) {
	if ( $est_b === $i['student_id'] ) {
		$mes_b_mat = $i['month'];
	}
}
foreach ( ( is_wp_error( $general ) ? array() : $general['items'] ) as $i ) {
	if ( $est_b === $i['student_id'] ) {
		$mes_b_gen = $i['month'];
	}
}
edu_assert( 'el resumen por materia ve el atraso', $mes_b_mat && 1 === $mes_b_mat['atraso'] && 100 === $mes_b_mat['porcentaje'] );
edu_assert( 'el general no lo mezcla', $mes_b_gen && 0 === $mes_b_gen['atraso'] );

/* ── 4. Comunicados ──────────────────────────────────────────────────────── */

update_option( 'edu_wa_provider', 'disabled' );
$r = Edu_Announcement_Service::send(
	array(
		'scope'             => 'grade',
		'target_grade_id'   => $grado,
		'target_student_id' => 0,
		'title'             => '[Propia] Aviso de prueba',
		'body'              => 'Texto',
		'send_email'        => false,
		'send_whatsapp'     => true,
	)
);
if ( ! is_wp_error( $r ) ) {
	$ann_ids[] = (int) $r['id'];
}
edu_assert( 'avisa que el WhatsApp pedido no salió', ! is_wp_error( $r ) && true === $r['whatsapp_omitted'], is_wp_error( $r ) ? $r->get_error_code() : '' );

edu_test_finish();
