<?php
/**
 * Portal rector: «Carga de notas por docente».
 *
 * La consulta filtraba por `teachers.institution_id`, columna que no existe
 * (trampa conocida del esquema): MySQL devolvía error y el bloque no salía
 * nunca. Ahora el docente es de la institución por sus asignaciones activas,
 * y solo cuentan las notas de los componentes de esas asignaciones.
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
$ids    = array( 'inst' => array(), 'period' => array(), 'tri' => array(), 'grado' => array(), 'sub' => array(), 'teacher' => array(), 'est' => array(), 'user' => array() );

$colegio = function () use ( $wpdb, $p, $sufijo, &$ids ) {
	$wpdb->insert( $p . 'institutions', array( 'name' => 'Colegio Carga ' . $sufijo, 'regime' => 'sierra' ) );
	$inst = (int) $wpdb->insert_id;
	$wpdb->insert( $p . 'periods', array( 'institution_id' => $inst, 'name' => '2026-2027', 'regime' => 'sierra', 'start_date' => '2026-09-01', 'end_date' => '2027-07-01', 'is_active' => 1 ) );
	$period = (int) $wpdb->insert_id;
	$wpdb->insert( $p . 'trimesters', array( 'period_id' => $period, 'number' => 1, 'start_date' => '2026-09-01', 'end_date' => '2026-12-01' ) );
	$tri = (int) $wpdb->insert_id;
	$wpdb->insert( $p . 'grades', array( 'institution_id' => $inst, 'level' => 'basica', 'sub_level' => 'superior', 'name' => 'Octavo', 'paralelo' => 'A' ) );
	$grado = (int) $wpdb->insert_id;
	$ids['inst'][]   = $inst;
	$ids['period'][] = $period;
	$ids['tri'][]    = $tri;
	$ids['grado'][]  = $grado;
	return compact( 'inst', 'period', 'tri', 'grado' );
};

$materia = function ( $inst, $tri, $componentes ) use ( $wpdb, $p, $sufijo, &$ids ) {
	$wpdb->insert( $p . 'subjects', array( 'institution_id' => $inst, 'name' => 'Materia ' . count( $ids['sub'] ) . ' ' . $sufijo ) );
	$sub          = (int) $wpdb->insert_id;
	$ids['sub'][] = $sub;
	$comps        = array();
	for ( $i = 1; $i <= $componentes; $i++ ) {
		$wpdb->insert( $p . 'grade_components', array( 'subject_id' => $sub, 'trimester_id' => $tri, 'parcial_num' => 1, 'name' => 'Comp ' . $i, 'weight' => 1 ) );
		$comps[] = (int) $wpdb->insert_id;
	}
	return array( $sub, $comps );
};

$docente = function ( $nombre ) use ( $wpdb, $p, $sufijo, &$ids ) {
	$uid = wp_insert_user( array( 'user_login' => 'doc_carga_' . count( $ids['user'] ) . '_' . $sufijo, 'user_pass' => wp_generate_password(), 'role' => 'edu_docente', 'display_name' => $nombre . ' ' . $sufijo ) );
	$ids['user'][] = $uid;
	$wpdb->insert( $p . 'teachers', array( 'user_id' => $uid ) );
	$tid              = (int) $wpdb->insert_id;
	$ids['teacher'][] = $tid;
	return array( $uid, $tid );
};

$asignar = function ( $tid, $c, $sub, $activa = 1 ) use ( $wpdb, $p ) {
	$wpdb->insert( $p . 'teacher_assignments', array( 'teacher_id' => $tid, 'grade_id' => $c['grado'], 'subject_id' => $sub, 'period_id' => $c['period'], 'is_active' => $activa ) );
};

$estudiante = function ( $grado ) use ( $wpdb, $p, $sufijo, &$ids ) {
	$uid = wp_insert_user( array( 'user_login' => 'est_carga_' . count( $ids['user'] ) . '_' . $sufijo, 'user_pass' => wp_generate_password(), 'role' => 'edu_estudiante' ) );
	$ids['user'][] = $uid;
	$wpdb->insert( $p . 'students', array( 'user_id' => $uid, 'grade_id' => $grado, 'status' => 'active' ) );
	$ids['est'][] = (int) $wpdb->insert_id;
	return (int) $wpdb->insert_id;
};

$nota = function ( $est, $comp, $por ) use ( $wpdb, $p ) {
	$wpdb->insert( $p . 'grades_log', array( 'student_id' => $est, 'component_id' => $comp, 'score' => 8, 'registered_by' => $por ) );
};

edu_test_cleanup(
	function () use ( $wpdb, $p, &$ids ) {
		$in = static fn( $a ) => implode( ',', array_map( 'intval', $a ?: array( 0 ) ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- listas de IDs pasadas por intval.
		$wpdb->query( "DELETE FROM {$p}grades_log WHERE student_id IN (" . $in( $ids['est'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}students WHERE id IN (" . $in( $ids['est'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}teacher_assignments WHERE teacher_id IN (" . $in( $ids['teacher'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}teachers WHERE id IN (" . $in( $ids['teacher'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}grade_components WHERE trimester_id IN (" . $in( $ids['tri'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}subjects WHERE id IN (" . $in( $ids['sub'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}grades WHERE id IN (" . $in( $ids['grado'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}trimesters WHERE id IN (" . $in( $ids['tri'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}periods WHERE id IN (" . $in( $ids['period'] ) . ')' );
		$wpdb->query( "DELETE FROM {$p}institutions WHERE id IN (" . $in( $ids['inst'] ) . ')' );
		// phpcs:enable
		foreach ( $ids['user'] as $uid ) {
			wp_delete_user( $uid );
		}
	}
);

$a = $colegio();
$b = $colegio();

list( $mate, $c_mate )   = $materia( $a['inst'], $a['tri'], 3 );
list( $otra, $c_otra )   = $materia( $a['inst'], $a['tri'], 2 );
list( $mate_b, $c_b )    = $materia( $b['inst'], $b['tri'], 2 );

list( $u_activo, $t_activo ) = $docente( 'Docente Activo' );
list( $u_sin, $t_sin )       = $docente( 'Docente SinNotas' );
list( $u_ajeno, $t_ajeno )   = $docente( 'Docente OtroColegio' );
list( $u_baja, $t_baja )     = $docente( 'Docente DeBaja' );

$asignar( $t_activo, $a, $mate );
$asignar( $t_sin, $a, $otra );
$asignar( $t_ajeno, $b, $mate_b );
$asignar( $t_baja, $a, $otra, 0 );

$est_a = $estudiante( $a['grado'] );
$est_b = $estudiante( $b['grado'] );

// Activo: 2 de sus 3 componentes, uno con dos notas; más una nota en una
// materia que no dicta, que no debe contar.
$nota( $est_a, $c_mate[0], $u_activo );
$nota( $est_a, $c_mate[0], $u_activo );
$nota( $est_a, $c_mate[1], $u_activo );
$nota( $est_a, $c_otra[0], $u_activo );
// El docente del otro colegio carga en el suyo.
$nota( $est_b, $c_b[0], $u_ajeno );
// Una nota del rector en un componente del docente sin notas no es suya.
$nota( $est_a, $c_otra[1], $admin );

/* ── Portal ──────────────────────────────────────────────────────────────── */

