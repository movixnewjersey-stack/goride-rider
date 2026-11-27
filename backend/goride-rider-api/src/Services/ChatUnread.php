<?php

declare(strict_types=1);

namespace GoRideRider\Services;

/**
 * Mensajes del conductor que el pasajero aún no ha leído, por viaje.
 *
 * El «hasta dónde leyó» se guarda en el SERVIDOR (user meta de la cuenta del pasajero, una
 * clave por reserva), no en el teléfono: sobrevive a cerrar la app, reinstalar o cambiar de móvil.
 * No toca CHBS ni la tabla de mensajes (solo la lee) ni escribe post meta de reservas.
 */
final class ChatUnread
{
    public const META_PREFIX = 'goride_rider_chat_read_';

    /** @var callable(int,int):int  mensajes del CONDUCTOR con id > $afterId en la reserva */
    private $countDriverAfter;

    /** @var callable(int):int  id del último mensaje de la reserva (0 si no hay) */
    private $maxId;

    /**
     * @param callable(int,int):int $countDriverAfter
     * @param callable(int):int $maxId
     */
    public function __construct(callable $countDriverAfter, callable $maxId)
    {
        $this->countDriverAfter = $countDriverAfter;
        $this->maxId = $maxId;
    }

    public function lastRead(int $userId, int $bookingId): int
    {
        return max(0, (int) get_user_meta($userId, self::META_PREFIX . $bookingId, true));
    }

    public function count(int $userId, int $bookingId): int
    {
        return max(0, (int) ($this->countDriverAfter)($bookingId, $this->lastRead($userId, $bookingId)));
    }

    /**
     * Marca como leído hasta [$upToId]. Solo avanza (nunca retrocede) y nunca pasa del último
     * mensaje existente: un valor inventado no puede ocultar mensajes futuros.
     */
    public function markRead(int $userId, int $bookingId, int $upToId): int
    {
        $up = min(max(0, $upToId), max(0, (int) ($this->maxId)($bookingId)));
        if ($up > $this->lastRead($userId, $bookingId)) {
            update_user_meta($userId, self::META_PREFIX . $bookingId, $up);
        }

        return $this->count($userId, $bookingId);
    }
}
