import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/providers.dart';
import '../../trip/application/request_controller.dart';
import '../../trip/application/trip_providers.dart';

/// Cierra la sesión SIN poder quedarse colgado.
///
/// Orden: limpiar el estado del viaje -> quitar este teléfono de los avisos (con tiempo límite;
/// usa el Bearer, por eso va antes) -> borrar la sesión local. La sesión local SIEMPRE se borra,
/// aunque falle la red o Firebase: nunca se elimina la cuenta, solo se sale.
class LogoutService {
  LogoutService({
    required void Function() clearState,
    required Future<bool> Function() stopPush,
    required Future<void> Function() signOut,
    this.stopTimeout = const Duration(seconds: 8),
  })  : _clearState = clearState,
        _stopPush = stopPush,
        _signOut = signOut;

  final void Function() _clearState;
  final Future<bool> Function() _stopPush;
  final Future<void> Function() _signOut;
  final Duration stopTimeout;

  bool _running = false;

  bool get isRunning => _running;

  /// Devuelve `true` si el teléfono quedó desvinculado de los avisos en el servidor;
  /// `false` si la sesión local se cerró pero el aviso al servidor no se pudo completar.
  Future<bool> logout() async {
    if (_running) {
      return true;
    }
    _running = true;
    var serverClean = true;
    try {
      try {
        _clearState();
      } catch (_) {}
      try {
        serverClean = await _stopPush().timeout(stopTimeout);
      } catch (_) {
        serverClean = false;
      }
      await _signOut();
    } finally {
      _running = false;
    }
    return serverClean;
  }
}

final logoutServiceProvider = Provider<LogoutService>((ref) {
  return LogoutService(
    clearState: () {
      ref.read(activeTripControllerProvider.notifier).clear();
      ref.read(requestControllerProvider.notifier).reset();
    },
    stopPush: () => ref.read(pushServiceProvider).stop(unregister: true),
    signOut: () => ref.read(sessionControllerProvider.notifier).signOut(),
  );
});
