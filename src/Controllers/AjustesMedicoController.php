import 'dart:typed_data';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';
import 'package:url_launcher/url_launcher.dart';
import '../../core/api_service.dart';
import '../../core/theme_service.dart';
import '../formularios/ajustes_sedes_card.dart';
import '../formularios/firma_medico_card.dart';

class AjustesMedicoTab extends StatefulWidget {
  final Map usuario;
  final Function(Map)? onPerfilActualizado;

  const AjustesMedicoTab({
    super.key,
    required this.usuario,
    this.onPerfilActualizado,
  });

  @override
  State<AjustesMedicoTab> createState() => _AjustesMedicoTabState();
}

class _AjustesMedicoTabState extends State<AjustesMedicoTab> {
  bool _cargando = true;
  bool _datosInicializados = false;
  bool _subiendoAvatar = false;
  Uint8List? _avatarBytesLocal;

  bool _editandoPublico = false;
  bool _expandidoPersonales = false;
  bool _expandidoProfesionales = false;
  bool _expandidoFiscales = false;
  bool _expandidoBancarios = false;
  bool _expandidoSedes = false;

  bool _guardandoPublico = false;
  bool _guardandoPersonales = false;
  bool _guardandoProfesionales = false;
  bool _guardandoFiscales = false;
  bool _guardandoBancarios = false;
  bool _guardandoBiolink = false;
  int _indiceSedeGuardando = -1;
  bool _guardandoCalendario = false;
  bool _editandoCalendarioExistente = false;
  int _calendarioEditandoId = 0;
  bool _guardandoAsistente = false;

  Map<String, dynamic> _perfil = {};
  List _especialidadesCatalogo = [];
  List _ubicacionesPermitidas = [];
  List _calendarios = [];
  List _asistentes = [];

  final _avatarCtrl = TextEditingController();
  final _taglineCtrl = TextEditingController();
  final _bioCtrl = TextEditingController();
  final _biolinkSlugCtrl = TextEditingController();
  List _redesItems = [];

  final List _opcionesRedes = const [
    'Instagram',
    'LinkedIn',
    'X (Twitter)',
    'Facebook',
    'TikTok',
    'YouTube',
    'Sitio Web',
  ];

  final _nombreCtrl = TextEditingController();
  final _segundoNombreCtrl = TextEditingController();
  final _apellidoCtrl = TextEditingController();
  final _segundoApellidoCtrl = TextEditingController();
  final _fnacCtrl = TextEditingController();
  String _sexoSel = 'Femenino';

  final _ocupacionCtrl = TextEditingController();
  final _universidadCtrl = TextEditingController();
  String _especialidadSel = '';
  final _mppsCtrl = TextEditingController();
  final _cmmCtrl = TextEditingController();

  String _rifTipoSel = 'V';
  final _rifNumCtrl = TextEditingController();
  final _paisFiscalCtrl = TextEditingController(text: 'Venezuela');
  final _estadoFiscalCtrl = TextEditingController();
  final _direccionFiscalCtrl = TextEditingController();
  final _inicioFacturaCtrl = TextEditingController(text: '1');
  final _inicioPresupuestoCtrl = TextEditingController(text: '1');

  List _metodosCobroItems = [];

  final List<String> _bancosVenezuela = const [
    '0102 - Banco de Venezuela',
    '0104 - Banco Venezolano de Crédito',
    '0105 - Banco Mercantil',
    '0108 - Banco Provincial (BBVA)',
    '0114 - Bancaribe',
    '0115 - Banco Exterior',
    '0128 - Banco Caroní',
    '0134 - Banesco',
    '0137 - Banco Sofitasa',
    '0138 - Banco Plaza',
    '0146 - Bangente',
    '0151 - BFC Banco Fondo Común',
    '0156 - 100% Banco',
    '0157 - DelSur',
    '0163 - Banco del Tesoro',
    '0166 - Banco Agrícola de Venezuela',
    '0168 - Bancrecer',
    '0169 - Mi Banco / R4',
    '0171 - Banco Activo',
    '0172 - Bancamiga',
    '0173 - Banco Internacional de Desarrollo',
    '0174 - Banplus',
    '0175 - Banco Digital de los Trabajadores (Bicentenario)',
    '0177 - BANFANB',
    '0178 - N58 Banco Digital',
    '0191 - BNC Banco Nacional de Crédito',
  ];

  List _sedesItems = [];

  final _calNombreCtrl = TextEditingController();
  final _calCuposCtrl = TextEditingController(text: '1');
  int _calDuracion = 30;
  String _calAppointmentBuffer = '24 hours';
  String _calDefaultStatus = 'reservada';

  final List _diasSemana = [
    {'key': 'Monday', 'label': 'Lunes'},
    {'key': 'Tuesday', 'label': 'Martes'},
    {'key': 'Wednesday', 'label': 'Miércoles'},
    {'key': 'Thursday', 'label': 'Jueves'},
    {'key': 'Friday', 'label': 'Viernes'},
    {'key': 'Saturday', 'label': 'Sábado'},
    {'key': 'Sunday', 'label': 'Domingo'},
  ];
  final Map _diasSeleccionados = {};

  final _asisNombreCtrl = TextEditingController();
  final _asisApellidoCtrl = TextEditingController();
  final _asisCedulaCtrl = TextEditingController();
  final _asisWhatsappCtrl = TextEditingController();
  final _asisEmailCtrl = TextEditingController();

  Map get _usuarioActual => widget.usuario;
  Function(Map)? get _callbackPerfil => widget.onPerfilActualizado;

  int get _medicoId {
    final uid = int.tryParse((_usuarioActual['user_id'] ?? '0').toString()) ?? 0;
    if (uid > 0) return uid;
    return int.tryParse((_usuarioActual['id'] ?? '0').toString()) ?? 0;
  }

  String get _urlBaseSitio {
    String base = ApiService.baseUrl.trim();
    if (base.endsWith('/')) {
      base = base.substring(0, base.length - 1);
    }
    if (base.endsWith('/api')) {
      base = base.substring(0, base.length - 4);
    }
    final idxWp = base.indexOf('/wp-json');
    if (idxWp > 0) {
      base = base.substring(0, idxWp);
    }
    if (base.isEmpty || base.contains('localhost')) {
      return 'https://api.ginevapp.com';
    }
    return base;
  }

  String get _urlBaseAppWeb {
    try {
      final origin = Uri.base.origin;
      if (origin.startsWith('http') &&
          !origin.contains('localhost') &&
          !origin.contains('127.0.0.1')) {
        return origin;
      }
    } catch (_) {}
    return 'https://app.ginevapp.com';
  }

  String _normalizarSlug(String raw) {
    var s = raw.trim().toLowerCase();
    const mapaAcentos = {
      'á': 'a',
      'à': 'a',
      'ä': 'a',
      'â': 'a',
      'é': 'e',
      'è': 'e',
      'ë': 'e',
      'ê': 'e',
      'í': 'i',
      'ì': 'i',
      'ï': 'i',
      'î': 'i',
      'ó': 'o',
      'ò': 'o',
      'ö': 'o',
      'ô': 'o',
      'ú': 'u',
      'ù': 'u',
      'ü': 'u',
      'û': 'u',
      'ñ': 'n',
    };
    mapaAcentos.forEach((k, v) {
      s = s.replaceAll(k, v);
    });
    s = s.replaceAll(RegExp(r'[^a-z0-9\-]+'), '-');
    s = s.replaceAll(RegExp(r'-{2,}'), '-');
    s = s.replaceAll(RegExp(r'^-+|-+$'), '');
    return s;
  }

  String get _slugBiolinkActivo {
    final limpio = _normalizarSlug(_biolinkSlugCtrl.text);
    if (limpio.isNotEmpty) return limpio;
    final pref = _sexoSel == 'Femenino' ? 'dra' : 'dr';
    final nom = _normalizarSlug('${_nombreCtrl.text} ${_apellidoCtrl.text}');
    if (nom.isNotEmpty) return '$pref-$nom';
    return '$pref-medico-$_medicoId';
  }

  String get _urlBiolinkPublico {
    return '$_urlBaseAppWeb/#/dr/$_slugBiolinkActivo';
  }

  String get _urlCheckinQr {
    return '$_urlBaseSitio/marcar-llegada?medico_id=$_medicoId';
  }

  String _urlImagenQr({int size = 240}) {
    final encoded = Uri.encodeComponent(_urlCheckinQr);
    return 'https://api.qrserver.com/v1/create-qr-code/?size=${size}x$size&margin=10&data=$encoded';
  }

  bool get _personalesCompleto =>
      _nombreCtrl.text.trim().isNotEmpty && _apellidoCtrl.text.trim().isNotEmpty;

  bool get _profesionalesCompleto =>
      _especialidadSel.trim().isNotEmpty &&
      (_mppsCtrl.text.trim().isNotEmpty || _cmmCtrl.text.trim().isNotEmpty);

  bool get _fiscalesCompleto =>
      _rifNumCtrl.text.trim().replaceAll(RegExp(r'[^0-9]'), '').length >= 6;

  bool get _bancariosCompleto {
    final guardados = _perfil['metodos_cobro'];
    return guardados is List && guardados.isNotEmpty;
  }

  bool get _sedesCompleto {
    final sedes = _perfil['sedes'];
    return sedes is List && sedes.isNotEmpty;
  }

  @override
  void initState() {
    super.initState();
    if (!_datosInicializados) {
      _datosInicializados = true;
      _cargarDatosAjustes(mostrarSpinner: true);
    }
  }

  @override
  void dispose() {
    _avatarCtrl.dispose();
    _taglineCtrl.dispose();
    _bioCtrl.dispose();
    _biolinkSlugCtrl.dispose();
    for (final r in _redesItems) {
      (r['ctrl'] as TextEditingController).dispose();
    }
    _nombreCtrl.dispose();
    _segundoNombreCtrl.dispose();
    _apellidoCtrl.dispose();
    _segundoApellidoCtrl.dispose();
    _fnacCtrl.dispose();
    _ocupacionCtrl.dispose();
    _universidadCtrl.dispose();
    _mppsCtrl.dispose();
    _cmmCtrl.dispose();
    _rifNumCtrl.dispose();
    _paisFiscalCtrl.dispose();
    _estadoFiscalCtrl.dispose();
    _direccionFiscalCtrl.dispose();
    _inicioFacturaCtrl.dispose();
    _inicioPresupuestoCtrl.dispose();
    for (final m in _metodosCobroItems) {
      (m['cedulaCtrl'] as TextEditingController).dispose();
      (m['telefonoCtrl'] as TextEditingController).dispose();
      (m['cuentaCtrl'] as TextEditingController).dispose();
    }
    _calNombreCtrl.dispose();
    _calCuposCtrl.dispose();
    _asisNombreCtrl.dispose();
    _asisApellidoCtrl.dispose();
    _asisCedulaCtrl.dispose();
    _asisWhatsappCtrl.dispose();
    _asisEmailCtrl.dispose();
    for (final s in _sedesItems) {
      (s['pais'] as TextEditingController).dispose();
      (s['estado'] as TextEditingController).dispose();
      (s['ciudad'] as TextEditingController).dispose();
      (s['direccion'] as TextEditingController).dispose();
      (s['lat'] as TextEditingController).dispose();
      (s['lng'] as TextEditingController).dispose();
    }
    super.dispose();
  }

