import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:goride_rider_app/core/session/session.dart';
import 'package:goride_rider_app/core/session/session_controller.dart';
import 'package:goride_rider_app/core/storage/session_storage.dart';
import 'package:goride_rider_app/features/auth/application/logout_service.dart';

class _ThrowingStorage extends MemorySessionStorage {
  _ThrowingStorage(Session s) : super(s);

  @override
  Future<void> clear() async => throw Exception('keychain no disponible');
}

Session _session() => Session(
      token: 'tok',
      expiresAt: DateTime.now().add(const Duration(days: 1)),
      userId: 5,
      role: 'rider',
      email: 'a@e.com',
    );

void main() {
  group('LogoutService', () {
    test('cierre correcto: limpia estado, quita avisos, borra sesión y devuelve true', () async {
      final calls = <String>[];
      final s = LogoutService(
        clearState: () => calls.add('estado'),
        stopPush: () async {
          calls.add('push');
          return true;
        },
        signOut: () async => calls.add('sesion'),
      );
      expect(await s.logout(), true);
      expect(calls, ['estado', 'push', 'sesion'], reason: 'el push va ANTES de borrar la sesión (usa el Bearer)');
      expect(s.isRunning, false);
    });

    test('error de servidor: igual cierra la sesión y avisa con false', () async {
      var signedOut = false;
      final s = LogoutService(clearState: () {}, stopPush: () async => false, signOut: () async => signedOut = true);
      expect(await s.logout(), false);
      expect(signedOut, true);
    });

    test('excepción al quitar los avisos: igual cierra la sesión', () async {
      var signedOut = false;
      final s = LogoutService(clearState: () {}, stopPush: () async => throw Exception('boom'), signOut: () async => signedOut = true);
      expect(await s.logout(), false);
      expect(signedOut, true);
    });

    test('timeout: si quitar los avisos se cuelga, no bloquea y la sesión se cierra', () async {
      var signedOut = false;
      final s = LogoutService(
        clearState: () {},
        stopPush: () => Completer<bool>().future, // nunca termina
        signOut: () async => signedOut = true,
        stopTimeout: const Duration(milliseconds: 50),
      );
      expect(await s.logout().timeout(const Duration(seconds: 2)), false);
      expect(signedOut, true);
      expect(s.isRunning, false);
    });

    test('token expirado (401 al quitar avisos): se cierra igual, sin error', () async {
      var signedOut = false;
      final s = LogoutService(clearState: () {}, stopPush: () async => false, signOut: () async => signedOut = true);
      await expectLater(s.logout(), completion(false));
      expect(signedOut, true);
    });

    test('un fallo al limpiar el estado del viaje no impide cerrar', () async {
      var signedOut = false;
      final s = LogoutService(clearState: () => throw StateError('x'), stopPush: () async => true, signOut: () async => signedOut = true);
      expect(await s.logout(), true);
      expect(signedOut, true);
    });

    test('doble toque: solo se ejecuta una vez', () async {
      var n = 0;
      final gate = Completer<bool>();
      final s = LogoutService(clearState: () {}, stopPush: () => gate.future, signOut: () async => n++);
      final first = s.logout();
      await s.logout();
      gate.complete(true);
      await first;
      expect(n, 1);
    });
  });

  group('SessionController.signOut', () {
    test('limpia la sesión y reabrir la app NO la recupera', () async {
      final storage = MemorySessionStorage(_session());
      final c = SessionController(storage);
      await c.restore();
      expect(c.snapshot.isAuthenticated, true);
      await c.signOut();
      expect(c.snapshot.status, SessionStatus.unauthenticated);
      expect(storage.value, isNull);
      final reopened = SessionController(storage); // simula cerrar y abrir la app
      await reopened.restore();
      expect(reopened.snapshot.status, SessionStatus.unauthenticated);
    });

    test('si el almacén seguro falla, igual queda sin sesión (no se cuelga)', () async {
      final c = SessionController(_ThrowingStorage(_session()));
      await c.restore();
      await c.signOut();
      expect(c.snapshot.status, SessionStatus.unauthenticated);
    });
  });
}
