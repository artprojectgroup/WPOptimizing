<?php
/**
 * Firma de las capas curadas de la base de conocimiento: comprobarla antes de usar una capa.
 *
 * Las capas curadas (`rules`, `attrib`, `runtime`, `manifest`, `nombres`, `cobertura`) las firma
 * un firmante que corre en el Mac de Art Project Group, fuera del gateway. El gateway sólo guarda
 * y sirve la firma. Así, aunque alguien comprometiera el servidor de wpoptimizing.com, no podría
 * mandar a los sitios una regla que les quite un script o una atribución que les haga borrar
 * datos: lo que no viene firmado por una clave avalada por una de nuestras dos raíces se
 * rechaza, y el sitio se queda con la última capa buena que tenía.
 *
 * Contrato: docs/kb-firma.md en el repositorio del gateway.
 *
 * @package WPOptimizing
 */

defined( 'ABSPATH' ) || exit;

/**
 * Las dos claves raíz públicas. Las privadas no están en ningún servidor.
 *
 * @return array<string,string>
 */
function wpoptimizing_kb_firma_raices() {
	return array(
		'A' => 'kJWM1wZeu5oHW4r4EBRWy7fGvxN+EkzZKw6Xy1IhFH4=',
		'B' => 'NY4TczFlUfLTEz8Mn5nDOs6187a10mdlIfoyKsIv47Q=',
	);
}

/**
 * Las capas que tienen que llegar firmadas.
 *
 * @return string[]
 */
function wpoptimizing_kb_firma_capas() {
	return array( 'rules', 'attrib', 'runtime', 'manifest', 'nombres', 'cobertura' );
}

/**
 * Verificar una firma Ed25519 sin que una entrada rara lance una excepción.
 *
 * @param string $firma_b64 Firma, base64.
 * @param string $mensaje   Mensaje.
 * @param string $clave_b64 Clave pública, base64.
 * @return bool
 */
function wpoptimizing_kb_firma_ed25519( $firma_b64, $mensaje, $clave_b64 ) {
	$firma = base64_decode( (string) $firma_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ed25519 keys and signatures travel as base64.
	$clave = base64_decode( (string) $clave_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ed25519 keys and signatures travel as base64.
	if ( ! is_string( $firma ) || ! is_string( $clave ) || 64 !== strlen( $firma ) || 32 !== strlen( $clave ) ) {
		return false;
	}
	try {
		return sodium_crypto_sign_verify_detached( $firma, (string) $mensaje, $clave );
	} catch ( \Throwable $e ) {
		return false;
	}
}

/**
 * ¿Firma este documento estos bytes de esta capa, con una clave avalada por una raíz nuestra?
 *
 * Puro (no lee ni escribe opciones), para poder probarlo entero.
 *
 * @param mixed  $doc   Documento de firma decodificado.
 * @param string $capa  Capa.
 * @param string $bytes Contenido descargado.
 * @param int    $serie Mayor número de certificado ya visto: uno menor está retirado.
 * @param int    $desde Fecha de la última firma aceptada de esta capa: una anterior es una
 *                      capa vieja que alguien intenta colar otra vez.
 * @param array  $raices Raíces públicas; sólo las pruebas pasan otras.
 * @return bool
 */
function wpoptimizing_kb_firma_valida( $doc, $capa, $bytes, $serie = 0, $desde = 0, $raices = null ) {
	if ( ! is_array( $doc ) || 1 !== ( $doc['v'] ?? 0 ) || ( $doc['capa'] ?? '' ) !== $capa || ! is_int( $doc['firmado'] ?? null ) ) {
		return false;
	}
	$sha = hash( 'sha256', (string) $bytes );
	if ( ! hash_equals( $sha, (string) ( $doc['sha256'] ?? '' ) ) || strlen( (string) $bytes ) !== ( $doc['tamano'] ?? -1 ) || $doc['firmado'] < (int) $desde ) {
		return false;
	}
	$cert   = $doc['cert'] ?? null;
	$raices = is_array( $raices ) ? $raices : wpoptimizing_kb_firma_raices();
	if ( ! is_array( $cert ) || 1 !== ( $cert['v'] ?? 0 ) || ! is_int( $cert['serie'] ?? null ) || $cert['serie'] < max( 1, (int) $serie ) || ! is_int( $cert['emitido'] ?? null ) ) {
		return false;
	}
	$raiz    = (string) ( $cert['raiz'] ?? '' );
	$alcance = $cert['alcance'] ?? null;
	if ( ! isset( $raices[ $raiz ] ) || 44 !== strlen( $raices[ $raiz ] ) || ! is_array( $alcance ) || ! in_array( $capa, $alcance, true ) ) {
		return false;
	}
	$alcance = array_map( 'strval', $alcance );
	sort( $alcance );
	$msg_cert = "wpo-kb-cert/1\n" . (string) ( $cert['clave'] ?? '' ) . "\n" . $cert['serie'] . "\n" . implode( ',', $alcance ) . "\n" . $cert['emitido'];
	if ( ! wpoptimizing_kb_firma_ed25519( (string) ( $cert['firma'] ?? '' ), $msg_cert, $raices[ $raiz ] ) ) {
		return false;
	}
	$msg_capa = "wpo-kb-layer/1\n" . $capa . "\n" . $sha . "\n" . strlen( (string) $bytes ) . "\n" . $doc['firmado'];
	return wpoptimizing_kb_firma_ed25519( (string) ( $doc['firma'] ?? '' ), $msg_capa, (string) $cert['clave'] );
}

/**
 * ¿Se puede usar esta capa recién descargada? Pide su firma al gateway y la comprueba.
 *
 * Una capa que no se firma pasa sin más. Una curada sin firma válida se rechaza y el sitio se
 * queda con la copia que ya tenía. Al aceptar, recuerda la fecha de la firma y el número de
 * certificado, para que nadie pueda volver atrás con una capa o un certificado viejos.
 *
 * @param string $capa  Capa.
 * @param string $bytes Contenido descargado.
 * @return bool
 */
function wpoptimizing_kb_firma_ok( $capa, $bytes ) {
	if ( ! in_array( $capa, wpoptimizing_kb_firma_capas(), true ) ) {
		return true;
	}
	$resp = wp_remote_get(
		wpoptimizing_gateway_url() . '?file=' . rawurlencode( $capa ) . '&firma=1',
		array(
			'timeout'   => 20,
			'sslverify' => true,
			'headers'   => array(
				'Authorization' => 'Bearer ' . wpoptimizing_get_data_token(),
				'Accept'        => 'application/json',
			),
		)
	);
	if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
		return false;
	}
	$doc    = json_decode( (string) wp_remote_retrieve_body( $resp ), true, 6 );
	$estado = (array) get_option( 'wpoptimizing_kb_firma', array() );
	$serie  = (int) ( $estado['serie'] ?? 0 );
	$desde  = (int) ( $estado['capas'][ $capa ] ?? 0 );
	if ( ! wpoptimizing_kb_firma_valida( $doc, $capa, $bytes, $serie, $desde ) ) {
		return false;
	}
	$estado['serie']          = max( $serie, (int) $doc['cert']['serie'] );
	$estado['capas'][ $capa ] = (int) $doc['firmado'];
	update_option( 'wpoptimizing_kb_firma', $estado, false );
	return true;
}
