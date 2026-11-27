<?php

declare(strict_types=1);

namespace GoRideRider\Services;

/**
 * Registro técnico SEGURO de los avisos push al pasajero.
 *
 * Guarda (error_log + las últimas 40 entradas en una opción de WordPress):
 * evento, usuario destinatario, token presente/ausente (NUNCA el token), proyecto de Firebase,
 * respuesta HTTP de FCM, código y mensaje de error de FCM y estado final del envío.
 * No registra tokens, claves, contraseñas ni credenciales. Nunca lanza excepciones.
 */
final class PushDiagnostics
{
    public const OPTION = 'goride_rider_push_log';
    public const MAX = 40;

    /** @var null|array<string,mixed> envío en curso */
    private ?array $ctx = null;

    /** @var null|array<string,mixed> última respuesta HTTP de FCM del envío en curso */
    private ?array $http = null;

    /** Entrada suelta (p. ej. «se omitió el envío porque falta el token»). */
    public function note(string $event, int $userId, string $state, array $extra = []): void
    {
        $this->write(array_merge([
            'event' => $event, 'user_id' => $userId, 'state' => $state,
        ], $extra));
    }

    /** Antes de llamar a FCM: deja el contexto para asociarle la respuesta HTTP. */
    public function begin(string $event, int $userId, string $token): void
    {
        $this->ctx = ['event' => $event, 'user_id' => $userId, 'token' => $token !== '' ? $token : null];
        $this->http = null;
    }

    /** Después de llamar a FCM: escribe una sola entrada con el resultado completo. */
    public function finish(bool $ok): void
    {
        $c = $this->ctx;
        $h = $this->http;
        $this->ctx = null;
        $this->http = null;
        if ($c === null) {
            return;
        }
        $entry = [
            'event' => $c['event'], 'user_id' => $c['user_id'],
            'token' => $c['token'] !== null ? 'presente (' . strlen((string) $c['token']) . ' caracteres)' : 'ausente',
            'project' => $h['project'] ?? $this->configuredProject(),
            'http' => $h['http'] ?? null, 'fcm_code' => $h['code'] ?? null, 'fcm_message' => $h['message'] ?? null,
            'state' => $ok ? 'ENVIADO (FCM aceptó el mensaje)' : 'FALLÓ',
        ];
        if (!$ok && $h === null) {
            $entry['fcm_message'] = 'No hubo respuesta de FCM: falta la clase FCMService, la configuración (GORIDE_FCM_*) o falló la red/OAuth. Ver error_log "[GoRide API][FCMService]".';
        }
        $this->write($entry, (string) ($c['token'] ?? ''));
    }

    /**
     * Engancha 'http_api_debug' de WordPress: ($response, $context, $class, $args, $url).
     * Solo mira las llamadas a FCM durante un envío del pasajero.
     *
     * @param mixed $response
     */
    public function onHttp($response, $context = '', $class = '', $args = [], $url = ''): void
    {
        if ($this->ctx === null || !is_string($url) || preg_match('#^https://fcm\.googleapis\.com/v1/projects/([^/]+)/messages:send#', $url, $m) !== 1) {
            return;
        }
        $h = ['project' => $m[1], 'http' => null, 'code' => null, 'message' => null];
        if (is_array($response)) {
            $h['http'] = (int) ($response['response']['code'] ?? 0);
            $body = json_decode((string) ($response['body'] ?? ''), true);
            if (is_array($body) && isset($body['error']) && is_array($body['error'])) {
                $h['code'] = (string) ($body['error']['status'] ?? '');
                $h['message'] = (string) ($body['error']['message'] ?? '');
            }
        } elseif (is_object($response) && method_exists($response, 'get_error_message')) {
            $h['message'] = 'Error de red: ' . $response->get_error_message();
        }
        $this->http = $h;
    }

    /** @return list<array<string,mixed>> */
    public function entries(): array
    {
        $v = get_option(self::OPTION, []);

        return is_array($v) ? array_values($v) : [];
    }

    /** @return array<string,string> estado de la configuración de envío (sin secretos). */
    public function config(): array
    {
        $path = defined('GORIDE_FCM_SERVICE_ACCOUNT_PATH') ? (string) GORIDE_FCM_SERVICE_ACCOUNT_PATH : '';

        return [
            'Clase FCMService (goride-api)' => class_exists('\\GoRide\\Api\\Services\\FCMService') ? 'sí' : 'NO',
            'GORIDE_FCM_PROJECT_ID' => $this->configuredProject(),
            'Archivo de cuenta de servicio' => $path === '' ? 'constante NO definida' : (is_readable($path) ? 'existe y es legible' : 'NO existe / no legible'),
            'goride_get_booking_user_id()' => function_exists('goride_get_booking_user_id') ? 'sí' : 'NO',
        ];
    }

    private function configuredProject(): string
    {
        return defined('GORIDE_FCM_PROJECT_ID') ? (string) GORIDE_FCM_PROJECT_ID : '(no definido)';
    }

    /** @param array<string,mixed> $entry */
    private function write(array $entry, string $secret = ''): void
    {
        try {
            $entry = ['at' => gmdate('c')] + $entry;
            foreach ($entry as $k => $v) {
                if (is_string($v)) {
                    // Nunca dejar el token ni textos largos en el registro.
                    if ($secret !== '') {
                        $v = str_replace($secret, '[token]', $v);
                    }
                    $entry[$k] = function_exists('mb_substr') ? mb_substr($v, 0, 300) : substr($v, 0, 300);
                }
            }
            $log = $this->entries();
            $log[] = $entry;
            update_option(self::OPTION, array_slice($log, -self::MAX), false);
            error_log('[GORIDE-RIDER][push] ' . json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } catch (\Throwable $e) {
            // El registro jamás debe romper un viaje.
        }
    }
}
