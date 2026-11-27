<?php
/**
 * Plugin Name: GoRide Rider API
 * Description: API segura para la app nativa de pasajeros (cotización, reserva, viaje activo, conductor, chat-token y cancelación). Independiente de goride-api, goride-live y goride-dispatch: no los modifica.
 * Version: 1.0.0
 * Requires PHP: 8.1
 * Author: GoRide
 *
 * Dependencias en tiempo de ejecución (solo lectura / reutilización):
 *  - goride-api   : AuthMiddleware (login Bearer v2)
 *  - goride-live  : goride_get_or_create_token(), POST /goride/v1/cancel
 *  - Chauffeur Booking System (CHBS)
 * Desactivar este plugin revierte el cambio por completo: no crea tablas ni opciones permanentes.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GORIDE_RIDER_API_VERSION', '1.0.0');
define('GORIDE_RIDER_API_DIR', __DIR__);

foreach ([
    'Support/RiderException', 'Support/Geo', 'Support/QuoteToken', 'Support/TripState',
    'Services/ChbsGateway', 'Services/ChbsGatewayLive', 'Services/Settings', 'Services/ZoneGuard',
    'Services/ChbsDataBuilder', 'Services/TripReader', 'Services/QuoteService', 'Services/DemoMode', 'Services/ChatUnread', 'Services/PushDiagnostics', 'Services/PushAdminPage', 'Services/BookingService',
    'Services/CancelService', 'Services/PlacesService', 'Services/RiderAuth', 'Services/RiderPush', 'Rest/RiderController',
] as $goride_rider_file) {
    require_once __DIR__ . '/src/' . $goride_rider_file . '.php';
}
unset($goride_rider_file);

/**
 * Avisos push al pasajero. Se engancha a eventos que YA existen (cambio de
 * _goride_live_status y, si goride-live lo emite, goride_chat_message_inserted).
 * No modifica ninguna lógica existente; si algo falla, solo se registra.
 */
$goride_rider_diag = new \GoRideRider\Services\PushDiagnostics();
add_action('http_api_debug', [$goride_rider_diag, 'onHttp'], 10, 5);

$goride_rider_push = static function () use ($goride_rider_diag): \GoRideRider\Services\RiderPush {
    static $instance = null;
    if ($instance === null) {
        $instance = new \GoRideRider\Services\RiderPush(
            static function (string $token, array $data, array $alert): bool {
                if (!class_exists('\\GoRide\\Api\\Services\\FCMService')) {
                    return false;
                }

                // 3.er parámetro: alerta visible en iPhone (APNs); 4.º: alerta visible en Android.
                return (new \GoRide\Api\Services\FCMService())->send($token, $data, ['title' => $alert['title'], 'body' => $alert['body']], $alert);
            },
            static fn(int $bookingId): int => function_exists('goride_get_booking_user_id') ? (int) goride_get_booking_user_id($bookingId) : 0,
            $goride_rider_diag
        );
    }

    return $instance;
};
foreach (['added_post_meta', 'updated_post_meta'] as $goride_rider_hook) {
    add_action($goride_rider_hook, static function ($metaId, $postId, $metaKey, $value) use ($goride_rider_push): void {
        if ($metaKey === '_goride_live_status' && get_post_type((int) $postId) === 'chbs_booking') {
            $goride_rider_push()->onPostMeta($metaId, $postId, $metaKey, $value);
        }
    }, 10, 4);
}
unset($goride_rider_hook);
add_action('goride_chat_message_inserted', static function ($bookingId, $sender, $message, $messageId = 0) use ($goride_rider_push): void {
    $goride_rider_push()->onChatMessage($bookingId, $sender, $message, $messageId);
}, 10, 4);

