import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:google_maps_flutter/google_maps_flutter.dart';

import '../../../core/api/api_exception.dart';
import '../../../core/config/app_config.dart';
import '../../../core/location/location_service.dart';
import '../../../core/providers.dart';
import '../../../core/push/push_notice.dart' show rootMessengerKey;
import '../../auth/application/logout_service.dart';
import '../../auth/presentation/delete_account_screen.dart';
import '../../places/presentation/place_search_screen.dart';
import '../application/request_controller.dart';
import '../application/trip_providers.dart';
import '../domain/trip.dart';
import 'trip_format.dart';

class HomeScreen extends ConsumerStatefulWidget {
  const HomeScreen({super.key});

  @override
  ConsumerState<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends ConsumerState<HomeScreen> {
  GoogleMapController? _map;
  bool _locationAsked = false;
  bool _locating = false;
  bool _locationGranted = false;
  String? _locationNotice;
  bool _offerSettings = false;
  double? _biasLat;
  double? _biasLng;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _askLocationOnce());
  }

  @override
  void dispose() {
    _map?.dispose();
    super.dispose();
  }

  Future<void> _askLocationOnce() async {
    if (_locationAsked || !mounted) {
      return;
    }
    _locationAsked = true;
    // Directriz 5.1.1(iv) de Apple: no se muestra ningún aviso propio que el usuario pueda
    // posponer antes del permiso. Se pide directamente el permiso del sistema (el motivo está en
    // NSLocationWhenInUseUsageDescription). Si lo niega, solo se invita a escribir la dirección:
    // no se le pide cambiar de opinión ni se le envía a Ajustes de inmediato.
    await _locate();
  }

  /// [userInitiated] es true solo cuando la persona toca el botón «Usar mi ubicación».
  Future<void> _locate({bool userInitiated = false}) async {
    if (_locating) {
      return;
    }
    setState(() {
      _locating = true;
      _locationNotice = null;
      _offerSettings = false;
    });
    final result = await ref.read(locationServiceProvider).current();
    if (!mounted) {
      return;
    }
    switch (result.outcome) {
      case LocationOutcome.granted:
        _locationGranted = true;
        _biasLat = result.lat;
        _biasLng = result.lng;
        await _map?.animateCamera(CameraUpdate.newLatLngZoom(LatLng(result.lat!, result.lng!), 15));
        try {
          final p = await ref.read(placesRepositoryProvider).reverse(result.lat!, result.lng!);
          if (mounted) {
            ref.read(requestControllerProvider.notifier).setPickup(p);
          }
        } catch (e) {
          if (mounted) {
            _locationNotice = 'No pudimos obtener la dirección de tu posición. ${userMessage(e)} Escríbela a mano.';
          }
        }
      case LocationOutcome.denied:
        _locationNotice = 'Escribe la dirección de recogida para continuar.';
      case LocationOutcome.deniedForever:
        if (userInitiated) {
          _locationNotice = 'GoRide no tiene acceso a tu ubicación. Si quieres usarla, puedes activarla en Ajustes.';
          _offerSettings = true;
        } else {
          _locationNotice = 'Escribe la dirección de recogida para continuar.';
        }
      case LocationOutcome.serviceDisabled:
        _locationNotice = 'Escribe la dirección de recogida para continuar.';
      case LocationOutcome.unavailable:
        _locationNotice = 'No pudimos obtener tu ubicación. Escribe la dirección de recogida.';
    }
    if (mounted) {
      setState(() => _locating = false);
    }
  }

  Future<void> _pickPlace({required bool pickup}) async {
    final point = await Navigator.of(context).push<GeoPoint>(
      MaterialPageRoute<GeoPoint>(
        builder: (_) => PlaceSearchScreen(
          title: pickup ? 'Punto de recogida' : '¿A dónde vas?',
          biasLat: _biasLat,
          biasLng: _biasLng,
        ),
      ),
    );
    if (point == null || !mounted) {
      return;
    }
    final c = ref.read(requestControllerProvider.notifier);
    pickup ? c.setPickup(point) : c.setDropoff(point);
    unawaited(_map?.animateCamera(CameraUpdate.newLatLng(LatLng(point.lat, point.lng))));
  }

  Set<Marker> _markers(RequestState s) {
    return <Marker>{
      if (s.pickup != null)
        Marker(
          markerId: const MarkerId('pickup'),
          position: LatLng(s.pickup!.lat, s.pickup!.lng),
          infoWindow: const InfoWindow(title: 'Recogida'),
          icon: BitmapDescriptor.defaultMarkerWithHue(BitmapDescriptor.hueGreen),
        ),
      if (s.dropoff != null)
        Marker(
          markerId: const MarkerId('dropoff'),
          position: LatLng(s.dropoff!.lat, s.dropoff!.lng),
          infoWindow: const InfoWindow(title: 'Destino'),
          icon: BitmapDescriptor.defaultMarkerWithHue(BitmapDescriptor.hueRed),
        ),
    };
  }

  bool _signingOut = false;

  Future<void> _signOut() async {
    if (_signingOut) {
      return;
    }
    setState(() => _signingOut = true);
    // La sesión local siempre se cierra; el indicador desaparece al volver al inicio de sesión.
    final clean = await ref.read(logoutServiceProvider).logout();
    if (!clean) {
      rootMessengerKey.currentState?.showSnackBar(
        const SnackBar(
          content: Text('Cerraste sesión, pero no se pudo desvincular este teléfono de los avisos. Inicia sesión y vuelve a cerrarla con conexión si quieres evitarlo.'),
          duration: Duration(seconds: 6),
        ),
      );
    }
    if (mounted) {
      setState(() => _signingOut = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = ref.watch(requestControllerProvider);
    final active = ref.watch(activeTripControllerProvider);
    final config = ref.watch(serviceConfigProvider);

    // Un viaje creado por el servidor pasa a ser el viaje activo; el router abre la pantalla de viaje.
    ref.listen<RequestState>(requestControllerProvider, (prev, next) {
      final trip = next.createdTrip;
      if (trip != null && prev?.createdTrip == null) {
        ref.read(activeTripControllerProvider.notifier).adopt(trip);
        ref.read(requestControllerProvider.notifier).reset();
      }
    });

    final start = LatLng(_biasLat ?? AppConfig.defaultLat, _biasLng ?? AppConfig.defaultLng);
    final serviceDown = config.valueOrNull != null && !config.valueOrNull!.ready;

    return Scaffold(
      body: Stack(
        children: [
          Positioned.fill(
            child: GoogleMap(
              initialCameraPosition: CameraPosition(target: start, zoom: 13),
              onMapCreated: (c) => _map = c,
              markers: _markers(s),
              myLocationEnabled: _locationGranted,
              myLocationButtonEnabled: false,
              zoomControlsEnabled: false,
              mapToolbarEnabled: false,
            ),
          ),
          SafeArea(
            child: Align(
              alignment: Alignment.topLeft,
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: PopupMenuButton<String>(
                  tooltip: 'Menú',
                  icon: const CircleAvatar(child: Icon(Icons.menu)),
                  onSelected: (v) {
                    if (_signingOut) {
                      return;
                    }
                    if (v == 'logout') {
                      _signOut();
                    } else if (v == 'delete') {
                      Navigator.of(context).push<void>(MaterialPageRoute<void>(builder: (_) => const DeleteAccountScreen()));
                    }
                  },
                  itemBuilder: (_) => const [
                    PopupMenuItem<String>(value: 'logout', child: Text('Cerrar sesión')),
                    PopupMenuItem<String>(value: 'delete', child: Text('Eliminar mi cuenta')),
                  ],
                ),
              ),
            ),
          ),
          Align(
            alignment: Alignment.bottomCenter,
            child: _Panel(
              state: s,
              serviceDown: serviceDown,
              recoverError: active.recoverError,
              locationNotice: _locationNotice,
              locating: _locating,
              offerSettings: _offerSettings,
              onRetryRecover: () => ref.read(activeTripControllerProvider.notifier).recover(),
              onLocate: () => _locate(userInitiated: true),
              onOpenSettings: () => ref.read(locationServiceProvider).openAppSettings(),
              onPickPickup: () => _pickPlace(pickup: true),
              onPickDropoff: () => _pickPlace(pickup: false),
            ),
          ),
          if (_signingOut)
            const Positioned.fill(
              child: ColoredBox(
                key: Key('signing_out'),
                color: Color(0x99000000),
                child: Center(child: CircularProgressIndicator()),
              ),
            ),
        ],
      ),
    );
  }
}