edu_test_case( 'Portal rector: carga de notas por docente' );

edu_test_as( $admin, $a['inst'] );
$_GET['edu_tab'] = 'inicio';

$wpdb->suppress_errors( true );
$wpdb->last_error = '';
$html             = do_shortcode( '[edu_portal_rector]' );
$error            = $wpdb->last_error;
$wpdb->suppress_errors( false );
unset( $_GET['edu_tab'] );

edu_assert( 'el portal renderiza sin error de SQL', '' === $error, $error );
edu_assert( 'aparece el bloque', false !== strpos( $html, '<h3>Carga de notas por docente</h3>' ) );

// Fila de la tabla: nombre, componentes cargados y estado.
$fila = static function ( $nombre ) use ( $html, $sufijo ) {
	if ( ! preg_match( '#<td>' . preg_quote( esc_html( $nombre . ' ' . $sufijo ), '#' ) . '</td>\s*<td class="center">(\d+)</td>\s*<td>(.*?)</td>#s', $html, $m ) ) {
		return null;
	}
	return array( (int) $m[1], trim( wp_strip_all_tags( $m[2] ) ) );
};

$f = $fila( 'Docente Activo' );
edu_assert( 'activo: 2 componentes (no cuenta la materia que no dicta)', $f && 2 === $f[0], $f ? (string) $f[0] : 'no aparece' );
edu_assert( 'activo: estado «Activo»', $f && false !== strpos( $f[1], 'Activo' ) );

$f = $fila( 'Docente SinNotas' );
edu_assert( 'sin notas: aparece con 0 (la nota del rector no es suya)', $f && 0 === $f[0], $f ? (string) $f[0] : 'no aparece' );
edu_assert( 'sin notas: estado «Sin notas»', $f && false !== strpos( $f[1], 'Sin notas' ) );

edu_assert( 'el docente de otro colegio no aparece', null === $fila( 'Docente OtroColegio' ) );
edu_assert( 'el docente con asignación inactiva no aparece', null === $fila( 'Docente DeBaja' ) );

edu_test_finish();
