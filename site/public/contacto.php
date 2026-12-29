<?php
/**
 * Receptor del formulario de contacto de olpex.net.
 * Envía por SMTP autenticado (la función mail() de este hosting pierde los mensajes).
 *
 * La cuenta y la contraseña NO van en este archivo. Se leen de /home/olpex001/formulario-config.php
 * (una carpeta arriba de public_html, que no se publica). Ver formulario-config.EJEMPLO.php.
 *
 * Cambie aquí a quién llegan los mensajes.
 */
const CORREO_DESTINO = 'asesortecnico1@olpex.net';
const COPIA_A        = 'asesortecnico2@olpex.net, compras@olpex.net'; // copias (Cc), separadas por coma; vacío = sin copia

header('X-Content-Type-Options: nosniff');

$quiereJson = isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false;

function responder($ok, $mensaje, $codigo, $quiereJson) {
    http_response_code($codigo);
    if ($quiereJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'mensaje' => $mensaje], JSON_UNESCAPED_UNICODE);
    } else {
        // Envío sin JavaScript: volver a la página con el resultado
        header('Location: index.html?' . ($ok ? 'enviado=1' : 'error=1') . '#contacto');
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder(false, 'Método no permitido.', 405, $quiereJson);
}

// Campo trampa: si viene lleno es un bot. Se responde "ok" para no darle pistas.
if (!empty($_POST['website'])) {
    responder(true, 'Mensaje enviado.', 200, $quiereJson);
}

function limpiar($valor, $max) {
    $valor = trim((string) $valor);
    $valor = str_replace(["\r", "\n", "%0a", "%0d"], ' ', $valor); // evita inyección de cabeceras
    return mb_substr($valor, 0, $max);
}

/** Codifica un texto para usarlo en una cabecera de correo (acepta acentos). */
function cabecera_utf8($texto) {
    return '=?UTF-8?B?' . base64_encode($texto) . '?=';
}

/** Lee la respuesta del servidor SMTP (puede venir en varias líneas). */
function smtp_leer($fp) {
    $respuesta = '';
    while (($linea = fgets($fp, 515)) !== false) {
        $respuesta .= $linea;
        if (strlen($linea) < 4 || $linea[3] === ' ') break;
    }
    return $respuesta;
}

/** Envía un comando y verifica que la respuesta empiece con el código esperado. */
function smtp_paso($fp, $comando, $codigo) {
    if ($comando !== null) fwrite($fp, $comando . "\r\n");
    $respuesta = smtp_leer($fp);
    if (strpos($respuesta, (string) $codigo) !== 0) {
        throw new Exception('SMTP esperaba ' . $codigo . ' y recibió: ' . trim(substr($respuesta, 0, 120)));
    }
    return $respuesta;
}

