<?php
/**
 * Las cinco cabeceras de seguridad, mandadas desde PHP.
 *
 * ─── Por qué aquí y no en Kinsta ─────────────────────────────────────────
 *
 * Kinsta no deja poner cabeceras desde MyKinsta: hay que abrir un ticket por
 * sitio y esperar a que soporte las meta en nginx. Con 95 sitios eso son 95
 * tickets. Desde PHP es una sola versión del agente.
 *
 * ─── Por qué estos valores y no otros ────────────────────────────────────
 *
 * Son los mínimos que pide el panel y ninguno restringe lo que carga la
 * página. La política de contenido solo cierra tres cosas: objetos
 * (<object>/<embed>, el Flash de antes), la dirección base y que otra página
 * meta el sitio en un marco. NO toca scripts, estilos ni tipografías, que es
 * lo que rompe Elementor. El editor de Elementor carga el sitio en un marco
 * del MISMO dominio, así que `frame-ancestors 'self'` lo deja pasar.
 *
 * HSTS va SIN includeSubDomains: un subdominio sin certificado dejaría de
 * cargar, y desde aquí no se ve si existe alguno.
 *
 * ─── Si algo se rompe ────────────────────────────────────────────────────
 *
 *     wp option update swa_sin_cabeceras 1
 *
 * apaga las cinco en ese sitio sin tocar el resto del agente. Y si una
 * cabecera ya viene puesta por otro plugin, no se duplica.
 */

defined( 'ABSPATH' ) || exit;

class SWA_Cabeceras {

	private const VALORES = [
		'Strict-Transport-Security' => 'max-age=31536000',
		'X-Frame-Options'           => 'SAMEORIGIN',
		'Referrer-Policy'           => 'strict-origin-when-cross-origin',
		'Permissions-Policy'        => 'camera=(), microphone=(), geolocation=()',
		'Content-Security-Policy'   => "object-src 'none'; base-uri 'self'; frame-ancestors 'self'",
	];

	public static function init(): void {
		add_action( 'send_headers', [ __CLASS__, 'mandar' ] );
	}

	public static function apagadas(): bool {
		return (bool) get_option( 'swa_sin_cabeceras', false );
	}

	public static function mandar(): void {
		if ( headers_sent() || self::apagadas() ) {
			return;
		}

		$ya = self::ya_puestas();

		foreach ( self::VALORES as $nombre => $valor ) {
			if ( isset( $ya[ strtolower( $nombre ) ] ) ) {
				continue;
			}

			// HSTS por http no vale nada y los navegadores lo ignoran.
			if ( 'Strict-Transport-Security' === $nombre && ! is_ssl() ) {
				continue;
			}

			header( $nombre . ': ' . $valor );
		}
	}

	/** @return array<string,true> */
	private static function ya_puestas(): array {
		$ya = [];

		foreach ( headers_list() as $h ) {
			$nombre = strtolower( trim( strtok( $h, ':' ) ) );
			if ( '' !== $nombre ) {
				$ya[ $nombre ] = true;
			}
		}

		return $ya;
	}
}
