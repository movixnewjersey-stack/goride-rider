<?php

declare(strict_types=1);

namespace GoRideRider\Services;

use GoRideRider\Support\RiderException;
use GoRideRider\Support\TripState;

/**
 * Modo demo SOLO para la cuenta de prueba de la revisión de Apple.
 *
 * Garantías (verificadas por pruebas):
 *  - Apagado por defecto: solo actúa si wp-config.php define GORIDE_RIDER_DEMO_USER_ID
 *    con el ID de UNA cuenta; para cualquier otro usuario no hace nada.
 *  - NO crea reservas CHBS, NO escribe post meta, NO llama al despacho, a FCM, a Telegram
 *    ni a rutas REST internas. El viaje simulado vive en un único user meta de la propia cuenta demo.
 *  - Los ids de viaje demo (>= BASE_ID) no existen como reservas reales; el resto de la API
 *    ignora este modo.
 */
final class DemoMode
{
    public const META = 'goride_rider_demo_trip';
    public const BASE_ID = 2000000000;

    /** Segundos desde la solicitud para cada fase del viaje simulado. */
    public const T_ASSIGNED = 8;
    public const T_ARRIVED = 30;
    public const T_FINISHED = 50;

    /** @var callable():int */
    private $demoUserId;

    /** @param callable():int $demoUserId ID de la cuenta demo (0 = modo apagado) */
    public function __construct(callable $demoUserId)
    {
        $this->demoUserId = $demoUserId;
    }

    public function isDemoUser(int $userId): bool
    {
        $id = (int) ($this->demoUserId)();

        return $id > 0 && $userId === $id;
    }

    public static function isDemoTripId(int $tripId): bool
    {
        return $tripId >= self::BASE_ID;
    }

    public static function tripIdFor(int $userId): int
    {
        return self::BASE_ID + $userId;
    }

    /** ¿Este id de viaje es el viaje demo de ESTE usuario demo? */
    public function owns(int $userId, int $tripId): bool
    {
        return $this->isDemoUser($userId) && $tripId === self::tripIdFor($userId);
    }

    /**
     * @param array<string,mixed> $quote cotización ya verificada (firmada por el servidor)
     * @return array{trip:array<string,mixed>,replayed:bool}
     */
    public function create(int $userId, array $quote, string $idem, int $now): array
    {
        if (!$this->isDemoUser($userId)) {
            throw new RiderException('TRIP_NOT_FOUND');
        }
        $cur = $this->load($userId);
        if ($cur !== null && ($cur['idem'] ?? '') === $idem) {
            return ['trip' => $this->toArray($userId, $cur, $now), 'replayed' => true];
        }
        if ($cur !== null && TripState::blocksNewRequest($this->state($cur, $now))) {
            throw new RiderException('ACTIVE_TRIP_EXISTS', ['trip' => $this->toArray($userId, $cur, $now)]);
        }
        $rec = [
            'idem' => $idem, 'created' => $now, 'cancelled_at' => 0,
            'pu' => (array) ($quote['pu'] ?? []), 'do' => (array) ($quote['do'] ?? []),
            'gross' => (float) ($quote['gross'] ?? 0), 'cur' => (string) ($quote['cur'] ?? 'USD'),
        ];
        update_user_meta($userId, self::META, wp_json_encode_demo($rec));

        return ['trip' => $this->toArray($userId, $rec, $now), 'replayed' => false];
    }

    /** @return null|array<string,mixed> viaje demo que bloquea nuevas solicitudes, o null */
    public function active(int $userId, ?int $now = null): ?array
    {
        $now ??= time();
        $rec = $this->load($userId);
        if ($rec === null || !TripState::blocksNewRequest($this->state($rec, $now))) {
            return null;
        }

        return $this->toArray($userId, $rec, $now);
    }

    /** @return array<string,mixed> */
    public function get(int $userId, int $tripId, bool $withLocation = true, ?int $now = null): array
    {
        $rec = $this->owns($userId, $tripId) ? $this->load($userId) : null;
        if ($rec === null) {
            throw new RiderException('TRIP_NOT_FOUND');
        }

        return $this->toArray($userId, $rec, $now ?? time(), $withLocation);
    }

