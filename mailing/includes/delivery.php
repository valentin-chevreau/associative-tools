<?php
declare(strict_types=1);

/**
 * mailing/includes/delivery.php — Suivi de la remise réelle des messages, à partir du journal du serveur de messagerie (Postfix).
 *
 * Principe : chaque message part avec un Message-ID connu (colonne message_id). Postfix écrit dans son journal
 * « QUEUEID: message-id=<…> » puis « QUEUEID: to=<…>, relay=…, status=sent|deferred|bounced (réponse du serveur) ».
 * La tâche mailing/cron/sync_delivery.php relit ce journal et inscrit le résultat sur chaque ligne.
 * Pour les envois antérieurs au suivi (pas de message_id), --backfill les retrouve par adresse + heure d'envoi.
 *
 * Limite assumée : on connaît la réponse du serveur du destinataire (accepté, différé, refusé), pas ce qu'il en fait
 * ensuite (dossier courrier indésirable, ouverture).
 */

/** Statuts de remise → [libellé, ton de pastille]. */
function mailing_delivery_labels(): array {
    return [
        'delivered' => ['Remis', 'green'],
        'deferred'  => ['En attente (nouvel essai)', 'amber'],
        'bounced'   => ['Refusé', 'red'],
    ];
}

/** Les colonnes de suivi existent-elles (migration 006) ? */
function mailing_delivery_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $pdo->query("SELECT message_id, delivery_status, delivery_detail, delivery_at FROM mailing_recipients LIMIT 0");
        $pdo->query("SELECT message_id, delivery_status, delivery_detail, delivery_at FROM mailing_auto_log LIMIT 0");
        return $ready = true;
    } catch (Throwable) {
        return $ready = false;
    }
}

/** Fichiers du journal, du plus récent au plus ancien : base, base.1, base.2.gz, … */
function mailing_delivery_log_files(string $base, bool $all): array {
    $out = [];
    if (is_file($base)) $out[] = $base;
    if (is_file($base . '.1')) $out[] = $base . '.1';
    if ($all) {
        for ($i = 2; $i <= 12; $i++) {
            if (is_file($base . '.' . $i . '.gz')) $out[] = $base . '.' . $i . '.gz';
            elseif (is_file($base . '.' . $i)) $out[] = $base . '.' . $i;
        }
    }
    return $out;
}

/** Horodatage d'une ligne de journal : « 2026-11-26T13:14:02.68+01:00 » ou « Nov 26 13:14:02 ». */
function mailing_delivery_ts(string $tok, string $rest): ?int {
    if (preg_match('/^\d{4}-\d{2}-\d{2}T/', $tok)) {
        $t = strtotime($tok);
        return $t === false ? null : $t;
    }
    if (preg_match('/^[A-Z][a-z]{2}$/', $tok) && preg_match('/^\s*(\d{1,2})\s+(\d{2}:\d{2}:\d{2})/', $rest, $m)) {
        $t = strtotime($tok . ' ' . $m[1] . ' ' . $m[2]);
        return $t === false ? null : $t;
    }
    return null;
}

/**
 * Lit le journal et regroupe les lignes par numéro de file d'attente.
 * @return array<string,array{mid:?string,to:?string,status:?string,detail:string,first:?int,last:?int}>
 */
function mailing_delivery_parse(array $files, int $tailBytes = 0): array {
    $q = [];
    $touch = static function (string $id, ?int $ts) use (&$q): void {
        if (!isset($q[$id])) $q[$id] = ['mid' => null, 'to' => null, 'status' => null, 'detail' => '', 'first' => $ts, 'last' => $ts];
        if ($ts !== null) { $q[$id]['first'] = $q[$id]['first'] === null ? $ts : min($q[$id]['first'], $ts); $q[$id]['last'] = max((int)$q[$id]['last'], $ts); }
    };
    // Du plus ancien au plus récent, pour que la dernière ligne l'emporte.
    foreach (array_reverse($files) as $f) {
        $gz = str_ends_with($f, '.gz');
        $h = $gz ? @gzopen($f, 'rb') : @fopen($f, 'rb');
        if (!$h) continue;
        if ($tailBytes > 0 && !$gz) {
            $size = (int)@filesize($f);
            if ($size > $tailBytes) { fseek($h, $size - $tailBytes); fgets($h); }   // saute la ligne coupée
        }
        while (($line = $gz ? gzgets($h) : fgets($h)) !== false) {
            if (strpos($line, ' postfix/') === false) continue;
            if (!preg_match('/^(\S+)\s+(.*?)\bpostfix\/(\w+)\[\d+\]:\s+([0-9A-Za-z]{8,}):\s+(.*)$/s', $line, $m)) continue;
            [, $tok, $mid, $svc, $id, $body] = $m;
            $ts = mailing_delivery_ts($tok, $mid);
            if (preg_match('/^message-id=(<[^>]+>)/', $body, $mm)) {
                $touch($id, $ts); $q[$id]['mid'] = $mm[1];
            } elseif (preg_match('/\bto=<([^>]*)>.*?\bstatus=(sent|deferred|bounced)\s*\((.*)\)\s*$/s', $body, $mm)) {
                $touch($id, $ts);
                $q[$id]['to'] = mb_strtolower($mm[1], 'UTF-8');
                $q[$id]['status'] = $mm[2];
                $q[$id]['detail'] = trim(preg_replace('/\s+/', ' ', $mm[3]));
            } elseif (preg_match('/\bstatus=expired, returned to sender/', $body)) {
                $touch($id, $ts);
                $q[$id]['status'] = 'bounced';
                $q[$id]['detail'] = 'Abandonné après plusieurs jours d\'essais' . ($q[$id]['detail'] !== '' ? ' — ' . $q[$id]['detail'] : '');
            } elseif (preg_match('/^from=<[^>]*>, size=/', $body)) {
                $touch($id, $ts);
            }
        }
        $gz ? gzclose($h) : fclose($h);
    }
    return $q;
}