  Future _cargarDatosAjustes({bool mostrarSpinner = false}) async {
    if (mostrarSpinner && mounted) {
      setState(() => _cargando = true);
    }
    final res = await ApiService.obtenerAjustesMedico(_medicoId);
    if (!mounted) return;

    if (res is Map && res['status'] == 'success' && res['data'] != null) {
      final data = Map<String, dynamic>.from(res['data'] as Map);
      final perfilRaw = data['perfil'] is Map ? (data['perfil'] as Map) : _usuarioActual;
      _perfil = Map<String, dynamic>.from(perfilRaw);
      _especialidadesCatalogo = List.from(data['especialidades'] ?? []);
      _ubicacionesPermitidas = List.from(data['ubicaciones_permitidas'] ?? []);
      _calendarios = List.from(data['calendarios'] ?? []);
      _asistentes = List.from(data['asistentes'] ?? []);
    } else {
      _perfil = Map<String, dynamic>.from(_usuarioActual);
    }

    if (_especialidadesCatalogo.isEmpty || _ubicacionesPermitidas.isEmpty) {
      final catRes = await ApiService.obtenerCatalogos();
      if (!mounted) return;
      if (catRes is Map && catRes['status'] == 'success' && catRes['data'] is Map) {
        final catData = catRes['data'] as Map;
        if (_especialidadesCatalogo.isEmpty) {
          _especialidadesCatalogo = List.from(catData['especialidades'] ?? []);
        }
        if (_ubicacionesPermitidas.isEmpty) {
          _ubicacionesPermitidas = List.from(catData['ubicaciones_permitidas'] ?? []);
        }
      }
    }

    _sincronizarBloques();
    if (mounted) {
      setState(() => _cargando = false);
    }
  }

  Map _crearItemMetodoCobro({
    String tipo = 'pago_movil',
    String banco = '0102 - Banco de Venezuela',
    String cedulaTipo = 'V',
    String cedula = '',
    String telefono = '',
    String numeroCuenta = '',
  }) {
    final bancoValido = _bancosVenezuela.contains(banco) ? banco : _bancosVenezuela.first;
    final tipoCedValido = (cedulaTipo == 'V' || cedulaTipo == 'E' || cedulaTipo == 'J') ? cedulaTipo : 'V';
    return {
      'tipo': (tipo == 'transferencia') ? 'transferencia' : 'pago_movil',
      'banco': bancoValido,
      'cedula_tipo': tipoCedValido,
      'cedulaCtrl': TextEditingController(text: cedula),
      'telefonoCtrl': TextEditingController(text: telefono),
      'cuentaCtrl': TextEditingController(text: numeroCuenta),
    };
  }

  void _sincronizarBloques() {
    _avatarCtrl.text = (_perfil['avatar_url'] ?? '').toString();
    _taglineCtrl.text = (_perfil['tagline'] ?? '').toString();
    _bioCtrl.text = (_perfil['bio'] ?? '').toString();

    final slugGuardado = (_perfil['biolink_slug'] ?? _perfil['slug'] ?? '').toString().trim();
    if (slugGuardado.isNotEmpty) {
      _biolinkSlugCtrl.text = _normalizarSlug(slugGuardado);
    } else {
      final pref = ((_perfil['sexo'] ?? 'Femenino').toString() == 'Femenino') ? 'dra' : 'dr';
      final baseNom = _normalizarSlug('${_perfil['nombre'] ?? ''} ${_perfil['apellido'] ?? ''}');
      _biolinkSlugCtrl.text = baseNom.isNotEmpty ? '$pref-$baseNom' : '$pref-medico-$_medicoId';
    }

    for (final r in _redesItems) {
      (r['ctrl'] as TextEditingController).dispose();
    }
    _redesItems = [];

    final redesData = _perfil['redes_sociales'];
    if (redesData is List && redesData.isNotEmpty) {
      for (final item in redesData) {
        if (item is Map) {
          final redNombre = (item['red'] ?? 'Instagram').toString();
          _redesItems.add({
            'red': _opcionesRedes.contains(redNombre) ? redNombre : 'Instagram',
            'ctrl': TextEditingController(text: (item['usuario'] ?? '').toString()),
          });
        }
      }
    }
    if (_redesItems.isEmpty) {
      _redesItems.add({'red': 'Instagram', 'ctrl': TextEditingController()});
    }

    _nombreCtrl.text = (_perfil['nombre'] ?? '').toString();
    _segundoNombreCtrl.text = (_perfil['segundo_nombre'] ?? '').toString();
    _apellidoCtrl.text = (_perfil['apellido'] ?? '').toString();
    _segundoApellidoCtrl.text = (_perfil['segundo_apellido'] ?? '').toString();
    _fnacCtrl.text = (_perfil['fecha_nacimiento'] ?? '').toString();
    final sx = (_perfil['sexo'] ?? 'Femenino').toString();
    _sexoSel = (sx == 'Masculino' || sx == 'Femenino' || sx == 'Otro') ? sx : 'Femenino';

    _ocupacionCtrl.text = (_perfil['ocupacion'] ?? 'Médico Cirujano').toString();
    _universidadCtrl.text = (_perfil['universidad'] ?? '').toString();
    _mppsCtrl.text = (_perfil['mpps'] ?? '').toString();
    _cmmCtrl.text = (_perfil['cmm'] ?? '').toString();

    final espActual = (_perfil['especialidad'] ?? '').toString().trim();
    final nombresEsp = _especialidadesCatalogo
        .map((e) => (e is Map ? (e['nombre'] ?? '') : e).toString().trim())
        .where((n) => n.isNotEmpty)
        .toList();

    if (espActual.isNotEmpty && nombresEsp.contains(espActual)) {
      _especialidadSel = espActual;
    } else if (nombresEsp.isNotEmpty) {
      _especialidadSel = nombresEsp.first;
    } else {
      _especialidadSel = espActual.isNotEmpty ? espActual : 'Ginecología y Obstetricia';
    }

    final rt = (_perfil['rif_tipo'] ?? 'V').toString();
    _rifTipoSel = (rt == 'V' || rt == 'J' || rt == 'E') ? rt : 'V';
    _rifNumCtrl.text = (_perfil['rif_num'] ?? '').toString();
    _paisFiscalCtrl.text = (_perfil['pais_fiscal'] ?? 'Venezuela').toString();
    _estadoFiscalCtrl.text = (_perfil['estado_fiscal'] ?? '').toString();
    _direccionFiscalCtrl.text = (_perfil['direccion_fiscal'] ?? '').toString();

    final iniFact = (_perfil['inicio_factura'] ?? _perfil['numero_control'] ?? '1').toString().trim();
    final iniPres = (_perfil['inicio_presupuesto'] ?? '1').toString().trim();
    _inicioFacturaCtrl.text = iniFact.isEmpty ? '1' : iniFact;
    _inicioPresupuestoCtrl.text = iniPres.isEmpty ? '1' : iniPres;

    for (final m in _metodosCobroItems) {
      (m['cedulaCtrl'] as TextEditingController).dispose();
      (m['telefonoCtrl'] as TextEditingController).dispose();
      (m['cuentaCtrl'] as TextEditingController).dispose();
    }
    _metodosCobroItems = [];

    final metodosData = _perfil['metodos_cobro'];
    if (metodosData is List && metodosData.isNotEmpty) {
      for (final item in metodosData) {
        if (item is Map) {
          _metodosCobroItems.add(_crearItemMetodoCobro(
            tipo: (item['tipo'] ?? 'pago_movil').toString(),
            banco: (item['banco'] ?? '0102 - Banco de Venezuela').toString(),
            cedulaTipo: (item['cedula_tipo'] ?? 'V').toString(),
            cedula: (item['cedula'] ?? '').toString(),
            telefono: (item['telefono'] ?? '').toString(),
            numeroCuenta: (item['numero_cuenta'] ?? '').toString(),
          ));
        }
      }
    }
    if (_metodosCobroItems.isEmpty) {
      _metodosCobroItems.add(_crearItemMetodoCobro(
        cedulaTipo: _rifTipoSel,
        cedula: (_perfil['cedula'] ?? _rifNumCtrl.text).toString(),
        telefono: (_perfil['whatsapp'] ?? '').toString(),
      ));
    }

    for (final s in _sedesItems) {
      (s['pais'] as TextEditingController).dispose();
      (s['estado'] as TextEditingController).dispose();
      (s['ciudad'] as TextEditingController).dispose();
      (s['direccion'] as TextEditingController).dispose();
      (s['lat'] as TextEditingController).dispose();
      (s['lng'] as TextEditingController).dispose();
    }
    _sedesItems = [];

    final sedes = _perfil['sedes'];
    if (sedes is List && sedes.isNotEmpty) {
      for (final item in sedes) {
        if (item is Map) {
          _sedesItems.add(_crearControladoresSede(
            pais: (item['pais'] ?? 'Venezuela').toString(),
            estado: (item['estado'] ?? '').toString(),
            ciudad: (item['ciudad'] ?? '').toString(),
            direccion: (item['direccion'] ?? '').toString(),
            lat: (item['lat'] ?? '').toString(),
            lng: (item['lng'] ?? '').toString(),
          ));
        } else {
          _sedesItems.add(_crearControladoresSede(direccion: item.toString()));
        }
      }
    } else {
      _sedesItems.add(_crearControladoresSede());
    }
  }

  Map _crearControladoresSede({
    String pais = 'Venezuela',
    String estado = '',
    String ciudad = '',
    String direccion = '',
    String lat = '',
    String lng = '',
  }) {
    return {
      'pais': TextEditingController(text: pais),
      'estado': TextEditingController(text: estado),
      'ciudad': TextEditingController(text: ciudad),
      'direccion': TextEditingController(text: direccion),
      'lat': TextEditingController(text: lat),
      'lng': TextEditingController(text: lng),
    };
  }