// Cuenta eliminada (plugin goride-account-deletion): se retira el token de avisos de esa cuenta.
foreach (['added_user_meta', 'updated_user_meta'] as $goride_rider_hook) {
    add_action($goride_rider_hook, static function ($metaId, $userId, $metaKey): void {
        if ($metaKey === 'goride_account_deleted_at') {
            delete_user_meta((int) $userId, \GoRideRider\Services\RiderPush::META_TOKEN);
            delete_user_meta((int) $userId, \GoRideRider\Services\RiderPush::META_LANG);
        }
    }, 10, 3);
}
unset($goride_rider_hook);

(new \GoRideRider\Services\PushAdminPage($goride_rider_diag, $goride_rider_push))->register();

add_action('rest_api_init', static function () use ($goride_rider_push): void {
    $settings = new \GoRideRider\Services\Settings();
    $chbs = new \GoRideRider\Services\ChbsGatewayLive();
    $tokens = new \GoRideRider\Support\QuoteToken($settings->secret(), $settings->quoteTtlSeconds());
    $zones = new \GoRideRider\Services\ZoneGuard($chbs);
    $reader = new \GoRideRider\Services\TripReader(static fn(int $id): ?float => $chbs->bookingTotal($id));

    $demo = new \GoRideRider\Services\DemoMode(static fn(): int => $settings->demoUserId());

    $contact = static function (int $userId): array {
        $u = get_userdata($userId);
        if (!$u) {
            return [];
        }
        $phone = (string) get_user_meta($userId, 'phone', true);
        if ($phone === '') {
            $phone = (string) get_user_meta($userId, 'billing_phone', true);
        }
        $first = (string) get_user_meta($userId, 'first_name', true);
        $last = (string) get_user_meta($userId, 'last_name', true);

        return [
            'first_name' => trim($first) !== '' ? $first : (string) $u->display_name,
            'last_name'  => trim($last) !== '' ? $last : '-',
            'email'      => (string) $u->user_email,
            'phone'      => $phone,
        ];
    };

    // Cancelación: reutiliza EXACTAMENTE la ruta existente POST /goride/v1/cancel (misma lógica y hooks).
    $cancelExecutor = static function (int $bookingId, string $clientToken): bool {
        $req = new \WP_REST_Request('POST', '/goride/v1/cancel');
        $req->set_body_params(['booking_id' => $bookingId, 'token' => $clientToken]);
        $res = rest_do_request($req);
        $data = $res->get_data();

        return !$res->is_error() && is_array($data) && !empty($data['ok']);
    };

    (new \GoRideRider\Rest\RiderController(
        new \GoRideRider\Services\RiderAuth(),
        new \GoRideRider\Services\QuoteService($chbs, $settings, $tokens, $zones),
        new \GoRideRider\Services\BookingService($chbs, $settings, $tokens, $zones, $reader, $contact, $demo),
        new \GoRideRider\Services\CancelService($reader, $cancelExecutor),
        $reader,
        $chbs,
        $settings,
        new \GoRideRider\Services\PlacesService(
            static function (string $url): ?array {
                $res = wp_remote_get($url, ['timeout' => 8]);
                if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
                    return null;
                }
                $j = json_decode((string) wp_remote_retrieve_body($res), true);

                return is_array($j) ? $j : null;
            },
            static fn(): string => class_exists('CHBSOption') ? (string) \CHBSOption::getOption('google_map_api_key') : '',
            $chbs,
            $settings
        ),
        $goride_rider_push(),
        $demo,
        new \GoRideRider\Services\ChatUnread(
            static function (int $bookingId, int $afterId): int {
                global $wpdb;
                $t = $wpdb->prefix . 'goride_messages';

                return (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM $t WHERE booking_id=%d AND sender='driver' AND id>%d",
                    $bookingId,
                    $afterId
                ));
            },
            static function (int $bookingId): int {
                global $wpdb;
                $t = $wpdb->prefix . 'goride_messages';

                return (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(id) FROM $t WHERE booking_id=%d", $bookingId));
            }
        )
    ))->register();
});
