<?php
/**
 * El plugin arranca y registra lo que dice registrar.
 *
 * Es la prueba más barata y la que más veces ha valido la pena: detecta un
 * `require_once` que falta, una clase renombrada o una ruta que dejó de
 * registrarse, que son los errores que rompen el sitio entero.
 *
 * @package SistemaEducativo
 */

require __DIR__ . '/bootstrap.php';

edu_test_case( 'Arranque del plugin' );

edu_assert( 'el plugin carga', defined( 'EDU_VERSION' ), 'v' . ( defined( 'EDU_VERSION' ) ? EDU_VERSION : '?' ) );

// El esquema en la base debe ir al día con el código: si no, `maybe_migrate()`
// no ha corrido y las consultas van contra columnas que no existen.
edu_assert(
	'edu_db_version coincide con EDU_DB_VERSION',
	get_option( 'edu_db_version' ) === EDU_DB_VERSION,
	get_option( 'edu_db_version' ) . ' vs ' . EDU_DB_VERSION
);

/* ── Clases que tienen que existir ───────────────────────────────────────── */

$clases = array(
	'Edu_Service',
	'Edu_Context',
	'Edu_Audit',
	'Edu_Modules',
	'Edu_Spa',
	'Edu_Gradebook_Service',
	'Edu_Score_Service',
	'Edu_Submission_Service',
	'Edu_Payment_Service',
	'Edu_Report_Service',
	'Edu_Attendance_Service',
	'Edu_Announcement_Service',
	'Edu_Assignment_Service',
	'Edu_File_Service',
	'Edu_Api',
	'Edu_Api_Write_Routes',
	'Edu_Api_Report_Routes',
	'Edu_Grade_Calculator',
	'Edu_Qualitativa_Helper',
);

$faltan = array_values( array_filter( $clases, static fn( $c ) => ! class_exists( $c ) ) );
edu_assert( count( $clases ) . ' clases clave existen', ! $faltan, $faltan ? 'faltan: ' . implode( ', ', $faltan ) : '' );

/* ── Shortcodes ──────────────────────────────────────────────────────────── */

$shortcodes = array( 'edu_app', 'edu_portal_rector', 'edu_portal_docente', 'edu_portal_estudiante', 'edu_portal_padre' );
$sin        = array_values( array_filter( $shortcodes, static fn( $s ) => ! shortcode_exists( $s ) ) );
edu_assert( 'los 5 shortcodes se registran', ! $sin, $sin ? 'faltan: ' . implode( ', ', $sin ) : '' );

/* ── Rutas REST ──────────────────────────────────────────────────────────── */

do_action( 'rest_api_init' );
$rutas = array_keys( rest_get_server()->get_routes() );
$edu   = array_filter( $rutas, static fn( $r ) => 0 === strpos( $r, '/edu/v1' ) );

// El índice del namespace cuenta como una entrada más de las rutas propias.
edu_assert( 'edu/v1 registra sus rutas', count( $edu ) > 50, count( $edu ) . ' patrones' );

$imprescindibles = array(
	'/edu/v1/gradebook',
	'/edu/v1/gradebook/scores',
	'/edu/v1/students/(?P<id>\d+)/scores',
	'/edu/v1/students/(?P<id>\d+)/component-breakdown',
	'/edu/v1/assignments/(?P<id>\d+)/submissions',
	'/edu/v1/submissions/(?P<id>\d+)/grade',
	'/edu/v1/submissions/(?P<id>\d+)/return',
	'/edu/v1/files/(?P<id>\d+)/link',
);

$sin_ruta = array_values( array_filter( $imprescindibles, static fn( $r ) => ! in_array( $r, $rutas, true ) ) );
edu_assert( 'las rutas críticas están', ! $sin_ruta, $sin_ruta ? 'faltan: ' . implode( ' ', $sin_ruta ) : '' );

/* ── Handlers de wp-admin ────────────────────────────────────────────────── */

/*
 * Cada formulario del backend cuelga de un `admin_post_*`. Si un método se movió
 * a un servicio y el hook se quedó apuntando al viejo, la pantalla revienta al
 * guardar — y eso no se ve hasta que alguien intenta usarla.
 */
global $wp_filter;
$total = 0;
$rotos = array();

foreach ( $wp_filter as $hook => $obj ) {
	if ( 0 !== strpos( $hook, 'admin_post' ) ) {
		continue;
	}

	foreach ( $obj->callbacks as $cbs ) {
		foreach ( $cbs as $cb ) {
			$fn = $cb['function'];

			if ( ! is_array( $fn ) || ! is_string( $fn[0] ) || 0 !== strpos( $fn[0], 'Edu_' ) ) {
				continue;
			}

			$total++;

			if ( ! class_exists( $fn[0] ) || ! method_exists( $fn[0], $fn[1] ) || ! is_callable( $fn ) ) {
				$rotos[] = "$hook → {$fn[0]}::{$fn[1]}";
			}
		}
	}
}

