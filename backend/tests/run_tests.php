<?php
/**
 * Pruebas aisladas de goride-rider-api. NO tocan WordPress, base de datos,
 * red ni producción. Uso:  php tests/run_tests.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__);
require __DIR__ . '/wp_stubs.php';
foreach ([
    'Support/RiderException', 'Support/Geo', 'Support/QuoteToken', 'Support/TripState',
    'Services/ChbsGateway', 'Services/ChbsGatewayLive', 'Services/Settings', 'Services/ZoneGuard',
    'Services/ChbsDataBuilder', 'Services/TripReader', 'Services/QuoteService', 'Services/DemoMode', 'Services/ChatUnread', 'Services/PushDiagnostics', 'Services/PushAdminPage', 'Services/BookingService',
    'Services/CancelService', 'Services/PlacesService', 'Services/RiderAuth', 'Services/RiderPush', 'Rest/RiderController',
] as $f) {
    require __DIR__ . '/../goride-rider-api/src/' . $f . '.php';
}
require __DIR__ . '/fake_gateway.php';

use GoRideRider\Rest\RiderController;
use GoRideRider\Services\{ChatUnread, DemoMode, BookingService, CancelService, QuoteService, RiderAuth, Settings, TripReader, ZoneGuard};
use GoRideRider\Support\{Geo, QuoteToken, RiderException, TripState};

$pass = 0; $fail = 0;
function ok(bool $c, string $name): void { global $pass, $fail; if ($c) { $pass++; echo "  ok   $name\n"; } else { $fail++; echo "  FAIL $name\n"; } }
function throwsCode(callable $fn, string $code, string $name): void
{
    try { $fn(); ok(false, "$name (no lanzó)"); } catch (RiderException $e) { ok($e->errorCode() === $code, "$name [{$e->errorCode()}]"); }
}
function reset_world(): void { foreach (['__posts', '__meta', '__options', '__transients', '__locations', '__rest_calls'] as $k) { $GLOBALS[$k] = []; } $GLOBALS['__cancel_ok'] = true; $GLOBALS['__current_user'] = 0; }
function mk(?FakeGateway $g = null): array
{
    $g ??= new FakeGateway();
    $s = new Settings();
    $t = new QuoteToken('test-secret', 600);
    $z = new ZoneGuard($g);
    $r = new TripReader(static fn(int $id): ?float => $g->bookingTotal($id));
    $contact = static fn(int $u): array => $GLOBALS['__users'][$u]['contact'] ?? ['first_name' => 'Ana', 'last_name' => 'Pérez', 'email' => 'ana@example.com', 'phone' => '+19735550100'];
    $q = new QuoteService($g, $s, $t, $z);
    $b = new BookingService($g, $s, $t, $z, $r, $contact);
    $c = new CancelService($r, static fn(int $id, string $tok): bool => (rest_do_request((function () use ($id, $tok) { $x = new WP_REST_Request('POST', '/goride/v1/cancel'); $x->set_body_params(['booking_id' => $id, 'token' => $tok]); return $x; })()))->get_data()['ok'] ?? false);
    return compact('g', 's', 't', 'z', 'r', 'q', 'b', 'c');
}
$in = fn(array $o = []) => array_merge(['pickup' => ['lat' => 40.7357, 'lng' => -74.1724, 'address' => 'Newark, NJ', 'country_code' => 'US'], 'dropoff' => ['lat' => 40.7128, 'lng' => -74.0060, 'address' => 'New York, NY'], 'passengers' => 2], $o);

echo "== TripState\n";
$n = 1_000_000;
ok(TripState::resolve('', 'running', $n - 60, $n) === 'searching', 'running => searching');
ok(TripState::resolve('', 'no_drivers', $n - 60, $n) === 'no_drivers', 'no_drivers');
ok(TripState::resolve('', 'dispatch_failed', $n - 60, $n) === 'no_drivers', 'dispatch_failed => no_drivers');
ok(TripState::resolve('', 'no_drivers_in_radius', $n - 60, $n) === 'searching', 'no_drivers_in_radius es transitorio => searching');
ok(TripState::resolve('', 'running', $n - 2000, $n) === 'no_drivers', 'búsqueda vencida (30 min) => no_drivers (solo lectura)');
ok(TripState::resolve('accepted', 'accepted', $n - 2000, $n) === 'driver_assigned', 'accepted gana sobre antigüedad');
ok(TripState::resolve('arrived_at_pickup', 'accepted', $n, $n) === 'driver_arrived', 'arrived');
ok(TripState::resolve('finished', '', $n, $n) === 'finished', 'finished');
ok(TripState::resolve('cancelled_by_user', '', $n, $n) === 'cancelled', 'cancelled');
ok(TripState::resolve('accepted', 'cancelled_by_user', $n, $n) === 'cancelled', 'offer cancelada prevalece');
ok(TripState::isCancelable('driver_assigned') && !TripState::isCancelable('finished') && !TripState::isCancelable('cancelled'), 'cancelables');
ok(!TripState::blocksNewRequest('no_drivers') && TripState::blocksNewRequest('searching'), 'no_drivers no bloquea nuevo pedido');

echo "== QuoteToken\n";
$tk = new QuoteToken('s', 600); $tok = $tk->issue(['uid' => 5, 'gross' => 10.0], 1000);
ok($tk->verify($tok, 5, 1100)['gross'] == 10.0, 'verifica');
throwsCode(fn() => $tk->verify($tok, 6, 1100), 'QUOTE_INVALID', 'otro usuario');
throwsCode(fn() => $tk->verify($tok, 5, 1700), 'QUOTE_EXPIRED', 'vencido');
[$b64, $sig] = explode('.', $tok);
$evil = rtrim(strtr(base64_encode(json_encode(['uid' => 5, 'gross' => 0.01, 'exp' => 99999999])), '+/', '-_'), '=');
throwsCode(fn() => $tk->verify($evil . '.' . $sig, 5, 1100), 'QUOTE_INVALID', 'payload alterado (precio)');
throwsCode(fn() => (new QuoteToken('otra', 600))->verify($tok, 5, 1100), 'QUOTE_INVALID', 'otra llave');
throwsCode(fn() => $tk->verify('basura', 5, 1100), 'QUOTE_INVALID', 'malformado');

echo "== Geo\n";
ok(Geo::validLat(40.7) && !Geo::validLat(91) && !Geo::validLng(181) && !Geo::validLat('abc') && !Geo::validLat(NAN), 'rangos');
throwsCode(fn() => Geo::normalizePoint(['lat' => 'x', 'lng' => 1], 'pickup'), 'VALIDATION_ERROR', 'punto inválido');
$np = Geo::normalizePoint(['lat' => 1, 'lng' => 2, 'address' => "Calle \"1\"\n", 'country_code' => 'usa'], 'p');
ok($np['address'] === 'Calle 1' && $np['country_code'] === 'US', 'sanea dirección y país');
ok(abs(Geo::distanceKm(40.7357, -74.1724, 40.7128, -74.0060) - 14.4) < 1.0, 'haversine Newark-NYC ~14 km');

echo "== ZoneGuard\n";
reset_world(); $m = mk(); $pu = ['lat' => 40.7, 'lng' => -74.1, 'country_code' => 'US'];
$m['z']->assertAllowed($m['g']->form, $pu, $pu); ok(true, 'US permitido');
$m['g']->country = 'CO'; throwsCode(fn() => $m['z']->assertAllowed($m['g']->form, $pu, $pu), 'ZONE_NOT_ALLOWED', 'país no permitido (geocodificado en servidor)');
$m['g']->country = null; throwsCode(fn() => $m['z']->assertAllowed($m['g']->form, $pu, $pu), 'ZONE_UNVERIFIABLE', 'país no verificable => falla cerrado');
$m['g']->country = 'CO'; $pu2 = $pu; $pu2['country_code'] = 'US'; // el cliente miente
throwsCode(fn() => $m['z']->assertAllowed($m['g']->form, $pu2, $pu2), 'ZONE_NOT_ALLOWED', 'el país declarado por el cliente se ignora');
$m['g']->country = 'US'; $m['g']->zone['pickup'] = ['enabled' => true, 'countries' => [], 'area' => 'Newark', 'area_lat' => 40.7357, 'area_lng' => -74.1724, 'radius_km' => 20.0];
$m['z']->assertAllowed($m['g']->form, $pu, $pu); ok(true, 'dentro del radio');
throwsCode(fn() => $m['z']->assertAllowed($m['g']->form, ['lat' => 34.0, 'lng' => -118.2, 'country_code' => 'US'], $pu), 'ZONE_NOT_ALLOWED', 'fuera del radio');
$m['g']->zone['relation'] = 2; $m['z']->assertAllowed($m['g']->form, ['lat' => 34.0, 'lng' => -118.2, 'country_code' => 'US'], $pu); ok(true, 'relación OR');
$m['g']->zone['pickup']['enabled'] = false; $m['g']->zone['relation'] = 1;
$m['z']->assertAllowed($m['g']->form, ['lat' => 34.0, 'lng' => -118.2, 'country_code' => 'US'], $pu); ok(true, 'restricción desactivada = permitido');

echo "== QuoteService\n";
reset_world(); $m = mk(); $q = $m['q'];
$r = $q->quote(5, $in(), 1000);
ok($r['price']['total'] === 18.45 && $r['payment_method'] === 'cash' && $r['distance_km'] === 12.3 && $r['duration_min'] === 25, 'cotiza con precio del servidor');
ok(count($GLOBALS['__posts']) === 0 && $m['g']->createCalls === 0, 'cotizar NO crea reserva');
$r2 = $q->quote(5, $in(['price' => 0.01, 'distance_km' => 0.1, 'total' => 1]), 1000);
ok($r2['price']['total'] === 18.45 && $r2['distance_km'] === 12.3, 'precio/distancia enviados por el cliente se ignoran');
throwsCode(fn() => $q->quote(5, $in(['dropoff' => ['lat' => 40.7357, 'lng' => -74.1724]])), 'SAME_LOCATION', 'mismo punto');
throwsCode(fn() => $q->quote(5, $in(['pickup_at' => '2026-12-01T10:00:00Z'])), 'VALIDATION_ERROR', 'programado no soportado en MVP');
throwsCode(fn() => $q->quote(5, $in(['passengers' => 0])), 'VALIDATION_ERROR', 'pasajeros 0');
throwsCode(fn() => $q->quote(5, $in(['passengers' => 99])), 'VALIDATION_ERROR', 'pasajeros > máximo');
throwsCode(fn() => $q->quote(5, $in(['passengers' => 1.5])), 'VALIDATION_ERROR', 'pasajeros decimal');
throwsCode(fn() => $q->quote(5, ['pickup' => null, 'dropoff' => null]), 'VALIDATION_ERROR', 'sin puntos');
throwsCode(fn() => $q->quote(5, $in(['dropoff' => ['lat' => 10, 'lng' => 10]])), 'VALIDATION_ERROR', 'destino absurdamente lejos');
$m['g']->cash = false; throwsCode(fn() => $q->quote(5, $in()), 'PAYMENT_NOT_COMPATIBLE', 'efectivo incompatible: se informa, no se cambia config'); $m['g']->cash = true;
$m['g']->vehicle = null; throwsCode(fn() => $q->quote(5, $in()), 'QUOTE_UNAVAILABLE', 'vehículo no resoluble'); $m['g']->vehicle = ['id' => 77, 'name' => 'Automóvil'];
$m['g']->gross = 0.0; throwsCode(fn() => $q->quote(5, $in()), 'QUOTE_UNAVAILABLE', 'precio 0 rechazado'); $m['g']->gross = 18.45;
$m['g']->form['meta']['location_fixed_pickup_service_type_1'] = [1 => 'x']; throwsCode(fn() => $q->quote(5, $in()), 'QUOTE_UNAVAILABLE', 'formulario con ubicaciones fijas no soportado'); $m['g']->form['meta']['location_fixed_pickup_service_type_1'] = [];
$m['g']->country = 'CO'; throwsCode(fn() => $q->quote(5, $in()), 'ZONE_NOT_ALLOWED', 'zona fuera'); $m['g']->country = 'US';

echo "== BookingService\n";
reset_world(); $GLOBALS['__users'][5] = ['email' => 'ana@example.com']; $m = mk(); $g = $m['g'];
$quote = $m['q']->quote(5, $in(), time());
$res = $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0001']);
$bid = $res['trip']['booking_id'];
ok(!$res['replayed'] && $g->createCalls === 1 && $res['trip']['status'] === 'searching', 'crea la reserva');
ok((int) get_post_meta($bid, '_goride_user_id') === 5, 'reserva vinculada al usuario (_goride_user_id)');
ok(get_post_meta($bid, '_goride_rider_created_via') === 'rider_app', 'marcada como rider_app');
ok($g->lastCreateData['payment_id'] === 1 && $g->lastCreateData['client_contact_detail_phone_number'] === '+19735550100', 'efectivo + contacto del perfil (no del cliente)');
ok($g->lastCreateData['pickup_date_service_type_1'] === (new DateTimeImmutable('now', wp_timezone()))->format('d-m-Y'), 'fecha en formato estándar CHBS d-m-Y');
ok($res['trip']['price_matches_quote'] === true, 'precio guardado coincide con la cotización');
ok(!array_key_exists('token', $res['trip']) && !str_contains(json_encode($res['trip']), 'tok_'), 'la respuesta no contiene tokens');
$again = $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0001']);
ok($again['replayed'] && $again['trip']['booking_id'] === $bid && $g->createCalls === 1, 'doble toque / reintento: misma reserva, 1 sola creación');
ok($GLOBALS['__options'] === [], 'candados liberados tras éxito');
throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'otra-clave-0002']), 'ACTIVE_TRIP_EXISTS', 'segundo pedido con viaje activo');
ok($g->createCalls === 1, 'no se creó segunda reserva');

reset_world(); $m = mk(); $g = $m['g']; $quote = $m['q']->quote(5, $in(), time());
add_option('goride_rider_uk_5', (string) time()); // solicitud simultánea en curso
throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0003']), 'REQUEST_IN_PROGRESS', 'solicitud simultánea');
ok($g->createCalls === 0, 'simultánea no crea reserva'); delete_option('goride_rider_uk_5');
add_option('goride_rider_uk_5', (string) (time() - 500)); // candado huérfano viejo
$ok = $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0003']); ok(!$ok['replayed'], 'candado huérfano antiguo se libera solo');

reset_world(); $m = mk(); $g = $m['g']; $quote = $m['q']->quote(5, $in(), time());
throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id']]), 'IDEMPOTENCY_REQUIRED', 'sin clave de idempotencia');
throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'x']), 'VALIDATION_ERROR', 'clave inválida');
throwsCode(fn() => $m['b']->create(6, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0004']), 'QUOTE_INVALID', 'cotización de otro usuario');
throwsCode(fn() => $m['b']->create(5, ['quote_id' => 'abc.def', 'idempotency_key' => 'abcdefgh-0004']), 'QUOTE_INVALID', 'cotización falsa');
throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0004'], time() + 700), 'QUOTE_EXPIRED', 'cotización vencida');
$g->gross = 21.00; $e = null;
try { $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0005']); } catch (RiderException $x) { $e = $x; }
ok($e && $e->errorCode() === 'PRICE_CHANGED' && $e->extra()['price']['total'] === 21.0 && $g->createCalls === 0, 'tarifa cambió: PRICE_CHANGED con nuevo precio y sin crear'); $g->gross = 18.45;
$g->cash = false; throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0006']), 'PAYMENT_NOT_COMPATIBLE', 'pago ya no compatible'); $g->cash = true;
$g->country = 'CO'; throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0007']), 'ZONE_NOT_ALLOWED', 'zona cambió'); $g->country = 'US';
$GLOBALS['__users'][5]['contact'] = ['first_name' => 'Ana', 'last_name' => 'P', 'email' => 'a@a.com', 'phone' => ''];
throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0008']), 'VALIDATION_ERROR', 'sin teléfono en el perfil'); unset($GLOBALS['__users'][5]['contact']);
$g->createFails = true; throwsCode(fn() => $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0009']), 'BOOKING_CREATION_FAILED', 'CHBS falla: no se simula éxito');
ok($GLOBALS['__options'] === [] && count($GLOBALS['__posts']) === 0, 'tras fallo: candados liberados y sin reservas'); $g->createFails = false;
$retry = $m['b']->create(5, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'abcdefgh-0009']); ok(!$retry['replayed'] && count($GLOBALS['__posts']) === 1, 'reintento tras fallo crea una reserva');
// misma clave, otro usuario: no devuelve la reserva ajena
$GLOBALS['__users'][6] = []; $q6 = $m['q']->quote(6, $in(), time());
$o = $m['b']->create(6, ['quote_id' => $q6['quote_id'], 'idempotency_key' => 'abcdefgh-0009']);
ok(!$o['replayed'] && $o['trip']['booking_id'] !== $retry['trip']['booking_id'], 'la clave de idempotencia está aislada por usuario');

echo "== TripReader\n";
reset_world(); $m = mk(); $r = $m['r'];
$legacy = wp_test_make_booking(['chbs_client_contact_detail_email_address' => 'ana@example.com']);
ok(!$r->isOwner($legacy, 5), 'reserva sin _goride_user_id NO es de nadie (no se confía en email)');
$GLOBALS['__posts'][9001] = (object) ['ID' => 9001, 'post_type' => 'chbs_driver']; $GLOBALS['__meta'][9001] = ['chbs_first_name' => 'Carlos', 'chbs_contact_phone_number' => '555', 'chbs_contact_email_address' => 'c@x.com', '_thumbnail_id' => 12];
$trip = wp_test_make_booking(['_goride_user_id' => 5, '_goride_live_status' => 'accepted', '_goride_offer_state' => 'accepted', '_goride_assigned_driver_id' => 9001, 'chbs_driver_id' => 9001, 'chbs_vehicle_name' => 'Automóvil', 'chbs_coordinate' => [['lat' => 1.0, 'lng' => 2.0, 'address' => 'A'], ['lat' => 3.0, 'lng' => 4.0, 'address' => 'B']]]);
ok($r->isOwner($trip, 5) && !$r->isOwner($trip, 6) && !$r->isOwner(424242, 5) && !$r->isOwner($trip, 0), 'propiedad estricta');
$GLOBALS['__locations']["$trip:9001"] = ['lat' => '40.1', 'lng' => '-74.2', 'accuracy' => '8', 'updated_at' => (new DateTimeImmutable('-20 seconds', wp_timezone()))->format('Y-m-d H:i:s')];
$a = $r->toArray($trip, 5);
ok($a['status'] === 'driver_assigned' && $a['driver']['first_name'] === 'Carlos' && $a['driver']['photo_url'] !== null, 'conductor asignado con nombre y foto');
ok(!str_contains(json_encode($a), '555') && !str_contains(json_encode($a), 'c@x.com'), 'privacidad: no expone teléfono ni email del conductor');
ok($a['driver_location']['lat'] === 40.1 && $a['driver_location']['age_seconds'] >= 19 && $a['driver_location']['age_seconds'] <= 40, 'ubicación del conductor con antigüedad');
ok($a['can_cancel'] === true && $a['pickup']['address'] === 'A' && $a['dropoff']['lat'] === 3.0, 'datos de ruta y can_cancel');
$act = $r->findActiveFor(5); ok($act !== null && $act['booking_id'] === $trip, 'recupera viaje activo');
ok($r->findActiveFor(6) === null, 'otro usuario no ve viajes ajenos');
update_post_meta($trip, '_goride_live_status', 'finished'); unset($GLOBALS['__meta'][$trip]['_goride_assigned_driver_id']);
$f = $r->toArray($trip, 5); ok($f['status'] === 'finished' && $f['driver']['first_name'] === 'Carlos' && $f['driver_location'] === null && !$f['can_cancel'], 'finalizado: conserva conductor (chbs_driver_id) y no ofrece ubicación');
ok($r->findActiveFor(5) === null, 'finalizado ya no es viaje activo');
$nd = wp_test_make_booking(['_goride_user_id' => 5, '_goride_offer_state' => 'no_drivers']);
ok($r->findActiveFor(5)['status'] === 'no_drivers', 'sin conductores reciente se recupera para mostrar resultado');
$old = wp_test_make_booking(['_goride_user_id' => 9, '_goride_offer_state' => 'no_drivers'], time() - 5000); ok($r->findActiveFor(9) === null, 'sin conductores antiguo no se recupera');

echo "== CancelService\n";
reset_world(); $m = mk(); $c = $m['c'];
$t1 = wp_test_make_booking(['_goride_user_id' => 5, '_goride_offer_state' => 'running']);
throwsCode(fn() => $c->cancel(6, $t1), 'TRIP_NOT_FOUND', 'otro usuario: 404 (no revela existencia)');
throwsCode(fn() => $c->cancel(5, 777777), 'TRIP_NOT_FOUND', 'reserva inexistente');
$x = $c->cancel(5, $t1); ok($x['trip']['status'] === 'cancelled' && !$x['already_cancelled'] && count($GLOBALS['__rest_calls']) === 1, 'cancela vía ruta existente');
ok($GLOBALS['__rest_calls'][0][0] === '/goride/v1/cancel' && $GLOBALS['__rest_calls'][0][1]['token'] === 'tok_client_' . $t1, 'usa token de cliente interno del servidor');
$y = $c->cancel(5, $t1); ok($y['already_cancelled'] && count($GLOBALS['__rest_calls']) === 1, 'doble toque: idempotente, no repite la cancelación');
$t2 = wp_test_make_booking(['_goride_user_id' => 5, '_goride_live_status' => 'finished']);
throwsCode(fn() => $c->cancel(5, $t2), 'TRIP_NOT_CANCELABLE', 'viaje finalizado no se cancela'); ok(count($GLOBALS['__rest_calls']) === 1, 'no invocó la cancelación');
$t3 = wp_test_make_booking(['_goride_user_id' => 5, '_goride_live_status' => 'arrived_at_pickup']);
$c->cancel(5, $t3); ok(get_post_meta($t3, '_goride_live_status') === 'cancelled_by_user', 'cancela con conductor en el punto');
$GLOBALS['__cancel_ok'] = false; $t4 = wp_test_make_booking(['_goride_user_id' => 5]);
throwsCode(fn() => $c->cancel(5, $t4), 'CANCEL_FAILED', 'si la cancelación existente falla se informa'); $GLOBALS['__cancel_ok'] = true;

echo "== RiderController (HTTP)\n";
reset_world(); $GLOBALS['__users'][5] = ['email' => 'ana@example.com', 'display' => 'Ana']; $m = mk(); $g = $m['g'];
$mkc = function (?callable $auth = null) use ($m, $g) {
    $auth ??= static function (WP_REST_Request $r): int { $h = $r->get_header('authorization'); if (!$h) { throw new RuntimeException('AUTH_TOKEN_MISSING'); } return $h === 'Bearer u5' ? 5 : ($h === 'Bearer u6' ? 6 : throw new RuntimeException('AUTH_INVALID_TOKEN')); };
    return new RiderController(new RiderAuth($auth), $m['q'], $m['b'], $m['c'], $m['r'], $g, $m['s']);
};
$ctl = $mkc();
$req = function (string $m_, array $p = [], ?string $tok = 'Bearer u5') { $r = new WP_REST_Request($m_); $r->params = $p; if ($tok) { $r->headers['authorization'] = $tok; } return $r; };
$res = $ctl->run($req('POST', $in(), null), 'quote'); ok($res->status === 401 && $res->data['code'] === 'AUTH_TOKEN_MISSING', 'sin token => 401');
$res = $ctl->run($req('POST', $in(), 'Bearer zzz'), 'quote'); ok($res->status === 401 && $res->data['code'] === 'AUTH_INVALID_TOKEN', 'token inválido => 401');
$res = $ctl->run($req('POST', $in()), 'quote'); ok($res->status === 200 && $res->data['success'] === true && isset($res->data['data']['quote_id']), 'cotización 200 con sobre estándar');
ok(str_contains($res->headers['Cache-Control'], 'no-store'), 'sin caché');
$qid = $res->data['data']['quote_id'];
$g->noisy = true; $res = $ctl->run($req('POST', $in()), 'quote'); $g->noisy = false;
ok($res->status === 200 && is_array($res->data), 'salida PHP impresa por código legado de CHBS no rompe la respuesta');
$res = $ctl->run($req('POST', ['quote_id' => $qid, 'idempotency_key' => 'abcdefgh-1111']), 'book'); ok($res->status === 201 && $res->data['data']['replayed'] === false, 'reserva => 201');
$bid = $res->data['data']['trip']['booking_id'];
$res = $ctl->run($req('POST', ['quote_id' => $qid, 'idempotency_key' => 'abcdefgh-1111']), 'book'); ok($res->status === 200 && $res->data['data']['replayed'] === true, 'reintento => 200 replayed');
$r2_ = $req('POST', ['quote_id' => $qid]); $r2_->headers['idempotency-key'] = 'abcdefgh-1111'; $res = $ctl->run($r2_, 'book'); ok($res->status === 200 && $res->data['data']['replayed'] === true, 'acepta cabecera Idempotency-Key');
$rq = $req('GET'); $rq->params['id'] = (string) $bid; $res = $ctl->run($rq, 'trip'); ok($res->status === 200 && $res->data['data']['trip']['booking_id'] === $bid, 'GET trip del dueño');
$rq6 = $req('GET', [], 'Bearer u6'); $rq6->params['id'] = (string) $bid; $res = $ctl->run($rq6, 'trip'); ok($res->status === 404 && $res->data['code'] === 'TRIP_NOT_FOUND', 'GET trip de otro => 404');
$res = $ctl->run($rq6, 'chatToken'); ok($res->status === 404 && !str_contains(json_encode($res->data), 'tok_'), 'chat-token a no dueño: 404 sin token');
$res = $ctl->run($rq, 'chatToken'); ok($res->status === 200 && $res->data['data']['token'] === 'tok_client_' . $bid && $res->data['data']['booking_id'] === $bid, 'chat-token al dueño');
$res = $ctl->run($req('GET'), 'active'); ok($res->status === 200 && $res->data['data']['trip']['booking_id'] === $bid, 'active recupera');
$res = $ctl->run($req('GET', [], 'Bearer u6'), 'active'); ok($res->data['data']['trip'] === null, 'active de otro usuario: null');
$res = $ctl->run($rq, 'driver'); ok($res->status === 200 && $res->data['data']['driver'] === null && $res->data['data']['status'] === 'searching', 'driver: null mientras se busca');
$res = $ctl->run($rq, 'cancel'); ok($res->status === 200 && $res->data['data']['trip']['status'] === 'cancelled', 'cancelar');
$res = $ctl->run($rq, 'cancel'); ok($res->status === 200 && $res->data['data']['already_cancelled'] === true, 'cancelar de nuevo: idempotente');
$res = $ctl->run($req('GET'), 'config'); ok($res->data['data']['ready'] === true && $res->data['data']['payment_methods'] === ['cash'], 'config lista');
$g->cash = false; $res = $ctl->run($req('GET'), 'config'); ok($res->data['data']['ready'] === false && in_array('payment_not_compatible', $res->data['data']['blocking_reasons'], true), 'config informa pago incompatible'); $g->cash = true;
// excepción inesperada: 500 sin filtrar detalles internos
$boom = new RiderController(new RiderAuth(static fn($r) => 5), $m['q'], $m['b'], $m['c'], $m['r'], new class extends FakeGateway { public function form(int $id): ?array { throw new RuntimeException('SECRET db password=xyz'); } }, $m['s']);
$res = $boom->run($req('GET'), 'config'); ok($res->status === 500 && $res->data['code'] === 'INTERNAL_ERROR' && !str_contains(json_encode($res->data), 'xyz'), 'error interno: 500 sin filtrar detalles');
// límite de frecuencia en cotizaciones
reset_world(); $m = mk(); $ctl = new RiderController(new RiderAuth(static fn($r) => 5), $m['q'], $m['b'], $m['c'], $m['r'], $m['g'], $m['s']);
$last = null; for ($i = 0; $i < 21; $i++) { $last = $ctl->run($req('POST', $in()), 'quote'); }
ok($last->status === 429 && $last->data['code'] === 'RATE_LIMITED', 'límite de 20 cotizaciones / 10 min');

echo "== PlacesService\n";
reset_world(); $m = mk(); $urls = [];
$resp = ['status' => 'OK', 'predictions' => [['place_id' => 'ChIJabcdefghij', 'description' => 'x', 'structured_formatting' => ['main_text' => 'Newark Penn', 'secondary_text' => 'Newark, NJ']], ['description' => 'sin id']]];
$ps = new \GoRideRider\Services\PlacesService(function (string $u) use (&$urls, &$resp) { $urls[] = $u; return $resp; }, static fn() => 'KEY123', $m['g'], $m['s']);
$out = $ps->autocomplete('Newark', 40.7, -74.1, 'sess1234abcd');
ok(count($out) === 1 && $out[0]['primary'] === 'Newark Penn', 'autocomplete filtra sin place_id');
ok(str_contains($urls[0], 'key=KEY123') && str_contains($urls[0], 'language=es'), 'llave solo en la URL del servidor');
throwsCode(fn() => $ps->autocomplete('ab', null, null, ''), 'VALIDATION_ERROR', 'consulta demasiado corta');
$resp = ['status' => 'OVER_QUERY_LIMIT'];
throwsCode(fn() => $ps->autocomplete('Newark', null, null, ''), 'PLACES_UNAVAILABLE', 'estado de Google inválido => 503');
$resp = ['status' => 'OK', 'result' => ['geometry' => ['location' => ['lat' => 40.73, 'lng' => -74.17]], 'formatted_address' => 'Newark, NJ 07102, USA', 'address_components' => [['types' => ['postal_code'], 'long_name' => '07102', 'short_name' => '07102'], ['types' => ['country'], 'long_name' => 'United States', 'short_name' => 'US']]]];
$d = $ps->details('ChIJabcdefghij', 'sess1234abcd');
ok($d['lat'] === 40.73 && $d['zip_code'] === '07102' && $d['country_code'] === 'US', 'details con zip y país');
throwsCode(fn() => $ps->details('bad id!', ''), 'VALIDATION_ERROR', 'place_id inválido');
$noKey = new \GoRideRider\Services\PlacesService(fn($u) => $resp, static fn() => '', $m['g'], $m['s']);
throwsCode(fn() => $noKey->autocomplete('Newark', null, null, ''), 'PLACES_UNAVAILABLE', 'sin llave => 503');
$resp = ['status' => 'OK', 'results' => [['place_id' => 'ChIJrev1234567', 'formatted_address' => 'Calle 1', 'address_components' => []]]];
$rv = $ps->reverse(40.1, -74.2); ok($rv['lat'] === 40.1 && $rv['address'] === 'Calle 1', 'reverse conserva coordenadas pedidas');
throwsCode(fn() => $ps->reverse(99.0, 0.0), 'VALIDATION_ERROR', 'reverse con lat inválida');

echo "== Registro de rutas y aislamiento\n";
$GLOBALS['__routes'] = [];
$ctl->register();
$paths = array_map(fn($r) => $r[0] . $r[1], $GLOBALS['__routes']);
ok(count($paths) === 14, '14 rutas registradas');
ok(count(array_unique(array_map(fn($r) => $r[0], $GLOBALS['__routes']))) === 1 && $GLOBALS['__routes'][0][0] === 'goride-rider/v1', 'solo namespace goride-rider/v1 (no toca goride/v1 ni goride/v2)');
$src = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../goride-rider-api')) as $f) { if ($f->isFile() && str_ends_with((string) $f, '.php')) { $src .= file_get_contents((string) $f); } }
ok(!preg_match("/update_post_meta\([^)]*_goride_(live_status|assigned_driver_id|offer_state|driver_token)/", $src), 'el plugin nunca escribe estado de viaje, asignación ni token de conductor');
ok(!preg_match('/register_rest_route\([^;]*[\'"]goride\/v[12][\'"]/', $src), 'no registra rutas en namespaces existentes');
ok(!str_contains($src, 'goride_dispatch') && !str_contains($src, 'goride_notify_client_status') && !str_contains($src, 'goride_get_driver_fcm_token') && substr_count($src, 'FCMService())->send(') === 1, 'no toca despacho ni el token FCM del conductor (FCMService solo se invoca para avisar al pasajero)');
ok(!preg_match('/dbDelta|CREATE TABLE|\$wpdb->(insert|update|delete|query)/', $src), 'no crea tablas ni escribe con $wpdb');
ok(!str_contains($src, 'wp_create_nonce') && !preg_match('/get_param\([\'"]token[\'"]\)/', $src), 'no acepta token de reserva del cliente como credencial');

echo "\n== Moneda de CHBS en llamadas REST (ChbsGatewayLive) ==\n";
// Réplica fiel de CHBSCurrency::getFormCurrency()/getExchangeRate() del CHBS real (leídas del plugin del usuario).
if (!class_exists('CHBSCurrency')) {
    class CHBSCurrency
    {
        public static function getBaseCurrency() { return 'USD'; }
        public static function getFormCurrency() { return array_key_exists('currency', $_GET) ? $_GET['currency'] : null; }
        public static function getExchangeRate() { return self::getBaseCurrency() != self::getFormCurrency() ? 0 : 1; }
    }
    class CHBSPrice { public static function format($v, $c) { return '$' . number_format((float) $v, 2); } }
    class CHBSBooking
    {
        public function calculatePrice($data, $a, $b, $c)
        {
            $g = 30.14 * CHBSCurrency::getExchangeRate();
            return ['total' => ['sum' => ['gross' => ['value' => $g, 'format' => (string) $g], 'net' => ['value' => $g, 'format' => (string) $g]]]];
        }
        public function sendBooking($data, $form) { return CHBSCurrency::getExchangeRate() > 0 ? 555 : false; }
        public function createBilling($id) { return ['summary' => ['value_gross' => 30.14 * CHBSCurrency::getExchangeRate()]]; }
    }
}
unset($_GET['currency']);
ok((new CHBSBooking())->calculatePrice([], null, false, true)['total']['sum']['gross']['value'] == 0, 'sin moneda en el contexto CHBS da precio 0 (reproduce el fallo real)');
$live = new GoRideRider\Services\ChbsGatewayLive();
$p = $live->price(['meta' => []], []);
ok($p['gross'] > 30.0 && $p['currency'] === 'USD', 'con el contexto de moneda el precio de CHBS sale correcto [' . $p['gross'] . ' ' . $p['currency'] . ']');
ok(!array_key_exists('currency', $_GET), 'se restaura $_GET (no deja la moneda puesta)');
$_GET['currency'] = 'EUR';
$live->price(['meta' => []], []);
ok($_GET['currency'] === 'EUR', 'si ya había moneda en $_GET se restaura el valor original');
unset($_GET['currency']);
ok($live->create(['meta' => []], [], 1) === 555, 'crear la reserva también usa la moneda base');
ok(abs($live->bookingTotal(5) - 30.14) < 0.001, 'el total de la reserva también usa la moneda base');
ok(!array_key_exists('currency', $_GET), 'tras crear/leer total tampoco queda moneda en $_GET');


echo "== Avisos push al pasajero\n";
$GLOBALS['__users'] = [7 => ['email' => 'a@x.com', 'display' => 'Ana', 'meta' => []], 8 => ['email' => 'b@x.com', 'display' => 'Beto', 'meta' => []]];
$sent = [];
$push = new GoRideRider\Services\RiderPush(
    function (string $t, array $d, array $a) use (&$sent): bool { $sent[] = [$t, $d, $a]; return true; },
    static fn(int $b): int => $b === 900 ? 7 : 0
);
$TOK = str_repeat('a', 30) . ':APA91b-token_1';
throwsCode(fn() => $push->saveToken(7, 'corto', ''), 'VALIDATION_ERROR', 'token demasiado corto se rechaza');
throwsCode(fn() => $push->saveToken(7, str_repeat('x y', 20), ''), 'VALIDATION_ERROR', 'token con caracteres inválidos se rechaza');
$push->saveToken(7, $TOK, 'en-US');
ok(get_user_meta(7, 'goride_rider_fcm_token', true) === $TOK && get_user_meta(7, 'goride_rider_lang', true) === 'en', 'guarda token e idioma (en)');
$push->saveToken(8, $TOK, '');
ok(get_user_meta(7, 'goride_rider_fcm_token', true) === '' && get_user_meta(8, 'goride_rider_fcm_token', true) === $TOK, 'el mismo teléfono pasa a la cuenta nueva y se quita de la anterior');
$push->saveToken(7, $TOK, 'fr');
ok(get_user_meta(7, 'goride_rider_lang', true) === 'es' && get_user_meta(8, 'goride_rider_fcm_token', true) === '', 'idioma desconocido => es; el token vuelve a la cuenta 7');
update_user_meta(7, 'goride_rider_lang', 'es');
ok($push->notifyStatus(900, 'accepted') === true && $sent[0][1]['type'] === 'trip_accepted' && $sent[0][2]['title'] === 'Conductor en camino' && $sent[0][2]['channel_id'] === 'goride_rider_updates', 'aviso de conductor aceptó');
ok($push->notifyStatus(900, 'accepted') === false && count($sent) === 1, 'no se duplica el mismo aviso');
$push->onPostMeta(1, 900, '_goride_live_status', 'arrived_at_pickup');
ok(count($sent) === 2 && $sent[1][1]['type'] === 'trip_arrived', 'hook de estado: conductor llegó');
$push->onPostMeta(1, 900, '_goride_live_status', 'cancelled_by_user');
$push->onPostMeta(1, 900, 'otra_clave', 'finished');
ok(count($sent) === 2, 'cancelado por el pasajero u otras claves no envían aviso');
$push->onPostMeta(1, 900, '_goride_live_status', 'finished');
ok(count($sent) === 3 && $sent[2][1]['type'] === 'trip_finished', 'hook de estado: viaje finalizado');
$push->onChatMessage(900, 'client', 'hola', 5);
ok(count($sent) === 3, 'mensaje del propio pasajero no genera aviso');
$push->onChatMessage(900, 'driver', "  Ya\nestoy   afuera  ", 6);
ok(count($sent) === 4 && $sent[3][1]['type'] === 'chat_message' && $sent[3][2]['body'] === 'Ya estoy afuera' && $sent[3][1]['message_id'] === '6', 'mensaje del conductor: texto limpio y id');
$push->onChatMessage(900, 'driver', str_repeat('é', 300), 7);
ok(mb_strlen($sent[4][2]['body']) === 120, 'el texto del aviso se recorta a 120 caracteres');
ok($push->notifyStatus(901, 'accepted') === false && $push->notifyChat(901, 'hola', 1) === false, 'sin pasajero resoluble no se envía nada');
$push->clearToken(7);
ok($push->notifyChat(900, 'hola', 8) === false, 'sin token no se envía');
$boom = new GoRideRider\Services\RiderPush(function () { throw new RuntimeException('fcm caído'); }, static fn(int $b): int => 7);
$boom->saveToken(7, $TOK, 'es');
ok($boom->notifyChat(900, 'hola', 9) === false, 'si el envío falla no lanza excepción');
ok(GoRideRider\Services\RiderPush::text('trip_finished', 'en')[0] === 'Trip finished', 'textos en inglés');
// FCMService real (archivo a subir): sin alerta Android el mensaje NO cambia; con alerta añade android.notification
eval('namespace GoRide\Api\Services { ' . preg_replace('/^<\?php\s*declare\(strict_types=1\);\s*namespace [^;]+;/s', '', file_get_contents('/mnt/user-data/outputs/rider_push/FCMService.php')) . ' }');
$base = GoRide\Api\Services\FCMService::buildMessage('tok', ['type' => 'x']);
ok(!isset($base['message']['android']['notification']) && $base['message']['android']['priority'] === 'high', 'FCMService: sin alerta Android el mensaje del conductor no cambia');
$withAlert = GoRide\Api\Services\FCMService::buildMessage('tok', ['type' => 'x'], null, ['title' => 'T', 'body' => 'B', 'channel_id' => 'c1']);
ok($withAlert['message']['android']['notification'] === ['title' => 'T', 'body' => 'B', 'sound' => 'default', 'channel_id' => 'c1'] && $withAlert['message']['apns']['headers']['apns-push-type'] === 'background', 'FCMService: con alerta Android añade notification y no toca iOS');
$both = GoRide\Api\Services\FCMService::buildMessage('tok', ['type' => 'x', 'notice_id' => 'n1'], ['title' => 'T', 'body' => 'B'], ['title' => 'T', 'body' => 'B', 'channel_id' => 'c1']);
ok($both['message']['apns']['headers']['apns-push-type'] === 'alert' && $both['message']['apns']['payload']['aps']['alert']['title'] === 'T' && !isset($both['message']['apns']['payload']['aps']['content-available']) && $both['message']['android']['notification']['channel_id'] === 'c1', 'FCMService: con alerta iOS y Android el iPhone recibe alerta visible (apns alert) y Android su notification');


echo "== Modo demo (cuenta de revisión de Apple)\n";
reset_world();
$GLOBALS['__users'][9] = ['email' => 'apple@example.com', 'display' => 'Apple Review'];
$GLOBALS['__users'][5] = ['email' => 'ana@example.com', 'display' => 'Ana'];
$dg = new FakeGateway(); $ds = new Settings(); $dt = new QuoteToken('test-secret', 600); $dz = new ZoneGuard($dg);
$dr = new TripReader(static fn(int $id): ?float => $dg->bookingTotal($id));
$dcontact = static fn(int $u): array => ['first_name' => 'Ana', 'last_name' => 'P', 'email' => 'a@e.com', 'phone' => '+1973'];
$demoId = 9;
$demo = new \GoRideRider\Services\DemoMode(function () use (&$demoId): int { return $demoId; });
$dq = new QuoteService($dg, $ds, $dt, $dz);
$db = new BookingService($dg, $ds, $dt, $dz, $dr, $dcontact, $demo);
$dc = new CancelService($dr, static fn(int $id, string $tok): bool => (rest_do_request((function () use ($id, $tok) { $x = new WP_REST_Request('POST', '/goride/v1/cancel'); $x->set_body_params(['booking_id' => $id, 'token' => $tok]); return $x; })()))->get_data()['ok'] ?? false);
$postsBefore = $GLOBALS['__posts']; $metaBefore = $GLOBALS['__meta'];
$quote = $dq->quote(9, $in(), 1_000_000);
$r1 = $db->create(9, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'demo-key-0001'], 1_000_001);
ok($dg->createCalls === 0, 'DEMO: no se llama a CHBS create (cero reservas reales)');
ok($GLOBALS['__posts'] === $postsBefore && $GLOBALS['__meta'] === $metaBefore, 'DEMO: no se crea ningún post ni post meta (no hay hooks de despacho, FCM ni Telegram)');
ok($GLOBALS['__rest_calls'] === [], 'DEMO: no se invoca ninguna ruta REST interna');
ok($r1['trip']['booking_id'] === 2000000009 && $r1['trip']['status'] === 'searching' && $r1['replayed'] === false, 'DEMO: viaje simulado en búsqueda con id fuera del rango real');
$rr = $db->create(9, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'demo-key-0001'], 1_000_002);
ok($rr['replayed'] === true, 'DEMO: reintento idempotente');
throwsCode(fn() => $db->create(9, ['quote_id' => $quote['quote_id'], 'idempotency_key' => 'demo-key-0002'], 1_000_003), 'ACTIVE_TRIP_EXISTS', 'DEMO: un solo viaje activo');
$st = fn(int $t) => $demo->get(9, 2000000009, true, 1_000_001 + $t);
ok($st(0)['status'] === 'searching' && $st(0)['driver'] === null, 'DEMO: t=0 buscando');
ok($st(10)['status'] === 'driver_assigned' && $st(10)['driver']['first_name'] === 'Conductor Demo' && $st(10)['driver_location'] !== null, 'DEMO: t=10 conductor asignado con ubicación');
ok($st(35)['status'] === 'driver_arrived', 'DEMO: t=35 llegó');
ok($st(60)['status'] === 'finished' && $st(60)['is_terminal'] === true, 'DEMO: t=60 finalizado');
ok($demo->active(9, 1_000_001 + 60) === null && $demo->active(9, 1_000_001 + 10) !== null, 'DEMO: active solo mientras bloquea');
$c1 = $demo->cancel(9, 2000000009, 1_000_001 + 10);
ok($c1['trip']['status'] === 'cancelled' && $c1['already_cancelled'] === false && $demo->cancel(9, 2000000009, 1_000_001 + 11)['already_cancelled'] === true, 'DEMO: cancelar e idempotencia');
ok($GLOBALS['__posts'] === $postsBefore && $GLOBALS['__meta'] === $metaBefore && $dg->createCalls === 0 && $GLOBALS['__rest_calls'] === [], 'DEMO: tras ver, cancelar y finalizar sigue sin tocar CHBS, post meta ni REST interna');
// Otro usuario NO entra en modo demo: su reserva sigue siendo real.
$q5 = $dq->quote(5, $in(), 1_000_000);
$rb = $db->create(5, ['quote_id' => $q5['quote_id'], 'idempotency_key' => 'real-key-0001'], 1_000_001);
ok($dg->createCalls === 1 && $rb['trip']['booking_id'] < DemoMode::BASE_ID, 'USUARIO NORMAL: la reserva sigue creándose en CHBS con id real');
throwsCode(fn() => $demo->get(5, 2000000009, true, 1_000_010), 'TRIP_NOT_FOUND', 'USUARIO NORMAL: no puede ver el viaje demo');
throwsCode(fn() => $demo->cancel(5, 2000000009, 1_000_010), 'TRIP_NOT_FOUND', 'USUARIO NORMAL: no puede cancelar el viaje demo');
throwsCode(fn() => $demo->create(5, [], 'x', 1_000_010), 'TRIP_NOT_FOUND', 'USUARIO NORMAL: DemoMode::create rechaza usuarios no demo');
$demoId = 0; // modo apagado (valor por defecto): nadie es demo
ok(!$demo->isDemoUser(9) && !$demo->isDemoUser(0), 'APAGADO: sin GORIDE_RIDER_DEMO_USER_ID nadie es demo');
$GLOBALS['__rest_calls'] = []; $dg->createCalls = 0; $demoId = 9;
// Controlador: rutas HTTP
$dctl = new RiderController(new RiderAuth(static fn(WP_REST_Request $r): int => ($r->get_header('authorization') === 'Bearer u9') ? 9 : 5), $dq, $db, $dc, $dr, $dg, $ds, null, null, $demo);
$dreq = function (string $m_, array $p = [], string $tok = 'Bearer u9') { $r = new WP_REST_Request($m_); $r->params = $p; $r->headers['authorization'] = $tok; return $r; };
$dres = $dctl->run($dreq('GET'), 'active'); ok($dres->status === 200 && $dres->data['data']['trip'] === null, 'HTTP DEMO: active vacío tras cancelar');
$dq2 = $dq->quote(9, $in(), time());
$dres = $dctl->run($dreq('POST', ['quote_id' => $dq2['quote_id'], 'idempotency_key' => 'demo-key-0003']), 'book');
ok($dres->status === 201 && $dres->data['data']['trip']['booking_id'] === 2000000009 && $dg->createCalls === 0, 'HTTP DEMO: reserva => 201 simulada, sin CHBS');
$dreq9 = $dreq('GET'); $dreq9->params['id'] = '2000000009';
ok($dctl->run($dreq9, 'trip')->status === 200 && $dctl->run($dreq9, 'driver')->status === 200, 'HTTP DEMO: trip y driver');
$dres = $dctl->run($dreq9, 'chatToken'); ok($dres->status === 503 && $dres->data['code'] === 'CHAT_TOKEN_UNAVAILABLE', 'HTTP DEMO: sin chat real (503 controlado)');
$dreq5 = $dreq('GET', [], 'Bearer u5'); $dreq5->params['id'] = '2000000009';
ok($dctl->run($dreq5, 'trip')->status === 404 && $dctl->run($dreq5, 'cancel')->status === 404 && $dctl->run($dreq5, 'chatToken')->status === 404, 'HTTP USUARIO NORMAL: viaje demo => 404 (trip, cancel, chat-token)');
$dres = $dctl->run($dreq9, 'cancel'); ok($dres->status === 200 && $dres->data['data']['trip']['status'] === 'cancelled' && $GLOBALS['__rest_calls'] === [], 'HTTP DEMO: cancelar sin llamar a /goride/v1/cancel');


echo "== Mensajes no leídos del chat (servidor)\n";
$GLOBALS['__msgs'] = [ // id => [booking, sender]
    11 => [900, 'driver'], 12 => [900, 'client'], 13 => [900, 'driver'], 14 => [901, 'driver'], 15 => [900, 'driver'],
];
$cu = new ChatUnread(
    static function (int $b, int $after): int { return count(array_filter($GLOBALS['__msgs'], static fn($m, $id) => $m[0] === $b && $m[1] === 'driver' && $id > $after, ARRAY_FILTER_USE_BOTH)); },
    static function (int $b): int { $ids = array_keys(array_filter($GLOBALS['__msgs'], static fn($m) => $m[0] === $b)); return $ids ? max($ids) : 0; }
);
$GLOBALS['__users'][5]['meta'] = []; $GLOBALS['__users'][6]['meta'] = [];
ok($cu->count(5, 900) === 3 && $cu->count(5, 901) === 1 && $cu->count(5, 777) === 0, 'UNREAD: cuenta solo mensajes del conductor, por reserva (no mezcla viajes)');
ok($cu->markRead(5, 900, 13) === 1, 'UNREAD: leer hasta el id 13 deja 1 (el 15)');
ok($cu->markRead(5, 900, 11) === 1 && $cu->lastRead(5, 900) === 13, 'UNREAD: nunca retrocede');
ok($cu->markRead(5, 900, 999999) === 0 && $cu->lastRead(5, 900) === 15, 'UNREAD: un id inventado se limita al último mensaje real');
$GLOBALS['__msgs'][16] = [900, 'driver'];
ok($cu->count(5, 900) === 1, 'UNREAD: un mensaje nuevo posterior sí cuenta (no queda oculto)');
ok($cu->count(5, 901) === 1 && $cu->count(6, 900) === 4, 'UNREAD: el puntero es por pasajero y por reserva');
// Persistencia en servidor: otra instancia (otro teléfono / app reabierta) ve lo mismo
$cu2 = new ChatUnread(static fn(int $b, int $a): int => 0, static fn(int $b): int => 16);
ok($cu2->lastRead(5, 900) === 15, 'UNREAD: el puntero vive en el servidor (sobrevive a reabrir la app)');
// HTTP
reset_world();
$GLOBALS['__users'][5] = ['email' => 'ana@example.com', 'display' => 'Ana', 'meta' => []];
$GLOBALS['__users'][6] = ['email' => 'luis@example.com', 'display' => 'Luis', 'meta' => []];
$ug = new FakeGateway(); $us = new Settings(); $ut = new QuoteToken('test-secret', 600); $uz = new ZoneGuard($ug);
$ur = new TripReader(static fn(int $id): ?float => $ug->bookingTotal($id));
$uq = new QuoteService($ug, $us, $ut, $uz);
$ub = new BookingService($ug, $us, $ut, $uz, $ur, static fn(int $u): array => ['first_name' => 'Ana', 'last_name' => 'P', 'email' => 'a@e.com', 'phone' => '+1973']);
$uc = new CancelService($ur, static fn(int $id, string $tok): bool => true);
$uctl = new RiderController(new RiderAuth(static fn(WP_REST_Request $r): int => $r->get_header('authorization') === 'Bearer u6' ? 6 : 5), $uq, $ub, $uc, $ur, $ug, $us, null, null, null, $cu);
$uq5 = $uq->quote(5, $in(), time());
$trip = $ub->create(5, ['quote_id' => $uq5['quote_id'], 'idempotency_key' => 'unread-key-0001'], time());
$bid = $trip['trip']['booking_id'];
$GLOBALS['__msgs'] = [21 => [$bid, 'driver'], 22 => [$bid, 'driver'], 23 => [$bid, 'client']];
$GLOBALS['__users'][5]['meta'] = [];
$mk = function (int $uid, string $m = 'GET', array $p = []) { $r = new WP_REST_Request($m); $r->params = $p; $r->headers['authorization'] = 'Bearer u' . $uid; return $r; };
$GLOBALS['__current_user'] = 5;
$res = $uctl->run($mk(5, 'GET', ['id' => (string) $bid]), 'trip');
ok($res->status === 200 && $res->data['data']['trip']['chat_unread'] === 2, 'HTTP: /trips/{id} incluye chat_unread = 2');
$res = $uctl->run($mk(5, 'GET'), 'active');
ok($res->data['data']['trip']['chat_unread'] === 2, 'HTTP: /trips/active incluye chat_unread');
$res = $uctl->run($mk(5, 'POST', ['id' => (string) $bid, 'up_to_id' => 22]), 'chatRead');
ok($res->status === 200 && $res->data['data']['chat_unread'] === 0, 'HTTP: POST chat/read deja 0');
$GLOBALS['__msgs'][24] = [$bid, 'driver'];
$res = $uctl->run($mk(5, 'GET', ['id' => (string) $bid]), 'trip');
ok($res->data['data']['trip']['chat_unread'] === 1, 'HTTP: llega otro mensaje => vuelve a 1');
$GLOBALS['__current_user'] = 6;
$res = $uctl->run($mk(6, 'POST', ['id' => (string) $bid, 'up_to_id' => 24]), 'chatRead');
ok($res->status === 404, 'HTTP: otro pasajero no puede marcar leído un viaje ajeno (404)');
ok($cu->lastRead(5, $bid) === 22, 'HTTP: el puntero ajeno no cambió');


echo "== Registro técnico seguro de push\n";
reset_world();
$GLOBALS['__users'] = [7 => ['email' => 'a@x.com', 'display' => 'Ana', 'meta' => []], 9 => ['email' => 'c@x.com', 'display' => 'Cris', 'meta' => []]];
$dg2 = new GoRideRider\Services\PushDiagnostics();
$TOKD = str_repeat('z', 40) . ':APA91b-SECRETO_NO_LOGUEAR';
$sentD = 0;
$pushD = new GoRideRider\Services\RiderPush(
    function (string $t, array $d, array $a) use (&$sentD, $dg2, $TOKD): bool {
        $sentD++;
        // Simula la respuesta de FCM que vería 'http_api_debug' (incluso con el token dentro del texto del error).
        $dg2->onHttp(['response' => ['code' => 403], 'body' => json_encode(['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'SenderId mismatch for ' . $TOKD]])], 'response', 'Requests', [], 'https://fcm.googleapis.com/v1/projects/otro-proyecto/messages:send');
        return false;
    },
    static fn(int $b): int => $b === 900 ? 7 : ($b === 901 ? 9 : 0),
    $dg2
);
$pushD->saveToken(7, $TOKD, 'es');
$pushD->notifyChat(900, 'Hola, ya llegué', 55);
$e = $dg2->entries(); $last = end($e);
ok($sentD === 1 && $last['event'] === 'chat_message' && $last['user_id'] === 7, 'DIAG: registra evento y usuario destinatario');
ok($last['token'] === 'presente (' . strlen($TOKD) . ' caracteres)', 'DIAG: token presente, sin imprimirlo');
ok($last['project'] === 'otro-proyecto' && $last['http'] === 403 && $last['fcm_code'] === 'PERMISSION_DENIED', 'DIAG: proyecto, HTTP y código de FCM');
ok(str_contains($last['fcm_message'], '[token]') && !str_contains(json_encode($dg2->entries()), $TOKD), 'DIAG: el token NUNCA queda en el registro (ni dentro del mensaje de FCM)');
ok(str_starts_with($last['state'], 'FALLÓ'), 'DIAG: estado final FALLÓ cuando FCM rechaza');
$pushD->notifyChat(901, 'hola', 56); // usuario 9 sin token
$e = $dg2->entries(); $last = end($e);
ok($last['user_id'] === 9 && str_contains($last['state'], 'sin token') === false && str_contains($last['state'], 'no tiene token'), 'DIAG: omitido porque el pasajero no tiene token');
$pushD->notifyChat(999, 'hola', 57); // reserva sin pasajero
$e = $dg2->entries(); $last = end($e);
ok(str_contains($last['state'], 'no se encontró el pasajero'), 'DIAG: omitido porque no se halló al pasajero de la reserva');
$okD = new GoRideRider\Services\RiderPush(function (): bool { return true; }, static fn(int $b): int => 7, $dg2);
$GLOBALS['__users'][7]['meta']['goride_rider_fcm_token'] = $TOKD;
ok($okD->sendTest(7) === true, 'DIAG: sendTest envía al token del usuario');
$e = $dg2->entries(); $last = end($e);
ok($last['event'] === 'admin_test' && str_starts_with($last['state'], 'ENVIADO'), 'DIAG: estado final ENVIADO');
ok($okD->sendTest(9) === false, 'DIAG: sendTest sin token no envía nada');
for ($i = 0; $i < 60; $i++) { $dg2->note('x', 1, 'n' . $i); }
ok(count($dg2->entries()) === 40, 'DIAG: el registro conserva solo las últimas 40 entradas');
$GLOBALS['__options'] = [];
$other = new GoRideRider\Services\PushDiagnostics();
$other->onHttp(['response' => ['code' => 200], 'body' => '{}'], 'response', 'Requests', [], 'https://fcm.googleapis.com/v1/projects/p/messages:send');
$other->onHttp(['response' => ['code' => 200], 'body' => '{}'], 'response', 'Requests', [], 'https://ejemplo.com/otra');
ok($other->entries() === [], 'DIAG: sin envío en curso, las llamadas HTTP ajenas se ignoran');

echo "\n$pass pruebas correctas, $fail fallidas\n";
exit($fail === 0 ? 0 : 1);