  void _notificar(String msg, {bool esError = false}) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(msg),
        backgroundColor: esError ? Colors.red.shade700 : AppThemeController.instance.primary,
      ),
    );
  }

  Future _copiarEnlaceQr() async {
    await Clipboard.setData(ClipboardData(text: _urlCheckinQr));
    _notificar('Enlace de recepción QR copiado al portapapeles');
  }

  Future _abrirQrParaImprimir() async {
    final uri = Uri.parse(_urlImagenQr(size: 600));
    await launchUrl(uri, mode: LaunchMode.externalApplication);
  }

  void _regenerarSlugSugerido() {
    final pref = _sexoSel == 'Femenino' ? 'dra' : 'dr';
    final nom = _normalizarSlug('${_nombreCtrl.text} ${_apellidoCtrl.text}');
    setState(() {
      _biolinkSlugCtrl.text = nom.isNotEmpty ? '$pref-$nom' : '$pref-medico-$_medicoId';
    });
  }

  Future _guardarBiolinkSlug() async {
    final slugLimpio = _normalizarSlug(_biolinkSlugCtrl.text);
    if (slugLimpio.length < 3) {
      _notificar('El identificador (slug) del BioLink debe tener al menos 3 caracteres', esError: true);
      return;
    }

    setState(() {
      _biolinkSlugCtrl.text = slugLimpio;
      _guardandoBiolink = true;
    });

    final res = await ApiService.guardarPerfilMedico({
      'medico_id': _medicoId,
      'seccion': 'biolink',
      'biolink_slug': slugLimpio,
      'slug': slugLimpio,
    });

    if (!mounted) return;
    setState(() => _guardandoBiolink = false);

    if (res is Map && res['status'] == 'success') {
      _perfil['biolink_slug'] = slugLimpio;
      _perfil['slug'] = slugLimpio;
      if (_callbackPerfil != null) {
        _callbackPerfil!(Map<String, dynamic>.from(_perfil));
      }
      _notificar(res['mensaje'] ?? 'BioLink Único actualizado correctamente');
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'No se pudo guardar el BioLink', esError: true);
    }
  }

  Future _copiarBiolink() async {
    await Clipboard.setData(ClipboardData(text: _urlBiolinkPublico));
    _notificar('BioLink Único copiado al portapapeles');
  }

  Future _abrirVistaPreviaBiolink() async {
    final uri = Uri.parse(_urlBiolinkPublico);
    await launchUrl(uri, mode: LaunchMode.externalApplication);
  }

  Future _compartirBiolinkWhatsapp() async {
    final prefijo = _sexoSel == 'Femenino' ? 'Dra.' : 'Dr.';
    final nombre = [_nombreCtrl.text.trim(), _apellidoCtrl.text.trim()].where((e) => e.isNotEmpty).join(' ');
    final tituloDoc = nombre.isNotEmpty ? '$prefijo $nombre' : 'tu especialista';
    final mensaje =
        'Hola, te comparto el enlace directo de consulta de $tituloDoc para ver servicios, horarios, solicitar presupuestos o agendar tu cita médica:\n$_urlBiolinkPublico';
    final uri = Uri.parse('https://wa.me/?text=${Uri.encodeComponent(mensaje)}');
    await launchUrl(uri, mode: LaunchMode.externalApplication);
  }

  Future _seleccionarYSubirAvatar() async {
    final picker = ImagePicker();
    final XFile? imagen = await picker.pickImage(
      source: ImageSource.gallery,
      maxWidth: 800,
      maxHeight: 800,
      imageQuality: 85,
    );

    if (imagen == null) return;

    final bytes = await imagen.readAsBytes();
    if (!mounted) return;
    setState(() {
      _avatarBytesLocal = bytes;
      _subiendoAvatar = true;
    });

    final res = await ApiService.subirAvatarMedico(_medicoId, bytes, imagen.name);
    if (!mounted) return;
    setState(() => _subiendoAvatar = false);

    if (res is Map && res['status'] == 'success' && res['avatar_url'] != null) {
      setState(() {
        _avatarCtrl.text = res['avatar_url'].toString();
        _perfil['avatar_url'] = res['avatar_url'].toString();
      });
      if (_callbackPerfil != null) {
        _callbackPerfil!(Map<String, dynamic>.from(_perfil));
      }
      _notificar(res['mensaje'] ?? 'Foto de perfil subida correctamente');
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'No se pudo subir la imagen', esError: true);
    }
  }

  Future _guardarBloquePublico() async {
    final redesPayload = [];
    for (final r in _redesItems) {
      final usr = (r['ctrl'] as TextEditingController).text.trim();
      if (usr.isNotEmpty) {
        redesPayload.add({'red': r['red'], 'usuario': usr});
      }
    }

    setState(() => _guardandoPublico = true);
    final res = await ApiService.guardarPerfilMedico({
      'medico_id': _medicoId,
      'seccion': 'publico',
      'avatar_url': _avatarCtrl.text.trim(),
      'tagline': _taglineCtrl.text.trim(),
      'bio': _bioCtrl.text.trim(),
      'redes_sociales': redesPayload,
    });
    if (!mounted) return;
    setState(() => _guardandoPublico = false);

    if (res is Map && res['status'] == 'success') {
      _perfil['avatar_url'] = _avatarCtrl.text.trim();
      _perfil['tagline'] = _taglineCtrl.text.trim();
      _perfil['bio'] = _bioCtrl.text.trim();
      _perfil['redes_sociales'] = redesPayload;
      if (_callbackPerfil != null) {
        _callbackPerfil!(Map<String, dynamic>.from(_perfil));
      }
      _notificar(res['mensaje'] ?? 'Perfil público actualizado');
      setState(() => _editandoPublico = false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al guardar perfil público', esError: true);
    }
  }

  Future _guardarBloquePersonales() async {
    if (_nombreCtrl.text.trim().isEmpty || _apellidoCtrl.text.trim().isEmpty) {
      _notificar('Nombre y Apellido son obligatorios', esError: true);
      return;
    }

    setState(() => _guardandoPersonales = true);
    final res = await ApiService.guardarPerfilMedico({
      'medico_id': _medicoId,
      'seccion': 'personales',
      'nombre': _nombreCtrl.text.trim(),
      'segundo_nombre': _segundoNombreCtrl.text.trim(),
      'apellido': _apellidoCtrl.text.trim(),
      'segundo_apellido': _segundoApellidoCtrl.text.trim(),
      'sexo': _sexoSel,
      'fecha_nacimiento': _fnacCtrl.text.trim(),
    });
    if (!mounted) return;
    setState(() => _guardandoPersonales = false);

    if (res is Map && res['status'] == 'success') {
      _notificar(res['mensaje'] ?? 'Datos personales actualizados');
      _perfil['nombre'] = _nombreCtrl.text.trim();
      _perfil['segundo_nombre'] = _segundoNombreCtrl.text.trim();
      _perfil['apellido'] = _apellidoCtrl.text.trim();
      _perfil['segundo_apellido'] = _segundoApellidoCtrl.text.trim();
      _perfil['sexo'] = _sexoSel;
      _perfil['fecha_nacimiento'] = _fnacCtrl.text.trim();
      if (_callbackPerfil != null) {
        _callbackPerfil!(Map<String, dynamic>.from(_perfil));
      }
      setState(() => _expandidoPersonales = false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al guardar datos personales', esError: true);
    }
  }

  Future _guardarBloqueProfesionales() async {
    setState(() => _guardandoProfesionales = true);
    final res = await ApiService.guardarPerfilMedico({
      'medico_id': _medicoId,
      'seccion': 'profesionales',
      'ocupacion': _ocupacionCtrl.text.trim(),
      'universidad': _universidadCtrl.text.trim(),
      'especialidad': _especialidadSel,
      'mpps': _mppsCtrl.text.trim(),
      'cmm': _cmmCtrl.text.trim(),
    });
    if (!mounted) return;
    setState(() => _guardandoProfesionales = false);

    if (res is Map && res['status'] == 'success') {
      _notificar(res['mensaje'] ?? 'Datos profesionales actualizados');
      _perfil['ocupacion'] = _ocupacionCtrl.text.trim();
      _perfil['universidad'] = _universidadCtrl.text.trim();
      _perfil['especialidad'] = _especialidadSel;
      _perfil['mpps'] = _mppsCtrl.text.trim();
      _perfil['cmm'] = _cmmCtrl.text.trim();
      if (_callbackPerfil != null) {
        _callbackPerfil!(Map<String, dynamic>.from(_perfil));
      }
      setState(() => _expandidoProfesionales = false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al guardar datos profesionales', esError: true);
    }
  }

  Future _guardarBloqueFiscales() async {
    final rifLimpio = _rifNumCtrl.text.trim().replaceAll(RegExp(r'[^0-9]'), '');
    if (rifLimpio.isEmpty || rifLimpio.length < 6) {
      _notificar('Ingrese un número de RIF válido (mínimo 6 dígitos numéricos)', esError: true);
      return;
    }

    final inicioFacturaNum = int.tryParse(_inicioFacturaCtrl.text.trim()) ?? 0;
    final inicioPresupuestoNum = int.tryParse(_inicioPresupuestoCtrl.text.trim()) ?? 0;

    if (inicioFacturaNum <= 0) {
      _notificar('El número de inicio de Factura / Control debe ser mayor o igual a 1', esError: true);
      return;
    }
    if (inicioPresupuestoNum <= 0) {
      _notificar('El número de inicio de Presupuesto debe ser mayor o igual a 1', esError: true);
      return;
    }

    setState(() => _guardandoFiscales = true);
    final res = await ApiService.guardarPerfilMedico({
      'medico_id': _medicoId,
      'seccion': 'fiscales',
      'rif_tipo': _rifTipoSel,
      'rif_num': rifLimpio,
      'pais_fiscal': _paisFiscalCtrl.text.trim(),
      'estado_fiscal': _estadoFiscalCtrl.text.trim(),
      'direccion_fiscal': _direccionFiscalCtrl.text.trim(),
      'inicio_factura': inicioFacturaNum,
      'numero_control': inicioFacturaNum,
      'inicio_presupuesto': inicioPresupuestoNum,
    });
    if (!mounted) return;
    setState(() => _guardandoFiscales = false);

    if (res is Map && res['status'] == 'success') {
      _rifNumCtrl.text = rifLimpio;
      _inicioFacturaCtrl.text = inicioFacturaNum.toString();
      _inicioPresupuestoCtrl.text = inicioPresupuestoNum.toString();
      _perfil['rif_tipo'] = _rifTipoSel;
      _perfil['rif_num'] = rifLimpio;
      _perfil['pais_fiscal'] = _paisFiscalCtrl.text.trim();
      _perfil['estado_fiscal'] = _estadoFiscalCtrl.text.trim();
      _perfil['direccion_fiscal'] = _direccionFiscalCtrl.text.trim();
      _perfil['inicio_factura'] = inicioFacturaNum;
      _perfil['numero_control'] = inicioFacturaNum;
      _perfil['inicio_presupuesto'] = inicioPresupuestoNum;
      if (_callbackPerfil != null) {
        _callbackPerfil!(Map<String, dynamic>.from(_perfil));
      }
      _notificar(res['mensaje'] ?? 'Datos fiscales y correlativos actualizados');
      setState(() => _expandidoFiscales = false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al guardar datos fiscales', esError: true);
    }
  }

  Future _guardarBloqueBancarios() async {
    final listaMetodos = [];
    for (int i = 0; i < _metodosCobroItems.length; i++) {
      final item = _metodosCobroItems[i];
      final tipo = item['tipo'].toString();
      final banco = item['banco'].toString();
      final cedTipo = item['cedula_tipo'].toString();
      final cedula = (item['cedulaCtrl'] as TextEditingController).text.trim().replaceAll(RegExp(r'[^0-9]'), '');
      final telefono = (item['telefonoCtrl'] as TextEditingController).text.trim().replaceAll(RegExp(r'[^0-9]'), '');
      final cuenta = (item['cuentaCtrl'] as TextEditingController).text.trim().replaceAll(RegExp(r'[^0-9]'), '');

      if (cedula.isEmpty) {
        _notificar('Ingrese la Cédula de Identidad / RIF en el Método #${i + 1}', esError: true);
        return;
      }
      if (tipo == 'pago_movil' && telefono.length < 10) {
        _notificar('Ingrese un teléfono válido (ej: 04141234567) en el Pago Móvil #${i + 1}', esError: true);
        return;
      }

      listaMetodos.add({
        'tipo': tipo,
        'banco': banco,
        'cedula_tipo': cedTipo,
        'cedula': cedula,
        'telefono': tipo == 'pago_movil' ? telefono : '',
        'numero_cuenta': tipo == 'transferencia' ? cuenta : '',
      });
    }

    setState(() => _guardandoBancarios = true);
    final res = await ApiService.guardarPerfilMedico({
      'medico_id': _medicoId,
      'seccion': 'bancarios',
      'metodos_cobro': listaMetodos,
    });
    if (!mounted) return;
    setState(() => _guardandoBancarios = false);

    if (res is Map && res['status'] == 'success') {
      _perfil['metodos_cobro'] = listaMetodos;
      _notificar(res['mensaje'] ?? 'Métodos de cobro guardados correctamente');
      setState(() => _expandidoBancarios = false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al guardar métodos de cobro', esError: true);
    }
  }

  Future _guardarSedeIndividual(int index) async {
    final sedeMap = _sedesItems[index];
    final pais = (sedeMap['pais'] as TextEditingController).text.trim();
    final ciudad = (sedeMap['ciudad'] as TextEditingController).text.trim();
    final dir = (sedeMap['direccion'] as TextEditingController).text.trim();

    if (pais.isEmpty || ciudad.isEmpty) {
      _notificar('Seleccione un País y una Ciudad permitida para la sede', esError: true);
      return;
    }
    if (dir.isEmpty) {
      _notificar('La dirección detallada de la sede es obligatoria', esError: true);
      return;
    }

    final listaSedes = [];
    for (final item in _sedesItems) {
      final d = (item['direccion'] as TextEditingController).text.trim();
      if (d.isNotEmpty) {
        listaSedes.add({
          'pais': (item['pais'] as TextEditingController).text.trim(),
          'estado': (item['estado'] as TextEditingController).text.trim(),
          'ciudad': (item['ciudad'] as TextEditingController).text.trim(),
          'direccion': d,
          'lat': (item['lat'] as TextEditingController).text.trim(),
          'lng': (item['lng'] as TextEditingController).text.trim(),
        });
      }
    }

    setState(() => _indiceSedeGuardando = index);
    final res = await ApiService.guardarPerfilMedico({
      'medico_id': _medicoId,
      'seccion': 'sedes',
      'sedes': listaSedes,
    });
    if (!mounted) return;
    setState(() => _indiceSedeGuardando = -1);

    if (res is Map && res['status'] == 'success') {
      _perfil['sedes'] = listaSedes;
      _notificar('Sede ${index + 1} guardada correctamente');
      setState(() {});
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al guardar sede', esError: true);
    }
  }

  void _iniciarEdicionCalendario(Map cal, List sedesGuardadas) {
    final sedeDefault = sedesGuardadas.isNotEmpty ? sedesGuardadas.first.toString() : 'Sede Principal';
    _calendarioEditandoId = int.tryParse((cal['id'] ?? '0').toString()) ?? 0;
    _calNombreCtrl.text = (cal['nombre_calendario'] ?? '').toString();
    _calDuracion = int.tryParse((cal['duracion_bloque'] ?? '30').toString()) ?? 30;
    _calCuposCtrl.text = (cal['cupos_por_bloque'] ?? '1').toString();
    _calAppointmentBuffer = (cal['appointment_buffer'] ?? '24 hours').toString();
    _calDefaultStatus = (cal['default_status'] ?? 'reservada').toString();

    _diasSeleccionados.clear();
    final diasConf = cal['dias_config'];
    if (diasConf is Map) {
      for (final entry in diasConf.entries) {
        final key = entry.key.toString();
        final info = entry.value is Map ? Map.from(entry.value) : {};
        final diaItem = _diasSemana.firstWhere((d) => d['key'] == key, orElse: () => {'label': key});
        _diasSeleccionados[key] = {
          'label': info['label'] ?? diaItem['label'],
          'modalidad': info['modalidad'] ?? 'bloques',
          'sede': info['sede'] ?? sedeDefault,
          'hora_inicio': info['hora_inicio'] ?? '08:00',
          'hora_fin': info['hora_fin'] ?? '12:00',
          'cupos_dia': (info['cupos_dia'] ?? '8').toString(),
        };
      }
    }

    setState(() {
      _editandoCalendarioExistente = true;
    });
  }

  Future _guardarCalendario() async {
    if (_calendarios.isNotEmpty && !_editandoCalendarioExistente) {
      _notificar('Ya tienes un calendario activo. Pulsa "Editar Calendario" para modificarlo.', esError: true);
      return;
    }

    if (_calNombreCtrl.text.trim().isEmpty) {
      _notificar('Ingrese un nombre para el calendario', esError: true);
      return;
    }
    if (_diasSeleccionados.isEmpty) {
      _notificar('Seleccione al menos un día de trabajo', esError: true);
      return;
    }

    final payload = {
      'medico_id': _medicoId,
      'nombre_calendario': _calNombreCtrl.text.trim(),
      'dias_config': _diasSeleccionados,
      'duracion_bloque': _calDuracion,
      'cupos_por_bloque': int.tryParse(_calCuposCtrl.text.trim()) ?? 1,
      'appointment_buffer': _calAppointmentBuffer,
      'cancellation_buffer': '24 hours',
      'prevent_after_date': '',
      'appointment_limit': 0,
      'default_status': _calDefaultStatus,
    };

    if (_editandoCalendarioExistente && _calendarioEditandoId > 0) {
      payload['id'] = _calendarioEditandoId;
    }

    setState(() => _guardandoCalendario = true);
    final res = await ApiService.guardarCalendarioMedico(payload);
    if (!mounted) return;
    setState(() => _guardandoCalendario = false);

    if (res is Map && res['status'] == 'success') {
      _notificar(res['mensaje'] ?? 'Calendario guardado correctamente');
      _calNombreCtrl.clear();
      _diasSeleccionados.clear();
      _editandoCalendarioExistente = false;
      _calendarioEditandoId = 0;
      await _cargarDatosAjustes(mostrarSpinner: false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al guardar calendario', esError: true);
    }
  }

  Future _eliminarCalendario(int calId) async {
    final res = await ApiService.eliminarCalendarioMedico(calId, _medicoId);
    if (!mounted) return;
    if (res is Map && res['status'] == 'success') {
      _notificar('Calendario eliminado');
      _editandoCalendarioExistente = false;
      _calendarioEditandoId = 0;
      await _cargarDatosAjustes(mostrarSpinner: false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al eliminar calendario', esError: true);
    }
  }

  Future _crearAsistente() async {
    if (_asisNombreCtrl.text.trim().isEmpty ||
        _asisCedulaCtrl.text.trim().isEmpty ||
        _asisWhatsappCtrl.text.trim().isEmpty) {
      _notificar('Complete nombre, cédula y WhatsApp del asistente', esError: true);
      return;
    }

    setState(() => _guardandoAsistente = true);
    final res = await ApiService.crearAsistenteMedico({
      'medico_id': _medicoId,
      'nombre': _asisNombreCtrl.text.trim(),
      'apellido': _asisApellidoCtrl.text.trim(),
      'cedula': _asisCedulaCtrl.text.trim(),
      'whatsapp': _asisWhatsappCtrl.text.trim(),
      'email': _asisEmailCtrl.text.trim(),
    });
    if (!mounted) return;
    setState(() => _guardandoAsistente = false);

    if (res is Map && res['status'] == 'success') {
      _notificar(res['mensaje'] ?? 'Asistente registrado');
      _asisNombreCtrl.clear();
      _asisApellidoCtrl.clear();
      _asisCedulaCtrl.clear();
      _asisWhatsappCtrl.clear();
      _asisEmailCtrl.clear();
      await _cargarDatosAjustes(mostrarSpinner: false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al crear asistente', esError: true);
    }
  }

  Future _eliminarAsistente(int userId) async {
    final res = await ApiService.eliminarAsistenteMedico(userId, _medicoId);
    if (!mounted) return;
    if (res is Map && res['status'] == 'success') {
      _notificar('Asistente desvinculado');
      await _cargarDatosAjustes(mostrarSpinner: false);
    } else {
      _notificar((res is Map ? res['mensaje'] : null) ?? 'Error al eliminar asistente', esError: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final tema = AppThemeController.instance;
    final esEscritorio = MediaQuery.of(context).size.width >= 900;

    if (_cargando) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(40),
          child: CircularProgressIndicator(color: tema.primary),
        ),
      );
    }

    final sedesNombres = _sedesItems
        .map((s) => (s['direccion'] as TextEditingController).text.trim())
        .where((d) => d.isNotEmpty)
        .toList();
    final agendasHabilitadas = (_fiscalesCompleto && _sedesCompleto) || _calendarios.isNotEmpty;

    final columnaIzquierdaPerfil = _construirTarjetaPerfilIzquierda(tema);
    final columnaDerechaDatos = Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _construirTarjetaPersonales(tema, esEscritorio),
        const SizedBox(height: 12),
        _construirTarjetaProfesionales(tema, esEscritorio),
        const SizedBox(height: 12),
        _construirTarjetaFiscales(tema, esEscritorio),
        const SizedBox(height: 12),
        _construirTarjetaBancarios(tema, esEscritorio),
        const SizedBox(height: 12),
        AjustesSedesCard(
          expandido: _expandidoSedes,
          completado: _sedesCompleto,
          sedesItems: _sedesItems,
          ubicacionesPermitidas: _ubicacionesPermitidas,
          indiceSedeGuardando: _indiceSedeGuardando,
          onToggle: () => setState(() => _expandidoSedes = !_expandidoSedes),
          onAgregarSede: () {
            setState(() => _sedesItems.add(_crearControladoresSede()));
          },
          onEliminarSede: (idx) {
            final sede = _sedesItems[idx] as Map;
            setState(() {
              (sede['pais'] as TextEditingController).dispose();
              (sede['estado'] as TextEditingController).dispose();
              (sede['ciudad'] as TextEditingController).dispose();
              (sede['direccion'] as TextEditingController).dispose();
              (sede['lat'] as TextEditingController).dispose();
              (sede['lng'] as TextEditingController).dispose();
              _sedesItems.removeAt(idx);
            });
          },
          onGuardarSede: _guardarSedeIndividual,
        ),
      ],
    );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Icon(Icons.settings_outlined, color: tema.primary, size: 22),
            const SizedBox(width: 8),
            Expanded(
              child: Text(
                'Ajustes · Perfil Profesional, Cuentas de Cobro y Agenda',
                style: TextStyle(fontSize: 19, fontWeight: FontWeight.bold, color: tema.textPrimary),
              ),
            ),
          ],
        ),
        const SizedBox(height: 18),

        if (esEscritorio)
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              SizedBox(width: 310, child: columnaIzquierdaPerfil),
              const SizedBox(width: 20),
              Expanded(child: columnaDerechaDatos),
            ],
          )
        else ...[
          columnaIzquierdaPerfil,
          const SizedBox(height: 16),
          columnaDerechaDatos,
        ],

        const SizedBox(height: 22),

        FirmaMedicoCard(
          medicoId: _medicoId,
          perfil: Map<String, dynamic>.from(_perfil),
          onFirmaActualizada: (url) {
            setState(() {
              _perfil['firma_url'] = url;
            });
            if (_callbackPerfil != null) {
              _callbackPerfil!(Map<String, dynamic>.from(_perfil));
            }
          },
        ),
        const SizedBox(height: 20),

        _construirSeccionCalendarios(tema, esEscritorio, agendasHabilitadas, sedesNombres),
        const SizedBox(height: 20),

        if (esEscritorio)
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(child: _construirSeccionQrRecepcion(tema, false)),
              const SizedBox(width: 20),
              Expanded(child: _construirSeccionBiolinkUnico(tema)),
            ],
          )
        else ...[
          _construirSeccionQrRecepcion(tema, false),
          const SizedBox(height: 16),
          _construirSeccionBiolinkUnico(tema),
        ],

        const SizedBox(height: 20),
        _construirSeccionAsistentes(tema, esEscritorio),
      ],
    );
  }

  Widget _construirTarjetaPerfilIzquierda(AppThemeController tema) {
    final prefijo = _sexoSel == 'Masculino' ? 'Dr.' : (_sexoSel == 'Femenino' ? 'Dra.' : 'Dr(a).');
    final nombreCompleto = [
      _nombreCtrl.text.trim(),
      _apellidoCtrl.text.trim(),
    ].where((e) => e.isNotEmpty).join(' ');

    final identificacion =
        '${_perfil['tipo_identificacion'] ?? 'V'}: ${_perfil['cedula'] ?? 'No especificada'}';
    final avatarUrl = _avatarCtrl.text.trim();
    final inicial = _nombreCtrl.text.trim().isNotEmpty ? _nombreCtrl.text.trim()[0].toUpperCase() : 'M';

    ImageProvider? imagenProvider;
    if (_avatarBytesLocal != null) {
      imagenProvider = MemoryImage(_avatarBytesLocal!);
    } else if (avatarUrl.isNotEmpty) {
      imagenProvider = NetworkImage(avatarUrl);
    }

    return Container(
      padding: const EdgeInsets.all(22),
      decoration: BoxDecoration(
        color: tema.background,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: tema.borderSoft),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Center(
            child: Stack(
              alignment: Alignment.bottomRight,
              children: [
                CircleAvatar(
                  radius: 48,
                  backgroundColor: tema.primary.withValues(alpha: 0.14),
                  backgroundImage: imagenProvider,
                  child: imagenProvider == null
                      ? Text(
                          inicial,
                          style: TextStyle(fontSize: 34, fontWeight: FontWeight.bold, color: tema.primary),
                        )
                      : null,
                ),
                InkWell(
                  onTap: _subiendoAvatar ? null : _seleccionarYSubirAvatar,
                  borderRadius: BorderRadius.circular(20),
                  child: Container(
                    padding: const EdgeInsets.all(6),
                    decoration: BoxDecoration(
                      color: tema.primary,
                      shape: BoxShape.circle,
                      border: Border.all(color: Colors.white, width: 2),
                    ),
                    child: _subiendoAvatar
                        ? const SizedBox(
                            width: 14,
                            height: 14,
                            child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2),
                          )
                        : const Icon(Icons.camera_alt, color: Colors.white, size: 15),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 14),
          Text(
            nombreCompleto.isNotEmpty ? '$prefijo $nombreCompleto' : 'Especialista Médico',
            textAlign: TextAlign.center,
            style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold, color: tema.textPrimary),
          ),
          if (_especialidadSel.isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(
              _especialidadSel,
              textAlign: TextAlign.center,
              style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: tema.primary),
            ),
          ],
          const SizedBox(height: 14),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
            decoration: BoxDecoration(
              color: tema.surface,
              borderRadius: BorderRadius.circular(8),
              border: Border.all(color: tema.borderSoft),
            ),
            child: Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Text(identificacion, style: TextStyle(fontSize: 13, color: tema.textPrimary)),
                Text('No modificable', style: TextStyle(fontSize: 11, color: tema.textSecondary)),
              ],
            ),
          ),
          const Divider(height: 24),
          if (!_editandoPublico) ...[
            _filaInfo(
              tema,
              'Titular:',
              _taglineCtrl.text.trim().isNotEmpty ? _taglineCtrl.text.trim() : 'No especificado',
            ),
            _filaInfo(
              tema,
              'Biografía:',
              _bioCtrl.text.trim().isNotEmpty ? _bioCtrl.text.trim() : 'Sin descripción registrada',
            ),
            const SizedBox(height: 6),
            Text('Redes Sociales:', style: TextStyle(fontSize: 13, fontWeight: FontWeight.bold, color: tema.textPrimary)),
            const SizedBox(height: 4),
            if (_redesItems.every((r) => (r['ctrl'] as TextEditingController).text.trim().isEmpty))
              Text('Ninguna configurada', style: TextStyle(fontSize: 13, color: tema.textSecondary))
            else
              ..._redesItems
                  .where((r) => (r['ctrl'] as TextEditingController).text.trim().isNotEmpty)
                  .map((r) => Padding(
                        padding: const EdgeInsets.only(bottom: 3),
                        child: Text(
                          '• ${r['red']}: ${(r['ctrl'] as TextEditingController).text.trim()}',
                          style: TextStyle(fontSize: 13, color: tema.textSecondary),
                        ),
                      )),
            const SizedBox(height: 14),
            OutlinedButton.icon(
              style: OutlinedButton.styleFrom(
                foregroundColor: tema.primary,
                side: BorderSide(color: tema.primary),
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
              ),
              onPressed: () => setState(() => _editandoPublico = true),
              icon: const Icon(Icons.edit_outlined, size: 16),
              label: const Text('Editar Perfil Público'),
            ),
          ] else ...[
            _campoTexto(
              tema,
              _taglineCtrl,
              'Tagline (Titular corto)',
              hint: 'Ej: Especialista en Salud de la Mujer',
            ),
            const SizedBox(height: 10),
            _campoTexto(
              tema,
              _bioCtrl,
              'Biografía Profesional',
              maxLines: 3,
            ),
            const SizedBox(height: 12),
            Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Text('Redes Sociales', style: TextStyle(fontSize: 13, fontWeight: FontWeight.bold, color: tema.textPrimary)),
                TextButton(
                  onPressed: () => setState(() {
                    _redesItems.add({'red': 'Instagram', 'ctrl': TextEditingController()});
                  }),
                  child: Text('+ Agregar', style: TextStyle(color: tema.primary, fontWeight: FontWeight.bold)),
                ),
              ],
            ),
            ...List.generate(_redesItems.length, (idx) {
              final item = _redesItems[idx];
              return Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: Column(
                  children: [
                    Row(
                      children: [
                        Expanded(
                          child: _selectorDesplegable(
                            tema,
                            label: 'Red',
                            valor: item['red'].toString(),
                            opciones: _opcionesRedes,
                            onChanged: (v) => setState(() => item['red'] = v ?? 'Instagram'),
                          ),
                        ),
                        if (_redesItems.length > 1)
                          IconButton(
                            icon: const Icon(Icons.delete_outline, color: Colors.red, size: 20),
                            onPressed: () => setState(() {
                              (item['ctrl'] as TextEditingController).dispose();
                              _redesItems.removeAt(idx);
                            }),
                          ),
                      ],
                    ),
                    const SizedBox(height: 6),
                    _campoTexto(
                      tema,
                      item['ctrl'] as TextEditingController,
                      'Usuario o enlace',
                      hint: '@usuario',
                    ),
                  ],
                ),
              );
            }),
            const SizedBox(height: 10),
            Row(
              children: [
                Expanded(
                  child: _botonGuardarBloque(
                    tema,
                    texto: _guardandoPublico ? 'Guardando...' : 'Guardar',
                    cargando: _guardandoPublico,
                    onPressed: _guardarBloquePublico,
                  ),
                ),
                const SizedBox(width: 8),
                OutlinedButton(
                  onPressed: () => setState(() => _editandoPublico = false),
                  child: const Text('Cancelar'),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }

  Widget _construirTarjetaPersonales(AppThemeController tema, bool esEscritorio) {
    final nombres = [_nombreCtrl.text.trim(), _segundoNombreCtrl.text.trim()].where((e) => e.isNotEmpty).join(' ');
    final apellidos = [_apellidoCtrl.text.trim(), _segundoApellidoCtrl.text.trim()].where((e) => e.isNotEmpty).join(' ');
    final resumen = '${_perfil['tipo_identificacion'] ?? 'V'}-${_perfil['cedula'] ?? ''} • $nombres $apellidos • $_sexoSel';

    return _tarjetaAcordeonBloque(
      tema,
      numero: 1,
      titulo: 'Datos Personales',
      resumen: resumen,
      completado: _personalesCompleto,
      expandido: _expandidoPersonales,
      onToggle: () => setState(() => _expandidoPersonales = !_expandidoPersonales),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          _filaDosColumnas(
            esEscritorio,
            _campoTexto(tema, _nombreCtrl, 'Primer Nombre *'),
            _campoTexto(tema, _segundoNombreCtrl, 'Segundo Nombre'),
          ),
          const SizedBox(height: 12),
          _filaDosColumnas(
            esEscritorio,
            _campoTexto(tema, _apellidoCtrl, 'Primer Apellido *'),
            _campoTexto(tema, _segundoApellidoCtrl, 'Segundo Apellido'),
          ),
          const SizedBox(height: 12),
          _filaDosColumnas(
            esEscritorio,
            _selectorDesplegable(
              tema,
              label: 'Género (Prefijo Dr./Dra.)',
              valor: _sexoSel,
              opciones: const ['Femenino', 'Masculino', 'Otro'],
              onChanged: (v) => setState(() => _sexoSel = v ?? 'Femenino'),
            ),
            _campoTexto(tema, _fnacCtrl, 'Fecha de Nacimiento (AAAA-MM-DD)', hint: '1985-06-15'),
          ),
          const SizedBox(height: 14),
          _botonGuardarBloque(
            tema,
            texto: _guardandoPersonales ? 'Guardando...' : 'Guardar Datos Personales',
            cargando: _guardandoPersonales,
            onPressed: _guardarBloquePersonales,
          ),
        ],
      ),
    );
  }

  Widget _construirTarjetaProfesionales(AppThemeController tema, bool esEscritorio) {
    final opcionesEsp = _especialidadesCatalogo
        .map((e) => (e is Map ? (e['nombre'] ?? '') : e).toString().trim())
        .where((n) => n.isNotEmpty)
        .toList();

    if (_especialidadSel.isNotEmpty && !opcionesEsp.contains(_especialidadSel)) {
      opcionesEsp.insert(0, _especialidadSel);
    }
    if (opcionesEsp.isEmpty) {
      opcionesEsp.addAll(const [
        'Ginecología y Obstetricia',
        'Medicina General',
        'Pediatría',
        'Cardiología',
        'Dermatología',
      ]);
    }

    final resumen =
        '$_especialidadSel • MPPS: ${_mppsCtrl.text.trim().isNotEmpty ? _mppsCtrl.text.trim() : 'Pendiente'} • CMM: ${_cmmCtrl.text.trim().isNotEmpty ? _cmmCtrl.text.trim() : 'Pendiente'}';

    return _tarjetaAcordeonBloque(
      tema,
      numero: 2,
      titulo: 'Datos Profesionales',
      resumen: resumen,
      completado: _profesionalesCompleto,
      expandido: _expandidoProfesionales,
      onToggle: () => setState(() => _expandidoProfesionales = !_expandidoProfesionales),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          _filaDosColumnas(
            esEscritorio,
            _campoTexto(tema, _ocupacionCtrl, 'Ocupación / Profesión', hint: 'Médico Cirujano'),
            _campoTexto(tema, _universidadCtrl, 'Universidad (Institución de egreso)', hint: 'Universidad Central de Venezuela'),
          ),
          const SizedBox(height: 12),
          _selectorDesplegable(
            tema,
            label: 'Especialidad (Catálogo gm_especialidades)',
            valor: opcionesEsp.contains(_especialidadSel) ? _especialidadSel : opcionesEsp.first,
            opciones: opcionesEsp,
            onChanged: (v) => setState(() => _especialidadSel = v ?? opcionesEsp.first),
          ),
          const SizedBox(height: 12),
          _filaDosColumnas(
            esEscritorio,
            _campoTexto(tema, _mppsCtrl, 'Matrícula MPPS', hint: 'Ej: 72170'),
            _campoTexto(tema, _cmmCtrl, 'Colegio de Médicos (CMM)', hint: 'Ej: 19023'),
          ),
          const SizedBox(height: 14),
          _botonGuardarBloque(
            tema,
            texto: _guardandoProfesionales ? 'Guardando...' : 'Guardar Datos Profesionales',
            cargando: _guardandoProfesionales,
            onPressed: _guardarBloqueProfesionales,
          ),
        ],
      ),
    );
  }

  Widget _construirTarjetaFiscales(AppThemeController tema, bool esEscritorio) {
    final resumen = _rifNumCtrl.text.trim().isNotEmpty
        ? 'RIF: $_rifTipoSel-${_rifNumCtrl.text.trim()} • Factura #${_inicioFacturaCtrl.text} • Presup. #${_inicioPresupuestoCtrl.text}'
        : 'RIF, dirección fiscal e inicio correlativo de factura / control y presupuesto';

    return _tarjetaAcordeonBloque(
      tema,
      numero: 3,
      titulo: 'Datos Fiscales y Correlativos',
      resumen: resumen,
      completado: _fiscalesCompleto,
      expandido: _expandidoFiscales,
      onToggle: () => setState(() => _expandidoFiscales = !_expandidoFiscales),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              SizedBox(
                width: 95,
                child: _selectorDesplegable(
                  tema,
                  label: 'Tipo RIF',
                  valor: _rifTipoSel,
                  opciones: const ['V', 'J', 'E'],
                  onChanged: (v) => setState(() => _rifTipoSel = v ?? 'V'),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: _campoTexto(tema, _rifNumCtrl, 'Número de RIF (solo números) *', hint: 'Ej: 180091479'),
              ),
            ],
          ),
          const SizedBox(height: 12),
          _filaDosColumnas(
            esEscritorio,
            _campoTexto(tema, _paisFiscalCtrl, 'País Fiscal', hint: 'Venezuela'),
            _campoTexto(tema, _estadoFiscalCtrl, 'Estado / Provincia', hint: 'Distrito Capital / Miranda'),
          ),
          const SizedBox(height: 12),
          _campoTexto(tema, _direccionFiscalCtrl, 'Dirección Fiscal completa', maxLines: 2),
          const SizedBox(height: 12),
          _filaDosColumnas(
            esEscritorio,
            _campoNumerico(
              tema,
              _inicioFacturaCtrl,
              'Inicio N° Factura (= N° Control) *',
              hint: 'Ej: 1',
            ),
            _campoNumerico(
              tema,
              _inicioPresupuestoCtrl,
              'Inicio N° Presupuesto *',
              hint: 'Ej: 1',
            ),
          ),
          const SizedBox(height: 14),
          _botonGuardarBloque(
            tema,
            texto: _guardandoFiscales ? 'Guardando...' : 'Guardar Datos Fiscales',
            cargando: _guardandoFiscales,
            onPressed: _guardarBloqueFiscales,
          ),
        ],
      ),
    );
  }

  Widget _construirTarjetaBancarios(AppThemeController tema, bool esEscritorio) {
    final guardados = (_perfil['metodos_cobro'] is List) ? (_perfil['metodos_cobro'] as List) : [];
    final resumen = guardados.isNotEmpty
        ? guardados.map((m) {
            if (m is! Map) return '';
            final etiqueta = m['tipo'] == 'pago_movil' ? 'Pago Móvil' : 'Transferencia';
            return '$etiqueta (${m['banco']})';
          }).where((s) => s.isNotEmpty).join(' • ')
        : 'Pago Móvil y Transferencia Bancaria (Bancos de Venezuela con código SUDEBAN)';

    return _tarjetaAcordeonBloque(
      tema,
      numero: 4,
      titulo: 'Datos Bancarios / Métodos de Cobro',
      resumen: resumen,
      completado: _bancariosCompleto,
      expandido: _expandidoBancarios,
      onToggle: () => setState(() => _expandidoBancarios = !_expandidoBancarios),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Text(
                'Cuentas habilitadas para recibir pagos de pacientes',
                style: TextStyle(fontSize: 13, fontWeight: FontWeight.w600, color: tema.textSecondary),
              ),
              TextButton.icon(
                onPressed: () {
                  setState(() {
                    _metodosCobroItems.add(_crearItemMetodoCobro());
                  });
                },
                icon: Icon(Icons.add_circle_outline, size: 18, color: tema.primary),
                label: Text('+ Agregar Método', style: TextStyle(color: tema.primary, fontWeight: FontWeight.bold)),
              ),
            ],
          ),
          const SizedBox(height: 8),
          ...List.generate(_metodosCobroItems.length, (idx) {
            final item = _metodosCobroItems[idx];
            final tipoActual = item['tipo'].toString();
            final esPagoMovil = tipoActual == 'pago_movil';

            return Container(
              margin: const EdgeInsets.only(bottom: 12),
              padding: const EdgeInsets.all(14),
              decoration: BoxDecoration(
                color: tema.surface,
                borderRadius: BorderRadius.circular(10),
                border: Border.all(color: tema.borderSoft),
              ),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: [
                      Text(
                        'Método de Cobro #${idx + 1}',
                        style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.bold, color: tema.primary),
                      ),
                      if (_metodosCobroItems.length > 1)
                        IconButton(
                          icon: const Icon(Icons.delete_outline, color: Colors.red, size: 20),
                          onPressed: () {
                            setState(() {
                              (item['cedulaCtrl'] as TextEditingController).dispose();
                              (item['telefonoCtrl'] as TextEditingController).dispose();
                              (item['cuentaCtrl'] as TextEditingController).dispose();
                              _metodosCobroItems.removeAt(idx);
                            });
                          },
                        ),
                    ],
                  ),
                  const SizedBox(height: 8),
                  _filaDosColumnas(
                    esEscritorio,
                    _selectorDesplegable(
                      tema,
                      label: 'Tipo de Método *',
                      valor: esPagoMovil ? 'Pago Móvil' : 'Transferencia Bancaria',
                      opciones: const ['Pago Móvil', 'Transferencia Bancaria'],
                      onChanged: (v) {
                        setState(() {
                          item['tipo'] = (v == 'Transferencia Bancaria') ? 'transferencia' : 'pago_movil';
                        });
                      },
                    ),
                    _selectorDesplegable(
                      tema,
                      label: 'Banco (Venezuela) *',
                      valor: item['banco'].toString(),
                      opciones: _bancosVenezuela,
                      onChanged: (v) => setState(() => item['banco'] = v ?? _bancosVenezuela.first),
                    ),
                  ),
                  const SizedBox(height: 10),
                  Row(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      SizedBox(
                        width: 90,
                        child: _selectorDesplegable(
                          tema,
                          label: 'Doc.',
                          valor: item['cedula_tipo'].toString(),
                          opciones: const ['V', 'E', 'J'],
                          onChanged: (v) => setState(() => item['cedula_tipo'] = v ?? 'V'),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: _campoNumerico(
                          tema,
                          item['cedulaCtrl'] as TextEditingController,
                          'Cédula de Identidad *',
                          hint: 'Ej: 18009147',
                        ),
                      ),
                      if (esPagoMovil) ...[
                        const SizedBox(width: 10),
                        Expanded(
                          child: _campoNumerico(
                            tema,
                            item['telefonoCtrl'] as TextEditingController,
                            'Teléfono Pago Móvil *',
                            hint: 'Ej: 04141234567',
                          ),
                        ),
                      ],
                    ],
                  ),
                  if (!esPagoMovil) ...[
                    const SizedBox(height: 10),
                    _campoNumerico(
                      tema,
                      item['cuentaCtrl'] as TextEditingController,
                      'Número de Cuenta Bancaria (20 dígitos)',
                      hint: 'Ej: 01020123456789012345',
                    ),
                  ],
                ],
              ),
            );
          }),
          const SizedBox(height: 6),
          _botonGuardarBloque(
            tema,
            texto: _guardandoBancarios ? 'Guardando...' : 'Guardar Métodos de Cobro',
            cargando: _guardandoBancarios,
            onPressed: _guardarBloqueBancarios,
          ),
        ],
      ),
    );
  }

  Widget _tarjetaAcordeonBloque(
    AppThemeController tema, {
    required int numero,
    required String titulo,
    required String resumen,
    required bool completado,
    required bool expandido,
    required VoidCallback onToggle,
    required Widget child,
  }) {
    final colorBorde = completado ? Colors.green.shade300 : (expandido ? tema.primary : tema.borderSoft);

    return Container(
      decoration: BoxDecoration(
        color: tema.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: colorBorde, width: expandido ? 1.5 : 1),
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
            onTap: onToggle,
            borderRadius: BorderRadius.circular(14),
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 14),
              child: Row(
                children: [
                  CircleAvatar(
                    radius: 17,
                    backgroundColor: completado ? Colors.green.shade600 : tema.primary.withValues(alpha: 0.14),
                    child: completado
                        ? const Icon(Icons.check, color: Colors.white, size: 19)
                        : Text(
                            '$numero',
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
                                titulo,
                                style: TextStyle(fontSize: 15.5, fontWeight: FontWeight.bold, color: tema.textPrimary),
                              ),
                            ),
                            const SizedBox(width: 8),
                            if (completado)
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
                          resumen,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: TextStyle(fontSize: 12.5, color: tema.textSecondary),
                        ),
                      ],
                    ),
                  ),
                  Icon(
                    expandido ? Icons.keyboard_arrow_up : Icons.keyboard_arrow_down,
                    color: tema.textSecondary,
                  ),
                ],
              ),
            ),
          ),
          if (expandido) ...[
            Divider(height: 1, color: tema.borderSoft),
            Padding(
              padding: const EdgeInsets.all(18),
              child: child,
            ),
          ],
        ],
      ),
    );
  }

  Widget _construirSeccionQrRecepcion(AppThemeController tema, bool esEscritorio) {
    return Container(
      padding: const EdgeInsets.all(22),
      decoration: BoxDecoration(
        color: tema.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: tema.borderSoft),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(Icons.qr_code_2_rounded, color: tema.primary, size: 24),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  'Código QR de Recepción y Sala de Espera',
                  style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold, color: tema.textPrimary),
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                decoration: BoxDecoration(
                  color: tema.primary.withValues(alpha: 0.1),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Text(
                  'QR Fijo del Consultorio',
                  style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: tema.primary),
                ),
              ),
            ],
          ),
          const Divider(height: 24),
          Flex(
            direction: esEscritorio ? Axis.horizontal : Axis.vertical,
            crossAxisAlignment: esEscritorio ? CrossAxisAlignment.center : CrossAxisAlignment.stretch,
            children: [
              Center(
                child: Container(
                  padding: const EdgeInsets.all(14),
                  decoration: BoxDecoration(
                    color: Colors.white,
                    borderRadius: BorderRadius.circular(14),
                    border: Border.all(color: tema.primary.withValues(alpha: 0.35), width: 2),
                    boxShadow: [
                      BoxShadow(
                        color: tema.primaryDark.withValues(alpha: 0.06),
                        blurRadius: 10,
                        offset: const Offset(0, 4),
                      ),
                    ],
                  ),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Image.network(
                        _urlImagenQr(size: 175),
                        width: 175,
                        height: 175,
                        fit: BoxFit.contain,
                        errorBuilder: (_, __, ___) => SizedBox(
                          width: 175,
                          height: 175,
                          child: Column(
                            mainAxisAlignment: MainAxisAlignment.center,
                            children: [
                              Icon(Icons.qr_code_2, size: 64, color: tema.primary),
                              const SizedBox(height: 8),
                              Text('Médico ID: #$_medicoId', style: const TextStyle(fontWeight: FontWeight.bold)),
                            ],
                          ),
                        ),
                      ),
                      const SizedBox(height: 8),
                      Text(
                        'ESCANEA PARA ANUNCIAR TU LLEGADA',
                        style: TextStyle(fontSize: 10, fontWeight: FontWeight.bold, color: tema.primaryDark),
                      ),
                    ],
                  ),
                ),
              ),
              SizedBox(width: esEscritorio ? 24 : 0, height: esEscritorio ? 0 : 18),
              Expanded(
                flex: esEscritorio ? 1 : 0,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'Automatiza el ingreso de tus pacientes en recepción',
                      style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: tema.textPrimary),
                    ),
                    const SizedBox(height: 8),
                    Text(
                      'Este código QR es fijo y exclusivo de tu consultorio. Imprímelo y colócalo en la recepción para que tus pacientes lo escaneen al llegar:\n'
                      '• Valida automáticamente si el paciente tiene cita agendada hoy.\n'
                      '• Cambia el estatus de la cita de Reservada a En Espera.\n'
                      '• Si el día está configurado por Orden de Llegada, le asigna su número correlativo de turno automáticamente.',
                      style: TextStyle(fontSize: 13, height: 1.45, color: tema.textSecondary),
                    ),
                    const SizedBox(height: 14),
                    Container(
                      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                      decoration: BoxDecoration(
                        color: tema.background,
                        borderRadius: BorderRadius.circular(10),
                        border: Border.all(color: tema.borderSoft),
                      ),
                      child: Row(
                        children: [
                          Icon(Icons.link, size: 17, color: tema.primary),
                          const SizedBox(width: 8),
                          Expanded(
                            child: SelectableText(
                              _urlCheckinQr,
                              style: TextStyle(fontSize: 12, color: tema.textPrimary, fontWeight: FontWeight.w500),
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 14),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        ElevatedButton.icon(
                          style: ElevatedButton.styleFrom(
                            backgroundColor: tema.primary,
                            foregroundColor: Colors.white,
                            padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 12),
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                          ),
                          onPressed: _abrirQrParaImprimir,
                          icon: const Icon(Icons.print_outlined, size: 18),
                          label: const Text('Descargar / Imprimir QR', style: TextStyle(fontWeight: FontWeight.bold)),
                        ),
                        OutlinedButton.icon(
                          style: OutlinedButton.styleFrom(
                            foregroundColor: tema.primary,
                            side: BorderSide(color: tema.primary),
                            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                          ),
                          onPressed: _copiarEnlaceQr,
                          icon: const Icon(Icons.copy_rounded, size: 17),
                          label: const Text('Copiar Enlace QR'),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _construirSeccionBiolinkUnico(AppThemeController tema) {
    return Container(
      padding: const EdgeInsets.all(22),
      decoration: BoxDecoration(
        color: tema.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: tema.borderSoft),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(Icons.share_arrival_time_outlined, color: tema.primary, size: 24),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  'BioLink Único de Consulta',
                  style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold, color: tema.textPrimary),
                ),
              ),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                decoration: BoxDecoration(
                  color: tema.primary.withValues(alpha: 0.1),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Text(
                  'Enlace Público',
                  style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: tema.primary),
                ),
              ),
            ],
          ),
          const Divider(height: 24),
          Text(
            'Comparte tu enlace directo en Instagram, WhatsApp o redes sociales',
            style: TextStyle(fontSize: 15, fontWeight: FontWeight.bold, color: tema.textPrimary),
          ),
          const SizedBox(height: 8),
          Text(
            'Cualquier paciente que ingrese a tu BioLink podrá conocer tu perfil profesional sin iniciar sesión:\n'
            '• Consultar tus servicios, combos y tarifas en USD / Bs.\n'
            '• Ver tus sedes de atención, horarios y disponibilidad.\n'
            '• Solicitar presupuestos formales o agendar su cita médica directamente.',
            style: TextStyle(fontSize: 13, height: 1.45, color: tema.textSecondary),
          ),
          const SizedBox(height: 14),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: TextField(
                  controller: _biolinkSlugCtrl,
                  onChanged: (_) => setState(() {}),
                  decoration: InputDecoration(
                    labelText: 'Identificador personalizado (Slug) *',
                    hintText: 'Ej: dra-maria-perez',
                    prefixText: '/dr/',
                    filled: true,
                    fillColor: tema.background,
                    border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                    suffixIcon: IconButton(
                      tooltip: 'Sugerir slug desde mi nombre',
                      onPressed: _regenerarSlugSugerido,
                      icon: Icon(Icons.auto_fix_high_rounded, color: tema.primary, size: 20),
                    ),
                  ),
                ),
              ),
              const SizedBox(width: 10),
              SizedBox(
                height: 54,
                child: ElevatedButton.icon(
                  style: ElevatedButton.styleFrom(
                    backgroundColor: tema.primary,
                    foregroundColor: Colors.white,
                    padding: const EdgeInsets.symmetric(horizontal: 16),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                  ),
                  onPressed: _guardandoBiolink ? null : _guardarBiolinkSlug,
                  icon: _guardandoBiolink
                      ? const SizedBox(
                          width: 16,
                          height: 16,
                          child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2),
                        )
                      : const Icon(Icons.save_outlined, size: 18),
                  label: Text(
                    _guardandoBiolink ? 'Guardando...' : 'Guardar',
                    style: const TextStyle(fontWeight: FontWeight.bold),
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
            decoration: BoxDecoration(
              color: tema.background,
              borderRadius: BorderRadius.circular(10),
              border: Border.all(color: tema.borderSoft),
            ),
            child: Row(
              children: [
                Icon(Icons.public_rounded, size: 17, color: tema.primary),
                const SizedBox(width: 8),
                Expanded(
                  child: SelectableText(
                    _urlBiolinkPublico,
                    style: TextStyle(fontSize: 12, color: tema.textPrimary, fontWeight: FontWeight.w600),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(height: 14),
          Wrap(
            spacing: 10,
            runSpacing: 10,
            children: [
              ElevatedButton.icon(
                style: ElevatedButton.styleFrom(
                  backgroundColor: tema.primary,
                  foregroundColor: Colors.white,
                  padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                ),
                onPressed: _copiarBiolink,
                icon: const Icon(Icons.copy_rounded, size: 17),
                label: const Text('Copiar BioLink', style: TextStyle(fontWeight: FontWeight.bold)),
              ),
              OutlinedButton.icon(
                style: OutlinedButton.styleFrom(
                  foregroundColor: tema.primary,
                  side: BorderSide(color: tema.primary),
                  padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                ),
                onPressed: _abrirVistaPreviaBiolink,
                icon: const Icon(Icons.open_in_new_rounded, size: 17),
                label: const Text('Vista Previa'),
              ),
              OutlinedButton.icon(
                style: OutlinedButton.styleFrom(
                  foregroundColor: const Color(0xFF128C7E),
                  side: const BorderSide(color: Color(0xFF128C7E)),
                  padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                ),
                onPressed: _compartirBiolinkWhatsapp,
                icon: const Icon(Icons.share_rounded, size: 17),
                label: const Text('Compartir por WhatsApp'),
              ),
            ],
          ),
        ],
      ),
    );
  }

  Widget _construirSeccionCalendarios(
    AppThemeController tema,
    bool esEscritorio,
    bool habilitado,
    List sedesGuardadas,
  ) {
    final sedeDefault = sedesGuardadas.isNotEmpty ? sedesGuardadas.first.toString() : 'Sede Principal';
    final tieneCalendario = _calendarios.isNotEmpty;
    final mostrarFormulario = (!tieneCalendario && habilitado) || _editandoCalendarioExistente;

    return Container(
      padding: const EdgeInsets.all(22),
      decoration: BoxDecoration(
        color: tema.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: tema.borderSoft),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(Icons.calendar_month_outlined, color: tema.primary, size: 22),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  'Mi Calendario y Horario de Atención',
                  style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold, color: tema.textPrimary),
                ),
              ),
              if (tieneCalendario && !_editandoCalendarioExistente)
                Container(
                  padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                  decoration: BoxDecoration(
                    color: Colors.green.shade50,
                    borderRadius: BorderRadius.circular(12),
                    border: Border.all(color: Colors.green.shade300),
                  ),
                  child: Text(
                    '${_calendarios.length} Calendario Activo',
                    style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: Colors.green.shade800),
                  ),
                ),
            ],
          ),
          const Divider(height: 24),
          if (tieneCalendario) ...[
            ..._calendarios.map((calRaw) {
              final cal = calRaw as Map;
              final diasMap = cal['dias_config'] is Map ? (cal['dias_config'] as Map) : {};
              final resumenDias = diasMap.values.map((v) {
                if (v is! Map) return '';
                final mod = v['modalidad'] == 'orden_llegada'
                    ? 'Orden llegada (${v['cupos_dia'] ?? 8} cupos)'
                    : 'Bloques (${v['hora_inicio']}-${v['hora_fin']})';
                return '${v['label'] ?? ''}: $mod';
              }).where((s) => s.isNotEmpty).join(' • ');

              return Container(
                margin: const EdgeInsets.only(bottom: 14),
                padding: const EdgeInsets.all(16),
                decoration: BoxDecoration(
                  color: tema.background,
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(color: tema.primary.withValues(alpha: 0.4)),
                ),
                child: Wrap(
                  alignment: WrapAlignment.spaceBetween,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  spacing: 12,
                  runSpacing: 12,
                  children: [
                    Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          (cal['nombre_calendario'] ?? 'Calendario Médico').toString(),
                          style: TextStyle(fontSize: 16, fontWeight: FontWeight.bold, color: tema.primary),
                        ),
                        const SizedBox(height: 4),
                        Text(
                          resumenDias.isNotEmpty
                              ? resumenDias
                              : 'Bloque: ${cal['duracion_bloque']} min • Cupos: ${cal['cupos_por_bloque']}',
                          style: TextStyle(fontSize: 12, color: tema.textSecondary),
                        ),
                      ],
                    ),
                    Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        OutlinedButton.icon(
                          onPressed: () => _iniciarEdicionCalendario(cal, sedesGuardadas),
                          icon: const Icon(Icons.edit_outlined, size: 17),
                          label: const Text('Editar Calendario'),
                        ),
                        const SizedBox(width: 8),
                        IconButton(
                          tooltip: 'Eliminar calendario',
                          icon: const Icon(Icons.delete_outline, color: Colors.red),
                          onPressed: () => _eliminarCalendario(int.tryParse(cal['id'].toString()) ?? 0),
                        ),
                      ],
                    ),
                  ],
                ),
              );
            }),
          ] else if (!habilitado) ...[
            Container(
              padding: const EdgeInsets.all(16),
              decoration: BoxDecoration(
                color: Colors.amber.shade50,
                borderRadius: BorderRadius.circular(12),
                border: Border.all(color: Colors.amber.shade300),
              ),
              child: Row(
                children: [
                  Icon(Icons.warning_amber_rounded, color: Colors.amber.shade800, size: 26),
                  const SizedBox(width: 12),
                  Expanded(
                    child: Text(
                      'Completa los Datos Fiscales (RIF) y al menos una Sede de Atención hasta ver el check verde para habilitar tu calendario.',
                      style: TextStyle(fontSize: 13, color: Colors.amber.shade900, fontWeight: FontWeight.w600),
                    ),
                  ),
                ],
              ),
            ),
          ],
          if (mostrarFormulario) ...[
            if (_editandoCalendarioExistente)
              Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Text('Editando Calendario', style: TextStyle(fontWeight: FontWeight.bold, color: tema.primary)),
                    TextButton(
                      onPressed: () => setState(() {
                        _editandoCalendarioExistente = false;
                        _calendarioEditandoId = 0;
                      }),
                      child: const Text('Cancelar edición'),
                    ),
                  ],
                ),
              ),
            _campoTexto(tema, _calNombreCtrl, 'Nombre del Calendario *', hint: 'Ej: Consulta Ginecológica Sede Principal'),
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: _diasSemana.map((d) {
                final key = d['key'] as String;
                final label = d['label'] as String;
                final activo = _diasSeleccionados.containsKey(key);
                return FilterChip(
                  label: Text(label),
                  selected: activo,
                  selectedColor: tema.primary.withValues(alpha: 0.2),
                  checkmarkColor: tema.primary,
                  onSelected: (sel) {
                    setState(() {
                      if (sel) {
                        _diasSeleccionados[key] = {
                          'label': label,
                          'modalidad': 'bloques',
                          'sede': sedeDefault,
                          'hora_inicio': '08:00',
                          'hora_fin': '12:00',
                          'cupos_dia': '8',
                        };
                      } else {
                        _diasSeleccionados.remove(key);
                      }
                    });
                  },
                );
              }).toList(),
            ),
            if (_diasSeleccionados.isNotEmpty) ...[
              const SizedBox(height: 14),
              ..._diasSeleccionados.entries.map((entry) {
                final diaKey = entry.key as String;
                final conf = entry.value as Map;
                final sedesLista = sedesGuardadas.isNotEmpty
                    ? sedesGuardadas.map((e) => e.toString()).toList()
                    : <String>[conf['sede']?.toString() ?? 'Sede Principal'];

                return Container(
                  margin: const EdgeInsets.only(bottom: 10),
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: tema.background,
                    borderRadius: BorderRadius.circular(10),
                    border: Border.all(color: tema.borderSoft),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(conf['label'] ?? diaKey, style: TextStyle(fontWeight: FontWeight.bold, color: tema.textPrimary)),
                      const SizedBox(height: 8),
                      Wrap(
                        spacing: 10,
                        runSpacing: 10,
                        children: [
                          SizedBox(
                            width: 220,
                            child: _selectorDesplegable(
                              tema,
                              label: 'Sede',
                              valor: sedesLista.contains(conf['sede']) ? conf['sede'] : sedesLista.first,
                              opciones: sedesLista,
                              onChanged: (v) => setState(() => conf['sede'] = v ?? sedesLista.first),
                            ),
                          ),
                          SizedBox(
                            width: 210,
                            child: _selectorDesplegable(
                              tema,
                              label: 'Modalidad',
                              valor: conf['modalidad'] == 'orden_llegada' ? 'Por orden de llegada' : 'Por horario / bloques',
                              opciones: const ['Por horario / bloques', 'Por orden de llegada'],
                              onChanged: (v) {
                                setState(() {
                                  conf['modalidad'] = (v == 'Por orden de llegada') ? 'orden_llegada' : 'bloques';
                                });
                              },
                            ),
                          ),
                          SizedBox(
                            width: 105,
                            child: TextFormField(
                              initialValue: conf['hora_inicio'],
                              decoration: const InputDecoration(labelText: 'Inicio', border: OutlineInputBorder(), isDense: true),
                              onChanged: (v) => conf['hora_inicio'] = v,
                            ),
                          ),
                          SizedBox(
                            width: 105,
                            child: TextFormField(
                              initialValue: conf['hora_fin'],
                              decoration: const InputDecoration(labelText: 'Fin', border: OutlineInputBorder(), isDense: true),
                              onChanged: (v) => conf['hora_fin'] = v,
                            ),
                          ),
                          if (conf['modalidad'] == 'orden_llegada')
                            SizedBox(
                              width: 115,
                              child: TextFormField(
                                initialValue: conf['cupos_dia'].toString(),
                                keyboardType: TextInputType.number,
                                decoration: const InputDecoration(labelText: 'Cupos día', border: OutlineInputBorder(), isDense: true),
                                onChanged: (v) => conf['cupos_dia'] = v,
                              ),
                            ),
                        ],
                      ),
                    ],
                  ),
                );
              }),
            ],
            const SizedBox(height: 12),
            _filaDosColumnas(
              esEscritorio,
              _selectorDesplegable(
                tema,
                label: 'Duración del Bloque',
                valor: '$_calDuracion minutos',
                opciones: const ['15 minutos', '30 minutos', '45 minutos', '60 minutos'],
                onChanged: (v) => setState(() => _calDuracion = int.tryParse((v ?? '30').split(' ').first) ?? 30),
              ),
              _campoTexto(tema, _calCuposCtrl, 'Cupos por Bloque', hint: '1'),
            ),
            const SizedBox(height: 12),
            _filaDosColumnas(
              esEscritorio,
              _selectorDesplegable(
                tema,
                label: 'Buffer de Anticipación',
                valor: _calAppointmentBuffer == 'none' ? 'Sin buffer' : '24 horas antes',
                opciones: const ['24 horas antes', 'Sin buffer'],
                onChanged: (v) => setState(() => _calAppointmentBuffer = (v == 'Sin buffer') ? 'none' : '24 hours'),
              ),
              _selectorDesplegable(
                tema,
                label: 'Estado Inicial de Cita',
                valor: _calDefaultStatus == 'pendiente' ? 'Pendiente' : 'Aprobar Inmediatamente',
                opciones: const ['Aprobar Inmediatamente', 'Pendiente'],
                onChanged: (v) => setState(() => _calDefaultStatus = (v == 'Pendiente') ? 'pendiente' : 'reservada'),
              ),
            ),
            const SizedBox(height: 14),
            _botonGuardarBloque(
              tema,
              texto: _guardandoCalendario
                  ? 'Guardando...'
                  : (_editandoCalendarioExistente ? 'Actualizar Calendario' : 'Guardar Calendario'),
              cargando: _guardandoCalendario,
              onPressed: _guardarCalendario,
            ),
          ],
        ],
      ),
    );
  }

  Widget _construirSeccionAsistentes(AppThemeController tema, bool esEscritorio) {
    return Container(
      padding: const EdgeInsets.all(22),
      decoration: BoxDecoration(
        color: tema.surface,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: tema.borderSoft),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(Icons.support_agent_outlined, color: tema.primary, size: 22),
              const SizedBox(width: 10),
              Text('Mi Equipo de Asistentes', style: TextStyle(fontSize: 17, fontWeight: FontWeight.bold, color: tema.textPrimary)),
            ],
          ),
          const Divider(height: 24),
          _filaDosColumnas(
            esEscritorio,
            _campoTexto(tema, _asisNombreCtrl, 'Nombre *'),
            _campoTexto(tema, _asisApellidoCtrl, 'Apellido *'),
          ),
          const SizedBox(height: 12),
          _filaDosColumnas(
            esEscritorio,
            _campoTexto(tema, _asisCedulaCtrl, 'Cédula *'),
            _campoTexto(tema, _asisWhatsappCtrl, 'WhatsApp *', hint: '584121234567'),
          ),
          const SizedBox(height: 12),
          _campoTexto(tema, _asisEmailCtrl, 'Correo Electrónico'),
          const SizedBox(height: 14),
          _botonGuardarBloque(
            tema,
            texto: _guardandoAsistente ? 'Registrando...' : 'Agregar Asistente',
            cargando: _guardandoAsistente,
            onPressed: _crearAsistente,
          ),
          if (_asistentes.isNotEmpty) ...[
            const Divider(height: 26),
            ..._asistentes.map((asis) {
              return ListTile(
                contentPadding: EdgeInsets.zero,
                leading: CircleAvatar(
                  backgroundColor: tema.primary.withValues(alpha: 0.12),
                  child: Icon(Icons.person_outline, color: tema.primary),
                ),
                title: Text('${asis['nombre'] ?? ''} ${asis['apellido'] ?? ''}', style: const TextStyle(fontWeight: FontWeight.bold)),
                subtitle: Text('Cédula: ${asis['cedula'] ?? ''} • WhatsApp: ${asis['whatsapp'] ?? ''}'),
                trailing: IconButton(
                  icon: const Icon(Icons.delete_outline, color: Colors.red),
                  onPressed: () => _eliminarAsistente(int.tryParse((asis['user_id'] ?? '0').toString()) ?? 0),
                ),
              );
            }),
          ],
        ],
      ),
    );
  }

  Widget _filaInfo(AppThemeController tema, String etiqueta, String valor) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: RichText(
        text: TextSpan(
          style: TextStyle(fontSize: 13.5, color: tema.textPrimary),
          children: [
            TextSpan(text: '$etiqueta ', style: const TextStyle(fontWeight: FontWeight.bold)),
            TextSpan(text: valor, style: TextStyle(color: tema.textSecondary)),
          ],
        ),
      ),
    );
  }

  Widget _filaDosColumnas(bool esEscritorio, Widget izq, Widget der) {
    if (!esEscritorio) {
      return Column(
        children: [
          izq,
          const SizedBox(height: 12),
          der,
        ],
      );
    }
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(child: izq),
        const SizedBox(width: 12),
        Expanded(child: der),
      ],
    );
  }

  Widget _botonGuardarBloque(
    AppThemeController tema, {
    required String texto,
    required bool cargando,
    required VoidCallback onPressed,
  }) {
    return ElevatedButton.icon(
      style: ElevatedButton.styleFrom(
        backgroundColor: tema.primary,
        foregroundColor: Colors.white,
        padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 13),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
      ),
      onPressed: cargando ? null : onPressed,
      icon: cargando
          ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2))
          : const Icon(Icons.save_outlined, size: 18),
      label: Text(texto, style: const TextStyle(fontWeight: FontWeight.w600)),
    );
  }

  Widget _campoTexto(
    AppThemeController tema,
    TextEditingController ctrl,
    String label, {
    String? hint,
    int maxLines = 1,
    Function(String)? onChanged,
  }) {
    return TextField(
      controller: ctrl,
      maxLines: maxLines,
      onChanged: onChanged,
      decoration: InputDecoration(
        labelText: label,
        hintText: hint,
        filled: true,
        fillColor: tema.surface,
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
      ),
    );
  }

  Widget _campoNumerico(
    AppThemeController tema,
    TextEditingController ctrl,
    String label, {
    String? hint,
    String? helperText,
  }) {
    return TextField(
      controller: ctrl,
      keyboardType: TextInputType.number,
      inputFormatters: [FilteringTextInputFormatter.digitsOnly],
      decoration: InputDecoration(
        labelText: label,
        hintText: hint,
        helperText: helperText,
        helperMaxLines: 2,
        filled: true,
        fillColor: tema.surface,
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
      ),
    );
  }

  Widget _selectorDesplegable(
    AppThemeController tema, {
    required String label,
    required String valor,
    required List opciones,
    required Function(String?) onChanged,
  }) {
    final listaLimpia = opciones.map((e) => e.toString()).toSet().toList();
    final valorValido = listaLimpia.contains(valor) ? valor : listaLimpia.first;

    return DropdownButtonFormField<String>(
      value: valorValido,
      isExpanded: true,
      decoration: InputDecoration(
        labelText: label,
        filled: true,
        fillColor: tema.surface,
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
      ),
      items: listaLimpia
          .map((op) => DropdownMenuItem<String>(value: op, child: Text(op, overflow: TextOverflow.ellipsis)))
          .toList(),
      onChanged: onChanged,
    );
  }
}