<?php
namespace App\Controllers;

use App\Config\Database;
use PDO;
use Exception;

class CatalogoController {
    public static function obtenerTodos() {
        try {
            $pdo = Database::conectar();

            $tiposIdentificacion = $pdo->query("SELECT id, codigo, nombre FROM gm_tipo_identificacion ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $tiposUsuario        = $pdo->query("SELECT id, nombre, slug FROM gm_tipo_usuario ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $estatusCita         = $pdo->query("SELECT id, nombre, slug, color_hex FROM gm_estatus_cita ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $estatusPaciente     = $pdo->query("SELECT id, nombre, slug FROM gm_estatus_paciente ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $estatusHistoria     = $pdo->query("SELECT id, nombre, slug FROM gm_estatus_historia ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            $especialidades      = $pdo->query("SELECT id, nombre, slug FROM gm_especialidades ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);

            $stmtUbicaciones = $pdo->query(
                "SELECT id, pais, codigo_pais, bandera, estado, ciudad, activo
                 FROM gm_ubicaciones_permitidas
                 WHERE activo = 1
                 ORDER BY pais ASC, estado ASC, ciudad ASC"
            );
            $ubicacionesPermitidas = $stmtUbicaciones ? $stmtUbicaciones->fetchAll(PDO::FETCH_ASSOC) : [];

            $stmtTasa   = $pdo->query("SELECT tasa_usd, fecha FROM gm_tasa_bcv ORDER BY id DESC LIMIT 1");
            $ultimaTasa = $stmtTasa ? $stmtTasa->fetch(PDO::FETCH_ASSOC) : null;

            echo json_encode([
                "status" => "success",
                "data"   => [
                    "tipos_identificacion"   => $tiposIdentificacion,
                    "tipos_usuario"          => $tiposUsuario,
                    "estatus_cita"           => $estatusCita,
                    "estatus_paciente"       => $estatusPaciente,
                    "estatus_historia"       => $estatusHistoria,
                    "especialidades"         => $especialidades,
                    "ubicaciones_permitidas" => $ubicacionesPermitidas,
                    "tasa_bcv"               => $ultimaTasa ? $ultimaTasa['tasa_usd'] : null,
                    "tasa_bcv_fecha"         => $ultimaTasa ? $ultimaTasa['fecha'] : null
                ]
            ], JSON_UNESCAPED_UNICODE);

        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "mensaje" => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }
}
```[cite: 10, 11]

---

### 2. Nuevo componente: `lib/medico/formularios/ajustes_sedes_card.dart`

Este archivo encapsula toda la tarjeta **5. Sedes de Atención**, valida que **País** y **Ciudad** salgan exclusivamente de `gm_ubicaciones_permitidas` (con respaldo seguro por si aún no cargó el catálogo), rellena el `estado` asociado a la ciudad elegida y centra el mapa al cambiar de ciudad o país[cite: 9, 10]:

```dart
import 'package:flutter/material.dart';
import '../../core/theme_service.dart';
import 'mapa_sede_osm_picker.dart';

class AjustesSedesCard extends StatefulWidget {
  final bool expandido;
  final bool completado;
  final List sedesItems;
  final List ubicacionesPermitidas;
  final int indiceSedeGuardando;
  final VoidCallback onToggle;
  final VoidCallback onAgregarSede;
  final Function(int index) onEliminarSede;
  final Function(int index) onGuardarSede;
  final Function(int index, String pais, String estado, String ciudad)? onUbicacionCambiada;

  const AjustesSedesCard({
    super.key,
    required this.expandido,
    required this.completado,
    required this.sedesItems,
    required this.ubicacionesPermitidas,
    required this.indiceSedeGuardando,
    required this.onToggle,
    required this.onAgregarSede,
    required this.onEliminarSede,
    required this.onGuardarSede,
    this.onUbicacionCambiada,
  });

  @override
  State<AjustesSedesCard> createState() => _AjustesSedesCardState();
}

class _AjustesSedesCardState extends State<AjustesSedesCard> {
  // Coordenadas de referencia rápidas para centrar el mapa al elegir una ciudad permitida
  static const Map<String, List<double>> _coordsCiudades = {
    'caracas': [10.4806, -66.9036],
    'chacao': [10.4910, -66.8536],
    'el hatillo': [10.4227, -66.8260],
    'los teques': [10.3445, -66.9989],
    'guarenas': [10.4701, -66.6075],
    'guatire': [10.4762, -66.5425],
    'maracaibo': [10.6427, -71.6125],
    'san francisco': [10.5833, -71.6333],
    'cabimas': [10.4000, -71.4400],
    'ciudad ojeda': [10.1972, -71.3186],
    'valencia': [10.1621, -68.0077],
    'naguanagua': [10.2586, -68.0125],
    'san diego': [10.2547, -67.9531],
    'puerto cabello': [10.4678, -68.0125],
    'guacara': [10.2333, -67.8667],
    'maracay': [10.2469, -67.5958],
    'turmero': [10.2300, -67.4700],
    'cagua': [10.1869, -67.4586],
    'la victoria': [10.2250, -67.3300],
    'barquisimeto': [10.0678, -69.3474],
    'cabudare': [10.0289, -69.2564],
    'carora': [10.1750, -70.0778],
    'barcelona': [10.1363, -64.6863],
    'lecheria': [10.1942, -64.6914],
  };

  List> get _ubicacionesLimpias {
    final resultado = >[];
    for (final raw in widget.ubicacionesPermitidas) {
      if (raw is Map) {
        final activo = (raw['activo'] ?? 1).toString();
        if (activo == '0' || activo.toLowerCase() == 'false') continue;
        final pais = (raw['pais'] ?? '').toString().trim();
        final estado = (raw['estado'] ?? '').toString().trim();
        final ciudad = (raw['ciudad'] ?? '').toString().trim();
        final bandera = (raw['bandera'] ?? '').toString().trim();
        final codigoPais = (raw['codigo_pais'] ?? '').toString().trim();
        if (pais.isNotEmpty && ciudad.isNotEmpty) {
          resultado.add({
            'pais': pais,
            'estado': estado,
            'ciudad': ciudad,
            'bandera': bandera,
            'codigo_pais': codigoPais,
          });
        }
      }
    }
    return resultado;
  }

  List<String> get _paisesPermitidos {
    final paises = _ubicacionesLimpias
        .map((u) => u['pais']!)
        .toSet()
        .toList();
    paises.sort();
    if (paises.isEmpty) return ['Venezuela'];
    return paises;
  }

  List> _ciudadesPorPais(String pais) {
    return _ubicacionesLimpias
        .where((u) => u['pais']!.toLowerCase() == pais.trim().toLowerCase())
        .toList();
  }

  void _aplicarUbicacionPermitida(
    Map sede,
    int index, {
    required String pais,
    required String ciudad,
    String? estadoForzado,
  }) {
    final paisCtrl = sede['pais'] as TextEditingController;
    final estadoCtrl = sede['estado'] as TextEditingController;
    final ciudadCtrl = sede['ciudad'] as TextEditingController;
    final latCtrl = sede['lat'] as TextEditingController;
    final lngCtrl = sede['lng'] as TextEditingController;

    final coincidencias = _ciudadesPorPais(pais);
    Map<String, String>? match;
    for (final item in coincidencias) {
      if (item['ciudad']!.toLowerCase() == ciudad.trim().toLowerCase()) {
        match = item;
        break;
      }
    }
    match ??= coincidencias.isNotEmpty ? coincidencias.first : null;

    final ciudadFinal = match?['ciudad'] ?? ciudad;
    final estadoFinal = estadoForzado ?? (match?['estado'] ?? estadoCtrl.text);

    setState(() {
      paisCtrl.text = pais;
      ciudadCtrl.text = ciudadFinal;
      estadoCtrl.text = estadoFinal;

      final coords = _coordsCiudades[ciudadFinal.trim().toLowerCase()];
      if (coords != null) {
        latCtrl.text = coords[0].toStringAsFixed(6);
        lngCtrl.text = coords[1].toStringAsFixed(6);
      }
    });

    widget.onUbicacionCambiada?.call(index, pais, estadoFinal, ciudadFinal);
  }

  @override
  Widget build(BuildContext context) {
    final tema = AppThemeController.instance;
    final esEscritorio = MediaQuery.of(context).size.width >= 900;

    String resumenSedes = 'Consultorios, país/ciudad permitidos y mapa OpenStreetMap';
    if (widget.completado && widget.sedesItems.isNotEmpty) {
      final primera = widget.sedesItems.first as Map;
      final ciudadTxt = (primera['ciudad'] as TextEditingController).text.trim();
      final dirTxt = (primera['direccion'] as TextEditingController).text.trim();
      final etiquetaUbicacion = ciudadTxt.isNotEmpty ? '$ciudadTxt • $dirTxt' : dirTxt;
      resumenSedes = '${widget.sedesItems.length} sede(s) • $etiquetaUbicacion';
    }

    final colorBorde = widget.completado
        ? Colors.green.shade300
        : (widget.expandido ? tema.primary : tema.borderSoft);

    return Container(
      decoration: BoxDecoration(
        color: tema.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: colorBorde, width: widget.expandido ? 1.5 : 1),
        boxShadow: [
          BoxShadow(
            color: tema.primaryDark.withValues(alpha: 0.04),
            blurRadius: 8,
            offset: const Offset(0, 3),
          ),
        ],
      ),
      child: Column(
        children: [
          InkWell(
            onTap: widget.onToggle,
            borderRadius: BorderRadius.circular(14),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 14),
              child: Row(
                children: [
                  CircleAvatar(
                    radius: 17,
                    backgroundColor: widget.completado
                        ? Colors.green.shade600
                        : tema.primary.withValues(alpha: 0.14),
                    child: widget.completado
                        ? const Icon(Icons.check, color: Colors.white, size: 19)
                        : Text(
                            '5',
                            style: TextStyle(fontWeight: FontWeight.bold, color: tema.primary),
                          ),
                  ),
                  const SizedBox(width: 14),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          children: [
                            Flexible(
                              child: Text(
                                'Sedes de Atención',
                                style: TextStyle(
                                  fontSize: 15.5,
                                  fontWeight: FontWeight.bold,
                                  color: tema.textPrimary,
                                ),
                              ),
                            ),
                            const SizedBox(width: 8),
                            if (widget.completado)
                              Container(
                                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
                                decoration: BoxDecoration(
                                  color: Colors.green.shade50,
                                  borderRadius: BorderRadius.circular(10),
                                  border: Border.all(color: Colors.green.shade300),
                                ),
                                child: Text(
                                  'Completado',
                                  style: TextStyle(
                                    fontSize: 11,
                                    fontWeight: FontWeight.bold,
                                    color: Colors.green.shade800,
                                  ),
                                ),
                              ),
                          ],
                        ),
                        const SizedBox(height: 3),
                        Text(
                          resumenSedes,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: TextStyle(fontSize: 12.5, color: tema.textSecondary),
                        ),
                      ],
                    ),
                  ),
                  Icon(
                    widget.expandido ? Icons.keyboard_arrow_up : Icons.keyboard_arrow_down,
                    color: tema.textSecondary,
                  ),
                ],
              ),
            ),
          ),
          if (widget.expandido) ...[
            Divider(height: 1, color: tema.borderSoft),
            Padding(
              padding: const EdgeInsets.all(18),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Expanded(
                        child: Text(
                          'País y ciudad filtrados desde gm_ubicaciones_permitidas',
                          style: TextStyle(fontSize: 12.5, color: tema.textSecondary),
                        ),
                      ),
                      const SizedBox(width: 8),
                      OutlinedButton.icon(
                        style: OutlinedButton.styleFrom(
                          foregroundColor: tema.primary,
                          side: BorderSide(color: tema.primary),
                        ),
                        onPressed: widget.onAgregarSede,
                        icon: const Icon(Icons.add_location_alt_outlined, size: 18),
                        label: const Text('+ Agregar otra Sede'),
                      ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  ...List.generate(widget.sedesItems.length, (idx) {
                    final sede = widget.sedesItems[idx] as Map;
                    final paisCtrl = sede['pais'] as TextEditingController;
                    final estadoCtrl = sede['estado'] as TextEditingController;
                    final ciudadCtrl = sede['ciudad'] as TextEditingController;
                    final direccionCtrl = sede['direccion'] as TextEditingController;
                    final latCtrl = sede['lat'] as TextEditingController;
                    final lngCtrl = sede['lng'] as TextEditingController;
                    final guardandoEsta = widget.indiceSedeGuardando == idx;

                    final paisesDisponibles = _paisesPermitidos;
                    String paisSeleccionado = paisCtrl.text.trim();
                    if (!paisesDisponibles.contains(paisSeleccionado)) {
                      paisSeleccionado = paisesDisponibles.first;
                      if (paisCtrl.text.trim() != paisSeleccionado) {
                        paisCtrl.text = paisSeleccionado;
                      }
                    }

                    final ciudadesDelPais = _ciudadesPorPais(paisSeleccionado);
                    final nombresCiudades = ciudadesDelPais
                        .map((c) => c['ciudad']!)
                        .toSet()
                        .toList();

                    String ciudadSeleccionada = ciudadCtrl.text.trim();
                    if (nombresCiudades.isNotEmpty) {
                      if (!nombresCiudades.contains(ciudadSeleccionada)) {
                        ciudadSeleccionada = nombresCiudades.first;
                        ciudadCtrl.text = ciudadSeleccionada;
                      }
                      final matchCiudad = ciudadesDelPais.firstWhere(
                        (c) => c['ciudad'] == ciudadSeleccionada,
                        orElse: () => ciudadesDelPais.first,
                      );
                      final estadoMatch = (matchCiudad['estado'] ?? '').trim();
                      if (estadoMatch.isNotEmpty && estadoCtrl.text.trim() != estadoMatch) {
                        estadoCtrl.text = estadoMatch;
                      }
                    }

                    final selectorPais = DropdownButtonFormField<String>(
                      value: paisSeleccionado,
                      isExpanded: true,
                      decoration: InputDecoration(
                        labelText: 'País permitido *',
                        filled: true,
                        fillColor: tema.surface,
                        border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                      ),
                      items: paisesDisponibles
                          .map((p) => DropdownMenuItem<String>(
                                value: p,
                                child: Text(p, overflow: TextOverflow.ellipsis),
                              ))
                          .toList(),
                      onChanged: (nuevoPais) {
                        if (nuevoPais == null) return;
                        final ciudadesNuevoPais = _ciudadesPorPais(nuevoPais);
                        final primeraCiudad = ciudadesNuevoPais.isNotEmpty
                            ? ciudadesNuevoPais.first['ciudad']!
                            : '';
                        _aplicarUbicacionPermitida(
                          sede,
                          idx,
                          pais: nuevoPais,
                          ciudad: primeraCiudad,
                        );
                      },
                    );

                    final selectorCiudad = nombresCiudades.isNotEmpty
                        ? DropdownButtonFormField<String>(
                            value: ciudadSeleccionada,
                            isExpanded: true,
                            decoration: InputDecoration(
                              labelText: 'Ciudad permitida *',
                              filled: true,
                              fillColor: tema.surface,
                              border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                            ),
                            items: nombresCiudades
                                .map((c) => DropdownMenuItem<String>(
                                      value: c,
                                      child: Text(c, overflow: TextOverflow.ellipsis),
                                    ))
                                .toList(),
                            onChanged: (nuevaCiudad) {
                              if (nuevaCiudad == null) return;
                              _aplicarUbicacionPermitida(
                                sede,
                                idx,
                                pais: paisSeleccionado,
                                ciudad: nuevaCiudad,
                              );
                            },
                          )
                        : TextField(
                            controller: ciudadCtrl,
                            decoration: InputDecoration(
                              labelText: 'Ciudad *',
                              filled: true,
                              fillColor: tema.surface,
                              border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                            ),
                          );

                    final campoEstado = TextField(
                      controller: estadoCtrl,
                      readOnly: nombresCiudades.isNotEmpty,
                      decoration: InputDecoration(
                        labelText: 'Estado / Provincia',
                        helperText: nombresCiudades.isNotEmpty
                            ? 'Sincronizado automáticamente según la ciudad elegida'
                            : null,
                        filled: true,
                        fillColor: nombresCiudades.isNotEmpty ? tema.background : tema.surface,
                        border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                      ),
                    );

                    final campoDireccion = TextField(
                      controller: direccionCtrl,
                      decoration: InputDecoration(
                        labelText: 'Dirección detallada (Calle, edificio, piso, consultorio) *',
                        hintText: 'Ej: Av. Principal, Centro Médico, Piso 2, Cons. 204',
                        filled: true,
                        fillColor: tema.surface,
                        border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                      ),
                    );

                    return Container(
                      margin: const EdgeInsets.only(bottom: 14),
                      padding: const EdgeInsets.all(16),
                      decoration: BoxDecoration(
                        color: tema.background,
                        borderRadius: BorderRadius.circular(12),
                        border: Border.all(color: tema.borderSoft),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            mainAxisAlignment: MainAxisAlignment.spaceBetween,
                            children: [
                              Text(
                                'Sede de Consulta #${idx + 1}',
                                style: TextStyle(
                                  fontSize: 15,
                                  fontWeight: FontWeight.bold,
                                  color: tema.primary,
                                ),
                              ),
                              if (widget.sedesItems.length > 1)
                                IconButton(
                                  icon: const Icon(Icons.delete_outline, color: Colors.red),
                                  onPressed: () => widget.onEliminarSede(idx),
                                ),
                            ],
                          ),
                          const SizedBox(height: 10),
                          if (esEscritorio) ...[
                            Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Expanded(child: selectorPais),
                                const SizedBox(width: 12),
                                Expanded(child: selectorCiudad),
                              ],
                            ),
                            const SizedBox(height: 10),
                            Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Expanded(child: campoEstado),
                                const SizedBox(width: 12),
                                Expanded(flex: 2, child: campoDireccion),
                              ],
                            ),
                          ] else ...[
                            selectorPais,
                            const SizedBox(height: 10),
                            selectorCiudad,
                            const SizedBox(height: 10),
                            campoEstado,
                            const SizedBox(height: 10),
                            campoDireccion,
                          ],
                          MapaSedeOsmPicker(
                            key: ValueKey('sede_osm_${idx}_${paisSeleccionado}_$ciudadSeleccionada'),
                            paisCtrl: paisCtrl,
                            estadoCtrl: estadoCtrl,
                            ciudadCtrl: ciudadCtrl,
                            direccionCtrl: direccionCtrl,
                            latCtrl: latCtrl,
                            lngCtrl: lngCtrl,
                          ),
                          const SizedBox(height: 12),
                          ElevatedButton.icon(
                            style: ElevatedButton.styleFrom(
                              backgroundColor: tema.primary,
                              foregroundColor: Colors.white,
                              padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 13),
                              shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                            ),
                            onPressed: guardandoEsta ? null : () => widget.onGuardarSede(idx),
                            icon: guardandoEsta
                                ? const SizedBox(
                                    width: 16,
                                    height: 16,
                                    child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2),
                                  )
                                : const Icon(Icons.save_outlined, size: 18),
                            label: Text(
                              guardandoEsta ? 'Guardando Sede...' : 'Guardar Sede',
                              style: const TextStyle(fontWeight: FontWeight.w600),
                            ),
                          ),
                        ],
                      ),
                    );
                  }),
                ],
              ),
            ),
          ],
        ],
      ),
    );
  }
}