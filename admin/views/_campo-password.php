<?php
/**
 * Filas «Usuario» y «Contraseña» de la ficha de una persona (estudiante, docente).
 *
 * Espera $edu_pw_user: el WP_User de la ficha, o null si es un alta nueva.
 * La contraseña la valida y la guarda Edu_People_Service::set_password().
 *
 * @package SistemaEducativo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$edu_pw_es_propia = $edu_pw_user && get_current_user_id() === (int) $edu_pw_user->ID;
?>
<?php if ( $edu_pw_user ) : ?>
	<tr>
		<th><?php esc_html_e( 'Usuario', 'sistema-educativo' ); ?></th>
		<td>
			<code><?php echo esc_html( $edu_pw_user->user_login ); ?></code>
			<p class="description"><?php esc_html_e( 'Con este usuario (o con su email) inicia sesión.', 'sistema-educativo' ); ?></p>
			<?php
			// La cédula como usuario: solo si la institución lo activó (Institución → Cuentas).
			$edu_lc_cedula = Edu_People_Service::cedula_de_usuario( $edu_pw_user->ID );
			if ( ! Edu_People_Service::login_cedula_activo() ) :
				?>
				<p class="description"><?php esc_html_e( 'No se puede cambiar: esta institución no usa la cédula como usuario de ingreso (se activa en Institución → Cuentas).', 'sistema-educativo' ); ?></p>
			<?php elseif ( ! is_wp_error( $edu_lc_cedula ) && '' !== $edu_lc_cedula && $edu_lc_cedula === $edu_pw_user->user_login ) : ?>
				<p class="description">✓ <?php esc_html_e( 'Es su cédula.', 'sistema-educativo' ); ?></p>
			<?php elseif ( $edu_pw_es_propia ) : ?>
				<p class="description"><?php esc_html_e( 'Es tu propia cuenta: su usuario no se cambia desde aquí.', 'sistema-educativo' ); ?></p>
			<?php elseif ( ! Edu_People_Service::es_cuenta_del_sistema( $edu_pw_user ) ) : ?>
				<p class="description">⚠ <?php esc_html_e( 'No es su cédula, pero esta cuenta ya existía en el sitio o tiene otros roles: su usuario no se cambia.', 'sistema-educativo' ); ?></p>
			<?php else : ?>
				<p>
					<label>
						<input type="checkbox" name="edu_login_cedula" value="1">
						<strong>⚠ <?php esc_html_e( 'No es su cédula. Poner la cédula como usuario de ingreso al guardar', 'sistema-educativo' ); ?></strong>
					</label>
				</p>
				<p class="description"><?php esc_html_e( 'Se usa la cédula de esta ficha. La contraseña y el email no cambian; a la persona se le cierra la sesión y su usuario anterior deja de servir.', 'sistema-educativo' ); ?></p>
			<?php endif; ?>
		</td>
	</tr>
<?php endif; ?>
<tr>
	<th><label for="edu-password"><?php echo esc_html( $edu_pw_user ? __( 'Nueva contraseña', 'sistema-educativo' ) : __( 'Contraseña', 'sistema-educativo' ) ); ?></label></th>
	<td>
		<?php if ( $edu_pw_es_propia ) : ?>
			<p class="description"><?php esc_html_e( 'Esta es tu propia cuenta: cambia tu contraseña desde «Perfil» de WordPress.', 'sistema-educativo' ); ?></p>
		<?php else : ?>
			<input id="edu-password" name="edu_password" type="password" class="regular-text" autocomplete="new-password"
				minlength="<?php echo (int) Edu_People_Service::PASSWORD_MIN; ?>" maxlength="<?php echo (int) Edu_People_Service::PASSWORD_MAX; ?>">
			<button type="button" class="button" aria-controls="edu-password"
				data-ver="<?php esc_attr_e( 'Ver', 'sistema-educativo' ); ?>" data-ocultar="<?php esc_attr_e( 'Ocultar', 'sistema-educativo' ); ?>"
				onclick="var c=document.getElementById('edu-password'),v=c.type==='password';c.type=v?'text':'password';this.textContent=v?this.dataset.ocultar:this.dataset.ver;">
				<?php esc_html_e( 'Ver', 'sistema-educativo' ); ?>
			</button>
			<p class="description">
				<?php
				if ( $edu_pw_user ) {
					esc_html_e( 'Déjala vacía para no cambiarla. Al cambiarla se cierran las sesiones abiertas de esta persona y no se le envía ningún correo: hay que entregársela.', 'sistema-educativo' );
				} else {
					esc_html_e( 'Opcional. Si la dejas vacía se genera una al azar y la persona tendrá que usar «¿Olvidaste tu contraseña?». Si la cuenta ya existía, se le cambia por esta.', 'sistema-educativo' );
				}
				echo ' ';
				/* translators: %d: mínimo de caracteres */
				printf( esc_html__( 'Mínimo %d caracteres.', 'sistema-educativo' ), (int) Edu_People_Service::PASSWORD_MIN );
				?>
			</p>
		<?php endif; ?>
	</td>
</tr>