function mailing_delivery_map(string $s): string {
    return $s === 'sent' ? 'delivered' : $s;
}

/**
 * Met à jour les lignes (newsletters et messages automatiques).
 * @return array{checked:int,updated:int,matched:int,error:?string}
 */
function mailing_delivery_sync(PDO $pdo, string $logFile, bool $backfill = false, int $tolerance = 180): array {
    $res = ['checked' => 0, 'updated' => 0, 'matched' => 0, 'error' => null];
    if (!is_readable($logFile)) {
        $res['error'] = is_file($logFile)
            ? "Journal Postfix illisible ($logFile) : droits insuffisants pour la tâche planifiée."
            : "Journal Postfix introuvable ($logFile).";
        return $res;
    }
    $files = mailing_delivery_log_files($logFile, $backfill);
    $q = mailing_delivery_parse($files, $backfill ? 0 : 24 * 1024 * 1024);

    $mid2q = [];
    $to2q = [];
    foreach ($q as $id => $r) {
        if ($r['mid'] !== null) $mid2q[$r['mid']] = $id;
        if ($backfill && $r['to'] !== null && $r['first'] !== null) $to2q[$r['to']][] = $id;
    }

    // décalage entre l'heure de la base et UTC (sent_at est écrit par NOW())
    $dbOff = (int)$pdo->query("SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())")->fetchColumn();

    $targets = [
        // table => [colonne statut d'envoi, valeur « envoyé », colonne d'erreur, colonne date d'envoi]
        'mailing_recipients' => ['status', 'sent', 'error', 'sent_at'],
        'mailing_auto_log'   => ['status', 'sent', 'error', 'sent_at'],
    ];
    foreach ($targets as $table => [$stCol, $stSent, $errCol, $dateCol]) {
        $upd = $pdo->prepare("UPDATE $table SET message_id = COALESCE(message_id, ?), delivery_status = ?, delivery_detail = ?, delivery_at = FROM_UNIXTIME(?)
                              , $stCol = IF(? = 'bounced', 'failed', $stCol), $errCol = IF(? = 'bounced', ?, $errCol) WHERE id = ?");
        $apply = static function (int $rowId, ?string $mid, array $r) use ($upd, &$res): void {
            $ds = mailing_delivery_map((string)$r['status']);
            $detail = mb_substr((string)$r['detail'], 0, 255);
            $upd->execute([$mid, $ds, $detail, (int)($r['last'] ?? time()), $ds, $ds, $detail, $rowId]);
            $res['updated']++;
        };

        if (!$backfill) {
            $st = $pdo->query("SELECT id, message_id FROM $table
                WHERE message_id IS NOT NULL AND (delivery_status IS NULL OR delivery_status = 'deferred')
                  AND $dateCol >= NOW() - INTERVAL 8 DAY ORDER BY id DESC LIMIT 5000");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $res['checked']++;
                $id = $mid2q[$row['message_id']] ?? null;
                if ($id === null || $q[$id]['status'] === null) continue;
                $res['matched']++;
                $apply((int)$row['id'], null, $q[$id]);
            }
        } else {
            $cut = $pdo->quote(date('Y-m-d H:i:s', min(array_filter(array_column($q, 'first')) ?: [time()]) + $dbOff - 3600));
            $st = $pdo->query("SELECT id, email, $dateCol AS d FROM $table
                WHERE message_id IS NULL AND $stCol = '$stSent' AND $dateCol IS NOT NULL AND $dateCol >= $cut ORDER BY id");
            $used = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $res['checked']++;
                $email = mb_strtolower((string)$row['email'], 'UTF-8');
                $t = strtotime((string)$row['d'] . ' UTC') - $dbOff;
                $best = null; $bestGap = $tolerance + 1;
                foreach ($to2q[$email] ?? [] as $id) {
                    if (isset($used[$id]) || $q[$id]['status'] === null) continue;
                    $gap = abs((int)$q[$id]['first'] - $t);
                    if ($gap < $bestGap) { $best = $id; $bestGap = $gap; }
                }
                if ($best === null) continue;
                $used[$best] = true;
                $res['matched']++;
                $apply((int)$row['id'], $q[$best]['mid'], $q[$best]);
            }
        }
    }
    return $res;
}
