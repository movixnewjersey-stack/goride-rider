import 'dart:async';

import '../api/api_client.dart';
import '../config/app_config.dart';
import 'push_gateway.dart';
import 'push_notice.dart';

/// Registra el token FCM del teléfono en el servidor mientras haya sesión,
/// para que el servidor avise al pasajero (conductor aceptó / llegó / viaje
/// finalizado / mensaje del conductor). Nunca lanza: un fallo de avisos no
/// debe afectar al resto de la app.
class PushService {
  PushService({
    required PushGateway gateway,
    required ApiClient api,
    required String Function() language,
    void Function(PushNotice notice)? onForegroundMessage,
    this.stopTimeout = const Duration(seconds: 4),
  })  : _gateway = gateway,
        _api = api,
        _language = language,
        _onForegroundMessage = onForegroundMessage;

  final PushGateway _gateway;
  final ApiClient _api;
  final String Function() _language;
  final void Function(PushNotice notice)? _onForegroundMessage;

  /// Tiempo máximo de cada paso de [stop]: un fallo de red o de Firebase no puede colgar el cierre de sesión.
  final Duration stopTimeout;

  static const String _p = AppConfig.riderPrefix;

  StreamSubscription<String>? _refreshSub;
  StreamSubscription<PushNotice>? _foregroundSub;
  bool _active = false;
  bool _registered = false;

  bool get isActive => _active;

  /// Empieza a registrar el token (idempotente).
  Future<void> start() async {
    if (_active) {
      return;
    }
    _active = true;
    try {
      await _gateway.requestPermission();
      final token = await _gateway.token();
      if (token != null && token.isNotEmpty) {
        await _register(token);
      }
    } catch (_) {}
    if (!_active) {
      return;
    }
    _refreshSub = _gateway.tokenRefresh.listen((t) => unawaited(_register(t)));
    _foregroundSub = _gateway.foregroundMessages.listen((n) => _onForegroundMessage?.call(n));
  }

  /// Si el último registro no llegó al servidor (sin red, plugin inactivo…), lo reintenta.
  Future<void> retryIfNeeded() async {
    if (_active && !_registered) {
      await refresh();
    }
  }

  /// Vuelve a enviar el token (p. ej. si cambió el idioma elegido).
  Future<void> refresh() async {
    if (!_active) {
      return;
    }
    final token = await _gateway.token();
    if (token != null && token.isNotEmpty) {
      await _register(token);
    }
  }

  /// Deja de escuchar. Con [unregister] también quita el token del servidor
  /// (hay que llamarlo ANTES de borrar la sesión, porque usa el Bearer).
  ///
  /// Devuelve `true` si todo salió bien (o no se pidió quitar el token) y `false` si el
  /// servidor o Firebase no respondieron a tiempo. Nunca lanza ni se cuelga.
  Future<bool> stop({bool unregister = false}) async {
    _active = false;
    _registered = false;
    final refreshSub = _refreshSub;
    final foregroundSub = _foregroundSub;
    _refreshSub = null;
    _foregroundSub = null;
    await _quiet(() => refreshSub?.cancel());
    await _quiet(() => foregroundSub?.cancel());
    if (!unregister) {
      return true;
    }
    final server = await _quiet(() => _api.post('$_p/push/token/clear'));
    final phone = await _quiet(() => _gateway.deleteToken());

    return server && phone;
  }

  /// Ejecuta [step] con tiempo límite; `false` si falló o tardó demasiado.
  Future<bool> _quiet(Future<Object?>? Function() step) async {
    try {
      await (step() ?? Future<void>.value()).timeout(stopTimeout);
      return true;
    } catch (_) {
      return false;
    }
  }

  Future<void> _register(String token) async {
    try {
      await _api.post('$_p/push/token', body: <String, dynamic>{'token': token, 'lang': _language()});
      _registered = true;
    } catch (_) {
      _registered = false;
    }
  }
}
