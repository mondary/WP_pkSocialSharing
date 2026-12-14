<?php
/**
 * Plugin Name: PK Social Token Alerts
 * Description: Envoie un e-mail dédié quand un token de partage social expire ou est refusé.
 * Version: 2026.12.22
 * Author: cmondary
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Adresse de destination. Par défaut l'adresse admin du site.
 */
function pk_social_token_alert_email(): string {
	$to = (string) apply_filters('pk_social_token_alert_email', get_option('admin_email'));
	return is_email($to) ? $to : '';
}

function pk_social_smtp_password(): string {
	return (string) get_option('pk_social_smtp_password', '');
}

/**
 * Configure PHPMailer en SMTP o2switch uniquement pour nos alertes.
 */
function pk_social_smtp_configure($phpmailer): void {
	$password = pk_social_smtp_password();
	if ($password === '') {
		return;
	}
	$phpmailer->isSMTP();
	$phpmailer->Host = (string) apply_filters('pk_social_smtp_host', 'vivaldi.o2switch.net');
	$phpmailer->Port = (int) apply_filters('pk_social_smtp_port', 465);
	$phpmailer->SMTPAuth = true;
	$phpmailer->Username = (string) apply_filters('pk_social_smtp_username', 'punchline@pouark.com');
	$phpmailer->Password = $password;
	$phpmailer->SMTPSecure = 'ssl';
	$phpmailer->From = (string) apply_filters('pk_social_smtp_from', 'punchline@pouark.com');
	$phpmailer->FromName = 'Mondary Social Alerts';
}

function pk_social_send_mail(string $to, string $subject, string $body): bool {
	add_action('phpmailer_init', 'pk_social_smtp_configure');
	$sent = wp_mail($to, $subject, $body, ['Content-Type: text/plain; charset=UTF-8']);
	remove_action('phpmailer_init', 'pk_social_smtp_configure');
	return (bool) $sent;
}

/**
 * Détecte les erreurs qui imposent une reconnexion OAuth / un nouveau token.
 */
function pk_social_token_error(string $network, string $message): bool {
	$m = strtolower($message);
	if ($m === '') {
		return false;
	}
	$token_words = ['token', 'oauth', 'refresh', 'expir', 'unauthorized', 'non connecté', 'non connecte'];
	$has_token_word = false;
	foreach ($token_words as $word) {
		if (strpos($m, $word) !== false) {
			$has_token_word = true;
			break;
		}
	}
	if (!$has_token_word) {
		return false;
	}
	if ($network === 'linkedin') {
		return strpos($m, 'token') !== false || strpos($m, '401') !== false || strpos($m, 'refresh') !== false;
	}
	if ($network === 'x') {
		return strpos($m, '401') !== false
			|| strpos($m, '403') !== false
			|| strpos($m, 'token') !== false
			|| strpos($m, 'oauth') !== false
			|| strpos($m, 'non connecté') !== false
			|| strpos($m, 'non connecte') !== false;
	}
	if (in_array($network, ['facebook', 'instagram', 'threads'], true)) {
		return strpos($m, 'expir') !== false || strpos($m, '401') !== false || strpos($m, '403') !== false || strpos($m, 'token') !== false;
	}
	if ($network === 'medium') {
		return strpos($m, 'token') !== false || strpos($m, '401') !== false || strpos($m, '403') !== false;
	}
	return false;
}

/**
 * Envoie l'alerte, au plus une fois toutes les 12 h par réseau.
 */