/** Envía el mensaje ya armado (cabeceras + cuerpo) por SMTP con SSL y autenticación. */
function smtp_enviar(array $cfg, $de, array $destinatarios, $mensajeCompleto) {
    $host    = $cfg['host']   ?? 'mail.olpex.net';
    $puerto  = (int) ($cfg['puerto'] ?? 465);
    $contexto = stream_context_create(['ssl' => [
        'verify_peer'      => true,
        'verify_peer_name' => true,
        'peer_name'        => $host,
    ]]);
    $fp = @stream_socket_client("ssl://$host:$puerto", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $contexto);
    if (!$fp) {
        throw new Exception("No se pudo conectar a $host:$puerto ($errno $errstr)");
    }
    stream_set_timeout($fp, 15);
    try {
        smtp_paso($fp, null, 220);
        smtp_paso($fp, 'EHLO olpex.net', 250);
        smtp_paso($fp, 'AUTH LOGIN', 334);
        smtp_paso($fp, base64_encode($cfg['usuario']), 334);
        smtp_paso($fp, base64_encode($cfg['clave']), 235);
        smtp_paso($fp, "MAIL FROM:<$de>", 250);
        foreach ($destinatarios as $d) {
            smtp_paso($fp, "RCPT TO:<$d>", 250);
        }
        smtp_paso($fp, 'DATA', 354);
        // Saltos de línea CRLF y "dot-stuffing" (un punto al inicio de línea se duplica).
        $datos = preg_replace('/\r\n|\r|\n/', "\r\n", $mensajeCompleto);
        $datos = preg_replace('/^\./m', '..', $datos);
        fwrite($fp, $datos . "\r\n.\r\n");
        smtp_paso($fp, null, 250);
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

$nombre   = limpiar($_POST['nombre']   ?? '', 100);
$empresa  = limpiar($_POST['empresa']  ?? '', 120);
$correo   = limpiar($_POST['correo']   ?? '', 150);
$telefono = limpiar($_POST['telefono'] ?? '', 40);
$area     = limpiar($_POST['area']     ?? '', 60);
$mensaje  = mb_substr(trim((string) ($_POST['mensaje'] ?? '')), 0, 3000);

if ($nombre === '' || $mensaje === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    responder(false, 'Faltan datos obligatorios o el correo no es válido.', 422, $quiereJson);
}

// Credenciales: fuera de public_html, así no quedan publicadas.
$rutaConfig = dirname(__DIR__) . '/formulario-config.php';
$cfg = is_readable($rutaConfig) ? include $rutaConfig : null;
if (!is_array($cfg) || empty($cfg['usuario']) || empty($cfg['clave'])) {
    error_log('contacto.php: falta o es inválido ' . $rutaConfig);
    responder(false, 'El formulario no está configurado.', 500, $quiereJson);
}

$asunto = 'Nuevo contacto desde la web' . ($area !== '' ? " - $area" : '') . ": $nombre";

$cuerpo  = "Nuevo mensaje desde el formulario de olpex.net\n\n";
$cuerpo .= "Nombre:   $nombre\n";
$cuerpo .= "Empresa:  " . ($empresa  !== '' ? $empresa  : '-') . "\n";
$cuerpo .= "Correo:   $correo\n";
$cuerpo .= "Teléfono: " . ($telefono !== '' ? $telefono : '-') . "\n";
$cuerpo .= "Área:     " . ($area     !== '' ? $area     : '-') . "\n\n";
$cuerpo .= "Mensaje:\n$mensaje\n";

// Destinatarios: principal + copias válidas.
$copias = array_values(array_filter(array_map('trim', explode(',', COPIA_A)), function ($c) {
    return $c !== '' && filter_var($c, FILTER_VALIDATE_EMAIL);
}));
$destinatarios = array_merge([CORREO_DESTINO], $copias);

$de = $cfg['usuario'];
$cabeceras   = [];
$cabeceras[] = 'From: OLPEX Web <' . $de . '>';
$cabeceras[] = 'To: ' . CORREO_DESTINO;
if ($copias) $cabeceras[] = 'Cc: ' . implode(', ', $copias);
$cabeceras[] = 'Reply-To: ' . cabecera_utf8($nombre) . ' <' . $correo . '>';
$cabeceras[] = 'Subject: ' . cabecera_utf8($asunto);
$cabeceras[] = 'Date: ' . date('r');
$cabeceras[] = 'Message-ID: <' . bin2hex(random_bytes(12)) . '@olpex.net>';
$cabeceras[] = 'MIME-Version: 1.0';
$cabeceras[] = 'Content-Type: text/plain; charset=UTF-8';
$cabeceras[] = 'Content-Transfer-Encoding: base64';

$mensajeCompleto = implode("\r\n", $cabeceras) . "\r\n\r\n" . chunk_split(base64_encode($cuerpo));

try {
    smtp_enviar($cfg, $de, $destinatarios, $mensajeCompleto);
} catch (Throwable $e) {
    error_log('contacto.php: ' . $e->getMessage());
    responder(false, 'El servidor no pudo enviar el correo.', 500, $quiereJson);
}

responder(true, 'Mensaje enviado.', 200, $quiereJson);
