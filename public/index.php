<?php
date_default_timezone_set('America/Caracas');
ini_set('display_errors', '0');
error_reporting(E_ALL);
ob_start();

// Cabeceras CORS globales (deben enviarse antes de cualquier salida o redirección)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
header("Access-Control-Allow-Origin: " . ($origin !== '' ? $origin : '*'));
header("Vary: Origin");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, Accept, X-Requested-With, apikey, X-Client-UUID, X-Idempotency-Key");
header("Access-Control-Max-Age: 86400");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code(200);
    exit;
}

header("Content-Type: application/json; charset=utf-8");

set_exception_handler(function ($e) {
    if (class_exists(\App\Services\IdempotencyService::class)) {
        \App\Services\IdempotencyService::liberarLlaveActual();
    }
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code(500);
    echo json_encode([
        "status"  => "error",
        "mensaje" => "Error en " . basename($e->getFile()) . " línea " . $e->getLine() . ": " . $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
    exit;
});

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (class_exists(\App\Services\IdempotencyService::class)) {
            \App\Services\IdempotencyService::liberarLlaveActual();
        }
        if (ob_get_length()) {
            ob_clean();
        }
        http_response_code(500);
        echo json_encode([
            "status"  => "error",
            "mensaje" => "Error en " . basename($error['file']) . " línea " . $error['line'] . ": " . $error['message']
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
});

require_once __DIR__ . '/../src/Config/Database.php';
require_once __DIR__ . '/../src/Services/MailerService.php';
require_once __DIR__ . '/../src/Services/IdempotencyService.php';
require_once __DIR__ . '/../src/Documentos/InformeMedicoPdfGenerator.php';
require_once __DIR__ . '/../src/Documentos/ValidadorInformePublico.php';
require_once __DIR__ . '/../src/Documentos/FacturaPdfGenerator.php';
if (file_exists(__DIR__ . '/../src/Documentos/PresupuestoPdfGenerator.php')) {
    require_once __DIR__ . '/../src/Documentos/PresupuestoPdfGenerator.php';
}
require_once __DIR__ . '/../src/Controllers/CatalogoController.php';
require_once __DIR__ . '/../src/Controllers/PacienteController.php';
require_once __DIR__ . '/../src/Controllers/PacientePerfilController.php';
require_once __DIR__ . '/../src/Controllers/AuthController.php';
require_once __DIR__ . '/../src/Controllers/CalendarioController.php';
require_once __DIR__ . '/../src/Controllers/FinanzaServicioController.php';
if (file_exists(__DIR__ . '/../src/Controllers/CuentasPorCobrarController.php')) {
    require_once __DIR__ . '/../src/Controllers/CuentasPorCobrarController.php';
}
if (file_exists(__DIR__ . '/../src/Controllers/CitaColaCheckInService.php')) {
    require_once __DIR__ . '/../src/Controllers/CitaColaCheckInService.php';
}
if (file_exists(__DIR__ . '/../src/Controllers/CitaFinanciamientoService.php')) {
    require_once __DIR__ . '/../src/Controllers/CitaFinanciamientoService.php';
}
require_once __DIR__ . '/../src/Controllers/CitaController.php';
if (file_exists(__DIR__ . '/../src/Services/GeminiClinicalRefiner.php')) {
    require_once __DIR__ . '/../src/Services/GeminiClinicalRefiner.php';
}
require_once __DIR__ . '/../src/Controllers/HistoriaController.php';
require_once __DIR__ . '/../src/Controllers/AudioController.php';
require_once __DIR__ . '/../src/Controllers/ArchivoController.php';
if (file_exists(__DIR__ . '/../src/Controllers/PresupuestoController.php')) {
    require_once __DIR__ . '/../src/Controllers/PresupuestoController.php';
}
require_once __DIR__ . '/../src/Controllers/AjustesMedicoController.php';
require_once __DIR__ . '/../src/Controllers/FirmaMedicoController.php';
require_once __DIR__ . '/../src/Controllers/BiolinkController.php';
require_once __DIR__ . '/../src/Controllers/RegistroMedicoPublicoController.php';
require_once __DIR__ . '/../src/Controllers/MasterAdminController.php';

use App\Services\IdempotencyService;
use App\Controllers\FirmaMedicoController;
use App\Controllers\CatalogoController;
use App\Controllers\PacienteController;
use App\Controllers\PacientePerfilController;
use App\Controllers\AuthController;
use App\Controllers\CalendarioController;
use App\Controllers\CitaController;
use App\Controllers\HistoriaController;
use App\Controllers\AudioController;
use App\Controllers\ArchivoController;
use App\Controllers\FinanzaServicioController;
use App\Controllers\PresupuestoController;
use App\Controllers\AjustesMedicoController;
use App\Controllers\BiolinkController;
use App\Controllers\RegistroMedicoPublicoController;
use App\Controllers\MasterAdminController;
use App\Documentos\ValidadorInformePublico;
use App\Documentos\FacturaPdfGenerator;
use App\Documentos\PresupuestoPdfGenerator;

// Interceptor global para códigos QR que vengan con ?wpgm_marcar_llegada=1&medico_id=X
if (isset($_GET['wpgm_marcar_llegada']) && $_GET['wpgm_marcar_llegada'] == '1') {
    if (ob_get_length()) {
        ob_clean();
    }
    CitaController::renderizarCheckInWeb();
    exit;
}

$rawUri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$uri = ($rawUri !== '/' && substr($rawUri, -1) === '/') ? rtrim($rawUri, '/') : $rawUri;

// Normalizar si el proxy inverso de Easypanel/Traefik recortó el prefijo /api
$rutasSinPrefijoApi = [
    '/marcar-llegada',
    '/sala-espera',
    '/validar-informe',
    '/validar-presupuesto',
    '/validar-factura',
];
if (
    $uri !== '/' &&
    strpos($uri, '/api') !== 0 &&
    strpos($uri, '/uploads/') !== 0 &&
    !in_array($uri, $rutasSinPrefijoApi, true)
) {
    $uri = '/api' . $uri;
}

$method = $_SERVER['REQUEST_METHOD'];

$rawBody = file_get_contents('php://input');
$decodedBody = json_decode($rawBody, true);
$input = is_array($decodedBody) ? $decodedBody : $_POST;

// Interceptar peticiones de escritura con client_uuid para garantizar idempotencia offline-first
IdempotencyService::interceptar($method, $uri, $input);

if ($uri === '/' || $uri === '/api') {
    echo json_encode([
        "status" => "success",
        "mensaje" => "¡API de GinevApp funcionando correctamente en Easypanel!",
        "endpoints_disponibles" => [
            "POST /api/auth/enviar-otp",
            "POST /api/auth/verificar-otp",
            "POST /api/auth/registro-enviar-otp",
            "POST /api/auth/registro-completar",
            "POST /api/publico/consultar-cedula",
            "GET /api/catalogos",
            "GET /api/configuracion/tema",
            "GET /api/publico/ubicaciones-permitidas",
            "GET /api/publico/biolink",
            "POST /api/publico/biolink/verificar-whatsapp",
            "POST /api/publico/biolink/agendar",
            "POST /api/publico/biolink/presupuesto",
            "GET /api/publico/registro-medico/planes",
            "POST /api/publico/registro-medico/validar-sacs",
            "POST /api/publico/registro-medico/enviar-otp",
            "POST /api/publico/registro-medico/completar",
            "GET /api/marketplace/medicos",
            "GET /api/pacientes",
            "POST /api/pacientes",
            "GET /api/paciente/perfil",
            "POST /api/paciente/perfil",
            "POST /api/paciente/avatar",
            "GET /api/paciente/avatar/ver",
            "GET /api/calendarios",
            "POST /api/calendarios",
            "GET /api/calendarios/disponibilidad",
            "GET /api/citas",
            "POST /api/citas",
            "PUT /api/citas",
            "POST /api/citas/check-in-qr",
            "GET /marcar-llegada",
            "POST /api/citas/iniciar-atencion",
            "GET /api/historias",
            "GET /api/historias/antecedentes",
            "POST /api/historias",
            "PUT /api/historias",
            "GET /api/historias/pdf",
            "POST /api/transcribir-audio",
            "GET /validar-informe",
            "PUT /api/examenes",
            "GET /api/archivo",
            "POST /api/archivo/examenes",
            "PUT /api/archivo/examenes",
            "PUT /api/archivo/examenes/{id}",
            "POST /api/archivo/examenes/{id}",
            "DELETE /api/archivo/examenes/{id}",
            "POST /api/archivo/examenes/actualizar",
            "GET /api/servicios",
            "POST /api/servicios",
            "POST /api/servicios/estado",
            "DELETE /api/servicios",
            "GET /api/tasa-bcv",
            "POST /api/tasa-bcv",
            "GET /api/tasa-bcv/sincronizar",
            "GET /api/finanzas",
            "POST /api/finanzas",
            "GET /api/finanzas/cuentas-por-cobrar",
            "POST /api/finanzas/cuentas-por-cobrar/abono",
            "POST /api/finanzas/cuentas-por-cobrar/reportar-pago",
            "GET /api/finanzas/pagos-reportados",
            "POST /api/finanzas/cuentas-por-cobrar/validar-pago",
            "POST /api/finanzas/egreso",
            "POST /api/finanzas/eliminar-egresos",
            "POST /api/finanzas/facturar",
            "GET /api/presupuestos",
            "POST /api/presupuestos",
            "GET /api/presupuestos/pdf",
            "GET /validar-presupuesto",
            "GET /validar-factura",
            "GET /api/medico/ajustes",
            "PUT /api/medico/ajustes",
            "POST /api/medico/perfil",
            "POST /api/medico/calendarios",
            "DELETE /api/medico/calendarios",
            "POST /api/medico/asistentes",
            "DELETE /api/medico/asistentes",
            "POST /api/medico/avatar",
            "GET /api/medico/avatar/ver",
            "GET /api/master/resumen",
            "POST /api/master/consultar-cedula",
            "GET /api/master/usuarios",
            "POST /api/master/usuarios",
            "POST /api/master/usuarios/estado",
            "DELETE /api/master/usuarios",
            "GET /api/master/configuracion",
            "POST /api/master/notificaciones",
            "POST /api/master/notificaciones/test-whatsapp",
            "POST /api/master/notificaciones/test-email",
            "POST /api/master/ia",
            "POST /api/master/ia/probar",
            "POST /api/master/tema",
            "GET /api/master/planes",
            "POST /api/master/planes",
            "DELETE /api/master/planes",
            "GET /api/master/suscripciones",
            "POST /api/master/suscripciones",
            "POST /api/master/suscripciones/estado",
            "GET /api/master/ubicaciones",
            "POST /api/master/ubicaciones",
            "POST /api/master/ubicaciones/estado",
            "DELETE /api/master/ubicaciones",
            "POST /api/master/ubicaciones/precargar-venezuela",
            "POST /api/master/ajustes-operativos",
            "POST /api/master/identidad/icono",
            "GET /api/master/cobranza-pacientes",
            "POST /api/master/cobranza-pacientes/registrar-pago",
            "POST /api/master/cobranza-pacientes/validar-pago"
        ]
    ], JSON_UNESCAPED_UNICODE);

} elseif ($uri === '/api/auth/enviar-otp' && $method === 'POST') {
    AuthController::enviarOtp($input);

} elseif ($uri === '/api/auth/verificar-otp' && $method === 'POST') {
    AuthController::verificarOtp($input);

} elseif ($uri === '/api/auth/registro-enviar-otp' && $method === 'POST') {
    AuthController::registroEnviarOtp($input);

} elseif ($uri === '/api/auth/registro-completar' && $method === 'POST') {
    AuthController::registroCompletar($input);

} elseif ($uri === '/api/publico/consultar-cedula' && $method === 'POST') {
    AuthController::consultarCedulaVenezuela($input);

} elseif ($uri === '/api/catalogos' && $method === 'GET') {
    CatalogoController::obtenerTodos();

} elseif ($uri === '/api/configuracion/tema' && $method === 'GET') {
    AuthController::obtenerTema();

} elseif ($uri === '/api/publico/ubicaciones-permitidas' && $method === 'GET') {
    MasterAdminController::listarUbicacionesPublicas();

} elseif ($uri === '/api/publico/biolink' && $method === 'GET') {
    BiolinkController::obtenerBiolink();

} elseif ($uri === '/api/publico/biolink/verificar-whatsapp' && $method === 'POST') {
    BiolinkController::verificarWhatsapp($input);

} elseif ($uri === '/api/publico/biolink/agendar' && $method === 'POST') {
    BiolinkController::agendarCita($input);

} elseif ($uri === '/api/publico/biolink/presupuesto' && $method === 'POST') {
    BiolinkController::solicitarPresupuesto($input);

} elseif ($uri === '/api/publico/registro-medico/planes' && $method === 'GET') {
    RegistroMedicoPublicoController::listarPlanesPublicos();

} elseif ($uri === '/api/publico/registro-medico/validar-sacs' && $method === 'POST') {
    RegistroMedicoPublicoController::validarMedicoSacs($input);

} elseif ($uri === '/api/publico/registro-medico/enviar-otp' && $method === 'POST') {
    RegistroMedicoPublicoController::enviarOtpMedico($input);

} elseif ($uri === '/api/publico/registro-medico/completar' && $method === 'POST') {
    RegistroMedicoPublicoController::completarRegistroMedico($input);

} elseif (($uri === '/api/marketplace/medicos' || $uri === '/api/publico/medicos') && $method === 'GET') {
    CitaController::listarMarketplace();

} elseif ($uri === '/api/pacientes' && $method === 'GET') {
    if (method_exists(PacienteController::class, 'listarPacientes')) {
        PacienteController::listarPacientes();
    } else {
        PacienteController::listar();
    }

} elseif ($uri === '/api/pacientes' && $method === 'POST') {
    if (method_exists(PacienteController::class, 'crearPaciente')) {
        PacienteController::crearPaciente($input);
    } else {
        PacienteController::crear($input);
    }

} elseif ($uri === '/api/paciente/perfil' && $method === 'GET') {
    PacientePerfilController::obtenerPerfil();

} elseif ($uri === '/api/paciente/perfil' && $method === 'POST') {
    PacientePerfilController::guardarPerfil($input);

} elseif ($uri === '/api/paciente/avatar' && $method === 'POST') {
    PacientePerfilController::subirAvatar();

} elseif ($uri === '/api/paciente/avatar/ver' && $method === 'GET') {
    PacientePerfilController::verAvatar();

} elseif ($uri === '/api/calendarios' && $method === 'GET') {
    CalendarioController::listar();

} elseif ($uri === '/api/calendarios' && $method === 'POST') {
    CalendarioController::guardar($input);

} elseif ($uri === '/api/calendarios/disponibilidad' && $method === 'GET') {
    CalendarioController::disponibilidad();

} elseif ($uri === '/api/calendarios/disponibilidad-mes' && $method === 'GET') {
    CalendarioController::disponibilidadMes();

} elseif ($uri === '/api/citas' && $method === 'GET') {
    CitaController::listar();

} elseif ($uri === '/api/citas' && $method === 'POST') {
    CitaController::crear($input);

} elseif ($uri === '/api/citas' && $method === 'PUT') {
    CitaController::actualizar($input);

} elseif ($uri === '/api/citas/check-in-qr' && $method === 'POST') {
    CitaController::checkInQr($input);

} elseif (($uri === '/marcar-llegada' || $uri === '/sala-espera' || $uri === '/api/citas/check-in-qr') && in_array($method, ['GET', 'POST'], true)) {
    if (ob_get_length()) {
        ob_clean();
    }
    CitaController::renderizarCheckInWeb();

} elseif ($uri === '/api/citas/iniciar-atencion' && $method === 'POST') {
    CitaController::iniciarAtencion($input);

} elseif ($uri === '/api/historias' && $method === 'GET') {
    HistoriaController::listar();

} elseif ($uri === '/api/historias/antecedentes' && $method === 'GET') {
    HistoriaController::obtenerUltimosAntecedentes();

} elseif ($uri === '/api/historias' && $method === 'POST') {
    HistoriaController::crear($input);

} elseif ($uri === '/api/historias' && $method === 'PUT') {
    if (method_exists(HistoriaController::class, 'actualizar')) {
        HistoriaController::actualizar($input);
    } else {
        ArchivoController::actualizarHistoria($input);
    }

} elseif ($uri === '/api/transcribir-audio' && $method === 'POST') {
    AudioController::transcribir($input);

} elseif ($uri === '/api/refinar-texto-clinico' && $method === 'POST') {
    AudioController::refinarTexto($input);

} elseif ($uri === '/api/examenes' && $method === 'PUT') {
    HistoriaController::actualizarExamen($input);

} elseif ($uri === '/api/historias/pdf' && $method === 'GET') {
    if (ob_get_length()) {
        ob_clean();
    }
    HistoriaController::imprimirPdf();

} elseif (($uri === '/validar-informe' || $uri === '/api/validar-informe') && $method === 'GET') {
    if (ob_get_length()) {
        ob_clean();
    }
    ValidadorInformePublico::renderizar();

} elseif ($uri === '/api/archivo' && $method === 'GET') {
    ArchivoController::listar();

} elseif ($uri === '/api/archivo/examenes' && $method === 'POST') {
    ArchivoController::crearExamen($input);

} elseif (($uri === '/api/archivo/examenes' && $method === 'PUT') || ($uri === '/api/archivo/examenes/actualizar' && $method === 'POST')) {
    ArchivoController::actualizarExamen($input);

} elseif (preg_match('#^/api/archivo/examenes/(\d+)$#', $uri, $matches) && in_array($method, ['PUT', 'POST'], true)) {
    ArchivoController::actualizarExamen($input, (int)$matches[1]);

} elseif ($uri === '/api/archivo/examenes' && $method === 'DELETE') {
    ArchivoController::eliminarExamen(0);

} elseif (preg_match('#^/api/archivo/examenes/(\d+)$#', $uri, $matches) && $method === 'DELETE') {
    ArchivoController::eliminarExamen((int)$matches[1]);

} elseif ($uri === '/api/archivo/historias' && in_array($method, ['PUT', 'POST'], true)) {
    ArchivoController::actualizarHistoria($input);

} elseif ($uri === '/api/servicios' && $method === 'GET') {
    FinanzaServicioController::listarServicios();

} elseif ($uri === '/api/servicios' && $method === 'POST') {
    FinanzaServicioController::crearServicio($input);

} elseif ($uri === '/api/servicios/estado' && $method === 'POST') {
    FinanzaServicioController::cambiarEstadoServicio($input);

} elseif ($uri === '/api/servicios' && $method === 'DELETE') {
    FinanzaServicioController::eliminarServicio();

} elseif ($uri === '/api/tasa-bcv' && $method === 'GET') {
    FinanzaServicioController::obtenerTasaBcv();

} elseif ($uri === '/api/tasa-bcv' && $method === 'POST') {
    FinanzaServicioController::guardarTasaBcv($input);

} elseif ($uri === '/api/tasa-bcv/sincronizar' && $method === 'GET') {
    FinanzaServicioController::sincronizarTasaBcv();

} elseif ($uri === '/api/finanzas' && $method === 'GET') {
    FinanzaServicioController::listarFinanzas();

} elseif ($uri === '/api/finanzas' && $method === 'POST') {
    FinanzaServicioController::registrarMovimiento($input);

} elseif ($uri === '/api/finanzas/cuentas-por-cobrar' && $method === 'GET') {
    FinanzaServicioController::listarCuentasPorCobrar();

} elseif ($uri === '/api/finanzas/cuentas-por-cobrar/abono' && $method === 'POST') {
    FinanzaServicioController::registrarAbonoCuentaPorCobrar($input);

} elseif ($uri === '/api/finanzas/cuentas-por-cobrar/reportar-pago' && $method === 'POST') {
    FinanzaServicioController::reportarPagoCuotaPaciente($input);

} elseif ($uri === '/api/finanzas/pagos-reportados' && $method === 'GET') {
    FinanzaServicioController::listarPagosReportados();

} elseif ($uri === '/api/finanzas/cuentas-por-cobrar/validar-pago' && $method === 'POST') {
    FinanzaServicioController::validarPagoCuota($input);

} elseif ($uri === '/api/finanzas/egreso' && $method === 'POST') {
    FinanzaServicioController::registrarEgreso($input);

} elseif ($uri === '/api/finanzas/eliminar-egresos' && $method === 'POST') {
    FinanzaServicioController::eliminarEgresos($input);

} elseif ($uri === '/api/finanzas/facturar' && $method === 'POST') {
    FinanzaServicioController::facturarMovimiento($input);

} elseif ($uri === '/api/presupuestos' && $method === 'GET') {
    PresupuestoController::listarPresupuestos();

} elseif ($uri === '/api/presupuestos' && $method === 'POST') {
    PresupuestoController::crearPresupuesto($input);

} elseif (preg_match('#^/api/presupuestos/(\d+)/aprobar$#', $uri, $matches) && $method === 'POST') {
    PresupuestoController::aprobarYCargarPresupuesto((int)$matches[1], $input);

} elseif ($uri === '/api/presupuestos/pdf' && $method === 'GET') {
    if (ob_get_length()) {
        ob_clean();
    }
    PresupuestoPdfGenerator::imprimirPdf();
    exit;

} elseif (preg_match('#^/uploads/presupuestos_medicos/presupuesto-(\d+)-#', $uri, $matches) && $method === 'GET') {
    if (ob_get_length()) {
        ob_clean();
    }
    PresupuestoPdfGenerator::imprimirPdf((int)$matches[1]);
    exit;

} elseif (($uri === '/validar-presupuesto' || $uri === '/api/validar-presupuesto') && $method === 'GET') {
    if (ob_get_length()) {
        ob_clean();
    }
    PresupuestoPdfGenerator::renderizarValidadorPublico();

} elseif (($uri === '/validar-factura' || $uri === '/api/validar-factura') && $method === 'GET') {
    if (ob_get_length()) {
        ob_clean();
    }
    FacturaPdfGenerator::renderizarValidadorPublico();

} elseif ($uri === '/api/medico/ajustes' && $method === 'GET') {
    AjustesMedicoController::obtenerTodo();

} elseif ($uri === '/api/medico/ajustes' && in_array($method, ['PUT', 'POST'], true)) {
    AjustesMedicoController::actualizarAjustes($input);

} elseif ($uri === '/api/medico/perfil' && $method === 'POST') {
    AjustesMedicoController::guardarPerfil();

} elseif ($uri === '/api/medico/calendarios' && $method === 'POST') {
    AjustesMedicoController::guardarCalendario();

} elseif ($uri === '/api/medico/calendarios' && $method === 'DELETE') {
    AjustesMedicoController::eliminarCalendario();

} elseif ($uri === '/api/medico/asistentes' && $method === 'POST') {
    AjustesMedicoController::crearAsistente();

} elseif ($uri === '/api/medico/asistentes' && $method === 'DELETE') {
    AjustesMedicoController::eliminarAsistente();

} elseif ($uri === '/api/medico/firma' && $method === 'GET') {
    FirmaMedicoController::obtenerFirma();
} elseif ($uri === '/api/medico/firma/canvas' && $method === 'POST') {
    FirmaMedicoController::guardarDesdeCanvas($input);
} elseif ($uri === '/api/medico/firma/imagen' && $method === 'POST') {
    FirmaMedicoController::procesarImagenes($input);
} elseif ($uri === '/api/medico/firma/ver' && $method === 'GET') {
    FirmaMedicoController::verFirma();
} elseif ($uri === '/api/medico/firma' && $method === 'DELETE') {
    FirmaMedicoController::eliminarFirma();

} elseif ($uri === '/api/medico/avatar' && $method === 'POST') {
    AjustesMedicoController::subirAvatar();

} elseif ($uri === '/api/medico/avatar/ver' && $method === 'GET') {
    if (ob_get_length()) {
        ob_clean();
    }
    $archivo = basename($_GET['file'] ?? '');
    $ruta = __DIR__ . '/uploads/avatars/' . $archivo;
    if ($archivo !== '' && file_exists($ruta)) {
        $info = @getimagesize($ruta);
        header('Content-Type: ' . ($info['mime'] ?? 'image/jpeg'));
        header('Cache-Control: public, max-age=86400');
        readfile($ruta);
        exit;
    }
    http_response_code(404);
    exit;

// =========================================================================
// RUTAS EXCLUSIVAS DEL MASTER ADMIN (gm_masteradmin)
// =========================================================================
} elseif ($uri === '/api/master/resumen' && $method === 'GET') {
    MasterAdminController::obtenerResumen();

} elseif ($uri === '/api/master/consultar-cedula' && $method === 'POST') {
    MasterAdminController::consultarCedulaCne($input);

} elseif ($uri === '/api/master/usuarios' && $method === 'GET') {
    MasterAdminController::listarUsuarios();

} elseif ($uri === '/api/master/usuarios' && $method === 'POST') {
    MasterAdminController::guardarUsuario($input);

} elseif ($uri === '/api/master/usuarios/estado' && $method === 'POST') {
    MasterAdminController::cambiarEstadoUsuario($input);

} elseif ($uri === '/api/master/usuarios' && $method === 'DELETE') {
    MasterAdminController::eliminarUsuario();

} elseif ($uri === '/api/master/configuracion' && $method === 'GET') {
    MasterAdminController::obtenerConfiguracion();

} elseif ($uri === '/api/master/notificaciones' && $method === 'POST') {
    MasterAdminController::guardarNotificaciones($input);

} elseif ($uri === '/api/master/notificaciones/test-whatsapp' && $method === 'POST') {
    MasterAdminController::probarWhatsapp($input);

} elseif ($uri === '/api/master/notificaciones/test-email' && $method === 'POST') {
    MasterAdminController::probarEmail($input);

} elseif ($uri === '/api/master/ia' && $method === 'POST') {
    MasterAdminController::guardarClavesIa($input);

} elseif ($uri === '/api/master/ia/probar' && $method === 'POST') {
    MasterAdminController::probarClavesIa($input);

} elseif ($uri === '/api/master/tema' && $method === 'POST') {
    MasterAdminController::guardarTema($input);

} elseif ($uri === '/api/master/planes' && $method === 'GET') {
    MasterAdminController::listarPlanes();

} elseif ($uri === '/api/master/planes' && $method === 'POST') {
    MasterAdminController::guardarPlan($input);

} elseif ($uri === '/api/master/planes' && $method === 'DELETE') {
    MasterAdminController::eliminarPlan();

} elseif ($uri === '/api/master/suscripciones' && $method === 'GET') {
    MasterAdminController::listarSuscripciones();

} elseif ($uri === '/api/master/suscripciones' && $method === 'POST') {
    MasterAdminController::asignarSuscripcion($input);

} elseif ($uri === '/api/master/suscripciones/estado' && $method === 'POST') {
    MasterAdminController::cambiarEstadoSuscripcion($input);

} elseif ($uri === '/api/master/ubicaciones' && $method === 'GET') {
    MasterAdminController::listarUbicacionesMaster();

} elseif ($uri === '/api/master/ubicaciones' && $method === 'POST') {
    MasterAdminController::guardarUbicacion($input);

} elseif ($uri === '/api/master/ubicaciones/estado' && $method === 'POST') {
    MasterAdminController::cambiarEstadoUbicacion($input);

} elseif ($uri === '/api/master/ubicaciones' && $method === 'DELETE') {
    MasterAdminController::eliminarUbicacion();

} elseif ($uri === '/api/master/ubicaciones/precargar-venezuela' && $method === 'POST') {
    MasterAdminController::precargarVenezuela($input);

} elseif ($uri === '/api/master/ajustes-operativos' && $method === 'POST') {
    MasterAdminController::guardarAjustesOperativos($input);

} elseif ($uri === '/api/master/identidad/icono' && $method === 'POST') {
    MasterAdminController::subirIconoPlataforma();

} elseif (($uri === '/api/master/cobranza-pacientes' || $uri === '/api/master/finanzas/citas' || $uri === '/api/master/finanzas/pagos') && $method === 'GET') {
    MasterAdminController::listarCobranzaPacientes();

} elseif (($uri === '/api/master/cobranza-pacientes/registrar-pago' || $uri === '/api/master/finanzas/pagos') && $method === 'POST') {
    MasterAdminController::registrarPagoPaciente($input);

} elseif ($uri === '/api/master/cobranza-pacientes/validar-pago' && $method === 'POST') {
    MasterAdminController::validarPagoPaciente($input);

} else {
    http_response_code(404);
    echo json_encode([
        "status" => "error",
        "mensaje" => "Endpoint no encontrado: $method $uri"
    ], JSON_UNESCAPED_UNICODE);
}