edu_assert( "los $total handlers admin_post resuelven", ! $rotos, $rotos ? implode( ' | ', $rotos ) : '' );

/* ── Contrato de los servicios ───────────────────────────────────────────── */

/*
 * CLAUDE.md: los servicios exponen métodos `public static`. Un método de
 * instancia ahí es señal de que alguien se salió del patrón.
 */
$no_estaticos = array();
foreach ( glob( EDU_PLUGIN_DIR . 'includes/services/*.php' ) as $archivo ) {
	$clase = 'Edu_' . str_replace(
		' ',
		'_',
		ucwords( str_replace( '-', ' ', substr( basename( $archivo, '.php' ), strlen( 'class-edu-' ) ) ) )
	);

	if ( ! class_exists( $clase ) ) {
		continue;
	}

	$rc = new ReflectionClass( $clase );
	foreach ( $rc->getMethods( ReflectionMethod::IS_PUBLIC ) as $m ) {
		if ( $m->class === $clase && ! $m->isStatic() ) {
			$no_estaticos[] = "$clase::{$m->name}()";
		}
	}
}

edu_assert( 'los servicios solo exponen métodos estáticos', ! $no_estaticos, implode( ', ', $no_estaticos ) );

/* ── Carga bajo demanda ──────────────────────────────────────────────────── */

/*
 * Las clases se cargan por Edu_Autoloader::MAPA. Una clase nueva que no se
 * agregue al mapa no revienta hasta que alguien la usa, así que se busca aquí:
 * cada `class Edu_*` del plugin tiene que estar en el mapa, apuntando a su archivo.
 */
$en_disco = array();
foreach ( array( 'includes', 'modules', 'public', 'admin' ) as $carpeta ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( EDU_PLUGIN_DIR . $carpeta, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $archivo ) {
		if ( 'php' !== $archivo->getExtension() ) {
			continue;
		}
		if ( preg_match_all( '/^class (Edu_\w+)/m', file_get_contents( $archivo->getPathname() ), $m ) ) {
			$relativo = str_replace( '\\', '/', substr( $archivo->getPathname(), strlen( EDU_PLUGIN_DIR ) ) );
			foreach ( $m[1] as $clase ) {
				$en_disco[ $clase ] = ltrim( $relativo, '/' );
			}
		}
	}
}

$mal_mapeadas = array();
foreach ( $en_disco as $clase => $archivo ) {
	if ( 'Edu_Autoloader' !== $clase && ( Edu_Autoloader::MAPA[ $clase ] ?? null ) !== $archivo ) {
		$mal_mapeadas[] = "$clase ($archivo)";
	}
}
edu_assert( count( $en_disco ) . ' clases del plugin están en el mapa del autoloader', ! $mal_mapeadas, implode( ', ', $mal_mapeadas ) );

$sobran = array_diff_key( Edu_Autoloader::MAPA, $en_disco );
edu_assert( 'el mapa no apunta a archivos que no existen', ! $sobran, implode( ', ', array_keys( $sobran ) ) );

// Los shortcodes y los AJAX de los portales se registran con el nombre de la
// clase, sin cargarla: hay que comprobar que la clase y el método existen.
global $shortcode_tags;
$sc_rotos = array();
foreach ( $shortcode_tags as $tag => $fn ) {
	if ( is_array( $fn ) && is_string( $fn[0] ) && 0 === strpos( $fn[0], 'Edu_' ) && ! is_callable( $fn ) ) {
		$sc_rotos[] = "[$tag] → {$fn[0]}::{$fn[1]}";
	}
}
foreach ( array( 'wp_ajax_edu_get_subjects_for_grade', 'wp_ajax_edu_ack_announcement' ) as $hook ) {
	if ( ! has_action( $hook ) ) {
		$sc_rotos[] = "$hook sin registrar";
	}
}
edu_assert( 'los shortcodes y AJAX de los portales resuelven', ! $sc_rotos, implode( ' | ', $sc_rotos ) );

/* ── Módulos sin traducciones tempranas ──────────────────────────────────── */

// is_active() lee Edu_Modules::MODULOS; catalog() pone los textos. Si una
// lista crece y la otra no, el módulo nuevo quedaría sin interruptor o sin regla.
$cat = Edu_Modules::catalog();
edu_assert(
	'MODULOS y catalog() tienen los mismos módulos',
	array_keys( Edu_Modules::MODULOS ) === array_keys( $cat ),
	implode( ',', array_keys( Edu_Modules::MODULOS ) ) . ' vs ' . implode( ',', array_keys( $cat ) )
);
edu_assert( 'entregas sigue dependiendo de tareas', 'tareas' === ( $cat['entregas']['requiere'] ?? '' ) );

edu_test_finish();
