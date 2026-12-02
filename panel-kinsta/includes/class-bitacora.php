<?php
/**
 * La bitácora. Esto es el producto, no un accesorio.
 *
 * "No se guarde el correo, sino necesito que se guarde qué notifiqué, a quién
 * notifiqué y cuándo lo notifiqué" (02:58). Y el para qué, que es lo que manda
 * sobre todo el diseño: "yo cuando suceda algo vengo y digo: oye, no me puedes
 * decir nada, porque mira, según el sistema, desde tal fecha hasta esta fecha,
 * aquí está, se hicieron 10 notificaciones" (02:48).
 *
 * Guardamos también el cuerpo del correo, aunque no lo pidió: es la diferencia
 * entre decir "le avisamos" y poder mostrar qué decía el aviso. Se puede apagar
 * en Ajustes.
 *
 * Una honestidad que tiene que estar en pantalla y no solo aquí: esto prueba
 * que el panel ENVIÓ. Probar que LLEGÓ depende de que el SMTP del sitio dé
 * acuse, y puede que no lo dé. La columna dice "enviado", no "entregado".
 */

defined( 'ABSPATH' ) || exit;

class SWPK_Bitacora {

	public const CLIENTE  = 'aviso_cliente';
	public const ASESORA  = 'aviso_asesora';
	public const SOPORTE  = 'aviso_soporte';
	public const CAIDA    = 'aviso_caida';
	public const RESUMEN  = 'resumen_semanal';

	/**
	 * Resultado de una prueba que uno se manda a sí mismo. No es un tipo
	 * aparte a propósito: la fila tiene que seguir saliendo al filtrar por su
	 * aviso —es el mismo correo— y lo que cambia es que no le llegó a nadie
	 * más. Ver SWPK_Correos::desviar_a().
	 */
	public const RES_PRUEBA = 'prueba';

	public static function tipos(): array {
		return [
			self::CLIENTE => 'Cliente',
			self::ASESORA => 'Asesora',
			self::SOPORTE => 'Soporte',
			self::CAIDA   => 'Caída',
			self::RESUMEN => 'Resumen semanal',
		];
	}

	public const MOTIVO_DATOS_DE_PRUEBA = 'El panel está con datos de prueba (falta la llave de Kinsta): se armó pero no se envió.';

	/**
	 * ¿Este panel está con los sitios inventados de SWPK_Fuente_Demo, fuera
	 * del WordPress local? Entonces ningún aviso sale. Ver enviar().
	 */
	public static function con_datos_de_prueba(): bool {
		return 'local' !== wp_get_environment_type() && swpk_fuente()->es_demo();
	}

	/**
	 * Manda un correo y lo registra. Si el envío falla, también queda registrado:
	 * un fallo silencioso en la evidencia es peor que no tener evidencia.
	 *
	 * @param array<int,string> $destinatarios
	 */
	public static function enviar(
		string $tipo,
		array $destinatarios,
		string $asunto,
		string $cuerpo_html,
		string $sitio_id = '',
		string $resultado_ok = 'enviado'
	): bool {
		$destinatarios = array_values( array_unique( array_filter( array_map( 'sanitize_email', $destinatarios ) ) ) );

		if ( ! $destinatarios ) {
			self::registrar( $tipo, [], $asunto, $cuerpo_html, $sitio_id, 'sin_destinatario', 'No había a quién enviarle.' );
			return false;
		}

		// ── Con datos de prueba no sale nada ────────────────────────────────
		//
		// 01-12-2026: llegaron cinco «[Sigue caído]» de Hotel Casa Antigua,
		// Ferretería La Esperanza… sitios que no existen. Una copia del panel
		// sin la llave de Kinsta se pasa sola a SWPK_Fuente_Demo, el monitor
		// sondea sus dominios `.ejemplo.gt`, nunca contestan, y el aviso salía
		// de verdad a soporte. Una alarma falsa enseña a no leer las de verdad.
		//
		// Aquí y no en cada aviso, porque el monitor llama a este método
		// directo y no pasa por SWPK_Correos. Se registra igual, como
		// «armado, no salió», para que se vea qué se habría mandado.
		//
		// Quedan fuera dos casos: la prueba que uno se manda a sí mismo
		// (la pidió alguien con un clic) y el WordPress local, que captura el
		// correo en un archivo y es donde se prueban los avisos.
		if ( self::RES_PRUEBA !== $resultado_ok && self::con_datos_de_prueba() ) {
			self::registrar(
				$tipo,
				$destinatarios,
				$asunto,
				$cuerpo_html,
				$sitio_id,
				'simulado',
				self::MOTIVO_DATOS_DE_PRUEBA
			);
			return false;
		}

		$cabeceras = [ 'Content-Type: text/html; charset=UTF-8' ];

		$error = '';
		add_action(
			'wp_mail_failed',
			static function ( WP_Error $e ) use ( &$error ): void {
				$error = $e->get_error_message();
			}
		);

		$ok = wp_mail( $destinatarios, $asunto, $cuerpo_html, $cabeceras );

		self::registrar(
			$tipo,
			$destinatarios,
			$asunto,
			$cuerpo_html,
			$sitio_id,
			$ok ? $resultado_ok : 'fallo',
			$error
		);

		return (bool) $ok;
	}

