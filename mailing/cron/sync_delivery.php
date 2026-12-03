<?php
declare(strict_types=1);

// mailing/cron/sync_delivery.php
//
// Relit le journal de Postfix et inscrit, pour chaque message envoyé, s'il a été remis, différé ou refusé par le serveur
// du destinataire (Outlook, Gmail…). Affiché dans Mailing → Historique (détail d'une newsletter) et File d'envoi.
//
// Usage (CLI uniquement) :
//   php sync_delivery.php                 # passage normal (les derniers jours)
//   php sync_delivery.php --backfill      # rattrape l'historique : retrouve les envois passés par adresse + heure
//   php sync_delivery.php --log=/var/log/mail.log --tolerance=180
//
// Le journal /var/log/mail.log n'est lisible que par root et le groupe « adm ». Sans donner ce groupe au serveur web :
//   * * * * * root setpriv --reuid=www-data --regid=www-data --groups=adm,www-data php /chemin/vers/mailing/cron/sync_delivery.php >> /var/log/mailing_sync.log 2>&1
// (variable SUITE_ENV_FILE comme pour send_queue.php ; MAIL_LOG_FILE dans le .env pour un autre chemin de journal.)

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Ce script ne peut être exécuté qu'en ligne de commande.\n");
}

require_once dirname(__DIR__, 2) . '/shared/bootstrap.php';
require_once dirname(__DIR__) . '/includes/automations.php';
require_once dirname(__DIR__) . '/includes/delivery.php';
date_default_timezone_set(MAILING_TZ);

$backfill = false; $tolerance = 180; $log = '';
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--backfill') $backfill = true;
    elseif (preg_match('/^--tolerance=(\d{1,4})$/', $arg, $m)) $tolerance = (int)$m[1];
    elseif (preg_match('/^--log=(.+)$/', $arg, $m)) $log = $m[1];
}
if ($log === '') {
    $log = (string)(getenv('MAIL_LOG_FILE') ?: '');
    if ($log === '' && function_exists('suite_load_env_file') && function_exists('suite_env_path')) {
        $log = trim((string)(suite_load_env_file(suite_env_path())['MAIL_LOG_FILE'] ?? ''));
    }
    if ($log === '') $log = '/var/log/mail.log';
}

$pdo = _bootstrap_get_pdo();
if (!($pdo instanceof PDO)) { fwrite(STDERR, "Connexion base de données indisponible.\n"); exit(1); }
if (!mailing_tables_ready($pdo)) exit(0);
if (!mailing_delivery_ready($pdo)) { fwrite(STDERR, "Migration 006 (suivi de remise) pas encore exécutée.\n"); exit(0); }

$beat = static function (int $n, ?string $err) use ($pdo): void {
    try {
        $pdo->prepare("INSERT INTO mailing_cron_state (name, last_run_at, last_sent, last_failed, last_error) VALUES ('sync_delivery', NOW(), ?, 0, ?)
            ON DUPLICATE KEY UPDATE last_run_at = NOW(), last_sent = VALUES(last_sent), last_failed = 0, last_error = VALUES(last_error)")
            ->execute([$n, $err !== null ? mb_substr($err, 0, 255) : null]);
    } catch (Throwable) {
    }
};

if ((int)$pdo->query("SELECT GET_LOCK('mailing_sync_delivery', 0)")->fetchColumn() !== 1) exit(0);
try {
    $r = mailing_delivery_sync($pdo, $log, $backfill, $tolerance);
    $beat($r['updated'], $r['error']);
    if ($r['error'] !== null) { fwrite(STDERR, date('c') . ' ' . $r['error'] . "\n"); exit(1); }
    if ($backfill || $r['updated']) {
        echo date('c') . ($backfill ? ' rattrapage' : ' suivi') . " : {$r['checked']} message(s) examiné(s), {$r['matched']} retrouvé(s), {$r['updated']} mis à jour\n";
    }
} catch (Throwable $e) {
    $beat(0, $e->getMessage());
    throw $e;
} finally {
    $pdo->query("SELECT RELEASE_LOCK('mailing_sync_delivery')");
}