    /** @return array{trip:array<string,mixed>,already_cancelled:bool} */
    public function cancel(int $userId, int $tripId, ?int $now = null): array
    {
        $now ??= time();
        $rec = $this->owns($userId, $tripId) ? $this->load($userId) : null;
        if ($rec === null) {
            throw new RiderException('TRIP_NOT_FOUND');
        }
        $state = $this->state($rec, $now);
        if ($state === TripState::CANCELLED) {
            return ['trip' => $this->toArray($userId, $rec, $now), 'already_cancelled' => true];
        }
        if (!TripState::isCancelable($state)) {
            throw new RiderException('TRIP_NOT_CANCELABLE');
        }
        $rec['cancelled_at'] = $now;
        update_user_meta($userId, self::META, wp_json_encode_demo($rec));

        return ['trip' => $this->toArray($userId, $rec, $now), 'already_cancelled' => false];
    }

    /** @param array<string,mixed> $rec */
    private function state(array $rec, int $now): string
    {
        if ((int) ($rec['cancelled_at'] ?? 0) > 0) {
            return TripState::CANCELLED;
        }
        $e = $now - (int) ($rec['created'] ?? $now);

        return match (true) {
            $e >= self::T_FINISHED => TripState::FINISHED,
            $e >= self::T_ARRIVED => TripState::DRIVER_ARRIVED,
            $e >= self::T_ASSIGNED => TripState::DRIVER_ASSIGNED,
            default => TripState::SEARCHING,
        };
    }

    /**
     * @param array<string,mixed> $rec
     * @return array<string,mixed>
     */
    private function toArray(int $userId, array $rec, int $now, bool $withLocation = true): array
    {
        $state = $this->state($rec, $now);
        $pu = (array) $rec['pu'];
        $do = (array) $rec['do'];
        $hasDriver = TripState::hasDriver($state);
        $location = null;
        if ($withLocation && $hasDriver && isset($pu['lat'], $pu['lng'])) {
            // El conductor simulado se acerca en línea recta al punto de recogida.
            $span = max(1, self::T_ARRIVED - self::T_ASSIGNED);
            $p = $state === TripState::DRIVER_ARRIVED ? 1.0 : min(1.0, max(0.0, ($now - (int) $rec['created'] - self::T_ASSIGNED) / $span));
            $location = [
                'lat' => round((float) $pu['lat'] + 0.012 * (1 - $p), 6),
                'lng' => round((float) $pu['lng'] + 0.008 * (1 - $p), 6),
                'accuracy_m' => 10.0, 'updated_at' => gmdate('c', $now), 'age_seconds' => 0,
            ];
        }

        return [
            'booking_id' => self::tripIdFor($userId),
            'status' => $state,
            'status_raw' => ['live' => 'demo', 'offer' => 'demo'],
            'status_at' => gmdate('c', $now),
            'pickup' => $this->point($pu),
            'dropoff' => $this->point($do),
            'price' => ['total' => round((float) $rec['gross'], 2), 'currency' => (string) $rec['cur']],
            'payment_method' => 'cash',
            'vehicle_name' => 'Automóvil',
            'driver' => $hasDriver || $state === TripState::FINISHED ? ['id' => 0, 'first_name' => 'Conductor Demo', 'photo_url' => null] : null,
            'driver_location' => $location,
            'can_cancel' => TripState::isCancelable($state),
            'is_terminal' => TripState::isTerminal($state),
            'server_time' => gmdate('c', $now),
        ];
    }

    /**
     * @param array<string,mixed> $p
     * @return null|array{lat:?float,lng:?float,address:?string}
     */
    private function point(array $p): ?array
    {
        if ($p === []) {
            return null;
        }

        return [
            'lat' => isset($p['lat']) ? (float) $p['lat'] : null,
            'lng' => isset($p['lng']) ? (float) $p['lng'] : null,
            'address' => isset($p['address']) ? (string) $p['address'] : null,
        ];
    }

    /** @return null|array<string,mixed> */
    private function load(int $userId): ?array
    {
        $raw = get_user_meta($userId, self::META, true);
        $rec = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($rec) && isset($rec['created'], $rec['pu'], $rec['do']) ? $rec : null;
    }
}

/** Codifica el registro demo (sin depender de funciones de WordPress). */
function wp_json_encode_demo(array $rec): string
{
    return json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}