	/** @param array<int,string> $destinatarios */
	public static function registrar(
		string $tipo,
		array $destinatarios,
		string $asunto,
		string $cuerpo,
		string $sitio_id = '',
		string $resultado = 'enviado',
		string $error = ''
	): void {
		global $wpdb;

		$guardar_cuerpo = (bool) apply_filters( 'swpk_guardar_cuerpo_del_correo', true );

		$wpdb->insert(
			SWPK_Tablas::tabla( 'bitacora' ),
			[
				'enviado_en'     => current_time( 'mysql' ),
				'tipo'           => $tipo,
				'sitio_id'       => $sitio_id,
				'destinatarios'  => implode( ', ', $destinatarios ),
				'asunto'         => $asunto,
				'cuerpo'         => $guardar_cuerpo ? $cuerpo : null,
				'resultado'      => $resultado,
				'error'          => '' !== $error ? $error : null,
				'disparado_por'  => get_current_user_id(),
			]
		);
	}

	/** @return array<int,object> */
	public static function listar( int $limite = 100, string $sitio_id = '' ): array {
		global $wpdb;
		$tabla = SWPK_Tablas::tabla( 'bitacora' );

		if ( '' !== $sitio_id ) {
			return $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$tabla} WHERE sitio_id = %s ORDER BY enviado_en DESC, id DESC LIMIT %d", $sitio_id, $limite )
			) ?: [];
		}

		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$tabla} ORDER BY enviado_en DESC, id DESC LIMIT %d", $limite )
		) ?: [];
	}

	/**
	 * Los avisos de un rango de fechas. La pregunta del minuto 02:48, pero de
	 * toda la cartera y no de un sitio:
	 *
	 *   "Desde tal fecha hasta esta fecha, aquí está, se hicieron 10
	 *    notificaciones."
	 *
	 * Movimientos ya tenía su rango; esta pestaña se había quedado con una
	 * lista de los últimos 400 y nada más, que no contesta esa pregunta.
	 *
	 * @return array<int,object>
	 */
	public static function entre( string $desde, string $hasta, string $tipo = '', int $limite = 1000 ): array {
		global $wpdb;
		$tabla = SWPK_Tablas::tabla( 'bitacora' );

		$donde  = [ 'enviado_en BETWEEN %s AND %s' ];
		$params = [ $desde . ' 00:00:00', $hasta . ' 23:59:59' ];

		if ( '' !== $tipo ) {
			$donde[]  = 'tipo = %s';
			$params[] = $tipo;
		}

		$params[] = $limite;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$tabla} WHERE " . implode( ' AND ', $donde ) . ' ORDER BY enviado_en DESC, id DESC LIMIT %d',
				...$params
			)
		) ?: [];
	}

	/**
	 * Si alguna vez salió un aviso, de cualquier fecha.
	 *
	 * Hace falta para no mentir en la pantalla vacía: "todavía no se ha
	 * enviado ningún aviso" y "no hay ninguno con estos filtros" son dos cosas
	 * distintas, y antes la pantalla decía la primera en los dos casos.
	 */
	public static function hay_alguno(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( 'SELECT 1 FROM ' . SWPK_Tablas::tabla( 'bitacora' ) . ' LIMIT 1' );
	}

	/** Cuántos avisos se mandaron a un sitio entre dos fechas. La pregunta del minuto 02:48. */
	public static function conteo( string $sitio_id, string $desde, string $hasta, string $tipo = '' ): int {
		global $wpdb;
		$tabla = SWPK_Tablas::tabla( 'bitacora' );

		if ( '' !== $tipo ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$tabla} WHERE sitio_id = %s AND tipo = %s AND enviado_en BETWEEN %s AND %s",
					$sitio_id, $tipo, $desde, $hasta
				)
			);
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tabla} WHERE sitio_id = %s AND enviado_en BETWEEN %s AND %s",
				$sitio_id, $desde, $hasta
			)
		);
	}
}
