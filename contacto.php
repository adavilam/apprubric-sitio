<?php
/**
 * Formulario de contacto de apprubric.net: envía el mensaje a admin@apprubric.net y, si existe
 * contacto-crm.config.php (solo en el servidor, fuera de Git), también crea una Referencia en el CRM.
 *
 * Protecciones: campo trampa para robots (sitio_web), tiempo mínimo de llenado,
 * un envío por minuto por IP, límites de largo y limpieza de saltos de línea en
 * los encabezados (evita que alguien use el formulario para mandar correo a terceros).
 * Responde JSON si la página lo pide con fetch; si no, vuelve a la página.
 */

const DESTINO = 'admin@apprubric.net';
const REMITENTE = 'no-reply@apprubric.net';
const ESPERA_SEGUNDOS = 60;

function responder(int $codigo, string $mensaje): void
{
    $quiereJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    if ($quiereJson) {
        http_response_code($codigo);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['message' => $mensaje], JSON_UNESCAPED_UNICODE);
    } else {
        header('Location: /' . ($codigo === 200 ? '?enviado=1' : '') . '#contacto', true, 303);
    }
    exit;
}

function campo(string $nombre, int $max): string
{
    $valor = trim((string) ($_POST[$nombre] ?? ''));
    $valor = preg_replace('/[^\P{C}\n\t]/u', '', $valor) ?? '';

    return mb_substr($valor, 0, $max);
}

function linea(string $texto): string
{
    return trim(preg_replace('/[\r\n]+/', ' ', $texto) ?? '');
}

/**
 * Crea una Referencia en el CRM (EspoCRM, «Captura de Referencias»). Solo si existe
 * contacto-crm.config.php con ['url' => 'https://crm.apprubric.net/api/v1/LeadCapture/<clave>'].
 * Esa clave NO va en el repositorio (es público). Un fallo del CRM nunca impide el correo.
 */
function enviarAlCrm(string $nombre, string $correo, string $centro, string $telefono, string $interes, string $mensaje): void
{
    $archivo = __DIR__ . '/contacto-crm.config.php';
    $config = is_file($archivo) ? include $archivo : null;
    $url = is_array($config) ? (string) ($config['url'] ?? '') : '';
    if (! str_starts_with($url, 'https://') || ! function_exists('curl_init')) {
        return;
    }
    $datos = [
        'lastName' => $nombre,
        'emailAddress' => $correo,
        'accountName' => $centro,
        'description' => "Me interesa: {$interes}\n\n{$mensaje}",
    ];
    if ($telefono !== '') {
        $datos['phoneNumber'] = $telefono;
    }
    foreach ([$datos, array_diff_key($datos, ['phoneNumber' => 1])] as $intento) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($intento, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
        ]);
        curl_exec($ch);
        $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($codigo >= 200 && $codigo < 300) {
            return;
        }
        if ($codigo !== 400 || ! isset($intento['phoneNumber'])) {
            error_log("contacto.php: el CRM respondió {$codigo}");

            return;
        }
        // 400 con teléfono: suele ser un teléfono con formato raro; se reintenta sin él.
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /#contacto', true, 303);
    exit;
}

// Robots: llenan el campo trampa o envían en menos de 3 segundos. Se les responde "enviado".
$t = (int) ($_POST['t'] ?? 0);
if (campo('sitio_web', 200) !== '' || ($t > 0 && time() - $t < 3)) {
    responder(200, 'Mensaje enviado. Le responderemos pronto.');
}

$nombre = linea(campo('nombre', 120));
$correo = linea(campo('correo', 160));
$centro = linea(campo('centro', 160));
$telefono = linea(campo('telefono', 40));
$mensaje = campo('mensaje', 3000);

// «Me interesa»: solo valores conocidos (los botones «Solicitar prueba» lo eligen solos).
const INTERESES = [
    'prueba-colegio' => 'Prueba de 7 días de AppRubric Colegios',
    'demo-guiada' => 'Demostración guiada para su colegio',
    'docente' => 'AppRubric Docente',
    'otra' => 'Otra consulta',
];
$interes = INTERESES[campo('interes', 40)] ?? 'Otra consulta';

if (($_POST['consentimiento'] ?? '') !== '1') {
    responder(422, 'Marque la casilla para que podamos usar sus datos y responderle.');
}
if ($nombre === '' || $centro === '' || $mensaje === '') {
    responder(422, 'Complete nombre, correo, centro educativo y mensaje.');
}
if (! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    responder(422, 'Revise el correo: debe tener la forma nombre@dominio.com.');
}

// Un envío por minuto desde la misma dirección.
$marca = sys_get_temp_dir() . '/apprubric_contacto_' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'x');
if (is_file($marca) && time() - (int) @filemtime($marca) < ESPERA_SEGUNDOS) {
    responder(429, 'Ya recibimos un mensaje suyo hace un momento. Espere un minuto para enviar otro.');
}

$cuerpo = "Mensaje desde el formulario de apprubric.net\n\n"
    . "Le interesa: {$interes}\n"
    . "Nombre: {$nombre}\n"
    . "Correo: {$correo}\n"
    . "Centro educativo: {$centro}\n"
    . 'Teléfono: ' . ($telefono !== '' ? $telefono : '(no indicó)') . "\n\n"
    . "Mensaje:\n{$mensaje}\n";

$asunto = '=?UTF-8?B?' . base64_encode('AppRubric (' . $interes . '): ' . $nombre . ' (' . $centro . ')') . '?=';
$encabezados = implode("\r\n", [
    'From: AppRubric <' . REMITENTE . '>',
    'Reply-To: ' . $correo,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
]);

enviarAlCrm($nombre, $correo, $centro, $telefono, $interes, $mensaje);

if (! mail(DESTINO, $asunto, $cuerpo, $encabezados, '-f' . REMITENTE)) {
    responder(500, 'No se pudo enviar el mensaje. Escríbanos por WhatsApp al +505 5819 6269.');
}

@touch($marca);
responder(200, 'Mensaje enviado. Le responderemos pronto.');
