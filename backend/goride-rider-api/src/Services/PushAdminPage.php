<?php

declare(strict_types=1);

namespace GoRideRider\Services;

/**
 * Página «Herramientas > GoRide Push» (solo administradores): estado de la configuración,
 * últimos envíos y un botón de PRUEBA que manda un aviso al token del usuario indicado.
 * Nunca muestra tokens ni credenciales. Solo escribe el registro de diagnóstico.
 */
final class PushAdminPage
{
    public const ACTION = 'goride_rider_push_test';

    /** @param callable():RiderPush $push */
    public function __construct(private readonly PushDiagnostics $diag, private $push)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_management_page('GoRide Push', 'GoRide Push', 'manage_options', 'goride-rider-push', [$this, 'render']);
        });
        add_action('admin_post_' . self::ACTION, [$this, 'handleTest']);
    }

    public function handleTest(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('No autorizado', '', ['response' => 403]);
        }
        check_admin_referer(self::ACTION);
        $uid = (int) ($_POST['user_id'] ?? 0);
        ($this->push)()->sendTest($uid);
        wp_safe_redirect(admin_url('tools.php?page=goride-rider-push&probado=' . $uid));
        exit;
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('No autorizado', '', ['response' => 403]);
        }
        echo '<div class="wrap"><h1>GoRide Push (pasajeros)</h1>';
        echo '<h2>Configuración de envío</h2><table class="widefat striped" style="max-width:720px"><tbody>';
        foreach ($this->diag->config() as $k => $v) {
            echo '<tr><td>' . esc_html($k) . '</td><td><strong>' . esc_html($v) . '</strong></td></tr>';
        }
        echo '</tbody></table>';
        echo '<h2>Enviar aviso de prueba</h2><p>Manda un aviso real SOLO al teléfono de ese usuario (no avisa a conductores ni crea viajes).</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        echo '<input type="number" name="user_id" min="1" placeholder="ID de usuario" required> ';
        echo '<button class="button button-primary">Enviar prueba</button></form>';
        echo '<h2>Últimos envíos (más reciente arriba)</h2><table class="widefat striped"><thead><tr><th>Hora (UTC)</th><th>Evento</th><th>Usuario</th><th>Token</th><th>Proyecto</th><th>HTTP</th><th>Código FCM</th><th>Mensaje FCM</th><th>Estado</th></tr></thead><tbody>';
        foreach (array_reverse($this->diag->entries()) as $e) {
            echo '<tr>';
            foreach (['at', 'event', 'user_id', 'token', 'project', 'http', 'fcm_code', 'fcm_message', 'state'] as $k) {
                echo '<td>' . esc_html((string) ($e[$k] ?? '')) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
}