function pk_social_token_alert(string $network, string $message): bool {
	$to = pk_social_token_alert_email();
	if ($to === '') {
		return false;
	}
	$throttle_key = 'pk_social_token_alert_' . sanitize_key($network);
	if (get_transient($throttle_key)) {
		return false;
	}

	$site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
	$labels = [
		'linkedin' => 'LinkedIn',
		'x' => 'X',
		'facebook' => 'Facebook',
		'instagram' => 'Instagram',
		'threads' => 'Threads',
		'medium' => 'Medium',
	];
	$label = $labels[$network] ?? strtoupper($network);

	$subject = sprintf('[%s] %s : token à reconnecter', $site, $label);
	$body = "Un token de partage social doit être reconnecté.\n\n";
	$body .= "Réseau : " . $label . "\n";
	$body .= "Heure : " . wp_date('Y-m-d H:i:s') . "\n";
	$body .= "Erreur : " . $message . "\n\n";
	$body .= "Reconnecter : " . admin_url('admin.php?page=mondary-social-publisher&network=' . rawurlencode($network)) . "\n";
	$body .= "Si l'ancien slug est encore actif : " . admin_url('admin.php?page=pk-socialsharing&network=' . rawurlencode($network)) . "\n";

	$sent = pk_social_send_mail($to, $subject, $body);
	if ($sent) {
		set_transient($throttle_key, 1, 12 * HOUR_IN_SECONDS);
		update_option('pk_social_last_token_alert', [
			'network' => $network,
			'at' => time(),
			'message' => $message,
		], false);
	} else {
		error_log('PK Social Token Alerts: envoi SMTP échoué pour ' . $network);
	}
	return (bool) $sent;
}

/**
 * Surveille les mises à jour d'options du plugin social.
 */
add_action('updated_option', function ($option, $old_value, $value) {
	if ($option !== 'pkliap_options' || !is_array($value)) {
		return;
	}
	$old = is_array($old_value) ? $old_value : [];
	$map = [
		'linkedin' => 'last_share_error',
		'x' => 'last_x_error',
		'facebook' => 'last_fb_error',
		'instagram' => 'last_ig_error',
		'threads' => 'last_threads_error',
		'medium' => 'last_medium_error',
	];
	foreach ($map as $network => $key) {
		$new_msg = trim((string) ($value[$key] ?? ''));
		$old_msg = trim((string) ($old[$key] ?? ''));
		if ($new_msg === '' || $new_msg === $old_msg) {
			continue;
		}
		if (pk_social_token_error($network, $new_msg)) {
			pk_social_token_alert($network, $new_msg);
		}
	}
}, 10, 3);

/**
 * Routes de test et de configuration réservées aux administrateurs.
 */
add_action('rest_api_init', function () {
	register_rest_route('pk-token-alerts/v1', '/test', [
		'methods' => 'POST',
		'permission_callback' => static function () {
			return current_user_can('manage_options');
		},
		'callback' => static function () {
			$to = pk_social_token_alert_email();
			if ($to === '') {
				return new WP_REST_Response(['ok' => false, 'error' => 'Adresse e-mail admin invalide.'], 200);
			}
			$ok = pk_social_send_mail(
				$to,
				'[Mondary] Test alerte token',
				"Test de l'alerte token PK Social.\n\nHeure : " . wp_date('Y-m-d H:i:s') . "\nDestinataire : " . $to . "\n"
			);
			return new WP_REST_Response(['ok' => (bool) $ok, 'to' => $to, 'smtp' => pk_social_smtp_password() !== ''], 200);
		},
	]);

	register_rest_route('pk-token-alerts/v1', '/config', [
		'methods' => 'POST',
		'permission_callback' => static function () {
			return current_user_can('manage_options');
		},
		'callback' => static function (WP_REST_Request $request) {
			$password = (string) $request->get_param('smtp_password');
			if ($password === '') {
				return new WP_REST_Response(['ok' => false, 'error' => 'Mot de passe SMTP manquant.'], 400);
			}
			update_option('pk_social_smtp_password', $password, false);
			return new WP_REST_Response(['ok' => true, 'smtp' => true], 200);
		},
	]);

	register_rest_route('pk-token-alerts/v1', '/status', [
		'methods' => 'GET',
		'permission_callback' => static function () {
			return current_user_can('manage_options');
		},
		'callback' => static function () {
			return new WP_REST_Response([
				'version' => '2026.12.22',
				'email' => pk_social_token_alert_email(),
				'smtp' => pk_social_smtp_password() !== '',
				'last' => get_option('pk_social_last_token_alert', []),
			], 200);
		},
	]);
});
