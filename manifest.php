<?php
declare(strict_types=1);
require_once __DIR__ . '/shared/org.php';

// manifest.php — manifeste d'application web (installation sur l'écran d'accueil : iPhone, Android, ordinateur).
// Volontairement sans connexion ni session : le navigateur le lit sans cookie. Même logique de préfixe que suite_base().

$path = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$base = strpos($path, '/preprod-tools/') === 0 ? '/preprod-tools' : '/tools';
$v = (int)@filemtime(__DIR__ . '/assets/icons/icon-512.png');

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=3600');
echo json_encode([
    'name'             => 'Suite ' . suite_org_short(),
    'short_name'       => suite_org_short(),
    'description'      => "Outils de l'association " . suite_org_short() . " : planning, adhésions, dons, mailing.",
    'lang'             => 'fr',
    'id'               => $base . '/',
    'start_url'        => $base . '/index.php',
    'scope'            => $base . '/',
    'display'          => 'standalone',
    'orientation'      => 'any',
    'background_color' => '#fdf8f0',
    'theme_color'      => '#1a1510',
    'icons'            => [
        ['src' => $base . '/assets/icons/icon-192.png?v=' . $v,          'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => $base . '/assets/icons/icon-512.png?v=' . $v,          'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => $base . '/assets/icons/icon-maskable-512.png?v=' . $v, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
