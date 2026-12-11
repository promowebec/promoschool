<?php
/**
 * Utilidades compartidas para importación masiva vía CSV.
 *
 * @package SistemaEducativo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Edu_Import_Helper {

	/** Separador detectado en el CSV abierto por abrir_csv(). */
	private static string $delimitador = ',';

	/** true cuando leer_fila() ya pasó por la sección «--- NOTAS ---» de la plantilla. */
	private static bool $fin_datos = false;

	/**
	 * Abre un CSV, quita el BOM UTF-8 si está presente y detecta el separador.
	 *
	 * Excel con configuración regional de Ecuador (y casi toda Latinoamérica)
	 * guarda el «CSV» separado por punto y coma, no por coma. Leído con coma,
	 * cada fila llega como una sola columna y el importador decía «faltan
	 * columnas» aunque el archivo tuviera el formato correcto.
	 *
	 * @return resource
	 */
	public static function abrir_csv( string $path ) {
		$h   = fopen( $path, 'r' );
		$bom = fread( $h, 3 );
		if ( "\xEF\xBB\xBF" !== $bom ) {
			rewind( $h );
		}

		self::$delimitador = ',';
		self::$fin_datos   = false;

		// Se decide con la primera línea que no sea comentario ni vacía (la cabecera).
		$inicio = ftell( $h );
		for ( $i = 0; $i < 50 && false !== ( $linea = fgets( $h ) ); $i++ ) {
			$linea = trim( $linea );
			if ( '' === $linea || str_starts_with( $linea, '#' ) || str_starts_with( $linea, '"#' ) ) {
				continue;
			}
			$conteos = array(
				','  => substr_count( $linea, ',' ),
				';'  => substr_count( $linea, ';' ),
				"\t" => substr_count( $linea, "\t" ),
			);
			arsort( $conteos );
			if ( reset( $conteos ) > 0 ) {
				self::$delimitador = (string) key( $conteos );
			}
			break;
		}
		fseek( $h, $inicio );

		return $h;
	}

	/**
	 * Lee la siguiente fila del CSV abierto con abrir_csv().
	 *
	 * - Usa el separador detectado.
	 * - Convierte a UTF-8 las celdas guardadas en Windows-1252 («CSV (delimitado
	 *   por comas)» de Excel en Windows): sin esto sanitize_text_field() vacía
	 *   cualquier nombre con tilde o eñe.
	 * - Termina en la sección «--- NOTAS ---» de la plantilla, cuyas filas no
	 *   son datos.
	 *
	 * @param resource $h
	 * @return array|false
	 */
	public static function leer_fila( $h ): array|false {
		if ( self::$fin_datos ) {
			return false;
		}
		$row = fgetcsv( $h, 0, self::$delimitador, '"', '\\' );
		if ( false === $row ) {
			return false;
		}
		foreach ( $row as $k => $v ) {
			$v = (string) $v;
			if ( '' !== $v && ! mb_check_encoding( $v, 'UTF-8' ) ) {
				$v = mb_convert_encoding( $v, 'UTF-8', 'Windows-1252' );
			}
			$row[ $k ] = $v;
		}
		if ( str_starts_with( strtoupper( trim( $row[0] ?? '' ) ), '--- NOTAS' ) ) {
			self::$fin_datos = true;
			return false;
		}
		return $row;
	}

	/**
	 * Devuelve true si la fila es un comentario, la cabecera, una línea de
	 * referencia o está vacía.
	 */
	public static function es_fila_meta( array $row ): bool {
		$f = trim( $row[0] ?? '' );
		return '' === $f
			|| str_starts_with( $f, '#' )
			|| str_starts_with( $f, '---' )
			|| 'cedula' === strtolower( $f );
	}

	/** Email provisional para una cuenta sin email propio. */
	public static function email_provisional( string $cedula ): string {
		return $cedula . '@nodisponible.edu.ec';
	}

	/** Roles de adulto: pueden quedarse con el email de la cuenta de un estudiante. */
	private const ROLES_ADULTO = array( 'edu_padre', 'edu_docente' );

	/** true si la cuenta es la de un estudiante (tiene ficha en wp_edu_students). */
	private static function es_cuenta_de_estudiante( int $user_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}edu_students WHERE user_id = %d",
			$user_id
		) );
	}

	/** true si la cuenta es la de un estudiante de esa institución. */
	private static function es_estudiante_de( int $user_id, int $institution_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			"SELECT s.id FROM {$wpdb->prefix}edu_students s
			 JOIN {$wpdb->prefix}edu_grades g ON g.id = s.grade_id
			 WHERE s.user_id = %d AND g.institution_id = %d",
			$user_id,
			$institution_id
		) );
	}

	/**
	 * Cuenta de la persona con esa cédula, sea cual sea su rol.
	 *
	 * Primero el usuario cuyo login es la cédula; si no, la cuenta registrada
	 * con esa cédula en docentes o representantes (uno dado de alta a mano tiene
	 * un login derivado del email). Se ignora una cuenta de estudiante: es el
	 * daño del importador anterior, que metía al adulto en la cuenta del hijo, y
	 * no es la cuenta de esa persona.
	 */
	public static function usuario_por_cedula( string $cedula ): ?WP_User {
		if ( '' === $cedula ) {
			return null;
		}

		$u = get_user_by( 'login', $cedula );
		if ( $u ) {
			return $u;
		}

		global $wpdb;
		foreach ( array( 'edu_teachers', 'edu_parents' ) as $tabla ) {
			$uid = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT user_id FROM {$wpdb->prefix}{$tabla} WHERE cedula = %s",
				$cedula
			) );
			if ( $uid && ! self::es_cuenta_de_estudiante( $uid ) ) {
				$u = get_userdata( $uid );
				if ( $u ) {
					return $u;
				}
			}
		}
		return null;
	}

	/**
	 * Cambia el email de una cuenta sin el aviso automático de WordPress.
	 *
	 * WordPress manda «tu email cambió» a la dirección anterior, que aquí es la
	 * del representante o docente: reimportar en un colegio grande mandaría un
	 * correo por estudiante, síncrono y sin sentido para quien lo recibe.
	 */
	public static function cambiar_email_sin_aviso( int $user_id, string $email ): int|WP_Error {
		add_filter( 'send_email_change_email', '__return_false' );
		$r = wp_update_user( array( 'ID' => $user_id, 'user_email' => $email ) );
		remove_filter( 'send_email_change_email', '__return_false' );
		return $r;
	}

	/**
	 * Quita el email a la cuenta de un estudiante de la institución para que lo
	 * use un adulto (docente o representante). El estudiante queda con un email
	 * provisional y sigue entrando con su cédula.
	 *
	 * Solo si el estudiante es de la institución activa: un colegio no le cambia
	 * la cuenta a un estudiante de otro.
	 *
	 * @return WP_User|null La cuenta que cedió el email (para devolvérselo si
	 *                      algo falla después), o null si no se tocó nada.
	 */
	public static function liberar_email_de_estudiante( string $email, int $institution_id, string $para ): ?WP_User {
		$u = $email ? get_user_by( 'email', $email ) : false;
		if ( ! $u || ! self::es_estudiante_de( (int) $u->ID, $institution_id ) ) {
			return null;
		}

		$r = self::cambiar_email_sin_aviso( (int) $u->ID, self::email_provisional( $u->user_login ) );
		if ( is_wp_error( $r ) ) {
			return null;
		}

		Edu_Audit::log( 'email_transferido', 'user', (int) $u->ID, null, array( 'a' => $para ) );
		return $u;
	}

	/**
	 * Resuelve la cuenta para el alta manual de un docente o representante.
	 *
	 * - La misma cédula → la cuenta de esa persona.
	 * - Email de un estudiante de la institución → se le quita y se crea la
	 *   cuenta del adulto con él.
	 * - Email de una cuenta sin roles del sistema → se reutiliza.
	 * - Email de otra persona del colegio y la cédula no coincide → error: dos
	 *   adultos (por ejemplo, los padres) no pueden compartir una cuenta.
	 * - Email de otra cuenta y sin cédula para comparar → se reutiliza, como
	 *   antes.
	 *
	 * @return array|WP_Error array( 'usuario' => WP_User|null, 'cedido' => WP_User|null ).
	 *                        usuario null = crear una cuenta nueva con ese email.
	 */
	public static function cuenta_para_alta_manual( string $cedula, string $email, int $institution_id, string $rol ): array|WP_Error {
		$propia = self::usuario_por_cedula( $cedula );
		if ( $propia ) {
			return array( 'usuario' => $propia, 'cedido' => null );
		}

		$por_email = get_user_by( 'email', $email );
		if ( ! $por_email ) {
			return array( 'usuario' => null, 'cedido' => null );
		}

		if ( self::es_cuenta_de_estudiante( (int) $por_email->ID ) ) {
			$cedido = self::liberar_email_de_estudiante( $email, $institution_id, $rol );
			if ( ! $cedido ) {
				return new WP_Error( 'email_otra_persona' );
			}
			return array( 'usuario' => null, 'cedido' => $cedido );
		}

		$roles_edu = array_filter( (array) $por_email->roles, static fn( $r ) => str_starts_with( $r, 'edu_' ) );
		if ( $roles_edu && '' !== $cedula ) {
			return new WP_Error( 'email_otra_persona' );
		}

		return array( 'usuario' => $por_email, 'cedido' => null );
	}

	/**
	 * Crea o reutiliza un WP user identificado por cédula.
	 *
	 * - user_login = cédula
	 * - user_pass  = cédula  (contraseña inicial; el usuario debe cambiarla)
	 * - Si la persona ya tiene cuenta (login = cédula, o su ficha de docente o
	 *   representante) → reutiliza y añade rol. Así el docente que además es
	 *   representante tiene una sola cuenta.
	 * - Si el email lo tiene una cuenta SIN roles del sistema (un usuario normal
	 *   del sitio) → reutiliza y añade rol.
	 * - Si el email lo tiene otra persona del colegio, NO se junta: hermanos y
	 *   representantes suelen compartir correo, y juntar las cuentas metía al
	 *   adulto dentro de la cuenta del hijo (y le cambiaba el nombre).
	 *   · Adulto (representante o docente) y el email es de un estudiante de la
	 *     institución → el email pasa al adulto (a él le llegan los comunicados)
	 *     y el estudiante queda con uno provisional; sigue entrando con su cédula.
	 *   · Cualquier otro caso → la cuenta nueva lleva un email provisional.
	 * - Si no existe → crea nuevo usuario.
	 *
	 * @param string|null $nota Qué se hizo con el email, para el informe.
	 * @return int|WP_Error  user_id en éxito, WP_Error en error.
	 */
	public static function crear_usuario(
		string $cedula,
		string $nombres,
		string $apellidos,
		string $email,
		string $rol,
		?string &$nota = null
	): int|WP_Error {
		$display = trim( $nombres . ' ' . $apellidos );
		$nota    = '';

		$existing = self::usuario_por_cedula( $cedula );
		if ( $existing ) {
			$existing->add_role( $rol );
			wp_update_user( array(
				'ID'           => $existing->ID,
				'first_name'   => $nombres,
				'last_name'    => $apellidos,
				'display_name' => $display,
			) );
			return $existing->ID;
		}

		$email_final = $email ?: self::email_provisional( $cedula );
		$cedido      = null; // Estudiante que cedió el email, por si hay que devolvérselo.

		if ( $email ) {
			$by_email = get_user_by( 'email', $email );
			if ( $by_email ) {
				$roles_edu = array_filter( (array) $by_email->roles, static fn( $r ) => str_starts_with( $r, 'edu_' ) );

				if ( empty( $roles_edu ) ) {
					Edu_People_Service::marcar_si_ajena( $by_email );
					$by_email->add_role( $rol );
					wp_update_user( array(
						'ID'           => $by_email->ID,
						'first_name'   => $nombres,
						'last_name'    => $apellidos,
						'display_name' => $display,
					) );
					return $by_email->ID;
				}

				if ( in_array( $rol, self::ROLES_ADULTO, true ) ) {
					$cedido = self::liberar_email_de_estudiante( $email, Edu_Context::current_institution_id(), $rol . ' ' . $cedula );
				}

				if ( $cedido ) {
					$nota = sprintf(
						/* translators: %s: login del estudiante */
						__( 'El email lo tenía el estudiante %s: ahora es de esta cuenta y el estudiante quedó con uno provisional.', 'sistema-educativo' ),
						$cedido->user_login
					);
				} else {
					$email_final = self::email_provisional( $cedula );
					/* translators: %s: login de la otra cuenta */
					$nota = sprintf( __( 'El email ya es de otra cuenta (%s): se asignó uno provisional.', 'sistema-educativo' ), $by_email->user_login );
				}
			}
		}

		$user_id = wp_insert_user( array(
			'user_login'   => $cedula,
			'user_pass'    => $cedula,
			'user_email'   => $email_final,
			'first_name'   => $nombres,
			'last_name'    => $apellidos,
			'display_name' => $display,
			'role'         => $rol,
		) );

		if ( is_wp_error( $user_id ) && $cedido ) {
			self::cambiar_email_sin_aviso( (int) $cedido->ID, $email );
			$nota = '';
		}

		return $user_id;
	}

	/**
	 * Reparación del importador anterior, que juntaba cuentas por email: si la
	 * ficha de un docente o representante apunta a la cuenta de un estudiante
	 * (con otra cédula), le da su cuenta propia, mueve la ficha y le quita el
	 * rol al estudiante. Vínculos y asignaciones no se tocan: cuelgan de la
	 * ficha, no del usuario.
	 *
	 * @param string $tabla 'teachers' o 'parents'.
	 * @return array|null|WP_Error null si no había nada que separar;
	 *                             array( 'user_id', 'estudiante' ) si se separó.
	 */
	public static function separar_de_estudiante( string $tabla, int $ficha_id, int $user_id_actual, string $cedula, string $nombres, string $apellidos, string $email, ?string &$nota = null ): array|null|WP_Error {
		global $wpdb;
		$nota = '';
		$rol  = 'teachers' === $tabla ? 'edu_docente' : 'edu_padre';

		$ced_estudiante = $wpdb->get_var( $wpdb->prepare(
			"SELECT cedula FROM {$wpdb->prefix}edu_students WHERE user_id = %d AND cedula <> %s",
			$user_id_actual,
			$cedula
		) );
		if ( ! $ced_estudiante ) {
			return null;
		}

		$nuevo_uid = self::crear_usuario( $cedula, $nombres, $apellidos, $email, $rol, $nota );
		if ( is_wp_error( $nuevo_uid ) ) {
			return $nuevo_uid;
		}
		if ( (int) $nuevo_uid === $user_id_actual ) {
			return new WP_Error( 'no_separado', '' );
		}

		update_user_meta( $nuevo_uid, 'edu_institution_id', Edu_Context::current_institution_id() );
		$wpdb->update( $wpdb->prefix . 'edu_' . $tabla, array( 'user_id' => (int) $nuevo_uid ), array( 'id' => $ficha_id ), array( '%d' ), array( '%d' ) );

		$cuenta_hijo = get_userdata( $user_id_actual );
		if ( $cuenta_hijo ) {
			$cuenta_hijo->remove_role( $rol );
		}
		Edu_Audit::log(
			'teachers' === $tabla ? 'import_separa_docente' : 'import_separa_representante',
			'teachers' === $tabla ? 'teacher' : 'parent',
			$ficha_id,
			array( 'user_id' => $user_id_actual ),
			array( 'user_id' => (int) $nuevo_uid )
		);

		return array( 'user_id' => (int) $nuevo_uid, 'estudiante' => $ced_estudiante );
	}

	/** Importaciones con informe descargable y la capability que exige cada una. */
	private const INFORMES = array(
		'students' => 'edu_view_all',
		'parents'  => 'edu_manage_parents',
		'teachers' => 'edu_view_all',
	);

	/**
	 * Anota en el informe qué pasó con una fila del CSV.
	 *
	 * @param array  $detalle Informe que se va llenando (por referencia).
	 * @param string $estado  importado · actualizado · omitido · error.
	 */
	public static function detalle( array &$detalle, int $fila, string $estado, string $cedula, string $nombre, string $motivo ): void {
		$detalle[] = array(
			'fila'   => $fila,
			'estado' => $estado,
			'cedula' => $cedula,
			'nombre' => $nombre,
			'motivo' => $motivo,
		);
	}

	/**
	 * Guarda el resultado de importación en un transient (60 s) para el aviso
	 * de la pantalla, y el informe fila por fila durante una hora para poder
	 * descargarlo después de recargar.
	 */
	public static function guardar_resultado( string $clave, array $data ): void {
		set_transient( 'edu_import_' . $clave . '_' . get_current_user_id(), $data, 60 );
		if ( isset( $data['detalle'] ) ) {
			set_transient(
				'edu_import_informe_' . $clave . '_' . get_current_user_id(),
				array(
					'fecha'   => current_time( 'mysql' ),
					'detalle' => $data['detalle'],
				),
				HOUR_IN_SECONDS
			);
		}
	}

	/** admin-post: descarga el informe de la última importación del usuario. */
	public static function handle_descargar_informe(): void {
		check_admin_referer( 'edu_import_informe' );

		$clave = sanitize_key( wp_unslash( $_POST['clave'] ?? '' ) );
		if ( ! isset( self::INFORMES[ $clave ] ) || ! Edu_Context::can( self::INFORMES[ $clave ] ) ) {
			wp_die( esc_html__( 'Sin permiso.', 'sistema-educativo' ) );
		}

		$informe = get_transient( 'edu_import_informe_' . $clave . '_' . get_current_user_id() );
		if ( ! is_array( $informe ) ) {
			wp_die( esc_html__( 'El informe ya no está disponible: se guarda una hora después de importar. Vuelve a importar el archivo; las filas ya registradas saldrán como omitidas.', 'sistema-educativo' ) );
		}

		$estados = self::etiquetas_estado();
		$archivo = 'informe-importacion-' . $clave . '-' . gmdate( 'Ymd-His', strtotime( $informe['fecha'] ) ) . '.csv';

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $archivo . '"' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );

		// Punto y coma: es el separador que Excel en español abre directo en columnas.
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( __( 'Fila', 'sistema-educativo' ), __( 'Estado', 'sistema-educativo' ), __( 'Cédula', 'sistema-educativo' ), __( 'Nombre', 'sistema-educativo' ), __( 'Detalle', 'sistema-educativo' ) ), ';' );
		foreach ( $informe['detalle'] as $d ) {
			fputcsv( $out, array( $d['fila'], $estados[ $d['estado'] ] ?? $d['estado'], $d['cedula'], $d['nombre'], $d['motivo'] ), ';' );
		}
		fclose( $out );
		exit;
	}

	/** Etiqueta visible de cada estado del informe. */
	private static function etiquetas_estado(): array {
		return array(
			'importado' => __( 'Importado', 'sistema-educativo' ),
			'actualizado' => __( 'Actualizado', 'sistema-educativo' ),
			'omitido'   => __( 'Omitido', 'sistema-educativo' ),
			'error'     => __( 'No importado', 'sistema-educativo' ),
		);
	}

	/** Recupera y borra el resultado de importación del transient. */
	public static function obtener_resultado( string $clave ): array|false {
		$key  = 'edu_import_' . $clave . '_' . get_current_user_id();
		$data = get_transient( $key );
		if ( false !== $data ) {
			delete_transient( $key );
		}
		return $data;
	}

	/**
	 * Renderiza el bloque de resultado de importación en una vista admin.
	 *
	 * @param string $clave Clave de la importación (students, parents, teachers):
	 *                      con ella se ofrece la descarga del informe.
	 */
	public static function render_resultado( array $res, string $entidad, string $clave = '' ): void {
		if ( ! empty( $res['error_fatal'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>'
				. '<strong>' . esc_html__( 'Error en importación:', 'sistema-educativo' ) . '</strong> '
				. esc_html( $res['error_fatal'] ) . '</p></div>';
			return;
		}

		$ins  = (int) ( $res['inserted']     ?? 0 );
		$ski  = (int) ( $res['skipped']      ?? 0 );
		$asig = (int) ( $res['asignaciones'] ?? 0 );
		$vinc = (int) ( $res['vinculados']   ?? 0 );
		$errs = $res['errors'] ?? array();

		$con_errores = ! empty( $errs ) || in_array( 'error', array_column( $res['detalle'] ?? array(), 'estado' ), true );
		echo '<div class="notice ' . ( $con_errores ? 'notice-warning' : 'notice-success' ) . ' is-dismissible"><p>'
			. '<strong>' . esc_html__( 'Importación completada.', 'sistema-educativo' ) . '</strong> ';

		/* translators: %1$d: número de registros, %2$s: entidad */
		printf( esc_html__( '%1$d %2$s importado(s).', 'sistema-educativo' ), $ins, esc_html( $entidad ) );

		if ( $asig ) {
			echo ' ' . sprintf( esc_html__( '%d asignación(es) académica(s) creada(s).', 'sistema-educativo' ), $asig );
		}
		if ( $vinc ) {
			echo ' ' . sprintf( esc_html__( '%d vínculo(s) padre-estudiante creado(s).', 'sistema-educativo' ), $vinc );
		}
		if ( $ski ) {
			echo ' ' . sprintf( esc_html__( '%d omitido(s) (duplicado o faltante).', 'sistema-educativo' ), $ski );
		}
		echo '</p>';

		if ( isset( $res['detalle'] ) ) {
			self::render_detalle( $res['detalle'], $clave );
			echo '</div>';
			return;
		}

		if ( ! empty( $errs ) ) {
			echo '<ul style="margin-top:4px;padding-left:20px;list-style:disc;">';
			foreach ( $errs as $e ) {
				echo '<li>' . esc_html( $e ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Informe fila por fila, agrupado por estado: primero lo que no se importó,
	 * que es lo que hay que corregir.
	 */
	private static function render_detalle( array $detalle, string $clave ): void {
		$grupos = array(
			'error'     => __( 'No importados — corregir y volver a subir', 'sistema-educativo' ),
			'actualizado' => __( 'Actualizados — ya estaban registrados, se corrigieron sus datos', 'sistema-educativo' ),
			'omitido'   => __( 'Omitidos — ya estaban registrados', 'sistema-educativo' ),
			'importado' => __( 'Importados', 'sistema-educativo' ),
		);

		foreach ( $grupos as $estado => $titulo ) {
			$filas = array_filter( $detalle, static fn( $d ) => $estado === $d['estado'] );
			if ( empty( $filas ) ) {
				continue;
			}
			echo '<details style="margin:6px 0;"' . ( 'error' === $estado ? ' open' : '' ) . '>';
			echo '<summary style="cursor:pointer;font-weight:600;">' . esc_html( $titulo ) . ' (' . count( $filas ) . ')</summary>';
			echo '<table class="widefat striped" style="margin:6px 0 10px;max-width:900px;"><thead><tr>'
				. '<th style="width:50px;">' . esc_html__( 'Fila', 'sistema-educativo' ) . '</th>'
				. '<th style="width:110px;">' . esc_html__( 'Cédula', 'sistema-educativo' ) . '</th>'
				. '<th>' . esc_html__( 'Nombre', 'sistema-educativo' ) . '</th>'
				. '<th>' . esc_html__( 'Detalle', 'sistema-educativo' ) . '</th>'
				. '</tr></thead><tbody>';
			foreach ( $filas as $d ) {
				echo '<tr><td>' . (int) $d['fila'] . '</td><td>' . esc_html( $d['cedula'] ) . '</td><td>'
					. esc_html( $d['nombre'] ) . '</td><td>' . esc_html( $d['motivo'] ) . '</td></tr>';
			}
			echo '</tbody></table></details>';
		}

		if ( '' !== $clave && isset( self::INFORMES[ $clave ] ) ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:8px 0 10px;">
				<?php wp_nonce_field( 'edu_import_informe' ); ?>
				<input type="hidden" name="action" value="edu_import_informe">
				<input type="hidden" name="clave" value="<?php echo esc_attr( $clave ); ?>">
				<button type="submit" class="button">⬇ <?php esc_html_e( 'Descargar informe (Excel / CSV)', 'sistema-educativo' ); ?></button>
				<span style="margin-left:8px;color:#666;font-size:12px;"><?php esc_html_e( 'Disponible durante una hora.', 'sistema-educativo' ); ?></span>
			</form>
			<?php
		}
	}

	/**
	 * Renderiza el panel colapsable de importación CSV reutilizable.
	 *
	 * @param string $titulo         Título del panel.
	 * @param string $nonce_template Nonce para descarga de plantilla.
	 * @param string $action_template  action de admin-post para plantilla.
	 * @param string $nonce_import   Nonce para importación.
	 * @param string $action_import  action de admin-post para importar.
	 * @param string $input_name     Name del <input type="file">.
	 * @param array  $columnas       [ [col, obligatorio, descripcion], ... ]
	 * @param array  $notas          Notas adicionales.
	 * @param array  $casillas       [ name => etiqueta ] casillas opcionales del formulario.
	 */
	public static function render_panel_importacion(
		string $titulo,
		string $nonce_template,
		string $action_template,
		string $nonce_import,
		string $action_import,
		string $input_name,
		array  $columnas,
		array  $notas = array(),
		array  $casillas = array()
	): void {
		$panel_id = 'edu-import-' . sanitize_key( $action_import );
		?>
		<div style="margin-top:28px;">
			<button type="button"
			        onclick="(function(b){var p=document.getElementById('<?php echo esc_js( $panel_id ); ?>');p.style.display=p.style.display==='none'?'block':'none';b.textContent=p.style.display==='none'?'▶ <?php echo esc_js( $titulo ); ?>':'▼ <?php echo esc_js( $titulo ); ?>';})(this)"
			        class="button"
			        style="font-size:13px;">
				▶ <?php echo esc_html( $titulo ); ?>
			</button>

			<div id="<?php echo esc_attr( $panel_id ); ?>" style="display:none;margin-top:16px;padding:20px 24px;background:#fff;border:1px solid #c3c4c7;border-radius:4px;max-width:760px;">

				<h3 style="margin-top:0;"><?php echo esc_html( $titulo ); ?></h3>

				<div style="background:#f6f7f7;border:1px solid #ddd;border-radius:4px;padding:14px 16px;margin-bottom:18px;font-size:13px;">
					<strong><?php esc_html_e( 'Formato requerido:', 'sistema-educativo' ); ?></strong>
					<table style="margin-top:10px;border-collapse:collapse;width:100%;">
						<thead>
							<tr style="background:#e0e0e0;">
								<th style="padding:5px 10px;border:1px solid #ccc;text-align:left;"><?php esc_html_e( 'Columna', 'sistema-educativo' ); ?></th>
								<th style="padding:5px 10px;border:1px solid #ccc;text-align:center;"><?php esc_html_e( 'Req.', 'sistema-educativo' ); ?></th>
								<th style="padding:5px 10px;border:1px solid #ccc;text-align:left;"><?php esc_html_e( 'Valores / Ejemplo', 'sistema-educativo' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $columnas as $i => $col ) : ?>
							<tr<?php echo $i % 2 ? ' style="background:#fafafa;"' : ''; ?>>
								<td style="padding:5px 10px;border:1px solid #ccc;"><code><?php echo esc_html( $col[0] ); ?></code></td>
								<td style="padding:5px 10px;border:1px solid #ccc;text-align:center;"><?php echo $col[1] ? '✔' : '—'; ?></td>
								<td style="padding:5px 10px;border:1px solid #ccc;"><?php echo wp_kses( $col[2], array( 'code' => array() ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<?php if ( ! empty( $notas ) ) : ?>
					<ul style="margin:10px 0 0;padding-left:18px;color:#555;">
						<?php foreach ( $notas as $nota ) : ?>
							<li><?php echo esc_html( $nota ); ?></li>
						<?php endforeach; ?>
					</ul>
					<?php endif; ?>
				</div>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:16px;">
					<?php wp_nonce_field( $nonce_template ); ?>
					<input type="hidden" name="action" value="<?php echo esc_attr( $action_template ); ?>">
					<button type="submit" class="button button-secondary">
						⬇ <?php esc_html_e( 'Descargar plantilla CSV de ejemplo', 'sistema-educativo' ); ?>
					</button>
					<span style="margin-left:8px;color:#666;font-size:12px;">
						<?php esc_html_e( 'Abre en Excel, completa los datos y guarda como CSV UTF-8.', 'sistema-educativo' ); ?>
					</span>
				</form>

				<hr style="margin:16px 0;">

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<?php wp_nonce_field( $nonce_import ); ?>
					<input type="hidden" name="action" value="<?php echo esc_attr( $action_import ); ?>">
					<label style="display:block;margin-bottom:8px;font-weight:600;">
						<?php esc_html_e( 'Seleccionar archivo CSV:', 'sistema-educativo' ); ?>
					</label>
					<input type="file" name="<?php echo esc_attr( $input_name ); ?>" accept=".csv" required style="display:block;margin-bottom:12px;">
					<?php foreach ( $casillas as $c_name => $c_label ) : ?>
						<label style="display:block;margin-bottom:12px;">
							<input type="checkbox" name="<?php echo esc_attr( $c_name ); ?>" value="1">
							<?php echo esc_html( $c_label ); ?>
						</label>
					<?php endforeach; ?>
					<button type="submit" class="button button-primary">
						⬆ <?php esc_html_e( 'Importar', 'sistema-educativo' ); ?>
					</button>
				</form>
			</div>
		</div>
		<?php
	}
}
