<?php
header('Content-Type: application/json; charset=utf-8');

// 1. Verificación de seguridad simple
$tokenEsperado = 'GINEVAPP_N8N_2026_TOKEN';
$tokenRecibido = $_SERVER['HTTP_X_API_KEY'] ?? ($_POST['api_key'] ?? '');

if ($tokenRecibido !== $tokenEsperado) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Acceso denegado']);
    exit;
}

// 2. Validar que venga el archivo PDF
if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Archivo no recibido']);
    exit;
}

// 3. Guardar directamente en /app/public/uploads/examenes/
$directorio = __DIR__ . '/uploads/examenes/';
if (!is_dir($directorio)) {
    mkdir($directorio, 0775, true);
}

$nombreArchivo = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($_FILES['file']['name']));
$rutaDestino = $directorio . $nombreArchivo;

if (move_uploaded_file($_FILES['file']['tmp_name'], $rutaDestino)) {
    echo json_encode([
        'ok' => true,
        'archivo' => $nombreArchivo,
        'url_filebrowser' => 'https://ginevapp-filebrowser.tidwyf.easypanel.host/files/examenes/' . $nombreArchivo,
        'url_app' => 'https://ginevapp.com/uploads/examenes/' . $nombreArchivo
    ]);
} else {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'No se pudo mover el archivo']);
}