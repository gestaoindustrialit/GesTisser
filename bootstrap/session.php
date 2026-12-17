<?php
declare(strict_types=1);

if (defined('TASKFORCE_BOOTSTRAP_SESSION_LOADED')) {
    return;
}
define('TASKFORCE_BOOTSTRAP_SESSION_LOADED', true);

define('SHOPFLOOR_PIN_SECONDS', 11 * 3600);

function shopfloor_begin_pin_session()
{
    $_SESSION['login_mode'] = 'pin';
    $_SESSION['pin_expires_at'] = time() + SHOPFLOOR_PIN_SECONDS;
    // Keep the ID briefly past expiry so the server can redirect late submissions.
    $params = session_get_cookie_params();
    $path = $params['path'];
    if (PHP_VERSION_ID >= 70300) {
        unset($params['lifetime']);
        $params['expires'] = $_SESSION['pin_expires_at'] + 60;
        setcookie(session_name(), session_id(), $params);
        return;
    }
    setcookie(session_name(), session_id(), $_SESSION['pin_expires_at'] + 60,
        $path, $params['domain'], $params['secure'], $params['httponly']);
}

if (!function_exists('taskforce_start_session')) {
    function taskforce_start_session()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $session = app_config('session', []);
        session_name((string) ($session['name'] ?? 'gestisser_session'));
        $cookieLifetime = (int) ($session['lifetime'] ?? 28800);
        $cookiePath = '/';
        $cookieDomain = '';
        $cookieSecure = (bool) ($session['secure'] ?? false);
        $cookieHttpOnly = (bool) ($session['httponly'] ?? true);
        $cookieSameSite = (string) ($session['samesite'] ?? 'Lax');

        if (PHP_VERSION_ID >= 70300) {
            session_set_cookie_params([
                'lifetime' => $cookieLifetime,
                'path' => $cookiePath,
                'domain' => $cookieDomain,
                'secure' => $cookieSecure,
                'httponly' => $cookieHttpOnly,
                'samesite' => $cookieSameSite,
            ]);
        } else {
            $legacyPath = $cookiePath;
            if ($cookieSameSite !== '') {
                $legacyPath .= '; SameSite=' . $cookieSameSite;
            }
            session_set_cookie_params($cookieLifetime, $legacyPath, $cookieDomain, $cookieSecure, $cookieHttpOnly);
        }

        // Every request can collect other sessions in the same PHP storage.
        if ((int) ini_get('session.gc_maxlifetime') < SHOPFLOOR_PIN_SECONDS + 60) {
            ini_set('session.gc_maxlifetime', (string) (SHOPFLOOR_PIN_SECONDS + 60));
        }
        session_start();

        $now = time();
        $timeout = (int) ($session['inactivity_timeout'] ?? 1800);
        $lastSeen = (int) ($_SESSION['_last_seen_at'] ?? $now);
        if (($_SESSION['login_mode'] ?? '') === 'pin') {
            if (!isset($_SESSION['pin_expires_at'])) {
                // Sessions opened before deployment used Lisbon local time.
                $login = DateTime::createFromFormat('Y-m-d H:i:s', (string) ($_SESSION['login_at'] ?? ''), new DateTimeZone('Europe/Lisbon'));
                $_SESSION['pin_expires_at'] = $login ? $login->getTimestamp() + SHOPFLOOR_PIN_SECONDS : 0;
            }
            if ($now >= $_SESSION['pin_expires_at']) {
                session_unset();
                session_regenerate_id(true);
                header('Location: login.php?mode=pin', true, 303);
                exit;
            }
        } elseif ($now - $lastSeen > $timeout) {
            session_unset();
            session_destroy();
            session_start();
        }
        $_SESSION['_last_seen_at'] = $now;

        if (!isset($_SESSION['_initiated'])) {
            session_regenerate_id(true);
            $_SESSION['_initiated'] = time();
        }
    }
}

taskforce_start_session();