class _Panel extends ConsumerWidget {
  const _Panel({
    required this.state,
    required this.serviceDown,
    required this.recoverError,
    required this.locationNotice,
    required this.locating,
    required this.offerSettings,
    required this.onRetryRecover,
    required this.onLocate,
    required this.onOpenSettings,
    required this.onPickPickup,
    required this.onPickDropoff,
  });

  final RequestState state;
  final bool serviceDown;
  final String? recoverError;
  final String? locationNotice;
  final bool locating;
  final bool offerSettings;
  final VoidCallback onRetryRecover;
  final VoidCallback onLocate;
  final VoidCallback onOpenSettings;
  final VoidCallback onPickPickup;
  final VoidCallback onPickDropoff;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final controller = ref.read(requestControllerProvider.notifier);
    final quote = state.quote;

    return Material(
      elevation: 8,
      borderRadius: const BorderRadius.vertical(top: Radius.circular(20)),
      color: theme.colorScheme.surface,
      child: SafeArea(
        top: false,
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(16, 16, 16, 12),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (serviceDown)
                _Banner(
                  key: const Key('service_down'),
                  text: 'Servicio no disponible por ahora. Inténtalo más tarde.',
                  color: theme.colorScheme.errorContainer,
                ),
              if (recoverError != null)
                _Banner(
                  text: 'No pudimos comprobar si tienes un viaje en curso.',
                  color: theme.colorScheme.errorContainer,
                  action: TextButton(onPressed: onRetryRecover, child: const Text('Reintentar')),
                ),
              if (locationNotice != null)
                _Banner(
                  text: locationNotice!,
                  color: theme.colorScheme.secondaryContainer,
                  action: offerSettings ? TextButton(onPressed: onOpenSettings, child: const Text('Ajustes')) : null,
                ),
              _PlaceField(
                key: const Key('pickup_field'),
                icon: Icons.trip_origin,
                label: 'Recogida',
                value: state.pickup?.address,
                onTap: onPickPickup,
                trailing: IconButton(
                  tooltip: 'Usar mi ubicación',
                  onPressed: locating ? null : onLocate,
                  icon: locating
                      ? const SizedBox(width: 18, height: 18, child: CircularProgressIndicator(strokeWidth: 2))
                      : const Icon(Icons.my_location),
                ),
              ),
              const SizedBox(height: 8),
              _PlaceField(
                key: const Key('dropoff_field'),
                icon: Icons.place,
                label: '¿A dónde vas?',
                value: state.dropoff?.address,
                onTap: onPickDropoff,
              ),
              const SizedBox(height: 8),
              if (state.quoteStatus == QuoteStatus.loading)
                const Padding(
                  padding: EdgeInsets.symmetric(vertical: 12),
                  child: Center(child: CircularProgressIndicator()),
                ),
              if (state.quoteStatus == QuoteStatus.error)
                _Banner(
                  key: const Key('quote_error'),
                  text: state.quoteError ?? 'No pudimos cotizar.',
                  color: theme.colorScheme.errorContainer,
                  action: TextButton(onPressed: controller.requestQuote, child: const Text('Reintentar')),
                ),
              if (quote != null && state.quoteStatus == QuoteStatus.ready)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 8),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        quote.priceFormatted.isNotEmpty ? quote.priceFormatted : formatMoney(quote.priceTotal, quote.currency),
                        key: const Key('quote_price'),
                        style: theme.textTheme.headlineMedium,
                      ),
                      Text(
                        '${formatMiles(quote.distanceKm)} · ${formatMinutes(quote.durationMin)} · Pago en efectivo',
                        style: theme.textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
              if (state.priceChangedTo != null)
                Text(
                  'Nuevo precio: ${formatMoney(state.priceChangedTo, quote?.currency ?? 'USD')}',
                  key: const Key('price_changed'),
                  style: TextStyle(color: theme.colorScheme.error, fontWeight: FontWeight.w600),
                ),
              if (state.bookingError != null)
                Padding(
                  padding: const EdgeInsets.only(bottom: 8),
                  child: Text(
                    state.bookingError!,
                    key: const Key('booking_error'),
                    style: TextStyle(color: theme.colorScheme.error),
                  ),
                ),
              if (state.blockingTrip != null)
                OutlinedButton(
                  onPressed: () {
                    ref.read(activeTripControllerProvider.notifier).adopt(state.blockingTrip!);
                    controller.reset();
                  },
                  child: const Text('Ver mi viaje en curso'),
                ),
              const SizedBox(height: 8),
              FilledButton(
                key: const Key('request_button'),
                onPressed: (state.canRequest && !serviceDown) ? controller.confirm : null,
                child: state.bookingStatus == BookingStatus.submitting
                    ? const SizedBox(width: 22, height: 22, child: CircularProgressIndicator(strokeWidth: 2))
                    : Text(state.bookingOutcomeUnknown ? 'Reintentar' : 'Pedir viaje'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _PlaceField extends StatelessWidget {
  const _PlaceField({
    super.key,
    required this.icon,
    required this.label,
    required this.value,
    required this.onTap,
    this.trailing,
  });

  final IconData icon;
  final String label;
  final String? value;
  final VoidCallback onTap;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return InkWell(
      borderRadius: BorderRadius.circular(8),
      onTap: onTap,
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 6),
        decoration: BoxDecoration(
          border: Border.all(color: theme.colorScheme.outlineVariant),
          borderRadius: BorderRadius.circular(8),
        ),
        child: Row(
          children: [
            Icon(icon, size: 20),
            const SizedBox(width: 12),
            Expanded(
              child: Padding(
                padding: const EdgeInsets.symmetric(vertical: 8),
                child: Text(
                  value ?? label,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: value == null
                      ? theme.textTheme.bodyLarge?.copyWith(color: theme.colorScheme.onSurfaceVariant)
                      : theme.textTheme.bodyLarge,
                ),
              ),
            ),
            if (trailing != null) trailing!,
          ],
        ),
      ),
    );
  }
}

class _Banner extends StatelessWidget {
  const _Banner({super.key, required this.text, required this.color, this.action});

  final String text;
  final Color color;
  final Widget? action;

  @override
  Widget build(BuildContext context) {
    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
      decoration: BoxDecoration(color: color, borderRadius: BorderRadius.circular(8)),
      child: Row(
        children: [
          Expanded(child: Text(text, style: Theme.of(context).textTheme.bodySmall)),
          if (action != null) action!,
        ],
      ),
    );
  }
}
